{{-- Suppression définitive d'une mairie par le superadmin, avec ses comptes et ses registres : le nom doit être retapé. --}}
<div class="modal fade" id="purgeMairie-{{ $mairie->id }}" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" action="{{ route('mairies.destroy', $mairie) }}">
                @csrf
                @method('DELETE')
                <div class="modal-header">
                    <h5 class="modal-title"><i class='bx bx-trash me-2'></i>Supprimer {{ $mairie->name }} et toutes ses données</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
                </div>
                <div class="modal-body p-4">
                    <div class="alert alert-danger">
                        <strong>Définitif, sans récupération possible.</strong> Seront supprimés : la mairie, ses {{ $mairie->users_count }} compte(s),
                        toutes ses vignettes, tous ses actes et extraits, toute sa caisse, ses motos, ses propriétaires, ses tarifs et son historique.
                    </div>
                    <p class="small text-muted">Pour seulement couper l'accès et garder les registres, désactivez la mairie (bouton Modifier).</p>
                    <label for="confirm-name-{{ $mairie->id }}" class="form-label fw-semibold">Retapez le nom exact : {{ $mairie->name }}</label>
                    <input type="text" class="form-control" id="confirm-name-{{ $mairie->id }}" name="confirm_name" autocomplete="off" required>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                    <button type="submit" class="btn btn-danger">Tout supprimer</button>
                </div>
            </form>
        </div>
    </div>
</div>
