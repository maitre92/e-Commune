<?php

namespace Tests\Feature\Users;

use App\Enums\RoleName;
use App\Models\ActeMariage;
use App\Models\ActeNaissance;
use App\Models\ActivityLog;
use App\Models\DemandeVgt;
use App\Models\ExtraitNaissance;
use App\Models\Mairie;
use App\Models\Moto;
use App\Models\Recette;
use App\Models\User;
use App\Models\Versement;
use App\Services\Caisse\CaisseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsFoundation;
use Tests\TestCase;

/** Compte de test partagé : profil verrouillé par le superadmin, et suppression définitive par le superadmin. */
class SharedAccountTest extends TestCase
{
    use BuildsFoundation, RefreshDatabase;

    private const PASSWORD = 'Partage-2026';

    private User $superadmin;

    private Mairie $mairie;

    private User $shared;

    protected function setUp(): void
    {
        parent::setUp();
        $this->syncPermissions();
        Storage::fake('public');
        $this->superadmin = $this->superadmin();
        $this->mairie = Mairie::factory()->create([
            'civil_centre_type' => 'principal', 'civil_centre_name' => 'Test', 'civil_officer_name' => 'Officier Test',
            'civil_officer_title' => 'Officier', 'civil_extract_price' => 500,
        ]);
        $this->shared = $this->user(RoleName::Mairie, ['phone' => '+22370000060', 'password' => self::PASSWORD]);
        $this->shared->forceFill(['profile_locked' => true])->save();
    }

    private function user(RoleName $role, array $attributes = []): User
    {
        return User::factory()->state(['mairie_id' => $this->mairie->id] + $attributes)->withRole($role)->create();
    }

    private function login(string $device): string
    {
        return $this->postJson('/api/v1/auth/login', ['phone' => '70 00 00 60', 'password' => self::PASSWORD, 'device_name' => $device])->assertOk()->json('token');
    }

    public function test_nobody_changes_a_locked_profile_from_the_phone(): void
    {
        $token = $this->login('Tecno');
        $before = $this->shared->fresh()->only(['name', 'phone', 'password', 'photo_path']);

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.profile_locked', true);
        $this->withToken($token)->putJson('/api/v1/auth/password', ['current_password' => self::PASSWORD, 'password' => 'Autre-2027', 'password_confirmation' => 'Autre-2027'])
            ->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->withToken($token)->putJson('/api/v1/auth/profile', ['name' => 'Pirate', 'phone' => '70 11 22 33', 'phone_password' => self::PASSWORD])->assertUnprocessable();
        $this->withToken($token)->postJson('/api/v1/auth/photo', ['photo' => UploadedFile::fake()->image('x.jpg')])->assertUnprocessable();
        $this->withToken($token)->deleteJson('/api/v1/auth/photo')->assertUnprocessable();

        $this->assertSame($before, $this->shared->fresh()->only(['name', 'phone', 'password', 'photo_path']));
    }

    public function test_nobody_changes_a_locked_profile_on_the_web(): void
    {
        $new = ['current_password' => self::PASSWORD, 'password' => 'Autre-2027', 'password_confirmation' => 'Autre-2027'];

        $this->actingAs($this->shared)->put('/profile/password', $new)->assertSessionHasErrors('password');
        $this->actingAs($this->shared)->put('/password/change', $new)->assertSessionHasErrors('password');
        $this->actingAs($this->shared)->put('/profile', ['name' => 'Pirate', 'phone' => $this->shared->phone])->assertSessionHasErrors('name');
        $this->actingAs($this->shared)->get('/profile')->assertOk()->assertSee('Compte partagé')->assertDontSee('Changer le mot de passe');

        $this->assertTrue(Hash::check(self::PASSWORD, $this->shared->fresh()->password));
    }

    public function test_two_phones_with_the_same_name_stay_connected_on_a_shared_account(): void
    {
        $first = $this->login('Tecno Spark');
        $this->login('Tecno Spark');
        $this->assertSame(2, $this->shared->tokens()->count());
        $this->withToken($first)->getJson('/api/v1/auth/me')->assertOk();

        $this->shared->forceFill(['profile_locked' => false])->save();
        $this->login('Tecno Spark');
        $this->assertSame(1, $this->shared->tokens()->count(), 'Compte ordinaire : un seul jeton par appareil.');
    }

    public function test_only_the_superadmin_locks_and_manages_a_shared_account(): void
    {
        $agent = $this->user(RoleName::Mairie);
        $maire = $this->user(RoleName::Maire);
        $national = User::factory()->adminNational()->create();

        foreach ([$maire, $national] as $actor) {
            $this->actingAs($actor)->put("/users/{$agent->id}/profile-lock", ['locked' => 1])->assertForbidden();
            $this->actingAs($actor)->post("/users/{$this->shared->id}/reset-password")->assertForbidden();
            $this->actingAs($actor)->put("/users/{$this->shared->id}", ['name' => 'X', 'phone' => '70 00 00 61'])->assertForbidden();
            $this->actingAs($actor)->delete("/users/{$this->shared->id}", ['confirm_phone' => '70 00 00 60'])->assertForbidden();
        }

        $this->actingAs($this->superadmin)->put("/users/{$agent->id}/profile-lock", ['locked' => 1])->assertSessionHas('status');
        $this->assertTrue($agent->fresh()->profile_locked);
        $this->actingAs($this->superadmin)->post("/users/{$agent->id}/reset-password")->assertSessionHas('error');
        $this->actingAs($this->superadmin)->put("/users/{$agent->id}/profile-lock", ['locked' => 0])->assertSessionHas('status');
        $this->assertFalse($agent->fresh()->profile_locked);

        $temporary = User::factory()->mairie($this->mairie)->mustChangePassword()->create();
        foreach ([$temporary, $this->superadmin] as $refused) {
            $this->actingAs($this->superadmin)->put("/users/{$refused->id}/profile-lock", ['locked' => 1])->assertSessionHas('error');
            $this->assertFalse($refused->fresh()->profile_locked);
        }

        $this->actingAs($this->superadmin)->get('/users')->assertOk()->assertSee('Profil verrouillé')->assertSee('Tout supprimer');
    }

