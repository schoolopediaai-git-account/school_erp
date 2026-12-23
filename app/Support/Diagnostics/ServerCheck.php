<?php

namespace App\Support\Diagnostics;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Settings -> Server check: why pages on this server are slow.
 *
 * The live server is shared hosting with FTP only - no shell, no artisan - so
 * everything the owner needs to judge PHP, OPcache, Laravel's caches, the
 * environment and the database is read here and shown in the browser.
 *
 * Read-only: nothing is written anywhere. No reading throws - a function the
 * host has disabled becomes a line that says so. Never shows a secret: no
 * password, no APP_KEY, no key file, no host or user name of the database.
 *
 * Each line: ['label', 'value', 'state' => ok|warn|info, 'fix' => ?string].
 */
class ServerCheck
{
    public const OK = 'ok';

    public const WARN = 'warn';

    public const INFO = 'info';

    public function __construct(private readonly OpcacheProbe $opcache) {}

    /**
     * Every group of lines, in the order the page shows them.
     *
     * @return array<string, array{title: string, lines: list<array{label: string, value: string, state: string, fix: ?string}>}>
     */
    public function sections(): array
    {
        return [
            'opcache' => ['title' => __('OPcache'), 'lines' => $this->opcache()],
            'caches' => ['title' => __('Laravel caches'), 'lines' => $this->caches()],
            'php' => ['title' => __('PHP'), 'lines' => $this->php()],
            'environment' => ['title' => __('Environment'), 'lines' => $this->environment()],
            'database' => ['title' => __('Database'), 'lines' => $this->database()],
        ];
    }

    /** Whether OPcache is serving this request's scripts at all. */
    public function opcacheOn(): bool
    {
        if (! $this->opcache->loaded()) {
            return false;
        }

        $status = $this->opcache->status()['status'];

        if ($status !== null && array_key_exists('opcache_enabled', $status)) {
            return (bool) $status['opcache_enabled'];
        }

        return $this->iniOn($this->opcache->ini($this->enableKey()));
    }

    /** @return list<array{label: string, value: string, state: string, fix: ?string}> */
    private function php(): array
    {
        $lines = [];

        $lines[] = $this->line(
            __('PHP version'),
            PHP_VERSION.' ('.PHP_SAPI.')',
            version_compare(PHP_VERSION, '8.2.0', '>=') ? self::OK : self::WARN,
            version_compare(PHP_VERSION, '8.2.0', '>=') ? null : __('Pick PHP 8.2 or newer in the hosting panel (Select PHP Version).'),
        );

        $memory = (string) ini_get('memory_limit');
        $memoryBytes = $this->bytes($memory);
        $memoryLow = $memoryBytes !== -1 && $memoryBytes < 256 * 1024 * 1024;
        $lines[] = $this->line(
            __('Memory limit'),
            $memory,
            $memoryLow ? self::WARN : self::OK,
            $memoryLow ? __('Set memory_limit to 256M or more in Select PHP Version → Options. Big reports and imports need it.') : null,
        );

        $maxTime = (int) ini_get('max_execution_time');
        $lines[] = $this->line(
            __('Max execution time'),
            $maxTime === 0 ? __('No limit') : __(':s seconds', ['s' => $maxTime]),
            self::INFO,
            __('The host may still cut a request earlier (the live host stops at about 30 seconds).'),
        );

        $realpathLimit = (string) ini_get('realpath_cache_size');
        $realpathUsed = function_exists('realpath_cache_size') ? (int) realpath_cache_size() : null;
        $limitBytes = $this->bytes($realpathLimit);
        $realpathFull = $realpathUsed !== null && $limitBytes > 0 && $realpathUsed >= $limitBytes * 0.9;
        $lines[] = $this->line(
            __('Realpath cache'),
            $realpathUsed === null
                ? __(':limit (use not readable)', ['limit' => $realpathLimit])
                : __(':used used of :limit', ['used' => $this->size($realpathUsed), 'limit' => $realpathLimit]),
            $realpathFull ? self::WARN : self::OK,
            $realpathFull ? __('Nearly full: ask the host to raise realpath_cache_size to 4096K or more, so PHP stops looking up file paths again.') : null,
        );

        return $lines;
    }

