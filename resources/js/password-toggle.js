/**
 * The eye beside a password box: shows what was typed, and hides it again.
 *
 * One listener on the document, not one per box, so it works on the plain
 * login page (no Livewire, no Alpine) and on boxes Livewire draws later.
 * The button sits next to its input inside [data-password]; the label and
 * the pressed state say which way it went, for a screen reader too.
 */
export default function passwordToggle() {
    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-password-toggle]');

        if (! button) {
            return;
        }

        const input = button.closest('[data-password]')?.querySelector('input');

        if (! input) {
            return;
        }

        const show = input.type === 'password';

        input.type = show ? 'text' : 'password';
        button.setAttribute('aria-pressed', show ? 'true' : 'false');
        button.setAttribute('aria-label', show ? button.dataset.hideLabel : button.dataset.showLabel);
        button.querySelector('[data-eye="open"]')?.classList.toggle('hidden', show);
        button.querySelector('[data-eye="shut"]')?.classList.toggle('hidden', ! show);
        input.focus();
    });
}