    public function test_the_superadmin_deletes_an_account_with_everything_it_made_and_nothing_else(): void
    {
        $other = $this->user(RoleName::Mairie);
        $sell = fn (User $user, string $ch) => $this->actingAs($user)->post('/demandes-vgt/guichet', ['chassis_number' => $ch, 'type_or_brand' => '51 à 125 cm³']);
        $sell($this->shared, 'TEST1');
        $sell($other, 'VRAI1');

        $acte = ActeNaissance::factory()->create(['mairie_id' => $this->mairie->id, 'user_id' => $this->shared->id]);
        $kept = ActeNaissance::factory()->create(['mairie_id' => $this->mairie->id, 'user_id' => $other->id]);
        ActeMariage::factory()->create(['mairie_id' => $this->mairie->id, 'user_id' => $this->shared->id]);
        $this->actingAs($this->shared)->post("/actes-naissance/{$acte->id}/extrait");
        // Un autre agent délivre un extrait de l'acte de test, puis verse sa caisse.
        $this->actingAs($other)->post("/actes-naissance/{$acte->id}/extrait");
        ExtraitNaissance::query()->acrossMairies()->where('user_id', $other->id)->firstOrFail();
        $caissier = $this->user(RoleName::Caissier);
        $this->actingAs($caissier);
        app(CaisseService::class)->recevoir($other, $caissier);
        app(CaisseService::class)->recevoir($this->shared, $caissier);
        $this->shared->forceFill(['photo_path' => UploadedFile::fake()->image('t.jpg')->store('users/photos', 'public')])->save();
        $photo = $this->shared->photo_path;
        $this->shared->createToken('Tecno');
        $id = $this->shared->id;

        // Mauvais numéro : rien ne bouge.
        $this->actingAs($this->superadmin)->delete("/users/{$id}", ['confirm_phone' => '70 00 00 99'])->assertSessionHas('error');
        $this->assertNotNull(User::find($id));

        $this->actingAs($this->superadmin)->delete("/users/{$id}", ['confirm_phone' => '70 00 00 60'])->assertSessionHas('status');

        $this->assertNull(User::withTrashed()->find($id));
        foreach (['demandes_vgt', 'actes_naissance', 'actes_mariage', 'extraits_naissance', 'extraits_mariage', 'recettes', 'activity_logs', 'sessions'] as $table) {
            $this->assertSame(0, DB::table($table)->where('user_id', $id)->count(), $table);
        }
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $id)->count());
        $this->assertSame(0, DB::table('model_has_roles')->where('model_id', $id)->count());
        $this->assertFalse(DB::table('motos')->where('chassis_number', 'TEST1')->exists());
        $this->assertSame(0, ActivityLog::where('subject_type', User::class)->where('subject_id', $id)->count());
        Storage::disk('public')->assertMissing($photo);

        // Le travail des autres reste, et leur versement correspond à leurs recettes.
        $this->assertTrue(Moto::query()->acrossMairies()->where('chassis_number', 'VRAI1')->exists());
        $this->assertSame(1, DemandeVgt::query()->acrossMairies()->count());
        $this->assertSame([$kept->id], ActeNaissance::query()->acrossMairies()->pluck('id')->all());
        $recette = Recette::query()->acrossMairies()->sole();
        $versement = Versement::query()->acrossMairies()->sole();
        $this->assertSame([$recette->amount, 1], [$versement->amount, $versement->recettes_count]);
        $this->assertSame(1, ActivityLog::where('action', 'users.purged')->count());
    }

    public function test_receipts_of_other_agents_received_by_a_deleted_account_become_due_again(): void
    {
        $cashier = $this->user(RoleName::Caissier, ['phone' => '+22370000062']);
        $other = $this->user(RoleName::Mairie);
        $this->actingAs($other)->post('/demandes-vgt/guichet', ['chassis_number' => 'VRAI2', 'type_or_brand' => '51 à 125 cm³']);
        $this->actingAs($cashier);
        app(CaisseService::class)->recevoir($other, $cashier);

        $this->actingAs($this->superadmin)->delete("/users/{$cashier->id}", ['confirm_phone' => '70 00 00 62'])->assertSessionHas('status');

        $this->assertNull(Recette::query()->acrossMairies()->sole()->versement_id);
        $this->assertSame(0, Versement::query()->acrossMairies()->count());
    }

    public function test_other_roles_still_only_soft_delete(): void
    {
        $agent = $this->user(RoleName::Mairie);
        $acte = ActeNaissance::factory()->create(['mairie_id' => $this->mairie->id, 'user_id' => $agent->id]);

        $maire = $this->user(RoleName::Maire);
        $maire->givePermissionTo('users.delete');
        $this->actingAs($maire)->delete("/users/{$agent->id}")->assertSessionHas('status');

        $this->assertSoftDeleted($agent);
        $this->assertTrue(ActeNaissance::query()->acrossMairies()->whereKey($acte->id)->exists());
    }
}
