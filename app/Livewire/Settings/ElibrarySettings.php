<?php

namespace App\Livewire\Settings;

use App\Http\Requests\SmartClass\ElibrarySettingsRequest;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Services\Chat\ChatFiles;
use App\Support\SmartClass\ElibrarySettings as Settings;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Settings -> E-library settings (docs/design/smart-class-elibrary-plan.md
 * 7, 9.4): the biggest PDF that can be uploaded - with this server's own
 * upload limit beside it, and never saved above it - whether readers may
 * download or print, and for book zips the biggest page and the most pages
 * in a book (elibrary-flipbook-plan.md 4).
 *
 * Thin (ADR-002): the rules are ElibrarySettingsRequest's, the reading and
 * saving Support\SmartClass\ElibrarySettings'. The route's
 * `can:elibrary.settings` guards the page and every click on it.
 */
class ElibrarySettings extends Component
{
    use InteractsWithToasts;

    /** A string, as the browser sends it: an emptied box is refused as missing. */
    public string $max_upload_mb = '20';

    public bool $allow_download = false;

    /** Book zips (elibrary-flipbook-plan.md 4): strings for the same reason. */
    public string $max_book_page_kb = '1024';

    public string $max_book_pages = '500';

    public function mount(Settings $settings): void
    {
        $this->authorize('elibrary.settings');

        $this->fillFrom($settings);
    }

    #[Can('elibrary.settings')]
    public function save(Settings $settings): void
    {
        $data = $this->validate(
            ElibrarySettingsRequest::rulesFor(),
            ElibrarySettingsRequest::messagesFor(),
            ElibrarySettingsRequest::attributesFor(),
        );

        $settings->save($data, auth()->id());
        $this->fillFrom($settings);

        $this->toast(__('E-library settings saved.'));
    }

    private function fillFrom(Settings $settings): void
    {
        $setting = $settings->current();

        $this->max_upload_mb = (string) $setting->max_upload_mb;
        $this->allow_download = $setting->allow_download;
        $this->max_book_page_kb = (string) $setting->max_book_page_kb;
        $this->max_book_pages = (string) $setting->max_book_pages;
    }

    #[Layout('components.layouts.app')]
    public function render(Settings $settings)
    {
        $server = $settings->serverUploadLimitBytes();

        return view('livewire.settings.elibrary-settings', [
            'serverLimit' => $server === null ? null : ChatFiles::sizeLabel($server),
            'highest' => $settings->highestAllowedMb(),
            'minPageKb' => Settings::MIN_BOOK_PAGE_KB,
            'maxPageKb' => Settings::MAX_BOOK_PAGE_KB,
            'maxPages' => Settings::MAX_BOOK_PAGES,
        ])->title(__('E-library settings'));
    }
}
