<?php

namespace App\Services\SmartClass;

use App\Exceptions\DomainRefusal;
use App\Services\Chat\ChatFiles;
use App\Support\Content\Words;
use App\Support\SmartClass\GameSettings;
use ZipArchive;

/**
 * Checking a game zip (docs/design/smart-class-games-plan.md 3.2, 7 Q2,
 * 9.2, 9.2a). The browser checks the same rules first (resources/js/game-
 * zip-check.js reads browserRules(), so the two lists never differ); this is
 * the check that counts. A game zip comes from outside the school, so it is
 * treated as untrusted from the first byte.
 *
 * The whole zip is refused, with a plain reason naming the file, when:
 *
 *  Shape
 *  - it is not a real zip, or is bigger than the Games setting allows;
 *  - it does not hold exactly one .html / .htm file (the start page);
 *  - any file has a kind outside ALLOWED_EXTENSIONS (a PDF, a second zip);
 *  - any name could run on a server or hide: a DANGEROUS_EXTENSIONS part
 *    anywhere in the name (x.php, x.php.png, .htaccess, .user.ini), or a
 *    hidden name (.anything);
 *  - any name climbs out of the zip ("..", "/abs", "C:", a backslash, a
 *    control character) or is a symbolic link.
 *
 *  Zip bombs (read from the headers, before anything is unpacked; GameFiles
 *  counts again while unpacking)
 *  - more than MAX_ENTRIES entries;
 *  - one file bigger than the zip limit, or squeezed more than MAX_RATIO : 1
 *    (files from RATIO_FLOOR bytes up);
 *  - all files together bigger than UNPACK_FACTOR x the zip limit.
 *
 *  Harmful script (owner, 2026-11-20): every text file (TEXT_EXTENSIONS) is
 *  read, not only the HTML, against RULES - reaching the internet, leaving
 *  the game, hidden or run-from-text code, private data and the device,
 *  frames and plugins, mining, forms, SVG scripts - and every outside
 *  address it loads (URL_PATTERNS) must be on ALLOWED_HOSTS.
 *
 * Mac and Windows junk (__MACOSX/, .DS_Store, Thumbs.db, ._x) is skipped:
 * never counted as a second HTML file, never unpacked.
 */
class GameZip
{
    public const MAX_ENTRIES = 500;

    /** The files may unpack to at most this many times the zip size limit. */
    public const UNPACK_FACTOR = 5;

    /** The most one file may be squeezed: unpacked size / packed size. */
    public const MAX_RATIO = 100;

    /** Files smaller than this are not held to MAX_RATIO: they cannot be a bomb. */
    public const RATIO_FLOOR = 65536;

    /** @var list<string> */
    public const HTML_EXTENSIONS = ['html', 'htm'];

    /** @var list<string> besides the one HTML file */
    public const ALLOWED_EXTENSIONS = [
        'png', 'jpg', 'jpeg', 'webp', 'gif', 'svg',
        'mp3', 'ogg', 'wav', 'm4a',
        'css', 'js', 'json',
        'woff', 'woff2',
    ];

    /** textProblem()'s answer when a check could not run (a pattern gave up on a huge file): refuse. */
    public const CHECK_FAILED = '__check_failed__';

    /** @var list<string> the files read against RULES */
    public const TEXT_EXTENSIONS = ['html', 'htm', 'js', 'css', 'json', 'svg'];

