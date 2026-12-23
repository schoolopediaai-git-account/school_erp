<?php

namespace App\Support\Progress;

use Livewire\Component;
use Livewire\Features\SupportStreaming\SupportStreaming;

/**
 * Sends one progress message down the Livewire request that is still
 * running, with Livewire 3's own stream() - no queue, no cron, no
 * WebSockets, so it works on the FTP-only host.
 *
 * Livewire's stream() starts a text/event-stream response (with
 * X-Accel-Buffering: no), echoes the message and calls ob_flush() + flush().
 * That is not always enough on shared hosting, so before the first message
 * this also:
 *   - turns PHP's zlib.output_compression off for the request (it would hold
 *     the output to compress it) and asks Apache not to gzip it (mod_php's
 *     apache_setenv; the root .htaccess does the same for /livewire/update);
 *   - sends "Content-Encoding: none" and "Cache-Control: no-transform", which
 *     make mod_deflate and compressing proxies pass the stream through;
 *   - closes PHP's own output buffers (php.ini output_buffering), once the
 *     stream's headers are out, so each message leaves at once.
 * Whatever still holds the output (mod_fcgid's 64 KB buffer, a proxy) only
 * makes the messages arrive together at the end: the cover then shows its
 * plain spinner the whole time, exactly as before. Never a broken page.
 *
 * Not in the console: an artisan command and the test suite have no browser
 * to stream to (and an echo there would land in the output), so nothing is
 * sent. Tests that want to see the messages bind their own subclass.
 */
class ProgressStream
{
    /** The wire:stream name the overlay listens for, before ":<component id>". */
    public const TARGET = 'busy-progress';

    private bool $started = false;

    /** @param  array<string, mixed>  $message */
    public function send(Component $component, array $message): void
    {
        if (app()->runningInConsole()) {
            return;
        }

        $this->start();

        $component->stream(
            to: self::TARGET.':'.$component->getId(),
            content: (string) json_encode($message),
            replace: true,
        );
    }

    /** What lets the first message out at once. Once per request. */
    private function start(): void
    {
        if ($this->started) {
            return;
        }

        $this->started = true;

        if (! headers_sent()) {
            @ini_set('zlib.output_compression', '0');

            if (function_exists('apache_setenv')) {
                @apache_setenv('no-gzip', '1');
            }

            header('Content-Encoding: none');
            header('Cache-Control: no-cache, no-transform');
        }

        SupportStreaming::ensureStreamResponseStarted();

        while (ob_get_level() > 0) {
            if (! @ob_end_flush()) {
                break;
            }
        }
    }
}
