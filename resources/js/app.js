import './bootstrap';
import datePicker from './date-picker';
import searchableSelect from './searchable-select';

// Livewire ships Alpine, so register components on alpine:init rather than
// importing and starting Alpine ourselves.
document.addEventListener('alpine:init', () => {
    window.Alpine.data('datePicker', datePicker);
    window.Alpine.data('searchableSelect', searchableSelect);
});