    /**
     * A name holding any of these as one of its dot-parts is refused, even
     * as a second extension (x.php.png): they could run on a server.
     *
     * @var list<string>
     */
    public const DANGEROUS_EXTENSIONS = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phps', 'phar',
        'htaccess', 'htpasswd', 'ini', 'cgi', 'pl', 'py', 'rb', 'sh', 'bash', 'exe', 'com', 'bat', 'cmd',
        'ps1', 'vbs', 'jar', 'apk', 'dll', 'so', 'asp', 'aspx', 'jsp', 'shtml', 'wasm',
    ];

    /** @var list<string> the sites a game may load scripts, styles and fonts from */
    public const ALLOWED_HOSTS = [
        'cdnjs.cloudflare.com',
        'cdn.jsdelivr.net',
        'unpkg.com',
        'fonts.googleapis.com',
        'fonts.gstatic.com',
    ];

    /**
     * Where a rule looks:
     *  - any: every text file, whole;
     *  - markup: .html / .htm / .svg files, whole;
     *  - script: .js files, and the inside of every <script> in .html / .htm / .svg;
     *  - svg: .svg files, whole.
     */
    public const SCOPE_ANY = 'any';

    public const SCOPE_MARKUP = 'markup';

    public const SCOPE_SCRIPT = 'script';

    public const SCOPE_SVG = 'svg';

    /**
     * The harmful script rules. `pattern` is a regular expression source that
     * means the same in PHP (PCRE) and in the browser (JavaScript RegExp) -
     * no delimiters, no "~", no PCRE-only syntax - with `flags` "i" or "".
     * `reason` finishes "“game.js” cannot be uploaded: it ...".
     *
     * @var list<array{id: string, pattern: string, flags: string, scope: string, reason: string}>
     */
    #[Words]
    public const RULES = [
        // Reaching the outside.
        ['id' => 'fetch', 'pattern' => '\bfetch\s*\(', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'tries to talk to the internet (fetch)'],
        ['id' => 'xhr', 'pattern' => '\bXMLHttpRequest\b', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'tries to talk to the internet (XMLHttpRequest)'],
        ['id' => 'websocket', 'pattern' => '\bWebSocket\b', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'tries to talk to the internet (WebSocket)'],
        ['id' => 'eventsource', 'pattern' => '\bEventSource\b', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'tries to talk to the internet (EventSource)'],
        ['id' => 'beacon', 'pattern' => '\bsendBeacon\b', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'tries to send data to the internet (sendBeacon)'],
        ['id' => 'import-scripts', 'pattern' => '\bimportScripts\b', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'tries to load outside code (importScripts)'],
        ['id' => 'service-worker', 'pattern' => '\bserviceWorker\b', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'tries to install a background worker (serviceWorker)'],
        ['id' => 'rtc', 'pattern' => '\b(?:RTCPeer|RTCData|webkitRTC)', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'tries to connect to other devices (RTCPeerConnection)'],
        ['id' => 'prefetch', 'pattern' => '\brel\s*=\s*["\']?\s*(?:dns-prefetch|prefetch|prerender)\b', 'flags' => 'i', 'scope' => self::SCOPE_ANY, 'reason' => 'asks the phone to reach other websites in the background (prefetch)'],
        // Leaving the game.
        ['id' => 'window-open', 'pattern' => '\bwindow\s*\.\s*open\s*\(', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'opens new windows (window.open)'],
        ['id' => 'top-location', 'pattern' => '\b(?:top|parent)\s*\.\s*location\b', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'tries to move the page to another website (top.location)'],
        ['id' => 'location-set', 'pattern' => '\b(?:window|document|self)\s*\.\s*location\s*(?:\.\s*href\s*)?=(?!=)', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'tries to move the page to another website (location =)'],
        ['id' => 'location-href', 'pattern' => '\blocation\s*\.\s*href\s*=(?!=)', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'tries to move the page to another website (location.href =)'],
        ['id' => 'location-bare', 'pattern' => '\blocation\s*=(?!=)', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'tries to move the page to another website (location =)'],
        ['id' => 'location-index', 'pattern' => '\blocation\s*\[', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'tries to move the page to another website (location[...])'],
        ['id' => 'location-call', 'pattern' => '\blocation\s*\.\s*(?:replace|assign)\s*\(', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'tries to move the page to another website (location.replace)'],
        ['id' => 'meta-refresh', 'pattern' => '<meta\b[^>]*http-equiv\s*=\s*["\']?\s*refresh', 'flags' => 'i', 'scope' => self::SCOPE_ANY, 'reason' => 'tries to move the page to another website (meta refresh)'],
        ['id' => 'base', 'pattern' => '<base\b', 'flags' => 'i', 'scope' => self::SCOPE_ANY, 'reason' => 'changes where the page loads its files from (<base>)'],
        ['id' => 'javascript-link', 'pattern' => '\b(?:href|src|action|formaction)\s*=\s*["\']?\s*javascript\s*:', 'flags' => 'i', 'scope' => self::SCOPE_ANY, 'reason' => 'has a javascript: link'],
        ['id' => 'outside-link', 'pattern' => '<a\b[^>]*\bhref\s*=\s*["\']?\s*(?:https?:|\/\/)', 'flags' => 'i', 'scope' => self::SCOPE_ANY, 'reason' => 'has links to outside websites'],
        // Hidden or run-from-text code.
        ['id' => 'eval', 'pattern' => '\beval\s*\(', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'runs hidden code (eval)'],
        ['id' => 'new-function', 'pattern' => '\bnew\s+Function\b', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'runs hidden code (new Function)'],
        ['id' => 'function-call', 'pattern' => '\bFunction\s*\(', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'runs hidden code (Function)'],
        ['id' => 'constructor-call', 'pattern' => '\.constructor\s*\(', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'runs hidden code (.constructor)'],
        ['id' => 'reflect', 'pattern' => '\bReflect\s*\.\s*(?:apply|construct|get)\b', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'runs hidden code (Reflect)'],
        ['id' => 'dynamic-import', 'pattern' => '\bimport\s*\(', 'flags' => '', 'scope' => self::SCOPE_SCRIPT, 'reason' => 'loads outside code while it runs (import)'],
        ['id' => 'worker', 'pattern' => '\b(?:Shared)?Worker\s*\(', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'starts a hidden background script (Worker)'],
        ['id' => 'hidden-letters', 'pattern' => '\\\\u00[2-7][0-9a-fA-F]|\\\\u\{[2-7][0-9a-fA-F]\}|\\\\x[2-7][0-9a-fA-F]', 'flags' => '', 'scope' => self::SCOPE_SCRIPT, 'reason' => 'uses hidden letters (\\u or \\x codes)'],
        ['id' => 'built-name', 'pattern' => '\b(?:window|self|globalThis|top|parent|frames|document|navigator)\s*\[\s*["\'`][^"\'`]*["\'`]\s*\+|\[\s*["\'`][^"\'`]*["\'`]\s*\+\s*["\'`]', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'builds a hidden name from pieces'],
        ['id' => 'html-injection', 'pattern' => '\b(?:innerHTML|outerHTML|insertAdjacentHTML)\b[^;]{0,300}?(?:\son(?:error|load)\s*=|<\s*script\b|<\s*iframe\b)', 'flags' => 'i', 'scope' => self::SCOPE_ANY, 'reason' => 'writes a script or a hidden on... handler into the page'],
        ['id' => 'timer-string', 'pattern' => '\bset(?:Timeout|Interval)\s*\(\s*["\'`]', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'runs hidden code (setTimeout with text)'],
        ['id' => 'atob-write', 'pattern' => '\batob\s*\([\s\S]*?\bdocument\s*\.\s*write|\bdocument\s*\.\s*write[\s\S]*?\batob\s*\(', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'runs hidden code (atob with document.write)'],
        ['id' => 'char-codes', 'pattern' => '\bfromCharCode\s*\(\s*(?:\d+\s*,\s*){20,}', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'runs hidden code (a long String.fromCharCode list)'],
        ['id' => 'blob', 'pattern' => '[A-Za-z0-9+\/=]{2001,}', 'flags' => '', 'scope' => self::SCOPE_SCRIPT, 'reason' => 'hides code in a very long run of letters (more than 2000 without a break)'],
        ['id' => 'write-script', 'pattern' => '\bdocument\s*\.\s*write(?:ln)?\s*\([^)]*<\s*\/?\s*script', 'flags' => 'i', 'scope' => self::SCOPE_ANY, 'reason' => 'writes new scripts into the page (document.write)'],
        // Private data and the device.
        ['id' => 'cookie', 'pattern' => '\bdocument\s*\.\s*cookie\b', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'tries to read the phone’s saved logins (document.cookie)'],
        ['id' => 'local-storage', 'pattern' => '\blocalStorage\b', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'tries to read or save data on the phone (localStorage)'],
        ['id' => 'session-storage', 'pattern' => '\bsessionStorage\b', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'tries to read or save data on the phone (sessionStorage)'],
        ['id' => 'indexed-db', 'pattern' => '\bindexedDB\b', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'tries to read or save data on the phone (indexedDB)'],
        ['id' => 'geolocation', 'pattern' => '\bgeolocation\b', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'asks where the phone is (geolocation)'],
        ['id' => 'camera', 'pattern' => '\b(?:getUserMedia|mediaDevices|getDisplayMedia)\b', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'tries to use the camera or microphone'],
        ['id' => 'clipboard', 'pattern' => '\bnavigator\s*\.\s*clipboard\b', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'tries to read or change what is copied (clipboard)'],
        ['id' => 'notification', 'pattern' => '\bNotification\s*\.\s*requestPermission\b', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'asks to send notifications'],
        ['id' => 'credentials', 'pattern' => '\bnavigator\s*\.\s*credentials\b', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'tries to read saved passwords (navigator.credentials)'],
        ['id' => 'payment', 'pattern' => '\bPaymentRequest\b', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'asks for a payment (PaymentRequest)'],
        // Frames and plugins.
        ['id' => 'frame', 'pattern' => '<\s*(?:iframe|frame|frameset|object|embed|applet|portal)\b', 'flags' => 'i', 'scope' => self::SCOPE_ANY, 'reason' => 'opens another page or plugin inside it (iframe, object or embed)'],
        ['id' => 'create-frame', 'pattern' => '\bcreateElement\s*\(\s*["\'`]\s*(?:script|iframe|frame|object|embed|portal|link|meta|base|form)\b', 'flags' => 'i', 'scope' => self::SCOPE_ANY, 'reason' => 'makes a frame or a new script while it runs (createElement)'],
        ['id' => 'create-built', 'pattern' => '\bcreateElement\s*\(\s*["\'`][^"\'`]*["\'`]\s*\+', 'flags' => 'i', 'scope' => self::SCOPE_ANY, 'reason' => 'builds a hidden name from pieces (createElement)'],
        // Mining and heavy code.
        ['id' => 'wasm', 'pattern' => '\bWebAssembly\b|\.wasm\b', 'flags' => '', 'scope' => self::SCOPE_ANY, 'reason' => 'runs WebAssembly code'],
        ['id' => 'miner', 'pattern' => '\b(?:coinhive|cryptonight)\b|\bminer\s*\.\s*start\b', 'flags' => 'i', 'scope' => self::SCOPE_ANY, 'reason' => 'has a coin miner'],
        // Forms.
        ['id' => 'form', 'pattern' => '<form\b', 'flags' => 'i', 'scope' => self::SCOPE_ANY, 'reason' => 'has a form that could send what is typed'],
        ['id' => 'password', 'pattern' => '<input\b[^>]*\btype\s*=\s*["\']?\s*password', 'flags' => 'i', 'scope' => self::SCOPE_ANY, 'reason' => 'asks for a password'],
        // SVG pictures.
        ['id' => 'svg-script', 'pattern' => '<script\b', 'flags' => 'i', 'scope' => self::SCOPE_SVG, 'reason' => 'is a picture with a script inside'],
        ['id' => 'svg-event', 'pattern' => '\son[a-z]+\s*=', 'flags' => 'i', 'scope' => self::SCOPE_SVG, 'reason' => 'is a picture that runs code (an on... event)'],
    ];

    /**
     * Outside addresses a file loads. Group 1 is the address; it must be a
     * file in the zip (a relative name), a data: address where `data` is
     * true, or an http(s) address on ALLOWED_HOSTS.
     *
     * @var list<array{id: string, pattern: string, flags: string, scope: string, data: bool}>
     */
    public const URL_PATTERNS = [
        ['id' => 'script-src', 'pattern' => '<script\b[^>]*?\bsrc\s*=\s*["\']?\s*([^"\'\s>]+)', 'flags' => 'i', 'scope' => self::SCOPE_MARKUP, 'data' => false],
        ['id' => 'link-href', 'pattern' => '<link\b[^>]*?\bhref\s*=\s*["\']?\s*([^"\'\s>]+)', 'flags' => 'i', 'scope' => self::SCOPE_MARKUP, 'data' => true],
        ['id' => 'css-import', 'pattern' => '@import\s+(?:url\(\s*)?["\']?\s*([^"\'\s);]+)', 'flags' => 'i', 'scope' => self::SCOPE_ANY, 'data' => false],
        ['id' => 'css-url', 'pattern' => '\burl\(\s*["\']?\s*([^"\'\s)]+)', 'flags' => 'i', 'scope' => self::SCOPE_ANY, 'data' => true],
        // A picture or sound loaded from an outside site in code (new Image().src = "https://...").
        ['id' => 'src-set', 'pattern' => '\.src\s*=\s*["\'`]\s*((?:https?:)?\/\/[^"\'`\s]+)', 'flags' => 'i', 'scope' => self::SCOPE_ANY, 'data' => false],
        ['id' => 'src-attribute', 'pattern' => '\bsetAttribute\s*\(\s*["\'`](?:src|href)["\'`]\s*,\s*["\'`]\s*((?:https?:)?\/\/[^"\'`\s]+)', 'flags' => 'i', 'scope' => self::SCOPE_ANY, 'data' => false],
    ];

    public function __construct(
        private readonly GameSettings $settings,
    ) {}

    /** The biggest game zip, in bytes: the setting capped by the server. */
    public function maxBytes(): int
    {
        return $this->settings->maxGameBytes();
    }

    /**
     * Everything the browser check needs, JSON-ready: the same rules, the
     * same lists and limits. Patterns are JavaScript RegExp sources with
     * their flags (new RegExp(rule.pattern, rule.flags)); reasons are in the
     * screen's language.
     *
     * @return array{max_bytes: int, max_entries: int, unpack_factor: int, max_ratio: int, ratio_floor: int, html_extensions: list<string>, allowed_extensions: list<string>, text_extensions: list<string>, dangerous_extensions: list<string>, allowed_hosts: list<string>, rules: list<array{id: string, pattern: string, flags: string, scope: string, reason: string}>, url_patterns: list<array{id: string, pattern: string, flags: string, scope: string, data: bool}>}
     */
    public function browserRules(): array
    {
        return [
            'max_bytes' => $this->maxBytes(),
            'max_entries' => self::MAX_ENTRIES,
            'unpack_factor' => self::UNPACK_FACTOR,
            'max_ratio' => self::MAX_RATIO,
            'ratio_floor' => self::RATIO_FLOOR,
            'html_extensions' => self::HTML_EXTENSIONS,
            'allowed_extensions' => self::ALLOWED_EXTENSIONS,
            'text_extensions' => self::TEXT_EXTENSIONS,
            'dangerous_extensions' => self::DANGEROUS_EXTENSIONS,
            'allowed_hosts' => self::ALLOWED_HOSTS,
            'rules' => array_map(fn (array $rule) => [...$rule, 'reason' => __($rule['reason'])], self::RULES),
            'url_patterns' => self::URL_PATTERNS,
        ];
    }

    /**
     * Check a game zip. Returns the start page's path inside the zip, how
     * many files it holds, and their unpacked size.
     *
     * @return array{entry: string, files: int, bytes: int}
     *
     * @throws DomainRefusal
     */
    public function check(string $zipPath, string $originalName): array
    {
        $name = $originalName;

        if ($zipPath === '' || ! is_file($zipPath)) {
            throw $this->refuse(__('“:name” did not upload. Try again.', ['name' => $name]));
        }

        $size = (int) filesize($zipPath);
        $max = $this->maxBytes();

        if ($size <= 0) {
            throw $this->refuse(__('“:name” is empty.', ['name' => $name]));
        }

        if ($size > $max) {
            throw $this->refuse(__('“:name” is :size. A game file can be at most :max.', [
                'name' => $name, 'size' => ChatFiles::sizeLabel($size), 'max' => ChatFiles::sizeLabel($max),
            ]));
        }

        $zip = $this->open($zipPath, $name);

        try {
            return $this->checkEntries($zip, $name, $max);
        } finally {
            $zip->close();
        }
    }

    /** The start page's <title>, tidied, or null when it has none. */
    public function title(string $zipPath, string $entry): ?string
    {
        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            return null;
        }

        try {
            $html = $zip->getFromName($entry);
        } finally {
            $zip->close();
        }

        return is_string($html) ? self::titleOf($html) : null;
    }

    /** The <title> of an HTML text: tags stripped, entities read, spaces joined, at most 200 letters. */
    public static function titleOf(string $html): ?string
    {
        if (! preg_match('#<title\b[^>]*>(.*?)</title>#is', $html, $m)) {
            return null;
        }

        $title = html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $title = strip_tags($title);
        $title = trim((string) preg_replace('/\s+/u', ' ', $title));

        if (! mb_check_encoding($title, 'UTF-8')) {
            $title = mb_convert_encoding($title, 'UTF-8', 'UTF-8');
        }

        return $title === '' ? null : mb_substr($title, 0, 200);
    }

    /**
     * Junk an operating system left in the zip (__MACOSX/, .DS_Store,
     * Thumbs.db, desktop.ini, ._x) - skipped everywhere.
     */
    public static function isJunk(string $path): bool
    {
        $base = strtolower(basename($path));

        return str_starts_with($path, '__MACOSX/') || str_contains($path, '/__MACOSX/')
            || in_array($base, ['.ds_store', 'thumbs.db', 'desktop.ini'], true)
            || str_starts_with($base, '._');
    }

    /**
     * Whether a name inside the zip stays inside it: no "..", ".", empty
     * part, absolute path, drive letter, backslash or control character.
     */
    public static function isSafePath(string $path): bool
    {
        if ($path === '' || strlen($path) > 255 || str_contains($path, '\\') || preg_match('/[\x00-\x1F\x7F]/', $path) !== 0) {
            return false;
        }

        if (str_starts_with($path, '/') || str_contains($path, ':')) {
            return false;
        }

        foreach (explode('/', rtrim($path, '/')) as $part) {
            if ($part === '..' || $part === '.' || $part === '') {
                return false;
            }
        }

        return true;
    }

    /**
     * Why a file's name could be dangerous on a server, or null: in ANY part
     * of the path, a hidden name (.htaccess, .user.ini, .env), a dangerous
     * extension as any dot-part (shell.php/a.png, x.php.png), or a Windows
     * device name (con, nul, com1, lpt1 ...).
     */
    public static function nameProblem(string $path): ?string
    {
        foreach (explode('/', rtrim($path, '/')) as $part) {
            if (str_starts_with($part, '.')) {
                return __('a hidden file');
            }
        }

        return self::dangerousPart($path);
    }

    /**
     * A dangerous extension as any dot-part of any part of the path (shell.php/
     * a.png, x.php.png, ._x.php), or a Windows device name as any part's base
     * name - or null.
     */
    public static function dangerousPart(string $path): ?string
    {
        foreach (explode('/', rtrim($path, '/')) as $segment) {
            $parts = explode('.', strtolower($segment));
            $base = (string) array_shift($parts);

            if (preg_match('/^(?:con|prn|aux|nul|com[1-9]|lpt[1-9])$/', trim($base)) !== 0) {
                return __('a name Windows keeps for itself (:name)', ['name' => $base]);
            }

            foreach ($parts as $part) {
                if (in_array($part, self::DANGEROUS_EXTENSIONS, true)) {
                    return __('a file that could run on a server (.:ext)', ['ext' => $part]);
                }
            }
        }

        return null;
    }

    /**
     * What in one text file of the zip is not allowed, as a plain reason to
     * follow "it " ("tries to read the phone’s saved logins (document.cookie)") - or null
     * when it is clean. $file names its kind by its extension.
     */
    public static function textProblem(string $file, string $text): ?string
    {
        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $markup = in_array($extension, ['html', 'htm', 'svg'], true);

        $by = [
            self::SCOPE_ANY => $text,
            self::SCOPE_MARKUP => $markup ? $text : null,
            self::SCOPE_SVG => $extension === 'svg' ? $text : null,
            self::SCOPE_SCRIPT => match (true) {
                $extension === 'js' => $text,
                $markup => self::inlineScripts($text) ?? self::CHECK_FAILED,
                default => null,
            },
        ];

        if ($by[self::SCOPE_SCRIPT] === self::CHECK_FAILED) {
            return self::CHECK_FAILED;
        }

        foreach (self::RULES as $rule) {
            $subject = $by[$rule['scope']];

            if ($subject === null || $subject === '') {
                continue;
            }

            $found = preg_match(self::pcre($rule['pattern'], $rule['flags']), $subject);

            if ($found === false) {
                return self::CHECK_FAILED;
            }

            if ($found === 1) {
                return __($rule['reason']);
            }
        }

        foreach (self::URL_PATTERNS as $pattern) {
            $subject = $by[$pattern['scope']];

            if ($subject === null || $subject === '') {
                continue;
            }

            if (preg_match_all(self::pcre($pattern['pattern'], $pattern['flags']), $subject, $matches) === false) {
                return self::CHECK_FAILED;
            }

            foreach ($matches[1] as $url) {
                $problem = self::urlProblem(html_entity_decode($url, ENT_QUOTES | ENT_HTML5), $pattern['data']);

                if ($problem !== null) {
                    return $problem;
                }
            }
        }

        return null;
    }

    /** A rule's source as a PHP regular expression. */
    public static function pcre(string $pattern, string $flags): string
    {
        return '~'.$pattern.'~'.$flags;
    }

    private function open(string $zipPath, string $name): ZipArchive
    {
        $handle = fopen($zipPath, 'rb');
        $head = $handle === false ? '' : (string) fread($handle, 4);

        if ($handle !== false) {
            fclose($handle);
        }

        $zip = new ZipArchive;

        if ($head !== "PK\x03\x04" || $zip->open($zipPath, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw $this->refuse(__('“:name” is not a zip file. Put the game’s HTML file (and its pictures and sounds) in a zip and upload that.', ['name' => $name]));
        }

        return $zip;
    }

    /** @return array{entry: string, files: int, bytes: int} */
    private function checkEntries(ZipArchive $zip, string $name, int $max): array
    {
        if ($zip->numFiles > self::MAX_ENTRIES) {
            throw $this->refuse(__('“:name” has :count files. A game zip can have at most :max.', [
                'name' => $name, 'count' => $zip->numFiles, 'max' => self::MAX_ENTRIES,
            ]));
        }

        $limit = $max * self::UNPACK_FACTOR;
        $html = [];
        $text = [];
        $files = 0;
        $bytes = 0;

        // 1. Every header, before anything is read.
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);

            if ($stat === false) {
                throw $this->refuse(__('“:name” is broken and cannot be read. Make the zip again.', ['name' => $name]));
            }

            $path = (string) $stat['name'];
            $shown = mb_substr(mb_convert_encoding($path, 'UTF-8', 'UTF-8'), 0, 120);

            if (! self::isSafePath($path)) {
                throw $this->refuse(__('“:name” has a file with a name that is not allowed (“:file”). Make the zip again from the game’s folder.', ['name' => $name, 'file' => $shown]));
            }

            if ($this->isLink($zip, $i)) {
                throw $this->refuse(__('“:name” has a link (“:file”) in place of a file. Make the zip again with real files only.', ['name' => $name, 'file' => $shown]));
            }

            // Junk is skipped, but a dangerous extension is refused even there.
            $named = match (true) {
                str_ends_with($path, '/') => null,
                self::isJunk($path) => self::dangerousPart($path),
                default => self::nameProblem($path),
            };

            if ($named !== null) {
                throw $this->refuse(__('“:name” has “:file”, :reason. It is not allowed in a game.', ['name' => $name, 'file' => $shown, 'reason' => $named]));
            }

            if (str_ends_with($path, '/') || self::isJunk($path)) {
                continue;
            }

            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

            if (in_array($extension, self::HTML_EXTENSIONS, true)) {
                $html[] = $path;
            } elseif (! in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
                throw $this->refuse(__('“:name” has “:file”, which is not allowed in a game. A game zip can have one HTML file, pictures, sounds, css, js, json and font files only.', ['name' => $name, 'file' => $shown]));
            }

            $size = (int) $stat['size'];
            $packed = (int) $stat['comp_size'];

            if ($size > $max) {
                throw $this->refuse(__('“:name” has “:file”, which is :size when unzipped. One file can be at most :max.', [
                    'name' => $name, 'file' => $shown, 'size' => ChatFiles::sizeLabel($size), 'max' => ChatFiles::sizeLabel($max),
                ]));
            }

            if ($size >= self::RATIO_FLOOR && ($packed <= 0 || $size / $packed > self::MAX_RATIO)) {
                throw $this->refuse(__('“:name” has “:file”, which grows far too big when unzipped. This zip is not safe.', ['name' => $name, 'file' => $shown]));
            }

            $files++;
            $bytes += $size;

            if ($bytes > $limit) {
                throw $this->refuse(__('“:name” is too big when unzipped (more than :max). Use smaller pictures and sounds.', ['name' => $name, 'max' => ChatFiles::sizeLabel($limit)]));
            }

            if (in_array($extension, self::TEXT_EXTENSIONS, true)) {
                $text[] = $path;
            }
        }

        if ($html === []) {
            throw $this->refuse(__('“:name” has no HTML file. Put the game’s .html file in the zip.', ['name' => $name]));
        }

        if (count($html) > 1) {
            throw $this->refuse(__('“:name” has :count HTML files (:files). A game zip must have exactly one HTML file.', [
                'name' => $name, 'count' => count($html), 'files' => implode(', ', array_map(fn ($p) => mb_substr(mb_convert_encoding($p, 'UTF-8', 'UTF-8'), 0, 80), $html)),
            ]));
        }

        $entry = $html[0];

        // 2. Every text file read against the harmful script rules.
        foreach ($text as $path) {
            $content = $this->read($zip, $path, $max);

            if ($content === null) {
                throw $this->refuse(__('“:name” is broken and cannot be read. Make the zip again.', ['name' => $name]));
            }

            if ($path === $entry && ! self::looksLikeHtml($content)) {
                throw $this->refuse(__('“:file” in “:name” is not a real HTML page.', ['name' => $name, 'file' => $entry]));
            }

            $problem = self::textProblem($path, $content);

            if ($problem === self::CHECK_FAILED) {
                throw $this->refuse(__('This game could not be checked. Make the file smaller.'));
            }

            if ($problem !== null) {
                throw $this->refuse(__('“:file” in “:name” cannot be uploaded: it :reason. Ask claude.ai to make the game again without it.', [
                    'name' => $name, 'file' => mb_substr(mb_convert_encoding($path, 'UTF-8', 'UTF-8'), 0, 120), 'reason' => $problem,
                ]));
            }
        }

        return ['entry' => $entry, 'files' => $files, 'bytes' => $bytes];
    }

    /** One file's bytes, read no further than $max (+1 to notice more): null when it cannot be read or is bigger. */
    private function read(ZipArchive $zip, string $path, int $max): ?string
    {
        $stream = $zip->getStream($path);

        if ($stream === false) {
            return null;
        }

        $content = stream_get_contents($stream, $max + 1);
        fclose($stream);

        return is_string($content) && strlen($content) <= $max ? $content : null;
    }

    /** A Unix symbolic link stored in the zip (its mode in the external attributes). */
    private function isLink(ZipArchive $zip, int $index): bool
    {
        $opsys = 0;
        $attr = 0;

        if (! $zip->getExternalAttributesIndex($index, $opsys, $attr)) {
            return false;
        }

        return $opsys === ZipArchive::OPSYS_UNIX && ((($attr >> 16) & 0170000) === 0120000);
    }

    private static function looksLikeHtml(string $text): bool
    {
        if (str_contains(substr($text, 0, 8192), "\0")) {
            return false;
        }

        return (bool) preg_match('#<(!doctype\s+html|html|head|body|script|div|canvas)\b#i', $text);
    }

    /** The inside of every <script> ... </script>, joined - or null when it could not be read (fail closed). */
    private static function inlineScripts(string $markup): ?string
    {
        if (preg_match_all('#<script\b[^>]*>(.*?)</script\s*>#is', $markup, $m) === false || preg_last_error() !== PREG_NO_ERROR) {
            return null;
        }

        return implode("\n", $m[1]);
    }

    /**
     * Why a loaded address is not allowed, or null: a file in the zip (a
     * relative name), a data: address where allowed, or an http(s) address
     * on an allowed site.
     */
    private static function urlProblem(string $url, bool $data): ?string
    {
        $url = trim($url);
        $lower = strtolower($url);

        if ($url === '' || str_starts_with($lower, '#')) {
            return null;
        }

        if (str_starts_with($lower, 'data:')) {
            return $data ? null : __('loads code from a data: address');
        }

        // A scheme check that cannot run counts as absolute: refused unless on the allow list (fail closed).
        $absolute = str_starts_with($lower, '//') || preg_match('#^[a-z][a-z0-9+.-]*:#', $lower) !== 0;

        if (! $absolute) {
            return null;
        }

        $full = str_starts_with($lower, '//') ? 'https:'.$url : $url;
        $scheme = strtolower((string) parse_url($full, PHP_URL_SCHEME));
        $host = parse_url($full, PHP_URL_HOST);

        if (in_array($scheme, ['http', 'https'], true) && is_string($host) && in_array(strtolower($host), self::ALLOWED_HOSTS, true)) {
            return null;
        }

        return __('loads files from :site, which is not allowed (only cdnjs, jsdelivr, unpkg and Google Fonts)', [
            'site' => is_string($host) && $host !== '' ? $host : mb_substr($url, 0, 60),
        ]);
    }

    private function refuse(string $message): DomainRefusal
    {
        return DomainRefusal::forField('files', $message);
    }
}
