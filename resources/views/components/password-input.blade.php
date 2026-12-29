{{-- Champ mot de passe avec un œil pour l'afficher ou le masquer. Attributs passés tels quels au champ. --}}
@props(['name'])
<div class="input-group">
    <input type="password" id="{{ $name }}" name="{{ $name }}" {{ $attributes->class(['form-control', 'is-invalid' => $errors->has($name)]) }}>
    <button type="button" class="btn btn-outline-secondary password-toggle js-password-toggle" aria-label="Afficher le mot de passe" aria-pressed="false">
        <i class="bx bx-show"></i>
    </button>
</div>
@once
    @push('scripts')
        <script>
            document.addEventListener('click', function (event) {
                const button = event.target.closest('.js-password-toggle');
                if (!button) { return; }
                const input = button.parentElement.querySelector('input');
                const show = input.type === 'password';
                input.type = show ? 'text' : 'password';
                button.setAttribute('aria-pressed', show ? 'true' : 'false');
                button.setAttribute('aria-label', show ? 'Masquer le mot de passe' : 'Afficher le mot de passe');
                button.querySelector('i').className = show ? 'bx bx-hide' : 'bx bx-show';
            });
        </script>
    @endpush
@endonce
