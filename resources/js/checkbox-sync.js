/*
 | A checkbox drawn from the server (`@checked(...)` with a wire:click, no
 | wire:model) shows what the server last said - but only until somebody
 | clicks it. After a click the browser stops following the `checked`
 | attribute, so a re-render that changes the attribute leaves the tick as
 | it was: an "All" box stays empty with every row ticked, a box stays on
 | after Undo. On every Livewire re-render, set such a box's tick from the
 | new HTML.
 |
 | Boxes bound with wire:model, x-model or :checked keep their own tick.
 */
const bound = (el) => Array.from(el.attributes).some(({ name }) =>
    name.startsWith('wire:model') || name === 'x-model' || name.startsWith('x-model.')
    || name === ':checked' || name === 'x-bind:checked');

export default function checkboxSync(Livewire) {
    Livewire.hook('morph.updating', ({ el, toEl }) => {
        if (el.tagName !== 'INPUT' || (el.type !== 'checkbox' && el.type !== 'radio') || bound(el)) {
            return;
        }

        el.checked = toEl.hasAttribute('checked');
    });
}
