{{-- Suppression définitive d'un compte par le superadmin, avec toutes ses données : le numéro doit être retapé. --}}
<div class="modal fade" id="purgeUser-{{ $user->id }}" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" action="{{ route('users.destroy', $user) }}">
                @csrf
                @method('DELETE')
                <div class="modal-header">
                    <h5 class="modal-title"><i class='bx bx-trash me-2'></i>Supprimer {{ $user->name }} et toutes ses données</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
                </div>
                <div class="modal-body p-4">
                    <div class="alert alert-danger">
                        <strong>Définitif, sans récupération possible.</strong> Seront supprimés : le compte, ses vignettes, ses actes de
                        naissance et de mariage, leurs extraits, ses recettes et versements, les motos et propriétaires qu'il a créés, et son historique.
                    </div>
                    <p class="small text-muted">Pour seulement couper l'accès et garder les registres, désactivez le compte (bouton Modifier).</p>
                    <p class="mb-3">Mairie : <strong>{{ $user->mairie->name ?? '—' }}</strong></p>
                    <label for="confirm-phone-{{ $user->id }}" class="form-label fw-semibold">Retapez le numéro du compte ({{ $user->phone }})</label>
                    <input type="tel" class="form-control" id="confirm-phone-{{ $user->id }}" name="confirm_phone" autocomplete="off" required>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                    <button type="submit" class="btn btn-danger">Tout supprimer</button>
                </div>
            </form>
        </div>
    </div>
</div>
