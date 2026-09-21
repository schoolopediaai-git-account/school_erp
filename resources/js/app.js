import './bootstrap';
import datePicker from './date-picker';
import searchableSelect from './searchable-select';
import initTypewriters from './typewriter';
import attendanceGrid from './attendance-grid';
import marksGrid from './marks-grid';
import clockPicker from './clock-picker';
import rowActions from './row-actions';
import guide from './guide';
import textEdit from './text-edit';
import formDraft, { forgetOtherDrafts } from './form-draft';

initTypewriters();

// Rewording the application from the page it is on - super admin only, and
// dormant unless the page says the mode is on.
textEdit();

// A form draft lives only as long as its page is open: any other page drops it.
forgetOtherDrafts();
document.addEventListener('livewire:navigated', forgetOtherDrafts);

// Livewire ships Alpine, so register components on alpine:init rather than
// importing and starting Alpine ourselves.
document.addEventListener('alpine:init', () => {
    window.Alpine.data('datePicker', datePicker);
    window.Alpine.data('searchableSelect', searchableSelect);
    window.Alpine.data('attendanceGrid', attendanceGrid);
    window.Alpine.data('marksGrid', marksGrid);
    window.Alpine.data('clockPicker', clockPicker);
    window.Alpine.data('rowActions', rowActions);
    window.Alpine.data('guide', guide);
    window.Alpine.data('formDraft', formDraft);
});
