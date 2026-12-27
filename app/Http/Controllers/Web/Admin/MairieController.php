<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Web\StoreMairieRequest;
use App\Http\Requests\Web\UpdateMairieRequest;
use App\Models\Mairie;
use App\Models\User;
use App\Services\Users\DataPurger;
use App\Services\Users\UserProvisioningService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Écran Mairies : liste, création et modification en
 * modale, activation/désactivation, suppression (définitive avec toutes ses données par le superadmin, douce sinon). Désactiver une mairie coupe l'accès de tous
 * ses utilisateurs (sessions et jetons supprimés, ARCHITECTURE §11).
 */
class MairieController extends Controller
{
    public function index(): View
    {
        Gate::authorize('viewAny', Mairie::class);

        return view('mairies.index', [
            'mairies' => Mairie::withCount('users')->orderBy('name')->get(),
        ]);
    }

    public function store(StoreMairieRequest $request): RedirectResponse
    {
        $mairie = Mairie::create($request->validated());

        return redirect()->route('mairies.index')->with('status', "Mairie « {$mairie->name} » créée.");
    }

    public function update(UpdateMairieRequest $request, Mairie $mairie, UserProvisioningService $provisioning): RedirectResponse
    {
        $wasActive = $mairie->is_active;

        $mairie->update($request->validated());

        if ($wasActive && ! $mairie->is_active) {
            $mairie->users()->get()->each(fn (User $user) => $provisioning->revokeAccess($user));
        }

        return redirect()->route('mairies.index')->with('status', "Mairie « {$mairie->name} » modifiée.");
    }

    public function destroy(Request $request, Mairie $mairie, DataPurger $purger): RedirectResponse
    {
        Gate::authorize('delete', $mairie);

        // Le superadmin supprime définitivement la mairie, ses comptes et ses registres ; le nom doit être retapé.
        if ($request->user()->isSuperadmin()) {
            if (trim((string) $request->input('confirm_name')) !== trim($mairie->name)) {
                return redirect()->route('mairies.index')->with('error', 'Suppression annulée : le nom saisi ne correspond pas à cette mairie.');
            }

            try {
                $purger->purgeMairie($request->user(), $mairie);
            } catch (ValidationException $e) {
                return redirect()->route('mairies.index')->with('error', $e->getMessage());
            }

            return redirect()->route('mairies.index')->with('status', "Mairie « {$mairie->name} » supprimée avec toutes ses données.");
        }

        abort_if($mairie->users()->exists(), 403, 'Cette mairie a encore des utilisateurs rattachés : réaffectez-les avant de la supprimer.');

        $mairie->delete();

        return redirect()->route('mairies.index')->with('status', "Mairie « {$mairie->name} » supprimée.");
    }
}
