<?php

namespace App\Models;

use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;

/**
 * Where the school keeps new Gallery files (Settings -> School details ->
 * Media server): this server, Cloudflare R2 or Cloudinary, with each
 * service's own keys. One row a school; no row means this server.
 *
 * @property int $school_id
 * @property string $provider code in the `media_server` list
 * @property ?string $r2_account_id
 * @property ?string $r2_bucket
 * @property ?string $r2_access_key_id
 * @property ?string $r2_secret
 * @property ?string $r2_public_url
 * @property ?string $cloudinary_cloud_name
 * @property ?string $cloudinary_api_key
 * @property ?string $cloudinary_secret
 * @property int $photo_max_mb
 * @property int $video_max_mb
 */
class MediaServerSetting extends Model
{
    public const LIST = 'media_server';

    public const LOCAL = 'local';

    public const R2 = 'r2';

    public const CLOUDINARY = 'cloudinary';

    protected $guarded = ['id', 'school_id'];

    /** The secrets never leave the model: not in toArray(), toJson() or a Livewire payload. */
    protected $hidden = ['r2_secret', 'cloudinary_secret'];

    /** Biggest Gallery photo and video, in MB, until the school changes them. */
    public const PHOTO_MB = 2;

    public const VIDEO_MB = 5;

    /** The most a school may set: a photo is opened in memory, a video is sent on within one request. */
    public const PHOTO_MB_LIMIT = 10;

    public const VIDEO_MB_LIMIT = 50;

    protected $attributes = ['provider' => self::LOCAL, 'photo_max_mb' => self::PHOTO_MB, 'video_max_mb' => self::VIDEO_MB];

    protected function casts(): array
    {
        return [
            'r2_secret' => 'encrypted',
            'cloudinary_secret' => 'encrypted',
            'photo_max_mb' => 'integer',
            'video_max_mb' => 'integer',
        ];
    }

    /** The current school's row; a new, unsaved one (this server) when it has none. */
    public static function current(): self
    {
        $schoolId = app(SchoolContext::class)->schoolId();

        return static::query()->where('school_id', $schoolId)->first()
            ?? (new self)->forceFill(['school_id' => $schoolId]);
    }

    public function photoMb(): int
    {
        return min($this->photo_max_mb, self::photoMbLimit());
    }

    public function videoMb(): int
    {
        return min($this->video_max_mb, self::videoMbLimit());
    }

    /** The most that may be set: never more than the web server itself takes. */
    public static function photoMbLimit(): int
    {
        return min(self::PHOTO_MB_LIMIT, self::serverMb());
    }

    public static function videoMbLimit(): int
    {
        return min(self::VIDEO_MB_LIMIT, self::serverMb());
    }

    private static function serverMb(): int
    {
        return max(1, (int) floor(UploadedFile::getMaxFilesize() / 1048576));
    }

    /** What the chosen list value does: LOCAL, R2 or CLOUDINARY. */
    public function behaviour(): string
    {
        return self::behaviourOf((string) $this->provider);
    }

    public static function behaviourOf(string $provider): string
    {
        $behaviour = app(LookupCatalogue::class)->mapsTo(self::LIST, $provider);

        return in_array($behaviour, [self::R2, self::CLOUDINARY], true) ? $behaviour : self::LOCAL;
    }
}