    /** @return list<array{label: string, value: string, state: string, fix: ?string}> */
    private function opcache(): array
    {
        $turnOn = __('Ask the host to turn OPcache on (Select PHP Version → Extensions: opcache, then Options: opcache.enable = On). This is the biggest single speed-up for this ERP.');

        if (! $this->opcache->loaded()) {
            return [$this->line(__('OPcache'), __('Not installed'), self::WARN, $turnOn)];
        }

        $read = $this->opcache->status();
        $status = $read['status'];

        if (! $this->opcacheOn()) {
            return [$this->line(__('OPcache'), __('Installed but switched off'), self::WARN, $turnOn)];
        }

        $lines = [$this->line(__('OPcache'), __('On'), self::OK, null)];

        $validate = $this->opcache->ini('opcache.validate_timestamps');
        $freq = $this->opcache->ini('opcache.revalidate_freq');
        $lines[] = $this->line(
            __('Checks files for changes'),
            $validate === null ? __('Not readable') : ($this->iniOn($validate)
                ? ((int) $freq === 0 ? __('Yes, on every request') : __('Yes, every :s seconds', ['s' => $freq ?? '?']))
                : __('No - upload changes need a reset')),
            self::INFO,
            $validate !== null && ! $this->iniOn($validate)
                ? __('After uploading new files, open /clear-system once so the new code is used.')
                : null,
        );

        if ($status === null) {
            $lines[] = $this->line(__('OPcache details'), __('Not readable'), self::INFO, $read['reason']);

            return $lines;
        }

        $memory = is_array($status['memory_usage'] ?? null) ? $status['memory_usage'] : [];
        $used = (int) ($memory['used_memory'] ?? 0);
        $free = (int) ($memory['free_memory'] ?? 0);
        $wasted = (int) ($memory['wasted_memory'] ?? 0);
        $total = $used + $free + $wasted;
        $memoryTight = $total > 0 && $free < $total * 0.05;
        $lines[] = $this->line(
            __('OPcache memory'),
            __(':used used, :free free', ['used' => $this->size($used), 'free' => $this->size($free)]),
            $memoryTight ? self::WARN : self::OK,
            $memoryTight ? __('Almost full: ask the host to raise opcache.memory_consumption to 256 or more.') : null,
        );

        $stats = is_array($status['opcache_statistics'] ?? null) ? $status['opcache_statistics'] : [];
        $scripts = (int) ($stats['num_cached_scripts'] ?? 0);
        $maxKeys = (int) ($stats['max_cached_keys'] ?? 0);
        $keysTight = $maxKeys > 0 && $scripts >= $maxKeys * 0.9;
        $lines[] = $this->line(
            __('Cached scripts'),
            $maxKeys > 0 ? __(':n of :max', ['n' => number_format($scripts), 'max' => number_format($maxKeys)]) : number_format($scripts),
            $keysTight ? self::WARN : self::OK,
            $keysTight ? __('Nearly at the limit: ask the host to raise opcache.max_accelerated_files to 20000 or more.') : null,
        );

        $hitRate = (float) ($stats['opcache_hit_rate'] ?? 0);
        $hitLow = ((int) ($stats['hits'] ?? 0) + (int) ($stats['misses'] ?? 0)) > 1000 && $hitRate < 90;
        $lines[] = $this->line(
            __('Hit rate'),
            number_format($hitRate, 1).'%',
            $hitLow ? self::WARN : self::OK,
            $hitLow ? __('Low: OPcache keeps throwing scripts away. Usually its memory or file limit is too small.') : null,
        );

        $full = (bool) ($status['cache_full'] ?? false);
        $lines[] = $this->line(
            __('Cache full'),
            $full ? __('Yes') : __('No'),
            $full ? self::WARN : self::OK,
            $full ? __('Full: new scripts are not cached. Ask the host to raise opcache.memory_consumption and opcache.max_accelerated_files.') : null,
        );

        return $lines;
    }

    /** @return list<array{label: string, value: string, state: string, fix: ?string}> */
    private function caches(): array
    {
        $rebuild = __('Open /clear-system once - it rebuilds the config and route cache.');
        $app = app();

        $config = $app->configurationIsCached();
        $routes = $app->routesAreCached();
        $events = $app->eventsAreCached();

        $views = 0;
        try {
            $views = count(glob(config('view.compiled', storage_path('framework/views')).'/*.php') ?: []);
        } catch (Throwable) {
        }

        return [
            $this->line(__('Config cached'), $config ? __('Yes') : __('No'), $config ? self::OK : self::WARN, $config ? null : $rebuild),
            $this->line(__('Routes cached'), $routes ? __('Yes') : __('No'), $routes ? self::OK : self::WARN, $routes ? null : $rebuild),
            $this->line(__('Events cached'), $events ? __('Yes') : __('No'), self::INFO, $events ? null : __('Small gain only; fine to leave.')),
            $this->line(
                __('Compiled views'),
                number_format($views),
                $views > 0 ? self::OK : self::INFO,
                $views > 0 ? null : __('None yet: each page compiles its views on first open, so the first visit after an upload is slower.'),
            ),
        ];
    }

