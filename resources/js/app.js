import './bootstrap';
import datePicker from './date-picker';
import searchableSelect from './searchable-select';
import initTypewriters from './typewriter';
import attendanceGrid from './attendance-grid';
import marksGrid from './marks-grid';
import feeChart from './fee-chart';
import registerGrid from './register-grid';
import clockPicker from './clock-picker';
import rowActions from './row-actions';
import guide from './guide';
import textEdit from './text-edit';
import watchTitleCase from './title-case';
import formDraft, { forgetOtherDrafts } from './form-draft';
import layoutDesigner from './layout-designer';
import chart from './charts';
import chatTyping from './chat-typing';
import chatPage from './chat-page';
import { appConfirm, confirmDialog, installWireConfirm } from './app-confirm';
import imageFallback from './image-fallback';
import passwordToggle from './password-toggle';
import sessionWatch from './session-watch';
import checkboxSync from './checkbox-sync';
import bellWatch from './notification-popups';
import uploadSizeGuard from './upload-size-guard';
import busyOverlay from './busy-overlay';
import elibraryExplorer from './elibrary-explorer';
// Small: fflate inside it is loaded only when a book zip is picked.
import elibraryBookUpload from './elibrary-book-upload';
// Small too: fflate is loaded only when a game zip is picked (Manage Games).
import gameZipCheck from './game-zip-check';
// Drag to reorder (Gallery posts and a post's photos).
import sortGrid from './sort-grid';
import mp4Picker from './mp4-picker';

// The app's own confirm dialog for everything that used window.confirm().
window.appConfirm = appConfirm;
document.addEventListener('livewire:init', () => installWireConfirm(window.Livewire));

// A server-drawn checkbox keeps showing what the server says, even after a click.
document.addEventListener('livewire:init', () => checkboxSync(window.Livewire));

initTypewriters();

// A photo over 2 MB or a PDF over 3 MB is stopped as soon as it is picked.
uploadSizeGuard();

// The eye beside every password box.
passwordToggle();

// Signed out by the office: the open page goes to the sign-in page at once.
sessionWatch();

// A picture that cannot load shows the placeholder, not a broken icon.
imageFallback(document.querySelector('meta[name="image-placeholder"]')?.content);

// Rewording the application from the page it is on - super admin only, and
// dormant unless the page says the mode is on.
textEdit();

// Menu names, buttons, headings and labels in Title Case; sentences as written.
watchTitleCase();

// A form draft lives only as long as its page is open: any other page drops it.
forgetOtherDrafts();
document.addEventListener('livewire:navigated', forgetOtherDrafts);

// Livewire ships Alpine, so register components on alpine:init rather than
// importing and starting Alpine ourselves.
document.addEventListener('alpine:init', () => {
    window.Alpine.data('datePicker', datePicker);
    window.Alpine.data('sortGrid', sortGrid);
    window.Alpine.data('mp4Picker', mp4Picker);
    window.Alpine.data('searchableSelect', searchableSelect);
    window.Alpine.data('attendanceGrid', attendanceGrid);
    window.Alpine.data('marksGrid', marksGrid);
    window.Alpine.data('feeChart', feeChart);
    window.Alpine.data('registerGrid', registerGrid);
    window.Alpine.data('clockPicker', clockPicker);
    window.Alpine.data('rowActions', rowActions);
    window.Alpine.data('guide', guide);
    window.Alpine.data('formDraft', formDraft);
    window.Alpine.data('layoutDesigner', layoutDesigner);
    window.Alpine.data('chart', chart);
    window.Alpine.data('chatTyping', chatTyping);
    window.Alpine.data('chatPage', chatPage);
    window.Alpine.data('confirmDialog', confirmDialog);
    window.Alpine.data('bellWatch', bellWatch);
    window.Alpine.data('busyOverlay', busyOverlay);
    window.Alpine.data('elibraryExplorer', elibraryExplorer);
    window.Alpine.data('elibraryBookUpload', elibraryBookUpload);
    window.Alpine.data('gameZipCheck', gameZipCheck);
});
