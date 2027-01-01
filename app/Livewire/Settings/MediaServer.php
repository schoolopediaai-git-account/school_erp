<?php

namespace App\Livewire\Settings;

use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\MediaServerSetting;
use App\Services\ActivityLogger;
use App\Services\Media\MediaServer as Server;
use App\Services\Media\MediaServerException;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Component;

/**
 * The Gallery files card on Settings -> School details (owner, 2026-12-30):
 * where new Gallery photos and videos are kept - this server, Cloudflare R2
 * or Cloudinary - with that service's API details, and the biggest photo and
 * video the Gallery takes.
 *
 * Save tries the details first (a small picture is sent, opened and
 * deleted), so a wrong key is found here and not while posting. A saved
 * secret is never sent back to the page: its box stays empty, and empty
 * keeps it. Super admin only, as it holds the keys of a paid account.
 */
class MediaServer extends Component
{
    use InteractsWithToasts;

    /** @var array<string, string|int> */
    public array $form = [];

    /** What each secret's box is called, and its column. */
    private const SECRETS = ['r2_secret', 'cloudinary_secret'];

    private const DETAILS = [
        MediaServerSetting::R2 => ['r2_account_id', 'r2_bucket', 'r2_access_key_id', 'r2_public_url', 'r2_secret'],
        MediaServerSetting::CLOUDINARY => ['cloudinary_cloud_name', 'cloudinary_api_key', 'cloudinary_secret'],
        MediaServerSetting::LOCAL => [],
    ];

    public function mount(): void
    {
        $this->onlySuperAdmin();
        $this->fillForm(MediaServerSetting::current());
    }

    public function save(Server $server, ActivityLogger $activity): void
    {
        $this->onlySuperAdmin();

        $settings = MediaServerSetting::current();
        $this->form = array_map(fn ($value) => is_string($value) ? trim($value) : $value, $this->form);
        $this->validate($this->rules($settings), $this->messages(), $this->names());

        $chosen = MediaServerSetting::behaviourOf((string) $this->form['provider']);
        $keep = ['provider', 'photo_max_mb', 'video_max_mb', ...self::DETAILS[$chosen]];

        foreach ($keep as $column) {
            if (in_array($column, self::SECRETS, true) && $this->form[$column] === '') {
                continue;
            }

            $settings->{$column} = $this->form[$column];
        }

        if ($settings->isDirty(['provider', ...self::DETAILS[$chosen]])) {
            try {
                $server->check($settings);
            } catch (MediaServerException $e) {
                $this->addError('server', $e->getMessage());

                return;
            }
        }

        $settings->updated_by = auth()->id();
        $settings->save();

        $name = app(LookupCatalogue::class)->labelFor(MediaServerSetting::LIST, $settings->provider);
        $activity->log('settings.media-server', "Gallery files: kept on {$name}; photo up to {$settings->photo_max_mb} MB, video up to {$settings->video_max_mb} MB");
        $this->fillForm($settings);
        $this->toast($chosen === MediaServerSetting::LOCAL
            ? __('Saved. New Gallery files are kept on this server.')
            : __('Checked and saved. New Gallery files go to :server.', ['server' => $name]));
    }

    /** @return array<string, list<mixed>> */
    private function rules(MediaServerSetting $settings): array
    {
        $chosen = MediaServerSetting::behaviourOf((string) ($this->form['provider'] ?? ''));
        $secret = fn (string $column) => [$settings->{$column} ? 'nullable' : 'required', 'string', 'max:255'];

        return [
            'form.provider' => ['required', 'in:'.implode(',', array_keys($this->providers()))],
            'form.photo_max_mb' => ['required', 'integer', 'min:1', 'max:'.MediaServerSetting::photoMbLimit()],
            'form.video_max_mb' => ['required', 'integer', 'min:1', 'max:'.MediaServerSetting::videoMbLimit()],
            ...match ($chosen) {
                MediaServerSetting::R2 => [
                    'form.r2_account_id' => ['required', 'regex:/^[a-f0-9]{32}$/i'],
                    'form.r2_bucket' => ['required', 'regex:/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/'],
                    'form.r2_access_key_id' => ['required', 'regex:/^[A-Za-z0-9]{16,128}$/'],
                    'form.r2_secret' => $secret('r2_secret'),
                    'form.r2_public_url' => ['required', 'url:https', 'max:255'],
                ],
                MediaServerSetting::CLOUDINARY => [
                    'form.cloudinary_cloud_name' => ['required', 'regex:/^[A-Za-z0-9_-]{1,80}$/'],
                    'form.cloudinary_api_key' => ['required', 'regex:/^[0-9]{6,80}$/'],
                    'form.cloudinary_secret' => $secret('cloudinary_secret'),
                ],
                default => [],
            },
        ];
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return [
            'form.r2_account_id.regex' => __('The Account ID is 32 letters and digits. Copy it from the R2 page in Cloudflare.'),
            'form.r2_bucket.regex' => __('Type the bucket name as it is in Cloudflare: small letters, digits and dashes.'),
            'form.r2_access_key_id.regex' => __('Copy the Access Key ID from Cloudflare again.'),
            'form.r2_public_url.url' => __('Type the full address, starting with https://'),
            'form.cloudinary_cloud_name.regex' => __('Copy the cloud name from Cloudinary again.'),
            'form.cloudinary_api_key.regex' => __('The API key is digits only. Copy it from Cloudinary again.'),
        ];
    }

    /** @return array<string, string> */
    private function names(): array
    {
        return [
            'form.provider' => __('Keep new files on'),
            'form.photo_max_mb' => __('Biggest photo (MB)'),
            'form.video_max_mb' => __('Biggest video (MB)'),
            'form.r2_account_id' => __('Account ID'),
            'form.r2_bucket' => __('Bucket name'),
            'form.r2_access_key_id' => __('Access Key ID'),
            'form.r2_secret' => __('Secret Access Key'),
            'form.r2_public_url' => __('Public address'),
            'form.cloudinary_cloud_name' => __('Cloud name'),
            'form.cloudinary_api_key' => __('API key'),
            'form.cloudinary_secret' => __('API secret'),
        ];
    }

    /** @return array<string, string> */
    private function providers(): array
    {
        return app(LookupCatalogue::class)->options(MediaServerSetting::LIST);
    }

    private function fillForm(MediaServerSetting $settings): void
    {
        $this->form = [
            'provider' => $settings->provider,
            'photo_max_mb' => $settings->photoMb(),
            'video_max_mb' => $settings->videoMb(),
        ];

        foreach (array_merge(...array_values(self::DETAILS)) as $column) {
            $this->form[$column] = in_array($column, self::SECRETS, true) ? '' : (string) $settings->{$column};
        }
    }

    private function onlySuperAdmin(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
    }

    public function render()
    {
        $settings = MediaServerSetting::current();

        return view('livewire.settings.media-server', [
            'providers' => $this->providers(),
            'chosen' => MediaServerSetting::behaviourOf((string) ($this->form['provider'] ?? '')),
            'hasSecret' => ['r2' => (bool) $settings->r2_secret, 'cloudinary' => (bool) $settings->cloudinary_secret],
            'photoLimit' => MediaServerSetting::photoMbLimit(),
            'videoLimit' => MediaServerSetting::videoMbLimit(),
        ]);
    }
}
