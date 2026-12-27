<?php

namespace App\Services\Users;

use App\Models\ActeMariage;
use App\Models\ActeNaissance;
use App\Models\DemandeVgt;
use App\Models\ExtraitMariage;
use App\Models\ExtraitNaissance;
use App\Models\Mairie;
use App\Models\Moto;
use App\Models\Proprietaire;
use App\Models\Recette;
use App\Models\TarifVgt;
use App\Models\User;
use App\Models\Versement;
use App\Models\VignetteYear;
use App\Services\Audit\ActivityLogger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Suppression DÉFINITIVE par le superadmin, sans récupération possible :
 * - d'un compte, avec tout ce qu'il a produit (vignettes, actes, extraits, recettes, versements, motos et propriétaires
 *   créés, accès, photo, lignes d'audit) ;
 * - d'une mairie entière, avec tous ses comptes et tous ses registres.
 *
 * Exception voulue à la règle « le journal d'audit ne se supprime pas » (D11) : il ne reste qu'une ligne disant qui a
 * supprimé et combien. Tout ou rien (une transaction) : si le compte MySQL de production n'a pas le droit DELETE sur
 * activity_logs, rien n'est supprimé. Les autres rôles gardent la suppression douce.
 */
class DataPurger
{
    /** Tables d'une mairie, dans l'ordre imposé par les clés étrangères. */
    private const MAIRIE_TABLES = [
        'recettes' => Recette::class, 'versements' => Versement::class,
        'extraits_naissance' => ExtraitNaissance::class, 'extraits_mariage' => ExtraitMariage::class,
        'actes_naissance' => ActeNaissance::class, 'actes_mariage' => ActeMariage::class,
        'demandes_vgt' => DemandeVgt::class, 'motos' => Moto::class, 'proprietaires' => Proprietaire::class,
        'tarifs_vgt' => TarifVgt::class, 'vignette_years' => VignetteYear::class,
    ];

    public function __construct(private readonly ActivityLogger $logger) {}

    /**
     * @return array<string, int> nombre de lignes supprimées par type de donnée
     *
     * @throws AuthorizationException
     */
    public function purgeUser(User $actor, User $target): array
    {
        $this->assertSuperadmin($actor);
        if ($target->isSuperadmin()) {
            throw new AuthorizationException('Un compte superadmin ne se supprime pas avec ses données.');
        }

        $photo = $target->photo_path;

        $counts = DB::transaction(function () use ($actor, $target) {
            $counts = $this->purgeData(User::query()->lockForUpdate()->findOrFail($target->getKey()));
            $this->logger->log('users.purged', 'users', 'Compte supprimé définitivement avec ses données', new: $counts, actor: $actor);

            return $counts;
        });

        Storage::disk('public')->delete(array_filter([$photo]));

        return $counts;
    }

    /**
     * @return array<string, int> nombre de lignes supprimées par table
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function purgeMairie(User $actor, Mairie $mairie): array
    {
        $this->assertSuperadmin($actor);
        $id = $mairie->getKey();
        $files = DB::table('users')->where('mairie_id', $id)->pluck('photo_path')->push($mairie->logo_path, $mairie->monument_path)->filter()->all();

        $counts = DB::transaction(function () use ($actor, $mairie, $id) {
            Mairie::query()->lockForUpdate()->findOrFail($id);
            $users = User::withTrashed()->where('mairie_id', $id)->lockForUpdate()->get();
            $this->assertNoWorkElsewhere($users, $id);

            // L'audit d'abord : il se retrouve par les lignes encore présentes.
            $audit = DB::table('activity_logs')->where('mairie_id', $id)
                ->orWhereIn('user_id', $users->modelKeys())
                ->orWhere(fn ($q) => $q->where('subject_type', $mairie->getMorphClass())->where('subject_id', $id))
                ->orWhere(fn ($q) => $q->where('subject_type', (new User)->getMorphClass())->whereIn('subject_id', $users->modelKeys()))
                ->orWhere(fn ($q) => $q->whereIn('action', ['auth.login_failed', 'auth.lockout'])->whereIn('new_values->phone', $users->pluck('phone')))
                ->delete();
            foreach (self::MAIRIE_TABLES as $table => $class) {
                $audit += DB::table('activity_logs')->where('subject_type', (new $class)->getMorphClass())
                    ->whereIn('subject_id', DB::table($table)->where('mairie_id', $id)->select('id'))->delete();
            }

            $counts = [];
            foreach (array_keys(self::MAIRIE_TABLES) as $table) {
                $counts[$table] = DB::table($table)->where('mairie_id', $id)->delete();
            }
            $users->each(fn (User $user) => $this->deleteAccount($user));
            DB::table('mairies')->where('id', $id)->delete();

            $counts += ['comptes' => $users->count(), 'audit' => $audit];
            $this->logger->log('mairies.purged', 'mairies', "Mairie « {$mairie->name} » supprimée définitivement avec ses données", new: $counts, actor: $actor);

            return $counts;
        });

        Storage::disk('public')->delete($files);

        return $counts;
    }

    private function assertSuperadmin(User $actor): void
    {
        if (! $actor->isSuperadmin()) {
            throw new AuthorizationException('Seul le superadmin peut supprimer définitivement des données.');
        }
    }

    /**
     * Un agent muté a pu travailler dans une autre mairie : supprimer son compte toucherait aux registres de celle-ci.
     *
     * @param  Collection<int, User>  $users
     *
     * @throws ValidationException
     */
    private function assertNoWorkElsewhere(Collection $users, int $mairieId): void
    {
        $columns = [
            ['recettes', 'user_id'], ['versements', 'agent_id'], ['versements', 'received_by'], ['extraits_naissance', 'user_id'],
            ['extraits_mariage', 'user_id'], ['actes_naissance', 'user_id'], ['actes_mariage', 'user_id'], ['demandes_vgt', 'user_id'],
        ];
        $elsewhere = collect($columns)->flatMap(fn (array $c) => DB::table($c[0])->where('mairie_id', '!=', $mairieId)
            ->whereIn($c[1], $users->pluck('id'))->distinct()->pluck($c[1]))->unique();

        if ($elsewhere->isNotEmpty()) {
            $names = $users->whereIn('id', $elsewhere)->pluck('name')->implode(', ');

            throw ValidationException::withMessages(['mairie' => "Rien n'a été supprimé : {$names} a aussi travaillé dans une autre mairie. Rattachez ce compte à l'autre mairie, puis recommencez."]);
        }
    }

    /** @return array<string, int> */
    private function purgeData(User $user): array
    {
        $id = $user->getKey();

        $naissances = $this->ids('actes_naissance', 'user_id', [$id]);
        $mariages = $this->ids('actes_mariage', 'user_id', [$id]);
        $vignettes = $this->ids('demandes_vgt', 'user_id', [$id]);
        // Ses extraits, et ceux délivrés par d'autres sur ses actes.
        $extraitsN = $this->ids('extraits_naissance', 'user_id', [$id])->merge($this->ids('extraits_naissance', 'acte_naissance_id', $naissances))->unique()->values();
        $extraitsM = $this->ids('extraits_mariage', 'user_id', [$id])->merge($this->ids('extraits_mariage', 'acte_mariage_id', $mariages))->unique()->values();

        $recettes = $this->ids('recettes', 'user_id', [$id]);
        foreach ([[DemandeVgt::class, $vignettes], [ExtraitNaissance::class, $extraitsN], [ExtraitMariage::class, $extraitsM]] as [$class, $ids]) {
            $recettes = $recettes->merge(DB::table('recettes')->where('subject_type', (new $class)->getMorphClass())->whereIn('subject_id', $ids)->pluck('id'));
        }
        $recettes = $recettes->unique()->values();

        $versements = $this->ids('versements', 'agent_id', [$id])->merge($this->ids('versements', 'received_by', [$id]))->unique()->values();
        $touched = DB::table('recettes')->whereIn('id', $recettes)->whereNotNull('versement_id')->distinct()->pluck('versement_id')->diff($versements)->values();

        // Motos et propriétaires n'ont pas d'auteur en base : c'est l'audit qui dit lesquels ce compte a créés.
        $createdMotos = $this->createdBy($id, Moto::class);
        $createdOwners = $this->createdBy($id, Proprietaire::class);
        $vignetteMotos = DB::table('demandes_vgt')->whereIn('id', $vignettes)->get(['moto_id', 'vgt_year']);

        // Caisse : les recettes d'autres agents reçues par ce compte redeviennent « à verser ».
        DB::table('recettes')->whereIn('id', $recettes)->delete();
        DB::table('recettes')->whereIn('versement_id', $versements)->update(['versement_id' => null]);
        DB::table('versements')->whereIn('id', $versements)->delete();
        $emptied = collect();
        foreach ($touched as $versementId) {
            $left = DB::table('recettes')->where('versement_id', $versementId);
            if ((clone $left)->doesntExist()) {
                DB::table('versements')->where('id', $versementId)->delete();
                $emptied->push($versementId);

                continue;
            }
            DB::table('versements')->where('id', $versementId)->update(['amount' => (clone $left)->sum('amount'), 'recettes_count' => (clone $left)->count()]);
        }
        $versements = $versements->merge($emptied);

        DB::table('extraits_naissance')->whereIn('id', $extraitsN)->delete();
        DB::table('extraits_mariage')->whereIn('id', $extraitsM)->delete();
        DB::table('actes_naissance')->whereIn('id', $naissances)->delete();
        DB::table('actes_mariage')->whereIn('id', $mariages)->delete();
        DB::table('demandes_vgt')->whereIn('id', $vignettes)->delete();

        // Une moto ou un propriétaire encore utilisé par quelqu'un d'autre reste.
        $motos = $createdMotos->diff($this->values('demandes_vgt', 'moto_id', $createdMotos))->values();
        DB::table('motos')->whereIn('id', $motos)->delete();
        $owners = $createdOwners->diff($this->values('motos', 'proprietaire_id', $createdOwners))->values();
        DB::table('proprietaires')->whereIn('id', $owners)->delete();

        // Moto d'un autre agent vendue par ce compte : sa dernière année redevient celle de ses vignettes restantes.
        foreach ($vignetteMotos->groupBy('moto_id') as $motoId => $sold) {
            $last = DB::table('demandes_vgt')->where('moto_id', $motoId)->whereNull('deleted_at')->whereNotNull('payment_confirmed_at')->max('vgt_year');
            DB::table('motos')->where('id', $motoId)->where('vgt_year', $sold->max('vgt_year'))->update(['vgt_year' => $last]);
        }

        $audit = $this->purgeAudit($user, [
            User::class => collect([$id]),
            ActeNaissance::class => $naissances, ActeMariage::class => $mariages, DemandeVgt::class => $vignettes,
            ExtraitNaissance::class => $extraitsN, ExtraitMariage::class => $extraitsM,
            Recette::class => $recettes, Versement::class => $versements, Moto::class => $motos, Proprietaire::class => $owners,
        ]);

        $this->deleteAccount($user);

        return [
            'vignettes' => $vignettes->count(),
            'actes_naissance' => $naissances->count(),
            'actes_mariage' => $mariages->count(),
            'extraits' => $extraitsN->count() + $extraitsM->count(),
            'recettes' => $recettes->count(),
            'versements' => $versements->count(),
            'motos' => $motos->count(),
            'proprietaires' => $owners->count(),
            'audit' => $audit,
        ];
    }

    private function deleteAccount(User $user): void
    {
        $id = $user->getKey();

        DB::table('sessions')->where('user_id', $id)->delete();
        $user->tokens()->delete();
        foreach (['model_has_roles', 'model_has_permissions'] as $pivot) {
            DB::table($pivot)->where('model_type', $user->getMorphClass())->where('model_id', $id)->delete();
        }
        DB::table('users')->where('id', $id)->delete();
    }

    /** @param  array<class-string, Collection<int, int>>  $subjects */
    private function purgeAudit(User $user, array $subjects): int
    {
        return DB::table('activity_logs')->where(function ($query) use ($user, $subjects) {
            $query->where('user_id', $user->getKey())
                // Échecs de connexion : sans auteur, mais ils portent le numéro du compte.
                ->orWhere(fn ($q) => $q->whereIn('action', ['auth.login_failed', 'auth.lockout'])->where('new_values->phone', $user->phone));
            foreach ($subjects as $class => $ids) {
                $query->orWhere(fn ($q) => $q->where('subject_type', (new $class)->getMorphClass())->whereIn('subject_id', $ids));
            }
        })->delete();
    }

    /** @param  iterable<int, int>  $values */
    private function ids(string $table, string $column, iterable $values): Collection
    {
        return DB::table($table)->whereIn($column, collect($values))->pluck('id');
    }

    /** @param  Collection<int, int>  $values */
    private function values(string $table, string $column, Collection $values): Collection
    {
        return DB::table($table)->whereIn($column, $values)->distinct()->pluck($column);
    }

    /** @param  class-string  $class */
    private function createdBy(int $userId, string $class): Collection
    {
        $model = new $class;

        return DB::table('activity_logs')->where('user_id', $userId)->where('subject_type', $model->getMorphClass())
            ->where('action', $model->activityModule().'.created')->pluck('subject_id')->unique()->values();
    }
}