    /** @return list<array{label: string, value: string, state: string, fix: ?string}> */
    private function environment(): array
    {
        $env = (string) config('app.env');
        $production = $env === 'production';
        $debug = (bool) config('app.debug');
        $logLevel = (string) config('logging.channels.'.config('logging.default').'.level', 'debug');

        return [
            $this->line(__('APP_ENV'), $env, $production ? self::OK : self::INFO, $production ? null : __('The live server should say production.')),
            $this->line(
                __('APP_DEBUG'),
                $debug ? 'true' : 'false',
                $debug && $production ? self::WARN : ($debug ? self::INFO : self::OK),
                $debug && $production ? __('Set APP_DEBUG=false in .env on the live server: debug mode is slower and shows error details to anybody.') : null,
            ),
            $this->line(__('Session driver'), (string) config('session.driver'), self::INFO, null),
            $this->line(__('Cache store'), (string) config('cache.default'), self::INFO, null),
            $this->line(__('Queue connection'), (string) config('queue.default'), self::INFO, null),
            $this->line(
                __('Log level'),
                $logLevel,
                $production && $logLevel === 'debug' ? self::WARN : self::INFO,
                $production && $logLevel === 'debug' ? __('Set LOG_LEVEL=error in .env on the live server, so every request does not write to the log.') : null,
            ),
            $this->line(__('Timezone'), (string) config('app.timezone'), self::INFO, null),
        ];
    }

    /** @return list<array{label: string, value: string, state: string, fix: ?string}> */
    private function database(): array
    {
        $lines = [];
        $db = DB::connection();

        try {
            $version = (string) $db->selectOne('select version() as v')->v;
            $lines[] = $this->line(__('Server version'), $version, self::INFO, null);
        } catch (Throwable) {
            $lines[] = $this->line(__('Server version'), __('Not readable'), self::INFO, null);
        }

        try {
            $db->selectOne('select 1');
            $best = null;
            for ($i = 0; $i < 3; $i++) {
                $t = hrtime(true);
                $db->selectOne('select 1');
                $ms = (hrtime(true) - $t) / 1e6;
                $best = $best === null ? $ms : min($best, $ms);
            }
            $slow = $best > 5;
            $lines[] = $this->line(
                __('Round trip (SELECT 1)'),
                $this->ms((float) $best),
                $slow ? self::WARN : self::OK,
                $slow ? __('Slow link to the database. Ask the host whether the database is on the same server (DB_HOST=localhost).') : null,
            );
        } catch (Throwable $e) {
            $lines[] = $this->line(__('Round trip (SELECT 1)'), __('Failed'), self::WARN, mb_substr($e->getMessage(), 0, 160));
        }

        try {
            $t = hrtime(true);
            $count = (int) DB::table('users')->count();
            $ms = (hrtime(true) - $t) / 1e6;
            $lines[] = $this->line(
                __('Small real query'),
                __(':ms (counted :n logins)', ['ms' => $this->ms($ms), 'n' => number_format($count)]),
                $ms > 50 ? self::WARN : self::OK,
                $ms > 50 ? __('Slow for a tiny table: the database server is busy or short of memory.') : null,
            );
        } catch (Throwable) {
            $lines[] = $this->line(__('Small real query'), __('Failed'), self::WARN, null);
        }

        try {
            $row = $db->selectOne("show variables like 'innodb_buffer_pool_size'");
            $pool = $row === null ? null : (int) ((array) $row)['Value'];
            if ($pool !== null) {
                $small = $pool < 64 * 1024 * 1024;
                $lines[] = $this->line(
                    __('InnoDB buffer pool'),
                    $this->size($pool),
                    $small ? self::WARN : self::INFO,
                    $small ? __('Small: on shared hosting only the host can change it.') : null,
                );
            }
        } catch (Throwable) {
            // Not readable on this host - left out.
        }

        return $lines;
    }

    /** @return array{label: string, value: string, state: string, fix: ?string} */
    private function line(string $label, string $value, string $state, ?string $fix): array
    {
        return ['label' => $label, 'value' => $value, 'state' => $state, 'fix' => $fix];
    }

    private function enableKey(): string
    {
        return PHP_SAPI === 'cli' ? 'opcache.enable_cli' : 'opcache.enable';
    }

    private function iniOn(?string $value): bool
    {
        return in_array(strtolower(trim((string) $value)), ['1', 'on', 'yes', 'true'], true);
    }

    /** An ini size ("256M", "4096K", "-1") in bytes; -1 for no limit. */
    private function bytes(string $value): int
    {
        $value = trim($value);

        if ($value === '' || $value === '-1') {
            return -1;
        }

        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }

    public function size(int $bytes): string
    {
        return match (true) {
            $bytes >= 1024 ** 3 => number_format($bytes / 1024 ** 3, 1).' GB',
            $bytes >= 1024 ** 2 => number_format($bytes / 1024 ** 2, 1).' MB',
            $bytes >= 1024 => number_format($bytes / 1024, 0).' KB',
            default => $bytes.' B',
        };
    }

    public function ms(float $ms): string
    {
        return number_format($ms, $ms < 10 ? 2 : 0).' ms';
    }
}
