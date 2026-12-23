<?php

namespace App\Livewire\Settings;

use App\Http\Requests\Chat\ChatSettingsRequest;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Services\Chat\ChatSettingsService;
use Illuminate\Support\Number;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Settings -> Chat settings (docs/design/staff-chat-plan.md 2 item 13, 9):
 * the file size, the file types, the group size, and how long a message may
 * be edited or deleted for everyone. Shows the real upload limit of this
 * server beside the file size, since a file above it never arrives.
 *
 * Thin (ADR-002): the rules are ChatSettingsRequest's, the reading and
 * saving ChatSettingsService's. The route's `can:chat.settings` guards the
 * page and, through Livewire, every click on it.
 */
class ChatSettings extends Component
{
    use InteractsWithToasts;

    public string $max_file_mb = '5';

    /** @var list<string> */
    public array $allowed_file_types = [];

    public string $max_group_members = '100';

    public string $edit_minutes = '15';

    public string $delete_minutes = '60';

    public function mount(ChatSettingsService $settings): void
    {
        $this->authorize('chat.settings');

        $this->fillFrom($settings);
    }

    #[Can('chat.settings')]
    public function save(ChatSettingsService $settings): void
    {
        $data = $this->validate(
            ChatSettingsRequest::rulesFor(),
            ChatSettingsRequest::messagesFor(),
            ChatSettingsRequest::attributesFor(),
        );

        $settings->save($data, auth()->id());
        $this->fillFrom($settings);

        $this->toast(__('Chat settings saved.'));
    }

    /**
     * The number boxes are strings, as the browser sends them: an emptied
     * box stays empty and is refused as missing, never read as a number.
     */
    private function fillFrom(ChatSettingsService $settings): void
    {
        $setting = $settings->current();

        $this->max_file_mb = (string) $setting->max_file_mb;
        $this->allowed_file_types = $settings->allowedFileTypes($setting);
        $this->max_group_members = (string) $setting->max_group_members;
        $this->edit_minutes = (string) $setting->edit_minutes;
        $this->delete_minutes = (string) $setting->delete_minutes;
    }

    #[Layout('components.layouts.app')]
    public function render(ChatSettingsService $settings)
    {
        $server = $settings->serverUploadLimitBytes();

        return view('livewire.settings.chat-settings', [
            'fileTypes' => $settings->fileTypeOptions(),
            'serverLimit' => $server === null ? null : Number::fileSize($server, precision: 1),
            // The setting is above what the server takes: say so, plainly.
            'aboveServer' => $server !== null && ctype_digit($this->max_file_mb) && (int) $this->max_file_mb * 1024 * 1024 > $server,
            'blocked' => ChatSettingsService::BLOCKED_EXTENSIONS,
        ])->title(__('Chat settings'));
    }
}
