<?php

namespace App\Services\Media;

use App\Models\MediaServerSetting;
use App\Support\Media\S3Signature;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Keeps public media files (the Gallery's photos and videos) where the
 * school chose on School details: this server's public disk, Cloudflare R2
 * or Cloudinary (owner, 2026-12-30).
 *
 * A file is known by the store it went to and its path, e.g.
 * gallery/2026/12/<uuid>.webp - the same path in every store (Cloudinary's
 * public id is the path without its extension). The caller keeps both, so a
 * file is later deleted from where it is, not from where new files go.
 *
 * Several files go at the same time: the live host ends a request at 30
 * seconds.
 */
class MediaServer
{
    /** Files sent to the service at the same time. */
    private const TOGETHER = 6;

    private const TIMEOUT = 20;

    /**
     * Keep the files. All or nothing: when one fails, those already kept are
     * deleted again.
     *
     * @param  array<array-key, array{path: string, bytes: string, mime: string}>  $files
     * @return array<array-key, array{store: string, path: string, url: ?string}> url is null for this server
     *
     * @throws MediaServerException
     */
    public function putMany(array $files, ?MediaServerSetting $settings = null): array
    {
        $settings ??= MediaServerSetting::current();
        $store = $settings->behaviour();
        $kept = [];

        try {
            if ($store === MediaServerSetting::LOCAL) {
                foreach ($files as $key => $file) {
                    if (! Storage::disk('public')->put($file['path'], $file['bytes'])) {
                        throw new MediaServerException(__('The file could not be saved on this server. Check that the disk is not full.'));
                    }

                    $kept[$key] = ['store' => $store, 'path' => $file['path'], 'url' => null];
                }

                return $kept;
            }

            foreach (array_chunk($files, self::TOGETHER, true) as $chunk) {
                $answers = $this->send($chunk, fn (PendingRequest $http, array $file) => $store === MediaServerSetting::R2
                    ? $this->r2Put($http, $settings, $file)
                    : $this->cloudinaryPut($http, $settings, $file));
                $problem = null;

                foreach ($chunk as $key => $file) {
                    $answer = $answers[$key] ?? null;

                    if (! $answer instanceof Response || ! $answer->successful()) {
                        $problem ??= $this->problem($store, $answer);

                        continue;
                    }

                    $url = $store === MediaServerSetting::R2
                        ? rtrim((string) $settings->r2_public_url, '/').'/'.$file['path']
                        : (string) $answer->json('secure_url');
                    $kept[$key] = ['store' => $store, 'path' => $file['path'], 'url' => $url];

                    if (! str_starts_with($url, 'https://')) {
                        $problem ??= __('The media server did not give an address for the file.');
                    }
                }

                if ($problem !== null) {
                    throw new MediaServerException($problem);
                }
            }

            return $kept;
        } catch (Throwable $e) {
            $this->delete(array_values($kept), $settings);

            throw $e;
        }
    }

    /**
     * Delete files from where each one is. Never throws: a file left behind
     * is not worth failing the change that no longer needs it.
     *
     * @param  list<array{store: string, path: string}>  $files
     */
    public function delete(array $files, ?MediaServerSetting $settings = null): void
    {
        if ($files === []) {
            return;
        }

        try {
            $settings ??= MediaServerSetting::current();
            [$local, $away] = collect($files)->partition(fn (array $f) => $f['store'] === MediaServerSetting::LOCAL);

            if ($local->isNotEmpty()) {
                Storage::disk('public')->delete($local->pluck('path')->all());
            }

            foreach ($away->chunk(self::TOGETHER) as $chunk) {
                $this->send($chunk->values()->all(), fn (PendingRequest $http, array $file) => $file['store'] === MediaServerSetting::R2
                    ? $this->r2Delete($http, $settings, $file)
                    : $this->cloudinaryDelete($http, $settings, $file));
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Try the settings: send a small picture, open it the way a phone would,
     * delete it.
     *
     * @throws MediaServerException with what is wrong
     */
    public function check(MediaServerSetting $settings): void
    {
        if ($settings->behaviour() === MediaServerSetting::LOCAL) {
            return;
        }

        // A 1 x 1 picture.
        $picture = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
        $kept = $this->putMany([['path' => 'gallery/check/'.Str::uuid().'.png', 'bytes' => $picture, 'mime' => 'image/png']], $settings);

        try {
            $opened = Http::timeout(self::TIMEOUT)->connectTimeout(5)->withoutRedirecting()->get((string) $kept[0]['url'])->successful();
        } catch (ConnectionException) {
            $opened = false;
        } finally {
            $this->delete($kept, $settings);
        }

        if (! $opened) {
            throw new MediaServerException($settings->behaviour() === MediaServerSetting::R2
                ? __('The keys work, but a file does not open at the Public address. In Cloudflare, open the bucket’s Settings, turn on public access and copy that address here.')
                : __('The keys work, but the file does not open. Check in Cloudinary that public delivery is allowed.'));
        }
    }

    /**
     * @param  array<array-key, array<string, string>>  $files
     * @param  callable(PendingRequest, array<string, string>): mixed  $request
     * @return array<array-key, Response|Throwable>
     */
    private function send(array $files, callable $request): array
    {
        return Http::pool(function (Pool $pool) use ($files, $request) {
            foreach ($files as $key => $file) {
                $request($pool->as((string) $key)->timeout(self::TIMEOUT)->connectTimeout(5), $file);
            }
        });
    }

    // ----------------------------------------------------- Cloudflare R2

    /** @param  array<string, string>  $file */
    private function r2Put(PendingRequest $http, MediaServerSetting $settings, array $file): mixed
    {
        $url = $this->r2Url($settings, $file['path']);

        return $http
            ->withHeaders($this->r2Headers('PUT', $url, $file['bytes'], $settings, ['Cache-Control' => 'public, max-age=31536000']))
            ->withBody($file['bytes'], $file['mime'])
            ->put($url);
    }

    /** @param  array<string, string>  $file */
    private function r2Delete(PendingRequest $http, MediaServerSetting $settings, array $file): mixed
    {
        $url = $this->r2Url($settings, $file['path']);

        return $http->withHeaders($this->r2Headers('DELETE', $url, '', $settings))->delete($url);
    }

    private function r2Url(MediaServerSetting $settings, string $path): string
    {
        return "https://{$settings->r2_account_id}.r2.cloudflarestorage.com/{$settings->r2_bucket}/{$path}";
    }

    /**
     * @param  array<string, string>  $more
     * @return array<string, string>
     */
    private function r2Headers(string $method, string $url, string $body, MediaServerSetting $settings, array $more = []): array
    {
        return S3Signature::headers($method, $url, $body, (string) $settings->r2_access_key_id, (string) $settings->r2_secret, 'auto', now(), $more);
    }

    // -------------------------------------------------------- Cloudinary

    /** @param  array<string, string>  $file */
    private function cloudinaryPut(PendingRequest $http, MediaServerSetting $settings, array $file): mixed
    {
        return $http
            ->attach('file', $file['bytes'], basename($file['path']), ['Content-Type' => $file['mime']])
            ->post($this->cloudinaryUrl($settings, $file['path'], 'upload'), $this->cloudinarySigned($settings, $file['path']));
    }

    /** @param  array<string, string>  $file */
    private function cloudinaryDelete(PendingRequest $http, MediaServerSetting $settings, array $file): mixed
    {
        return $http->asForm()->post($this->cloudinaryUrl($settings, $file['path'], 'destroy'), $this->cloudinarySigned($settings, $file['path']));
    }

    private function cloudinaryUrl(MediaServerSetting $settings, string $path, string $action): string
    {
        $type = str_ends_with($path, '.mp4') ? 'video' : 'image';

        return "https://api.cloudinary.com/v1_1/{$settings->cloudinary_cloud_name}/{$type}/{$action}";
    }

    /** @return array<string, string> */
    private function cloudinarySigned(MediaServerSetting $settings, string $path): array
    {
        $values = ['public_id' => (string) preg_replace('/\.[a-z0-9]+$/', '', $path), 'timestamp' => (string) now()->getTimestamp()];
        $signature = sha1("public_id={$values['public_id']}&timestamp={$values['timestamp']}".$settings->cloudinary_secret);

        return [...$values, 'api_key' => (string) $settings->cloudinary_api_key, 'signature' => $signature];
    }

    // ---------------------------------------------------------- problems

    private function problem(string $store, mixed $answer): string
    {
        $name = $store === MediaServerSetting::R2 ? 'Cloudflare R2' : 'Cloudinary';

        if (! $answer instanceof Response) {
            return __(':server could not be reached. Check the details and the internet, then try again.', ['server' => $name]);
        }

        return match (true) {
            in_array($answer->status(), [401, 403], true) => __(':server refused the keys. Check them, and that they may write files.', ['server' => $name]),
            $answer->status() === 404 => $store === MediaServerSetting::R2
                ? __('Cloudflare R2 has no bucket with this name in this account.')
                : __('Cloudinary has no account with this cloud name.'),
            default => __(':server did not take the file (error :code). Try again in a while.', ['server' => $name, 'code' => $answer->status()]),
        };
    }
}
