<?php
/**
 * highwire.php - download complete issues and article PDFs from HighWire sites.
 *
 * HighWire journals are Drupal 7 sites with a fairly regular URL scheme:
 *
 *   /content/{volume}/{issue}                 issue table of contents
 *   /content/{volume}/{issue}/{article}       article landing page
 *   /content/early/{yyyy}/{mm}/{dd}/{article} ahead-of-print article
 *   /content/{volume}/{issue}.complete-issue.pdf
 *
 * This script uses several independent discovery methods, because no single
 * method works on every HighWire site:
 *
 *   - sitemap.xml / sitemap index files (best for the archive)
 *   - /content/by/year and the per-year archive pages
 *   - /content/current and /content/early/recent
 *   - the site's RSS feeds (current.xml, recent.xml, or feeds listed by
 *     highwire.org/lists/feeds.dtl)
 *
 * PDF links are always verified by looking at the bytes and content type.  A
 * HighWire PDF URL may redirect to the article's HTML landing page when the
 * paper is not accessible; such a response is recorded as "restricted" and is
 * never saved with a .pdf extension.
 *
 * Examples:
 *
 *   # Refresh the HighWire journal list (cached for 24 hours)
 *   php highwire.php discover
 *
 *   # Show the cached journal list
 *   php highwire.php list
 *
 *   # Crawl one journal, newest issue first, without downloading anything
 *   php highwire.php crawl --journal=https://demo.highwire.org --latest --dry-run
 *
 *   # Crawl the current issue of one journal
 *   php highwire.php crawl --journal=https://demo.highwire.org --latest
 *
 *   # Crawl one complete issue and all of its articles
 *   php highwire.php crawl --journal=https://www.ajnr.org --issue=46/12
 *
 *   # Crawl all journals in the cached list (this will take a very long time)
 *   php highwire.php crawl --all --out=downloads/highwire
 *
 *   # Resume an interrupted run.  The state file and the output files make the
 *   # script skip work that was already completed.
 *   php highwire.php crawl --all
 *
 * Notes:
 *   - highwire.org has brute-force protection, so the journal/feed lists are
 *     cached in .cache/ and are not fetched more than once a day.
 *   - A per-host delay and persistent cooldowns are used for Cloudflare and
 *     429/503 responses.  If a host is in a long cooldown it is skipped, so one
 *     blocked site does not stop the rest of the batch.
 *   - Authentication is not implemented.  Cookies can be supplied with
 *     --cookie (a Cookie: header value) or --cookie-jar (a Netscape cookie
 *     file), which is enough for an existing login/Cloudflare clearance cookie.
 */

require_once __DIR__ . '/booktools.php';

const HW_VERSION = '1.0';

class HwRateLimitedException extends Exception
{
    public function __construct(
        public readonly string $host,
        public readonly float $waitSeconds,
        string $message = ''
    ) {
        parent::__construct($message !== '' ? $message : "Rate limited: $host (wait " . round($waitSeconds) . 's)');
    }
}

final class HwContext
{
    public array $opts;
    public array $state = [];
    public array $hosts = [];
    public array $stats = [
        'journals' => 0,
        'journals_skipped' => 0,
        'issues' => 0,
        'issues_skipped' => 0,
        'articles_seen' => 0,
        'articles_attempted' => 0,
        'downloaded' => 0,
        'restricted' => 0,
        'no_pdf' => 0,
        'errors' => 0,
        'would_download' => 0,
    ];

    public string $out;
    public string $statePath;
    public string $hostsPath;
    public string $errorsPath;
    public string $cacheDir;
    public string $cookieDir;

    public float $lastStateSave = 0.0;
    public int $articlesSinceSave = 0;

    public function __construct(array $opts)
    {
        $this->opts = $opts;
        $this->out = rtrim($opts['out'], '/');
        $this->statePath = $opts['state'] ?: $this->out . '/.highwire-state.json';
        $this->hostsPath = $this->out . '/.highwire-hosts.json';
        $this->errorsPath = $this->out . '/.highwire-errors.log';
        $this->cacheDir = $this->out . '/.cache';
        $this->cookieDir = $this->out . '/.cookies';

        foreach ([$this->out, $this->cacheDir, $this->cookieDir] as $dir) {
            if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
                throw new RuntimeException("Cannot create directory: $dir");
            }
        }
    }
}

function hwDefaults(): array
{
    return [
        'out' => 'downloads/highwire',
        'state' => null,
        'journal' => [],
        'article' => [],
        'journals-file' => null,
        'all' => false,
        'latest' => false,
        'year' => null,
        'volume' => null,
        'issue' => null,
        'delay' => 2.0,
        'jitter' => 0.35,
        'timeout' => 60,
        'retries' => 4,
        'max-wait' => 120.0,
        'max-journals' => 0,
        'limit' => 0,
        'max-issues' => 0,
        'max-articles' => 0,
        'order' => 'desc',
        'sitemap' => true,
        'by-year' => false,
        'rss' => true,
        'complete-issues' => true,
        'articles' => true,
        'deep' => false,
        'refresh' => false,
        'force' => false,
        'dry-run' => false,
        'verbose' => false,
        'quiet' => false,
        'verify' => true,
        'require-highwire' => true,
        'save-html' => false,
        'cookie' => null,
        'cookie-jar' => null,
        'user-agent' => 'Booktools-HighWire/1.0 (journal archiving; local script)',
        'cloudflare-cooldown' => 900.0,
        'highwire-cooldown' => 1200.0,
        'state-save-every' => 20,
    ];
}

function hwPrintHelp(): void
{
    $help = <<<'TXT'
highwire.php - download complete issues and article PDFs from HighWire sites

Usage:
  php highwire.php [command] [options]

Commands:
  crawl       Discover and download journals/issues/articles (default)
  discover    Refresh the highwire.org journal and feed lists
  list        Show the cached journal list
  check       Check whether a URL looks like a HighWire site

Options:
  --journal=URL          Crawl this journal. May be repeated.
  --article=URL          Download one article page directly. May be repeated.
  --journals-file=FILE   Read journal URLs from FILE (one URL per line, # comments)
  --all                  Crawl every journal from the cached highwire.org list
  --out=DIR              Output directory (default: downloads/highwire)
  --state=FILE           State file (default: OUT/.highwire-state.json)
  --year=YYYY            Only crawl issues from this year (uses by-year pages)
  --volume=VOL           Only crawl issues from this volume
  --issue=VOL/ISSUE      Crawl exactly one issue, e.g. --issue=46/12
  --latest               Only the current issue and recent/early articles
  --order=asc|desc       Issue order within a journal (default: desc)
  --limit=N              Stop after N article downloads in this run
  --max-journals=N       Stop after N journals
  --max-issues=N         Stop after N issues
  --max-articles=N       Stop after N article download attempts

  --delay=SECONDS        Minimum delay between requests to one host (default: 2)
  --jitter=FRACTION      Random extra delay, 0..1 (default: 0.35)
  --timeout=SECONDS      HTTP timeout (default: 60)
  --retries=N            Retries for transient HTTP errors (default: 4)
  --max-wait=SECONDS     Skip a host instead of sleeping longer than this (default: 120)
  --cloudflare-cooldown=SECONDS  Cooldown after a Cloudflare challenge (default: 900)
  --highwire-cooldown=SECONDS    Cooldown for highwire.org blocks (default: 1200)

  --no-sitemap           Do not use sitemap.xml for discovery
  --by-year              Also fetch every /content/by/year/YYYY archive page
  --deep                 Follow more archive/recent pages (slower)
  --no-rss               Do not use RSS feeds
  --no-complete-issues   Do not download complete-issue PDFs
  --no-articles          Do not download individual article PDFs
  --save-html            Save the article/issue HTML page next to the PDF

  --refresh              Re-fetch highwire.org lists even if cached
  --force                Re-download/re-check items already in the state file
  --dry-run              Discover and report, but do not write downloaded files
  --verbose              Print each URL as it is processed
  --quiet                Only print warnings and errors
  --no-verify            Skip the HighWire-site check
  --allow-non-highwire   Continue with sites that do not look like HighWire

  --cookie=VALUE         Send this Cookie: header with every request
  --cookie-jar=FILE      Netscape cookie jar (default: OUT/.cookies/<host>.txt)
  --user-agent=VALUE     Override the User-Agent
  -h, --help             Show this help

Output layout:
  OUT/<host>/content/<volume>/<issue>.complete-issue.pdf
  OUT/<host>/content/<volume>/<issue>.complete-issue.txt.gz
  OUT/<host>/content/<volume>/<issue>/<article>.pdf
  OUT/<host>/content/<volume>/<issue>/<article>.txt.gz  (gzipped metadata)
  OUT/<host>/content/<volume>/<issue>/<article>.json
  OUT/<host>/content/<volume>/<issue>.issue.json
  OUT/.highwire-state.json
  OUT/.highwire-hosts.json          persistent per-host delays/cooldowns
  OUT/.highwire-errors.log
  OUT/journals.json                 cached journal list

Examples:
  php highwire.php crawl --journal=https://demo.highwire.org --latest --dry-run
  php highwire.php crawl --journal=https://www.ajnr.org --issue=46/12
  php highwire.php crawl --journal=https://ccjmprodcopy-stage.highwire.org --issue=92/6
  php highwire.php crawl --all --year=2025
TXT;
    echo $help . "\n";
}

function hwParseArgs(array $argv): array
{
    $opts = hwDefaults();
    $command = null;
    $positionals = [];

    $valueKeys = [
        'out', 'state', 'journals-file', 'delay', 'jitter', 'timeout', 'retries',
        'max-wait', 'limit', 'max-journals', 'max-issues', 'max-articles',
        'order', 'year', 'volume', 'issue', 'user-agent', 'cookie', 'cookie-jar',
        'cloudflare-cooldown', 'highwire-cooldown', 'state-save-every',
    ];
    $repeatKeys = ['journal' => true, 'article' => true];
    $boolMap = [
        'all', 'latest', 'refresh', 'force', 'dry-run', 'verbose', 'quiet',
        'deep', 'by-year', 'verify', 'require-highwire', 'save-html',
        'sitemap', 'rss', 'complete-issues', 'articles',
    ];

    for ($i = 1; $i < count($argv); $i++) {
        $arg = $argv[$i];

        if ($arg === '-h' || $arg === '--help') {
            $opts['help'] = true;
            continue;
        }
        if ($arg === '-v') {
            $opts['verbose'] = true;
            continue;
        }
        if ($arg === '-q') {
            $opts['quiet'] = true;
            continue;
        }
        if ($arg === '--') {
            for ($j = $i + 1; $j < count($argv); $j++) {
                $positionals[] = $argv[$j];
            }
            break;
        }

        if (str_starts_with($arg, '--')) {
            $arg = substr($arg, 2);
            $value = null;
            if (str_contains($arg, '=')) {
                [$key, $value] = explode('=', $arg, 2);
            } else {
                $key = $arg;
            }

            if ($key === 'no-sitemap') { $opts['sitemap'] = false; continue; }
            if ($key === 'no-rss') { $opts['rss'] = false; continue; }
            if ($key === 'no-complete-issues') { $opts['complete-issues'] = false; continue; }
            if ($key === 'no-articles') { $opts['articles'] = false; continue; }
            if ($key === 'no-verify') { $opts['verify'] = false; continue; }
            if ($key === 'allow-non-highwire') { $opts['require-highwire'] = false; continue; }
            if ($key === 'help') { $opts['help'] = true; continue; }

            if (isset($repeatKeys[$key])) {
                if ($value === null && isset($argv[$i + 1]) && !str_starts_with($argv[$i + 1], '-')) {
                    $value = $argv[++$i];
                }
                if ($value !== null && $value !== '') {
                    $opts[$key][] = $value;
                }
                continue;
            }

            if (in_array($key, $boolMap, true)) {
                // Allow --flag=0 / --flag=false for scripts.
                if ($value === null) {
                    $opts[$key] = true;
                } else {
                    $opts[$key] = !in_array(strtolower($value), ['0', 'false', 'no', 'off'], true);
                }
                continue;
            }

            if (in_array($key, $valueKeys, true)) {
                if ($value === null) {
                    if (!isset($argv[$i + 1])) {
                        fwrite(STDERR, "Missing value for --$key\n");
                        exit(2);
                    }
                    $value = $argv[++$i];
                }
                $opts[$key] = $value;
                continue;
            }

            fwrite(STDERR, "Unknown option: --$key\n");
            exit(2);
        }

        if ($command === null && in_array($arg, ['crawl', 'discover', 'list', 'check'], true)) {
            $command = $arg;
        } else {
            $positionals[] = $arg;
        }
    }

    // Numeric values.
    foreach (['delay', 'jitter', 'timeout', 'max-wait', 'cloudflare-cooldown', 'highwire-cooldown'] as $k) {
        $opts[$k] = (float) $opts[$k];
    }
    foreach (['retries', 'limit', 'max-journals', 'max-issues', 'max-articles', 'state-save-every'] as $k) {
        $opts[$k] = max(0, (int) $opts[$k]);
    }
    $opts['order'] = strtolower((string) $opts['order']) === 'asc' ? 'asc' : 'desc';

    // Positional URLs are treated as journals for "crawl", or as the URL to
    // check for "check".
    if ($positionals) {
        if ($command === 'check') {
            $opts['check-url'] = $positionals[0];
        } else {
            foreach ($positionals as $p) {
                $opts['journal'][] = $p;
            }
        }
    }

    if (!empty($opts['help'])) {
        return [$command ?: 'help', $opts];
    }
    if ($command === null) {
        $command = (!empty($opts['journal']) || !empty($opts['article']) || $opts['all'] || $opts['journals-file']) ? 'crawl' : 'help';
    }

    return [$command, $opts];
}

function hwLog(HwContext $ctx, string $message, string $level = 'info'): void
{
    if (($ctx->opts['quiet'] ?? false) && $level === 'info') {
        return;
    }
    if ($level === 'verbose' && empty($ctx->opts['verbose'])) {
        return;
    }
    $prefix = match ($level) {
        'error' => 'ERROR',
        'warn' => 'WARN ',
        'ok' => 'OK   ',
        default => '     ',
    };
    echo '[' . date('H:i:s') . "] $prefix $message\n";
}

function hwLogError(HwContext $ctx, string $context, string $message): void
{
    $line = json_encode([
        'time' => date('c'),
        'context' => $context,
        'message' => $message,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    @file_put_contents($ctx->errorsPath, $line, FILE_APPEND | LOCK_EX);
    $ctx->stats['errors']++;
}

function hwJson(mixed $value): string
{
    $json = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    return ($json === false ? '{}' : $json) . "\n";
}

function hwLoadJson(string $path, array $default = []): array
{
    if (!is_file($path)) {
        return $default;
    }
    $raw = file_get_contents($path);
    if ($raw === false || trim($raw) === '') {
        return $default;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : $default;
}

function hwLoadState(HwContext $ctx): void
{
    $ctx->state = hwLoadJson($ctx->statePath, []);
    if (!isset($ctx->state['version'])) {
        $ctx->state = [
            'version' => 1,
            'journals' => [],
            'issues' => [],
            'articles' => [],
            'updated' => date('c'),
        ];
    }
    $ctx->state['journals'] ??= [];
    $ctx->state['issues'] ??= [];
    $ctx->state['articles'] ??= [];
}

function hwSaveState(HwContext $ctx, bool $force = false): void
{
    if (!empty($ctx->opts['dry-run'])) {
        return;
    }
    $now = microtime(true);
    if (!$force
        && $ctx->articlesSinceSave < max(1, (int) $ctx->opts['state-save-every'])
        && ($now - $ctx->lastStateSave) < 20.0) {
        return;
    }
    $ctx->state['updated'] = date('c');
    atomic_file_put_contents($ctx->statePath, hwJson($ctx->state));
    $ctx->lastStateSave = $now;
    $ctx->articlesSinceSave = 0;
}

function hwLoadHosts(HwContext $ctx): void
{
    $ctx->hosts = hwLoadJson($ctx->hostsPath, []);
}

function hwSaveHosts(HwContext $ctx): void
{
    if (!empty($ctx->opts['dry-run'])) {
        return;
    }
    atomic_file_put_contents($ctx->hostsPath, hwJson($ctx->hosts));
}

function hwAcquireLock(HwContext $ctx)
{
    $path = $ctx->out . '/.highwire.lock';
    $fp = fopen($path, 'c');
    if ($fp === false) {
        throw new RuntimeException("Cannot open lock file: $path");
    }
    if (!flock($fp, LOCK_EX | LOCK_NB)) {
        fclose($fp);
        throw new RuntimeException("Another highwire.php run is already using {$ctx->out}");
    }
    return $fp;
}

function hwHostKey(string $url): string
{
    $p = parse_url($url);
    if (empty($p['host'])) {
        return 'unknown';
    }
    $host = strtolower($p['host']);
    if (!empty($p['port'])) {
        $host .= ':' . $p['port'];
    }
    return $host;
}

function hwOrigin(string $url): string
{
    $url = trim($url);
    if ($url === '') {
        return '';
    }
    if (!preg_match('~^[a-z][a-z0-9+.-]*://~i', $url)) {
        $url = 'https://' . ltrim($url, '/');
    }
    $p = parse_url($url);
    if (empty($p['host'])) {
        return '';
    }
    $scheme = strtolower($p['scheme'] ?? 'https');
    $origin = $scheme . '://' . strtolower($p['host']);
    if (!empty($p['port'])) {
        $origin .= ':' . $p['port'];
    }
    return $origin;
}

function hwNormalizeJournalUrl(string $url): string
{
    $url = trim($url);
    if ($url === '' || str_starts_with($url, '#')) {
        return '';
    }
    if (!preg_match('~^[a-z][a-z0-9+.-]*://~i', $url)) {
        $url = 'https://' . ltrim($url, '/');
    }
    return hwOrigin($url);
}

function hwHostFromBase(string $base): string
{
    return hwHostKey($base);
}

function hwNormalizePath(string $path): string
{
    $parts = [];
    foreach (explode('/', $path) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            array_pop($parts);
            continue;
        }
        $parts[] = $part;
    }
    return '/' . implode('/', $parts);
}

function hwResolveUrl(string $base, string $href): string
{
    $href = html_entity_decode(trim($href), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if ($href === '') {
        return '';
    }
    if (preg_match('~^[a-z][a-z0-9+.-]*://~i', $href)) {
        return $href;
    }
    $bp = parse_url($base);
    $scheme = $bp['scheme'] ?? 'https';
    $host = $bp['host'] ?? '';
    $port = isset($bp['port']) ? ':' . $bp['port'] : '';
    if ($host === '') {
        return $href;
    }
    if (str_starts_with($href, '//')) {
        return $scheme . ':' . $href;
    }
    if (str_starts_with($href, '/')) {
        return $scheme . '://' . $host . $port . $href;
    }

    $basePath = $bp['path'] ?? '/';
    $dir = str_ends_with($basePath, '/') ? $basePath : dirname($basePath);
    $dir = rtrim($dir, '/');
    $fragment = '';
    if (str_contains($href, '#')) {
        [$href, $fragment] = explode('#', $href, 2);
        $fragment = '#' . $fragment;
    }
    $query = '';
    if (str_contains($href, '?')) {
        [$href, $query] = explode('?', $href, 2);
        $query = '?' . $query;
    }
    $path = hwNormalizePath($dir . '/' . $href);
    return $scheme . '://' . $host . $port . $path . $query . $fragment;
}

function hwRebaseUrl(string $url, string $base): string
{
    $p = parse_url($url);
    if (empty($p['path'])) {
        return $url;
    }
    $bp = parse_url($base);
    $scheme = $bp['scheme'] ?? 'https';
    $host = $bp['host'] ?? '';
    $port = isset($bp['port']) ? ':' . $bp['port'] : '';
    $path = $p['path'];
    $query = isset($p['query']) ? '?' . $p['query'] : '';
    return $scheme . '://' . $host . $port . $path . $query;
}

/**
 * Convert the many HighWire URL variants to one canonical content URL.
 * Returns null for URLs that are not content pages.
 */
function hwCanonicalizeContentUrl(string $url): ?string
{
    $url = html_entity_decode(trim($url), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if ($url === '') {
        return null;
    }
    $p = parse_url($url);
    if (empty($p['host']) || empty($p['path'])) {
        return null;
    }

    $path = $p['path'];

    // Very old HighWire URLs: /cgi/content/short/13/1/E1?rss=1
    if (preg_match('~^/cgi/content/(?:short|full|abstract|long|reprint|pdf)/(.+)$~i', $path, $m)) {
        $path = '/content/' . $m[1];
    }

    // Remove known HighWire variants and download suffixes.
    $suffixes = [
        '.complete-issue.pdf',
        '.toc.pdf',
        '.full.pdf',
        '.supplement.pdf',
        '.cover.pdf',
        '.full',
        '.abstract',
        '.toc',
        '.index-by-author',
        '.most-cited',
        '.most-read',
        '.pdf',
    ];
    do {
        $changed = false;
        foreach ($suffixes as $suffix) {
            if (str_ends_with($path, $suffix)) {
                $path = substr($path, 0, -strlen($suffix));
                $changed = true;
                break;
            }
        }
    } while ($changed);

    $path = rtrim($path, '/');
    if ($path === '') {
        return null;
    }

    // Some links and PDF redirects use the journal corpus code in the path:
    // /content/jneuro/46/45/e1193262026 -> /content/46/45/e1193262026
    if (preg_match('~^/content/([A-Za-z][^/]*)/(\d+)/([^/]+)/(.+)$~', $path, $m)
        && !in_array(strtolower($m[1]), ['early', 'current', 'by', 'supplemental', 'collection'], true)) {
        $path = '/content/' . $m[2] . '/' . $m[3] . '/' . $m[4];
    }

    $scheme = strtolower($p['scheme'] ?? 'https');
    $host = strtolower($p['host']);
    $port = isset($p['port']) ? ':' . $p['port'] : '';
    return $scheme . '://' . $host . $port . $path;
}

/**
 * @return array{type:string,url:string,path:string,volume?:string,issue?:string}|null
 */
function hwClassifyContentUrl(string $url): ?array
{
    $canonical = hwCanonicalizeContentUrl($url);
    if ($canonical === null) {
        return null;
    }
    $path = parse_url($canonical, PHP_URL_PATH) ?: '';

    if (preg_match('~^/content/(\d+)/(\d+)$~', $path, $m)) {
        return [
            'type' => 'issue',
            'url' => $canonical,
            'path' => $path,
            'volume' => $m[1],
            'issue' => $m[2],
        ];
    }
    if (preg_match('~^/content/(\d+)/(\d+)/([^/]+)$~', $path, $m)) {
        return [
            'type' => 'article',
            'url' => $canonical,
            'path' => $path,
            'volume' => $m[1],
            'issue' => $m[2],
        ];
    }
    if (preg_match('~^/content/early/\d{4}/\d{2}/\d{2}/[^/]+$~', $path)) {
        return [
            'type' => 'article',
            'url' => $canonical,
            'path' => $path,
        ];
    }
    return null;
}

function hwIssueUrlForArticle(string $articleUrl): ?string
{
    $c = hwClassifyContentUrl($articleUrl);
    if ($c === null || $c['type'] !== 'article' || empty($c['volume']) || empty($c['issue'])) {
        return null;
    }
    $origin = hwOrigin($articleUrl);
    return $origin . '/content/' . $c['volume'] . '/' . $c['issue'];
}

function hwIssueSortKey(string $url): array
{
    $c = hwClassifyContentUrl($url);
    if ($c === null || $c['type'] !== 'issue') {
        return [0, 0];
    }
    return [(int) $c['volume'], (int) $c['issue']];
}

function hwIsCloudflareChallenge(string $body): bool
{
    if ($body === '') {
        return false;
    }
    $head = substr($body, 0, 20000);
    return str_contains($head, 'Just a moment...')
        || str_contains($head, '__cf_chl')
        || str_contains($head, 'cf-browser-verification')
        || str_contains($head, 'Enable JavaScript and cookies to continue')
        || str_contains($head, 'challenge-platform');
}

function hwIsBruteForceBlock(string $body): bool
{
    $head = strtolower(substr($body, 0, 20000));
    return str_contains($head, 'brute force')
        || str_contains($head, 'too many requests')
        || str_contains($head, 'temporarily blocked')
        || str_contains($head, 'you have been blocked');
}

function hwParseRetryAfter(?string $value): ?float
{
    if ($value === null || trim($value) === '') {
        return null;
    }
    $value = trim($value);
    if (ctype_digit($value)) {
        return (float) $value;
    }
    $ts = strtotime($value);
    if ($ts === false) {
        return null;
    }
    return max(0.0, (float) ($ts - time()));
}

function hwHostWait(HwContext $ctx, string $url): float
{
    $host = hwHostKey($url);
    $h = $ctx->hosts[$host] ?? [];
    $now = microtime(true);
    $next = max((float) ($h['nextAllowedAt'] ?? 0), (float) ($h['blockedUntil'] ?? 0));
    return max(0.0, $next - $now);
}

function hwThrottle(HwContext $ctx, string $url): void
{
    $host = hwHostKey($url);
    $wait = hwHostWait($ctx, $url);
    if ($wait <= 0) {
        return;
    }
    $maxWait = (float) $ctx->opts['max-wait'];
    if ($wait > $maxWait) {
        throw new HwRateLimitedException($host, $wait);
    }
    hwLog($ctx, 'waiting ' . number_format($wait, 1) . "s for $host", 'verbose');
    usleep((int) ceil($wait * 1_000_000));
}

function hwMarkHostResult(HwContext $ctx, string $url, int $status, array $headers, string $body): void
{
    $host = hwHostKey($url);
    $h = &$ctx->hosts[$host];
    if (!is_array($h)) {
        $h = [];
    }
    $now = microtime(true);
    $h['lastRequestAt'] = $now;
    $h['lastStatus'] = $status;

    $challenge = hwIsCloudflareChallenge($body) || hwIsBruteForceBlock($body);
    $retryAfter = hwParseRetryAfter($headers['retry-after'] ?? null);
    $failures = (int) ($h['failures'] ?? 0);

    if ($challenge) {
        $failures++;
        $cooldown = ($host === 'highwire.org' || $host === 'www.highwire.org')
            ? (float) $ctx->opts['highwire-cooldown']
            : (float) $ctx->opts['cloudflare-cooldown'];
        $h['failures'] = $failures;
        $h['blockedUntil'] = max((float) ($h['blockedUntil'] ?? 0), $now + $cooldown);
        $h['lastError'] = 'challenge';
    } elseif ($status === 429) {
        $failures++;
        $wait = max($retryAfter ?? 0.0, min(3600.0, 30.0 * (2 ** min(6, $failures))));
        $h['failures'] = $failures;
        $h['blockedUntil'] = max((float) ($h['blockedUntil'] ?? 0), $now + $wait);
        $h['lastError'] = 'http 429';
    } elseif ($status >= 500) {
        $failures++;
        $wait = min(300.0, 15.0 * (2 ** min(4, $failures)));
        $h['failures'] = $failures;
        $h['nextAllowedAt'] = max((float) ($h['nextAllowedAt'] ?? 0), $now + $wait);
        $h['lastError'] = "http $status";
    } else {
        if ($status < 400) {
            $h['failures'] = 0;
            unset($h['lastError']);
        }
        $delay = (float) $ctx->opts['delay'];
        if ($host === 'highwire.org' || $host === 'www.highwire.org') {
            $delay = max($delay, 10.0);
        }
        $jitter = max(0.0, min(1.0, (float) $ctx->opts['jitter']));
        $extra = $delay * $jitter * (mt_rand() / mt_getrandmax());
        $h['nextAllowedAt'] = $now + $delay + $extra;
    }

    hwSaveHosts($ctx);
}

function hwCookieJarPath(HwContext $ctx, string $url): string
{
    if (!empty($ctx->opts['cookie-jar'])) {
        return $ctx->opts['cookie-jar'];
    }
    $host = preg_replace('~[^a-z0-9.-]+~i', '_', hwHostKey($url));
    return $ctx->cookieDir . '/' . $host . '.txt';
}

function hwFetch(HwContext $ctx, string $url, array $options = []): array
{
    $retries = $options['retries'] ?? (int) $ctx->opts['retries'];
    $attempt = 0;
    $current = $url;
    $redirects = [];
    $maxRedirects = $options['max-redirects'] ?? 10;

    while (true) {
        hwThrottle($ctx, $current);

        $jar = hwCookieJarPath($ctx, $current);
        if (!is_file($jar)) {
            @touch($jar);
        }

        $headers = [];
        $ch = curl_init($current);
        $timeout = (int) ($options['timeout'] ?? $ctx->opts['timeout']);
        $requestHeaders = [
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,application/pdf;q=0.9,*/*;q=0.8',
            'Accept-Language: en-US,en;q=0.9',
            'Cache-Control: no-cache',
            'Pragma: no-cache',
        ];
        if (!empty($options['referer'])) {
            $requestHeaders[] = 'Referer: ' . $options['referer'];
        }
        if (!empty($ctx->opts['cookie'])) {
            $requestHeaders[] = 'Cookie: ' . $ctx->opts['cookie'];
        }
        if (!empty($options['headers'])) {
            $requestHeaders = array_merge($requestHeaders, $options['headers']);
        }

        curl_setopt_array($ch, [
            CURLOPT_URL => $current,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_LOW_SPEED_LIMIT => 10,
            CURLOPT_LOW_SPEED_TIME => max(30, $timeout),
            CURLOPT_ENCODING => '',
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_USERAGENT => $options['user-agent'] ?? $ctx->opts['user-agent'],
            CURLOPT_HTTPHEADER => $requestHeaders,
            CURLOPT_COOKIEFILE => $jar,
            CURLOPT_COOKIEJAR => $jar,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$headers) {
                $trimmed = trim($line);
                if ($trimmed === '' || str_starts_with($trimmed, 'HTTP/')) {
                    return strlen($line);
                }
                if (str_contains($trimmed, ':')) {
                    [$name, $value] = explode(':', $trimmed, 2);
                    $headers[strtolower(trim($name))] = trim($value);
                }
                return strlen($line);
            },
        ]);
        if (($options['method'] ?? 'GET') === 'HEAD') {
            curl_setopt($ch, CURLOPT_NOBODY, true);
        }
        if (!empty($options['max-bytes'])) {
            curl_setopt($ch, CURLOPT_MAXFILESIZE, (int) $options['max-bytes']);
        }

        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $contentType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $effective = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);

        if ($body === false) {
            $body = '';
        }
        if ($effective !== '') {
            $current = $effective;
        }

        hwMarkHostResult($ctx, $current, $status, $headers, $body);

        if ($errno !== 0) {
            if ($attempt < $retries) {
                $attempt++;
                continue;
            }
            throw new DownloadException("$current: $error ($errno)");
        }

        $location = $headers['location'] ?? null;
        if ($status >= 300 && $status < 400 && $location !== null && count($redirects) < $maxRedirects) {
            $next = hwResolveUrl($current, $location);
            $redirects[] = ['from' => $current, 'to' => $next, 'status' => $status];
            $current = $next;
            continue;
        }

        // Do not retry a Cloudflare challenge in the same run.  It is almost
        // never solved by waiting a few seconds, and hammering makes it worse.
        if (hwIsCloudflareChallenge($body) || hwIsBruteForceBlock($body)) {
            return [
                'url' => $current,
                'status' => $status,
                'headers' => $headers,
                'body' => $body,
                'content_type' => $contentType,
                'redirects' => $redirects,
                'error' => 'challenge',
            ];
        }

        $retryable = in_array($status, [429, 500, 502, 503, 504], true);
        if ($retryable && $attempt < $retries) {
            $wait = hwHostWait($ctx, $current);
            if ($wait > (float) $ctx->opts['max-wait']) {
                return [
                    'url' => $current,
                    'status' => $status,
                    'headers' => $headers,
                    'body' => $body,
                    'content_type' => $contentType,
                    'redirects' => $redirects,
                    'error' => 'rate limited',
                ];
            }
            $attempt++;
            continue;
        }

        return [
            'url' => $current,
            'status' => $status,
            'headers' => $headers,
            'body' => $body,
            'content_type' => $contentType,
            'redirects' => $redirects,
            'error' => null,
        ];
    }
}

function hwParseAttributes(string $tag): array
{
    $attrs = [];
    if (preg_match_all('~([a-zA-Z_:][-a-zA-Z0-9_:.]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))~s', $tag, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $m) {
            $doubleQuoted = $m[2] ?? '';
            $singleQuoted = $m[3] ?? '';
            $unquoted = $m[4] ?? '';
            $value = $doubleQuoted !== '' ? $doubleQuoted : ($singleQuoted !== '' ? $singleQuoted : $unquoted);
            $attrs[strtolower($m[1])] = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
    }
    return $attrs;
}

function hwStripText(string $html): string
{
    $html = preg_replace('~<(script|style)\b[^>]*>.*?</\1>~is', ' ', $html) ?? $html;
    $text = strip_tags($html);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(preg_replace('~\s+~u', ' ', $text) ?? $text);
}

/**
 * Extract meta tags and link tags.  Returns a map of lower-case names to
 * arrays of values, plus a special "_links" entry for <link> elements.
 */
function hwExtractHead( string $html): array
{
    $meta = [];
    if (preg_match_all('~<meta\b[^>]*>~i', $html, $matches)) {
        foreach ($matches[0] as $tag) {
            $a = hwParseAttributes($tag);
            $name = $a['name'] ?? ($a['property'] ?? null);
            if ($name === null || !isset($a['content'])) {
                continue;
            }
            $meta[strtolower($name)][] = $a['content'];
        }
    }
    $links = [];
    if (preg_match_all('~<link\b[^>]*>~i', $html, $matches)) {
        foreach ($matches[0] as $tag) {
            $a = hwParseAttributes($tag);
            if (isset($a['href'])) {
                $links[] = $a;
            }
        }
    }
    $meta['_links'] = $links;
    return $meta;
}

function hwFirstMeta(array $meta, string ...$names): ?string
{
    foreach ($names as $name) {
        $name = strtolower($name);
        if (!empty($meta[$name][0])) {
            return $meta[$name][0];
        }
    }
    return null;
}

function hwAllMeta(array $meta, string $name): array
{
    return array_values(array_filter($meta[strtolower($name)] ?? [], fn($v) => $v !== ''));
}

function hwExtractAnchors(string $html): array
{
    $anchors = [];
    if (preg_match_all('~<a\b([^>]*)>(.*?)</a>~is', $html, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $m) {
            $a = hwParseAttributes('<a ' . $m[1] . '>');
            $a['text'] = hwStripText($m[2]);
            $a['_raw'] = $m[0];
            $anchors[] = $a;
        }
    }
    return $anchors;
}

function hwMetaYear(array $meta): ?string
{
    $date = hwFirstMeta($meta, 'citation_publication_date', 'citation_date', 'dc.date', 'article:published_time');
    if ($date !== null && preg_match('~^(\d{4})~', $date, $m)) {
        return $m[1];
    }
    return null;
}

function hwExtractArticleMeta(string $html, string $pageUrl): array
{
    $head = hwExtractHead($html);
    $title = hwFirstMeta($head, 'citation_title', 'dc.title', 'og:title', 'twitter:title');
    if ($title === null && preg_match('~<title\b[^>]*>(.*?)</title>~is', $html, $m)) {
        $title = hwStripText($m[1]);
    }

    $authors = hwAllMeta($head, 'citation_author');
    if (!$authors) {
        $authors = hwAllMeta($head, 'dc.contributor');
    }

    $doiRaw = hwFirstMeta($head, 'citation_doi', 'dc.identifier');
    $doi = null;
    if ($doiRaw !== null) {
        if (function_exists('cleanDoi')) {
            $doi = cleanDoi($doiRaw);
        }
        if ($doi === null && preg_match('~10\.\d{4,9}/\S+~i', $doiRaw, $dm)) {
            $doi = rtrim($dm[0], '.,;:)]}>');
        }
    }

    $issn = hwAllMeta($head, 'citation_issn');
    $date = hwFirstMeta($head, 'citation_publication_date', 'citation_date', 'dc.date', 'article:published_time');
    $type = hwFirstMeta($head, 'type', 'citation_article_type');

    return [
        'document_type' => 'article',
        'title' => $title,
        'authors' => $authors,
        'doi' => $doi,
        'journal' => hwFirstMeta($head, 'citation_journal_title', 'prism.publicationname'),
        'publisher' => hwFirstMeta($head, 'citation_publisher', 'dc.publisher'),
        'issn' => $issn,
        'volume' => hwFirstMeta($head, 'citation_volume'),
        'issue' => hwFirstMeta($head, 'citation_issue'),
        'firstpage' => hwFirstMeta($head, 'citation_firstpage'),
        'lastpage' => hwFirstMeta($head, 'citation_lastpage'),
        'date' => $date,
        'year' => hwMetaYear($head),
        'doi_url' => $doi !== null ? 'https://doi.org/' . $doi : null,
        'abstract' => hwFirstMeta($head, 'citation_abstract', 'dc.description'),
        'article_type' => $type,
        'access' => hwFirstMeta($head, 'citation_access', 'dc.accessrights'),
        'rights' => hwFirstMeta($head, 'dc.rights'),
        'pisa' => hwFirstMeta($head, 'hw.pisa'),
        'source_url' => $pageUrl,
        'meta' => $head,
    ];
}

function hwExtractIssueMeta(string $html, string $pageUrl): array
{
    $head = hwExtractHead($html);
    $date = hwFirstMeta($head, 'citation_publication_date', 'citation_date', 'dc.date');
    return [
        'document_type' => 'issue',
        'title' => hwFirstMeta($head, 'citation_title', 'dc.title'),
        'journal' => hwFirstMeta($head, 'citation_journal_title'),
        'publisher' => hwFirstMeta($head, 'citation_publisher', 'dc.publisher'),
        'issn' => hwAllMeta($head, 'citation_issn'),
        'volume' => hwFirstMeta($head, 'citation_volume'),
        'issue' => hwFirstMeta($head, 'citation_issue'),
        'date' => $date,
        'year' => hwMetaYear($head),
        'source_url' => $pageUrl,
        'meta' => $head,
    ];
}

function hwExtractIssueArticleLinks(string $html, string $pageUrl): array
{
    $links = [];
    foreach (hwExtractAnchors($html) as $a) {
        if (empty($a['href'])) {
            continue;
        }
        $class = strtolower($a['class'] ?? '');
        $isCitation = str_contains($class, 'highwire-cite-linked-title')
            || str_contains($class, 'highlight-image-linked');
        if (!$isCitation) {
            continue;
        }
        $resolved = hwResolveUrl($pageUrl, $a['href']);
        $c = hwClassifyContentUrl($resolved);
        if ($c !== null && $c['type'] === 'article') {
            $links[$c['url']] = [
                'url' => $c['url'],
                'title' => $a['text'] ?? '',
            ];
        }
    }
    return $links;
}

function hwExtractGenericArticleLinks(string $html, string $pageUrl): array
{
    return hwExtractIssueArticleLinks($html, $pageUrl);
}

function hwExtractIssueLinks(string $html, string $pageUrl): array
{
    $links = [];
    foreach (hwExtractAnchors($html) as $a) {
        if (empty($a['href'])) {
            continue;
        }
        $resolved = hwResolveUrl($pageUrl, $a['href']);
        $c = hwClassifyContentUrl($resolved);
        if ($c !== null && $c['type'] === 'issue') {
            $links[$c['url']] = true;
        }
    }
    return array_keys($links);
}

function hwExtractYearLinks(string $html, string $pageUrl): array
{
    $years = [];
    foreach (hwExtractAnchors($html) as $a) {
        if (empty($a['href'])) {
            continue;
        }
        $resolved = hwResolveUrl($pageUrl, $a['href']);
        $path = parse_url($resolved, PHP_URL_PATH) ?: '';
        if (preg_match('~/content/by/year/(\d{4})$~', $path, $m)) {
            $years[$m[1]] = true;
        }
    }
    return array_keys($years);
}

function hwExtractPdfCandidates(string $html, string $pageUrl, array $meta): array
{
    $candidates = [];
    $add = function (?string $href, string $source, ?string $label = null) use (&$candidates, $pageUrl) {
        if ($href === null || trim($href) === '') {
            return;
        }
        $url = hwResolveUrl($pageUrl, $href);
        if ($url === '') {
            return;
        }
        $path = strtolower(parse_url($url, PHP_URL_PATH) ?: '');
        $labelLower = strtolower($label ?? '');
        if (preg_match('~(?:\.toc\.pdf|\.complete-issue\.pdf|\.cover[^/]*\.pdf|\.supplement[^/]*\.pdf|\.ppt|\.pptx|\.zip|\.epub)$~', $path)
            || str_contains($labelLower, 'table of contents')
            || str_contains($labelLower, 'complete issue')
            || str_contains($labelLower, 'supplement')) {
            return;
        }
        if (!isset($candidates[$url])) {
            $candidates[$url] = ['url' => $url, 'source' => $source, 'label' => $label];
        }
    };

    $add(hwFirstMeta($meta, 'citation_pdf_url'), 'citation_pdf_url');

    foreach ($meta['_links'] ?? [] as $link) {
        $type = strtolower($link['type'] ?? '');
        $rel = strtolower($link['rel'] ?? '');
        if ($type === 'application/pdf' && str_contains($rel, 'alternate')) {
            $add($link['href'] ?? null, 'alternate', $link['title'] ?? null);
        }
    }

    foreach (hwExtractAnchors($html) as $a) {
        $href = $a['href'] ?? '';
        if ($href === '') {
            continue;
        }
        $text = strtolower($a['text'] ?? '');
        $title = strtolower($a['title'] ?? '');
        $path = strtolower(parse_url(hwResolveUrl($pageUrl, $href), PHP_URL_PATH) ?: '');
        if (!str_ends_with($path, '.pdf') && !str_ends_with($path, '.full.pdf')) {
            continue;
        }
        if (!str_contains($text, 'pdf') && !str_contains($title, 'pdf') && !str_ends_with($path, '.full.pdf')) {
            continue;
        }
        $add($href, 'anchor', $a['text'] ?? null);
    }

    // HighWire's citation_pdf_url usually contains the corpus code, but some
    // sites only provide HW.pisa.  Reconstruct the canonical PDF path too.
    $pisa = hwFirstMeta($meta, 'hw.pisa');
    if ($pisa !== null && str_contains($pisa, ';')) {
        [$code, $rest] = explode(';', $pisa, 2);
        if ($code !== '' && $rest !== '') {
            $origin = hwOrigin($pageUrl);
            $add($origin . '/content/' . $code . '/' . $rest . '.full.pdf', 'hw.pisa');
        }
    }

    // Last-resort guesses.  They are harmless because the response is checked.
    $canonical = hwCanonicalizeContentUrl($pageUrl);
    if ($canonical !== null) {
        $add($canonical . '.full.pdf', 'guess');
    }

    return array_values($candidates);
}

function hwExtractCompleteIssueCandidates(string $html, string $pageUrl): array
{
    $candidates = [];
    $add = function (?string $href, string $source, ?string $label = null) use (&$candidates, $pageUrl) {
        if ($href === null || trim($href) === '') {
            return;
        }
        $url = hwResolveUrl($pageUrl, $href);
        if ($url === '') {
            return;
        }
        if (!isset($candidates[$url])) {
            $candidates[$url] = ['url' => $url, 'source' => $source, 'label' => $label];
        }
    };

    $head = hwExtractHead($html);
    foreach ($head['_links'] ?? [] as $link) {
        $type = strtolower($link['type'] ?? '');
        $title = strtolower($link['title'] ?? '');
        $href = $link['href'] ?? '';
        if ($type === 'application/pdf' && str_contains($title, 'complete issue')) {
            $add($href, 'alternate', $link['title'] ?? null);
        } elseif (str_contains(strtolower($href), 'complete-issue.pdf')) {
            $add($href, 'alternate', $link['title'] ?? null);
        }
    }

    foreach (hwExtractAnchors($html) as $a) {
        $href = $a['href'] ?? '';
        $text = strtolower($a['text'] ?? '');
        if (str_contains(strtolower($href), '.complete-issue.pdf')
            || str_contains(strtolower($href), '/local/complete-issue.pdf')
            || str_contains($text, 'complete issue')) {
            $add($href, 'anchor', $a['text'] ?? null);
        }
    }

    return array_values($candidates);
}

function hwIsPdfResponse(array $response): bool
{
    if ($response['status'] !== 200) {
        return false;
    }
    $body = ltrim($response['body'], "\xEF\xBB\xBF \t\r\n");
    if (str_starts_with($body, '%PDF-')) {
        return true;
    }
    $type = strtolower($response['content_type'] ?? '');
    if (str_contains($type, 'application/pdf')) {
        return !preg_match('~<html\b~i', substr($body, 0, 2048));
    }
    return false;
}

function hwClassifyHttpFailure(array $response): array
{
    $status = (int) $response['status'];
    $body = $response['body'] ?? '';
    $finalUrl = $response['url'] ?? '';

    if (hwIsCloudflareChallenge($body) || hwIsBruteForceBlock($body)) {
        return ['status' => 'cloudflare', 'reason' => 'Cloudflare challenge / brute-force block'];
    }
    if (in_array($status, [401, 403, 407], true)) {
        return ['status' => 'restricted', 'reason' => "HTTP $status (authentication or access denied)"];
    }
    if (in_array($status, [404, 410], true)) {
        return ['status' => 'not_found', 'reason' => "HTTP $status"];
    }
    if (in_array($status, [429, 503], true)) {
        return ['status' => 'rate_limited', 'reason' => "HTTP $status"];
    }
    if ($status === 200) {
        $lower = strtolower(substr($body, 0, 30000));
        $head = hwExtractHead($body);
        $access = strtolower((string) hwFirstMeta($head, 'dc.accessrights', 'citation_access'));
        if (str_contains($access, 'restricted')
            || str_contains($access, 'denied')
            || str_contains($access, 'no-access')
            || str_contains($lower, '/user/login') || str_contains($lower, 'sign in')
            || str_contains($lower, 'log in') || str_contains($lower, 'access denied')
            || str_contains($lower, 'purchase this article') || str_contains($lower, 'subscribe')) {
            return ['status' => 'restricted', 'reason' => 'login/paywall/restricted article page returned instead of PDF'];
        }
        return ['status' => 'not_pdf', 'reason' => 'server returned HTML instead of PDF', 'final_url' => $finalUrl];
    }
    return ['status' => 'failed', 'reason' => "HTTP $status", 'final_url' => $finalUrl];
}

function hwUrlPathForOutput(string $url): string
{
    $c = hwClassifyContentUrl($url);
    $path = $c['path'] ?? (parse_url($url, PHP_URL_PATH) ?: '/');
    $path = ltrim($path, '/');
    $segments = array_filter(explode('/', $path), fn($s) => $s !== '' && $s !== '.' && $s !== '..');
    $segments = array_map(fn($s) => filenameCleanup(rawurldecode($s), '_'), $segments);
    return implode('/', $segments);
}

function hwOutputBase(HwContext $ctx, string $url): string
{
    $host = preg_replace('~[^a-z0-9.-]+~i', '_', hwHostFromBase($url));
    return $ctx->out . '/' . $host . '/' . hwUrlPathForOutput($url);
}

function hwWriteFileAtomic(string $path, string $data): bool
{
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
        return false;
    }
    $tmp = $path . '.part';
    if (file_put_contents($tmp, $data) === false) {
        @unlink($tmp);
        return false;
    }
    if (!rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    @chmod($path, 0644);
    return true;
}

function hwWriteJsonFile(string $path, array $data): bool
{
    return hwWriteFileAtomic($path, hwJson($data));
}

function hwGzippedMetadataPath(string $pdfPath): string
{
    return replace_extension($pdfPath, 'txt.gz');
}

/**
 * Build a human-readable metadata summary followed by the full metadata as
 * JSON.  The result is written gzip-compressed next to each PDF.
 */
function hwMetadataText(array $meta): string
{
    $lines = [];
    $add = function (string $label, mixed $value) use (&$lines): void {
        if ($value === null || $value === false || $value === '') {
            return;
        }
        if (is_array($value)) {
            $items = [];
            foreach ($value as $item) {
                if (is_scalar($item)) {
                    $item = trim((string) $item);
                    if ($item !== '') {
                        $items[] = $item;
                    }
                }
            }
            if (!$items) {
                return;
            }
            $value = implode('; ', $items);
        }
        $value = trim((string) $value);
        if ($value !== '') {
            $lines[] = $label . ': ' . $value;
        }
    };

    $first = $meta['firstpage'] ?? null;
    $last = $meta['lastpage'] ?? null;
    $pages = null;
    if ($first !== null && $first !== '') {
        $pages = (string) $first;
        if ($last !== null && $last !== '' && (string) $last !== (string) $first) {
            $pages .= '-' . $last;
        }
    }

    $add('Title', $meta['title'] ?? null);
    $add('Authors', $meta['authors'] ?? []);
    $add('Journal', $meta['journal'] ?? null);
    $add('Publisher', $meta['publisher'] ?? null);
    $add('ISSN', $meta['issn'] ?? []);
    $add('Volume', $meta['volume'] ?? null);
    $add('Issue', $meta['issue'] ?? null);
    $add('Pages', $pages);
    $add('Date', $meta['date'] ?? null);
    $add('Year', $meta['year'] ?? null);
    $add('DOI', $meta['doi'] ?? null);
    $add('DOI URL', $meta['doi_url'] ?? null);
    $add('Article type', $meta['article_type'] ?? null);
    $add('Access', $meta['access'] ?? null);
    $add('Rights', $meta['rights'] ?? null);
    $add('Source URL', $meta['source_url'] ?? null);
    $add('PDF URL', $meta['pdf_url'] ?? ($meta['requested_pdf_url'] ?? null));
    $add('Downloaded', $meta['downloaded_at'] ?? null);
    $add('Abstract', $meta['abstract'] ?? null);

    $text = implode("\n", $lines);
    if ($text !== '') {
        $text .= "\n";
    }
    return $text . "\n--- JSON ---\n" . hwJson($meta);
}

function hwWriteGzippedMetadata(string $pdfPath, array $meta): bool
{
    if (!function_exists('gzencode')) {
        return false;
    }
    $compressed = gzencode(hwMetadataText($meta));
    if ($compressed === false) {
        return false;
    }
    return hwWriteFileAtomic(hwGzippedMetadataPath($pdfPath), $compressed);
}

function hwDownloadPdf(HwContext $ctx, string $url, string $destPath, array $meta, ?string $referer = null): array
{
    try {
        $response = hwFetch($ctx, $url, [
            'referer' => $referer,
            'headers' => ['Accept: application/pdf,*/*;q=0.8'],
        ]);
    } catch (HwRateLimitedException $e) {
        throw $e;
    } catch (Throwable $e) {
        hwLogError($ctx, $url, $e->getMessage());
        return ['status' => 'failed', 'reason' => $e->getMessage(), 'requested_url' => $url];
    }

    if (hwIsPdfResponse($response)) {
        if (!empty($ctx->opts['dry-run'])) {
            $ctx->stats['would_download']++;
            return [
                'status' => 'would_download',
                'requested_url' => $url,
                'final_url' => $response['url'],
                'bytes' => strlen($response['body']),
            ];
        }

        $meta['pdf_url'] = $response['url'];
        $meta['requested_pdf_url'] = $url;
        $meta['pdf_http_status'] = $response['status'];
        $meta['pdf_bytes'] = strlen($response['body']);
        $meta['downloaded_at'] = date('c');

        if (!hwWriteFileAtomic($destPath, $response['body'])) {
            return ['status' => 'failed', 'reason' => "cannot write $destPath"];
        }
        hwWriteJsonFile(replace_extension($destPath, 'json'), $meta);
        if (!hwWriteGzippedMetadata($destPath, $meta)) {
            hwLog($ctx, 'cannot write metadata sidecar for ' . basename($destPath), 'warn');
        }
        $ctx->stats['downloaded']++;
        return [
            'status' => 'saved',
            'requested_url' => $url,
            'final_url' => $response['url'],
            'path' => $destPath,
            'bytes' => strlen($response['body']),
        ];
    }

    $failure = hwClassifyHttpFailure($response);
    $failure['requested_url'] = $url;
    $failure['final_url'] = $response['url'];
    $failure['http_status'] = $response['status'];
    return $failure;
}

function hwLimitReached(HwContext $ctx): bool
{
    $limit = (int) $ctx->opts['limit'];
    return $limit > 0 && $ctx->stats['downloaded'] >= $limit;
}

function hwCountersReached(HwContext $ctx, string $counter, int $max): bool
{
    return $max > 0 && $ctx->stats[$counter] >= $max;
}

function hwProcessArticle(HwContext $ctx, string $base, string $articleUrl, array $context = []): bool
{
    $canonical = hwCanonicalizeContentUrl($articleUrl);
    if ($canonical === null) {
        return false;
    }
    $c = hwClassifyContentUrl($canonical);
    if ($c === null || $c['type'] !== 'article') {
        return false;
    }

    $ctx->stats['articles_seen']++;
    if (hwLimitReached($ctx) || hwCountersReached($ctx, 'articles_attempted', (int) $ctx->opts['max-articles'])) {
        return false;
    }

    $pdfPath = hwOutputBase($ctx, $canonical) . '.pdf';
    $jsonPath = hwOutputBase($ctx, $canonical) . '.json';
    $htmlPath = hwOutputBase($ctx, $canonical) . '.html';

    $st = &$ctx->state['articles'][$canonical];
    if (!is_array($st)) {
        $st = [];
    }

    if (!empty($ctx->opts['force'])) {
        unset($st['status']);
    }

    if (is_file($pdfPath) && filesize($pdfPath) > 0 && empty($ctx->opts['force'])) {
        $st['status'] = 'saved';
        $st['pdf_file'] = $pdfPath;
        $st['updated'] = date('c');
        return false;
    }

    $permanent = ['saved', 'restricted', 'no_pdf', 'not_found'];
    if (empty($ctx->opts['force']) && in_array($st['status'] ?? '', $permanent, true)) {
        return false;
    }

    $ctx->stats['articles_attempted']++;
    hwLog($ctx, "article $canonical", 'verbose');

    try {
        $response = hwFetch($ctx, $canonical, ['referer' => $base]);
    } catch (HwRateLimitedException $e) {
        $st['status'] = 'rate_limited';
        $st['reason'] = $e->getMessage();
        $st['updated'] = date('c');
        throw $e;
    } catch (Throwable $e) {
        $st['status'] = 'failed';
        $st['reason'] = $e->getMessage();
        $st['updated'] = date('c');
        $ctx->articlesSinceSave++;
        hwLogError($ctx, $canonical, $e->getMessage());
        return false;
    }

    if (($response['error'] ?? null) === 'challenge') {
        $st = array_merge($st, [
            'status' => 'cloudflare',
            'reason' => 'Cloudflare challenge / brute-force block',
            'source_url' => $canonical,
            'final_url' => $response['url'],
            'http_status' => $response['status'],
            'updated' => date('c'),
        ]);
        $ctx->stats['errors']++;
        $ctx->articlesSinceSave++;
        hwSaveState($ctx);
        return false;
    }

    if ($response['status'] !== 200) {
        $failure = hwClassifyHttpFailure($response);
        $st = array_merge($st, $failure, [
            'source_url' => $canonical,
            'final_url' => $response['url'],
            'http_status' => $response['status'],
            'updated' => date('c'),
        ]);
        if (in_array($failure['status'], ['restricted', 'no_pdf', 'not_found'], true)) {
            $ctx->stats[$failure['status'] === 'restricted' ? 'restricted' : 'no_pdf']++;
        } else {
            $ctx->stats['errors']++;
        }
        $ctx->articlesSinceSave++;
        hwSaveState($ctx);
        return false;
    }

    // A few HighWire sites link directly to a PDF from their feeds/sitemaps.
    if (hwIsPdfResponse($response)) {
        $meta = ['document_type' => 'article', 'source_url' => $canonical];
        $result = hwDownloadPdf($ctx, $canonical, $pdfPath, $meta, $base);
        $st = array_merge($st, $result, ['updated' => date('c')]);
        $ctx->articlesSinceSave++;
        hwSaveState($ctx);
        return ($result['status'] ?? '') === 'saved';
    }

    $html = $response['body'];
    $meta = hwExtractArticleMeta($html, $response['url']);
    $meta['source_url'] = $canonical;
    $meta['final_url'] = $response['url'];
    if (!empty($context['issue_url'])) {
        $meta['issue_url'] = $context['issue_url'];
    }

    if (!empty($ctx->opts['save-html']) && empty($ctx->opts['dry-run'])) {
        hwWriteFileAtomic($htmlPath, $html);
        $meta['html_file'] = $htmlPath;
    }

    if (!empty($ctx->opts['dry-run'])) {
        $candidates = hwExtractPdfCandidates($html, $response['url'], $meta);
        if (!$candidates) {
            $st['status'] = 'no_pdf';
            $st['reason'] = 'no PDF link found on article page';
        } else {
            $st['status'] = 'would_download';
            $st['pdf_candidates'] = array_column($candidates, 'url');
            $ctx->stats['would_download']++;
        }
        $st['title'] = $meta['title'] ?? null;
        $st['doi'] = $meta['doi'] ?? null;
        $st['updated'] = date('c');
        hwLog($ctx, 'would download ' . ($meta['title'] ?? $canonical), 'verbose');
        return false;
    }

    hwWriteJsonFile($jsonPath, $meta);

    $candidates = hwExtractPdfCandidates($html, $response['url'], $meta);
    if (!$candidates) {
        $st = array_merge($st, [
            'status' => 'no_pdf',
            'reason' => 'no PDF link found on article page',
            'title' => $meta['title'] ?? null,
            'doi' => $meta['doi'] ?? null,
            'source_url' => $canonical,
            'final_url' => $response['url'],
            'metadata_file' => $jsonPath,
            'updated' => date('c'),
        ]);
        $ctx->stats['no_pdf']++;
        $ctx->articlesSinceSave++;
        hwSaveState($ctx);
        return false;
    }

    $reasons = [];
    $bestStatus = 'failed';
    foreach ($candidates as $candidate) {
        if (hwLimitReached($ctx)) {
            break;
        }
        $result = hwDownloadPdf($ctx, $candidate['url'], $pdfPath, $meta, $response['url']);
        if (($result['status'] ?? '') === 'saved') {
            $st = array_merge($st, $result, [
                'title' => $meta['title'] ?? null,
                'doi' => $meta['doi'] ?? null,
                'source_url' => $canonical,
                'metadata_file' => $jsonPath,
                'pdf_candidate_source' => $candidate['source'],
                'updated' => date('c'),
            ]);
            $ctx->articlesSinceSave = 0;
            hwSaveState($ctx);
            hwLog($ctx, 'saved ' . ($meta['title'] ?? $canonical) . ' -> ' . basename($pdfPath), 'ok');
            return true;
        }
        $reason = $result['reason'] ?? ($result['status'] ?? 'unknown');
        $reasons[] = $candidate['source'] . ': ' . $reason;
        $bestStatus = $result['status'] ?? 'failed';
        if ($bestStatus === 'cloudflare' || $bestStatus === 'restricted') {
            break;
        }
    }

    if ($bestStatus === 'restricted') {
        $ctx->stats['restricted']++;
    } elseif (in_array($bestStatus, ['no_pdf', 'not_found', 'not_pdf'], true)) {
        $ctx->stats['no_pdf']++;
    } else {
        $ctx->stats['errors']++;
    }

    $st = array_merge($st, [
        'status' => $bestStatus,
        'reason' => implode('; ', $reasons),
        'title' => $meta['title'] ?? null,
        'doi' => $meta['doi'] ?? null,
        'source_url' => $canonical,
        'final_url' => $response['url'],
        'metadata_file' => $jsonPath,
        'updated' => date('c'),
    ]);
    $ctx->articlesSinceSave++;
    hwSaveState($ctx);
    return false;
}

function hwProcessIssue(HwContext $ctx, string $base, string $issueUrl): void
{
    $canonical = hwCanonicalizeContentUrl($issueUrl);
    if ($canonical === null) {
        return;
    }
    $c = hwClassifyContentUrl($canonical);
    if ($c === null || $c['type'] !== 'issue') {
        return;
    }

    $ctx->stats['issues']++;
    $st = &$ctx->state['issues'][$canonical];
    if (!is_array($st)) {
        $st = [];
    }
    if (empty($ctx->opts['force']) && ($st['status'] ?? '') === 'done') {
        return;
    }

    if (!empty($ctx->opts['volume']) && $c['volume'] !== (string) $ctx->opts['volume']) {
        return;
    }
    if (!empty($ctx->opts['issue'])
        && ($c['volume'] . '/' . $c['issue']) !== trim((string) $ctx->opts['issue'], '/')) {
        return;
    }

    hwLog($ctx, "issue $canonical", 'verbose');

    try {
        $response = hwFetch($ctx, $canonical, ['referer' => $base]);
    } catch (HwRateLimitedException $e) {
        $st['status'] = 'rate_limited';
        $st['reason'] = $e->getMessage();
        $st['updated'] = date('c');
        throw $e;
    } catch (Throwable $e) {
        $st['status'] = 'failed';
        $st['reason'] = $e->getMessage();
        $st['updated'] = date('c');
        hwLogError($ctx, $canonical, $e->getMessage());
        return;
    }

    if (($response['error'] ?? null) === 'challenge' || $response['status'] !== 200) {
        $failure = hwClassifyHttpFailure($response);
        $st = array_merge($st, $failure, [
            'http_status' => $response['status'],
            'updated' => date('c'),
        ]);
        hwLogError($ctx, $canonical, $failure['reason']);
        return;
    }

    $html = $response['body'];
    $meta = hwExtractIssueMeta($html, $response['url']);

    if (!empty($ctx->opts['year']) && !empty($meta['year']) && $meta['year'] !== (string) $ctx->opts['year']) {
        $st['status'] = 'skipped';
        $st['reason'] = 'year filter';
        return;
    }

    $articleLinks = hwExtractIssueArticleLinks($html, $response['url']);
    $issueJson = $meta;
    $issueJson['article_urls'] = array_keys($articleLinks);
    $issueJson['updated'] = date('c');

    $completeResult = null;
    if (!empty($ctx->opts['complete-issues'])) {
        $completeCandidates = hwExtractCompleteIssueCandidates($html, $response['url']);
        $issueBase = hwOutputBase($ctx, $canonical);
        $completePath = $issueBase . '.complete-issue.pdf';
        if (is_file($completePath) && filesize($completePath) > 0 && empty($ctx->opts['force'])) {
            $completeResult = ['status' => 'saved', 'path' => $completePath, 'reason' => 'already present'];
            $issueJson['complete_issue_pdf'] = $completePath;
        }
        foreach ($completeCandidates as $candidate) {
            if (!empty($ctx->opts['dry-run'])) {
                $completeResult = [
                    'status' => 'would_download',
                    'requested_url' => $candidate['url'],
                ];
                break;
            }
            $completeResult = hwDownloadPdf($ctx, $candidate['url'], $completePath, $meta, $response['url']);
            if (($completeResult['status'] ?? '') === 'saved') {
                $issueJson['complete_issue_pdf'] = $completePath;
                break;
            }
            if (($completeResult['status'] ?? '') === 'cloudflare') {
                break;
            }
            // A 404 on .toc.pdf or an alternate URL is normal; try the next one.
        }
        $issueJson['complete_issue_result'] = $completeResult;
    }

    $issueJsonPath = hwOutputBase($ctx, $canonical) . '.issue.json';
    if (empty($ctx->opts['dry-run'])) {
        hwWriteJsonFile($issueJsonPath, $issueJson);
    }

    if (!empty($ctx->opts['articles'])) {
        foreach ($articleLinks as $link) {
            if (hwLimitReached($ctx)) {
                break;
            }
            try {
                hwProcessArticle($ctx, $base, $link['url'], [
                    'issue_url' => $canonical,
                    'issue_title' => $meta['title'] ?? null,
                    'link_title' => $link['title'] ?? null,
                ]);
            } catch (HwRateLimitedException $e) {
                $st['status'] = 'partial';
                $st['reason'] = $e->getMessage();
                $st['article_urls'] = array_keys($articleLinks);
                $st['issue_file'] = $issueJsonPath;
                $st['updated'] = date('c');
                hwSaveState($ctx, true);
                throw $e;
            }
        }
    }

    $st = array_merge($st, [
        'status' => 'done',
        'title' => $meta['title'] ?? null,
        'date' => $meta['date'] ?? null,
        'year' => $meta['year'] ?? null,
        'volume' => $meta['volume'] ?? null,
        'issue' => $meta['issue'] ?? null,
        'article_urls' => array_keys($articleLinks),
        'issue_file' => $issueJsonPath,
        'complete_issue' => $completeResult,
        'updated' => date('c'),
    ]);
    hwSaveState($ctx);
}

function hwFetchText(HwContext $ctx, string $url, array $options = []): ?array
{
    try {
        $response = hwFetch($ctx, $url, $options);
    } catch (HwRateLimitedException $e) {
        throw $e;
    } catch (Throwable $e) {
        hwLog($ctx, "request failed: $url: " . $e->getMessage(), 'warn');
        return null;
    }
    return $response;
}

function hwDiscoverSitemaps(HwContext $ctx, string $base, bool $collectArticles, array &$issues, array &$articles): void
{
    $queue = [[$base . '/sitemap.xml', 0]];
    $seen = [];
    $sitemapCount = 0;

    while ($queue) {
        [$sitemapUrl, $depth] = array_shift($queue);
        if (isset($seen[$sitemapUrl]) || $depth > 4 || $sitemapCount > 100) {
            continue;
        }
        $seen[$sitemapUrl] = true;
        $sitemapCount++;

        $candidates = [hwRebaseUrl($sitemapUrl, $base)];
        $original = hwResolveUrl($base, $sitemapUrl);
        if ($original !== '' && $original !== $candidates[0]) {
            $candidates[] = $original;
        }

        $response = null;
        foreach ($candidates as $candidate) {
            $response = hwFetchText($ctx, $candidate, ['headers' => ['Accept: application/xml,text/xml,*/*;q=0.5']]);
            if ($response !== null && $response['status'] === 200) {
                break;
            }
        }
        if ($response === null || $response['status'] !== 200) {
            continue;
        }

        $body = $response['body'];
        if (!str_contains($body, '<urlset') && !str_contains($body, '<sitemapindex')) {
            continue;
        }

        if (preg_match_all('~<loc>\s*(?:<!\[CDATA\[)?(.*?)(?:\]\]>)?\s*</loc>~is', $body, $m)) {
            $locs = array_map(fn($v) => html_entity_decode(trim($v), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $m[1]);
        } else {
            $locs = [];
        }

        if (str_contains($body, '<sitemapindex')) {
            foreach ($locs as $loc) {
                if ($loc === '') {
                    continue;
                }
                $queue[] = [hwRebaseUrl($loc, $base), $depth + 1];
            }
            continue;
        }

        foreach ($locs as $loc) {
            if ($loc === '') {
                continue;
            }
            $contentUrl = hwRebaseUrl($loc, $base);
            $c = hwClassifyContentUrl($contentUrl);
            if ($c === null) {
                continue;
            }
            if ($c['type'] === 'issue') {
                $issues[$c['url']] = true;
            } elseif ($collectArticles) {
                $articles[$c['url']] = true;
            }
        }
    }

    hwLog($ctx, 'sitemap: ' . count($issues) . ' issues, ' . count($articles) . ' article URLs', 'verbose');
}

function hwDiscoverByYear(HwContext $ctx, string $base, bool $allYears, array &$issues): void
{
    $response = hwFetchText($ctx, $base . '/content/by/year');
    if ($response === null || $response['status'] !== 200) {
        return;
    }

    $yearLinks = hwExtractYearLinks($response['body'], $response['url']);
    foreach (hwExtractIssueLinks($response['body'], $response['url']) as $issueUrl) {
        $issues[$issueUrl] = true;
    }

    sort($yearLinks);
    if (!empty($ctx->opts['year'])) {
        $yearLinks = in_array((string) $ctx->opts['year'], $yearLinks, true)
            ? [(string) $ctx->opts['year']]
            : [(string) $ctx->opts['year']];
    } elseif (!$allYears) {
        // The archive page itself usually lists the most recent issues.  Only
        // fetch every year page in --deep or when no other discovery worked.
        $yearLinks = array_slice($yearLinks, -2);
    }

    foreach ($yearLinks as $year) {
        $url = $base . '/content/by/year/' . $year;
        $res = hwFetchText($ctx, $url);
        if ($res === null || $res['status'] !== 200) {
            continue;
        }
        foreach (hwExtractIssueLinks($res['body'], $res['url']) as $issueUrl) {
            $issues[$issueUrl] = true;
        }
    }

    hwLog($ctx, 'by-year: ' . count($issues) . ' issues', 'verbose');
}

function hwDiscoverCurrent(HwContext $ctx, string $base, bool $deep, array &$issues, array &$articles): void
{
    $paths = ['/content/current', '/content/early/recent'];
    for ($page = 0; $page < count($paths); $page++) {
        $path = $paths[$page];
        $url = $base . $path;
        $response = hwFetchText($ctx, $url);
        if ($response === null || $response['status'] !== 200) {
            continue;
        }

        $final = $response['url'];
        $finalClass = hwClassifyContentUrl($final);
        if ($finalClass !== null && $finalClass['type'] === 'issue') {
            $issues[$finalClass['url']] = true;
        }

        foreach (hwExtractGenericArticleLinks($response['body'], $final) as $link) {
            $articles[$link['url']] = true;
            $issueUrl = hwIssueUrlForArticle($link['url']);
            if ($issueUrl !== null) {
                $issues[$issueUrl] = true;
            }
        }

        if ($deep && str_contains($path, 'early/recent')) {
            // Follow a handful of pager pages.  HighWire uses ?page=N.
            for ($n = 1; $n <= 10; $n++) {
                $pagerUrl = $base . '/content/early/recent?page=' . $n;
                $pager = hwFetchText($ctx, $pagerUrl);
                if ($pager === null || $pager['status'] !== 200) {
                    break;
                }
                $found = 0;
                foreach (hwExtractGenericArticleLinks($pager['body'], $pager['url']) as $link) {
                    if (!isset($articles[$link['url']])) {
                        $found++;
                    }
                    $articles[$link['url']] = true;
                    $issueUrl = hwIssueUrlForArticle($link['url']);
                    if ($issueUrl !== null) {
                        $issues[$issueUrl] = true;
                    }
                }
                if ($found === 0) {
                    break;
                }
            }
        }
    }
}

function hwDiscoverRss(HwContext $ctx, string $base, array $journal, array &$issues, array &$articles): void
{
    $feeds = [];
    foreach (($journal['feeds'] ?? []) as $feed) {
        $feeds[$feed] = true;
    }
    $feeds[$base . '/rss/current.xml'] = true;
    $feeds[$base . '/rss/recent.xml'] = true;

    foreach (array_keys($feeds) as $feedUrl) {
        $response = hwFetchText($ctx, $feedUrl, ['headers' => ['Accept: application/rss+xml,application/xml,text/xml,*/*;q=0.5']]);
        if ($response === null || $response['status'] !== 200) {
            continue;
        }
        $body = $response['body'];
        $items = [];
        if (preg_match_all('~<item\b[^>]*>(.*?)</item>~is', $body, $m)) {
            $items = $m[1];
        } elseif (preg_match_all('~<entry\b[^>]*>(.*?)</entry>~is', $body, $m)) {
            $items = $m[1];
        }
        foreach ($items as $item) {
            $link = null;
            if (preg_match('~<link>\s*(?:<!\[CDATA\[)?(.*?)(?:\]\]>)?\s*</link>~is', $item, $lm)) {
                $link = trim($lm[1]);
            } elseif (preg_match('~<link\b[^>]*href=["\']([^"\']+)["\']~is', $item, $lm)) {
                $link = trim($lm[1]);
            } elseif (preg_match('~rdf:about=["\']([^"\']+)["\']~is', $item, $lm)) {
                $link = trim($lm[1]);
            }
            if ($link === null || $link === '') {
                continue;
            }
            $link = hwResolveUrl($response['url'], $link);
            $c = hwClassifyContentUrl($link);
            if ($c === null) {
                continue;
            }
            if ($c['type'] === 'article') {
                $articles[$c['url']] = true;
                $issueUrl = hwIssueUrlForArticle($c['url']);
                if ($issueUrl !== null) {
                    $issues[$issueUrl] = true;
                }
            } else {
                $issues[$c['url']] = true;
            }
        }
    }
}

function hwIsHighWireHtml(string $html): bool
{
    return str_contains($html, 'sites/all/modules/highwire/highwire/plugins/content_types/images/logo_small_hw_white.png')
        || str_contains($html, 'highwire.style.highwire.css')
        || str_contains($html, 'sites/all/modules/highwire')
        || str_contains($html, 'HW.pisa')
        || (str_contains($html, 'Generator" content="Drupal 7') && str_contains($html, 'highwire'));
}

function hwVerifyJournal(HwContext $ctx, string $base): ?bool
{
    if (empty($ctx->opts['verify'])) {
        return null;
    }
    try {
        $response = hwFetch($ctx, $base);
    } catch (HwRateLimitedException $e) {
        throw $e;
    } catch (Throwable $e) {
        hwLog($ctx, "could not verify $base: " . $e->getMessage(), 'warn');
        return null;
    }
    if ($response['status'] === 200) {
        if (hwIsCloudflareChallenge($response['body']) || hwIsBruteForceBlock($response['body'])) {
            return null;
        }
        return hwIsHighWireHtml($response['body']);
    }
    return null;
}

function hwJournalsFromFile(string $path): array
{
    if (!is_file($path)) {
        throw new RuntimeException("Journal file not found: $path");
    }
    $journals = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        $parts = preg_split('~\s+~', $line, 2);
        $url = hwNormalizeJournalUrl($parts[0]);
        if ($url === '') {
            continue;
        }
        $journals[$url] = [
            'url' => $url,
            'title' => $parts[1] ?? hwHostFromBase($url),
            'publisher' => null,
            'feeds' => [],
        ];
    }
    return array_values($journals);
}

function hwParseJournalsAz(string $xml): array
{
    $journals = [];
    if (trim($xml) === '') {
        return $journals;
    }
    $previous = libxml_use_internal_errors(true);
    $doc = simplexml_load_string($xml);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if ($doc === false) {
        return $journals;
    }

    foreach ($doc->channel->item as $item) {
        $link = trim((string) $item->link);
        $url = hwNormalizeJournalUrl($link);
        if ($url === '') {
            continue;
        }
        $dc = $item->children('http://purl.org/dc/elements/1.1/');
        $title = trim((string) $item->title);
        $publisher = trim((string) $dc->publisher);
        $identifier = trim((string) $dc->identifier);
        if (isset($journals[$url])) {
            if ($journals[$url]['title'] === '' && $title !== '') {
                $journals[$url]['title'] = $title;
            }
            continue;
        }
        $journals[$url] = [
            'url' => $url,
            'title' => $title !== '' ? $title : hwHostFromBase($url),
            'publisher' => $publisher !== '' ? $publisher : null,
            'identifier' => $identifier !== '' ? $identifier : null,
            'feeds' => [],
        ];
    }
    return array_values($journals);
}

function hwParseFeedsHtml(string $html, string $base): array
{
    $journals = [];
    foreach (hwExtractAnchors($html) as $a) {
        $href = $a['href'] ?? '';
        if ($href === '' || !str_contains($href, '/rss/')) {
            continue;
        }
        $feed = hwResolveUrl($base, $href);
        if ($feed === '') {
            continue;
        }
        $hostUrl = hwOrigin($feed);
        if ($hostUrl === '') {
            continue;
        }
        if (!isset($journals[$hostUrl])) {
            $journals[$hostUrl] = [
                'url' => $hostUrl,
                'title' => $a['text'] ?: hwHostFromBase($hostUrl),
                'publisher' => null,
                'feeds' => [],
            ];
        }
        if (str_ends_with(strtolower(parse_url($feed, PHP_URL_PATH) ?: ''), '.xml')) {
            $journals[$hostUrl]['feeds'][$feed] = true;
        }
    }

    foreach ($journals as &$journal) {
        $journal['feeds'] = array_keys($journal['feeds']);
        if (empty($journal['feeds'])) {
            $journal['feeds'] = [$journal['url'] . '/rss/current.xml'];
        }
    }
    return array_values($journals);
}

function hwCacheFresh(string $path, int $maxAge): bool
{
    return is_file($path) && (time() - filemtime($path)) < $maxAge;
}

function hwFetchHighwireList(HwContext $ctx, string $url, string $cachePath, int $maxAge): ?string
{
    if (empty($ctx->opts['refresh']) && hwCacheFresh($cachePath, $maxAge)) {
        $cached = file_get_contents($cachePath);
        if ($cached !== false && trim($cached) !== '') {
            hwLog($ctx, "using cached $cachePath", 'verbose');
            return $cached;
        }
    }

    try {
        $response = hwFetch($ctx, $url);
    } catch (HwRateLimitedException $e) {
        hwLog($ctx, "highwire.org is cooling down; using stale cache if available", 'warn');
        $response = null;
    } catch (Throwable $e) {
        hwLog($ctx, "could not fetch $url: " . $e->getMessage(), 'warn');
        $response = null;
    }

    if ($response !== null && $response['status'] === 200 && trim($response['body']) !== '') {
        hwWriteFileAtomic($cachePath, $response['body']);
        return $response['body'];
    }

    $stale = is_file($cachePath) ? file_get_contents($cachePath) : false;
    if ($stale !== false && trim($stale) !== '') {
        hwLog($ctx, "using stale $cachePath", 'warn');
        return $stale;
    }
    return null;
}

function hwDiscoverJournals(HwContext $ctx): array
{
    $azUrl = 'http://highwire.org/rss/journalsAZ.xml';
    $feedsUrl = 'http://highwire.org/lists/feeds.dtl';
    $azPath = $ctx->cacheDir . '/journalsAZ.xml';
    $feedsPath = $ctx->cacheDir . '/feeds.dtl';

    $az = hwFetchHighwireList($ctx, $azUrl, $azPath, 86400);
    $feedsHtml = hwFetchHighwireList($ctx, $feedsUrl, $feedsPath, 86400);

    $journals = $az !== null ? hwParseJournalsAz($az) : [];
    $byUrl = [];
    foreach ($journals as $j) {
        $byUrl[$j['url']] = $j;
    }

    if ($feedsHtml !== null) {
        foreach (hwParseFeedsHtml($feedsHtml, $feedsUrl) as $j) {
            if (isset($byUrl[$j['url']])) {
                $existing = &$byUrl[$j['url']];
                $existing['feeds'] = array_values(array_unique(array_merge($existing['feeds'] ?? [], $j['feeds'])));
                if (($existing['title'] ?? '') === '' || ($existing['title'] ?? '') === hwHostFromBase($j['url'])) {
                    $existing['title'] = $j['title'];
                }
                unset($existing);
            } else {
                $byUrl[$j['url']] = $j;
            }
        }
    }

    $journals = array_values($byUrl);
    usort($journals, fn($a, $b) => strcasecmp($a['title'] ?? $a['url'], $b['title'] ?? $b['url']));

    if ($journals && empty($ctx->opts['dry-run'])) {
        hwWriteJsonFile($ctx->out . '/journals.json', $journals);
    }
    return $journals;
}

function hwLoadJournals(HwContext $ctx): array
{
    $path = $ctx->out . '/journals.json';
    $journals = hwLoadJson($path, []);
    if (!$journals) {
        $journals = hwDiscoverJournals($ctx);
    }
    return $journals;
}

function hwSelectJournals(HwContext $ctx): array
{
    $selected = [];

    foreach ($ctx->opts['journal'] as $url) {
        $url = hwNormalizeJournalUrl($url);
        if ($url !== '') {
            $selected[$url] = [
                'url' => $url,
                'title' => hwHostFromBase($url),
                'publisher' => null,
                'feeds' => [],
            ];
        }
    }

    if (!empty($ctx->opts['journals-file'])) {
        foreach (hwJournalsFromFile($ctx->opts['journals-file']) as $j) {
            $selected[$j['url']] = $j;
        }
    }

    if ($ctx->opts['all'] || (!$selected && !empty($ctx->opts['journals-file']))) {
        foreach (hwLoadJournals($ctx) as $j) {
            $url = hwNormalizeJournalUrl($j['url'] ?? '');
            if ($url === '') {
                continue;
            }
            if (!isset($selected[$url])) {
                $selected[$url] = $j;
            } else {
                $selected[$url]['feeds'] = array_values(array_unique(array_merge(
                    $selected[$url]['feeds'] ?? [],
                    $j['feeds'] ?? []
                )));
            }
        }
    }

    // Enrich seeds from the cached list when possible.
    if ($selected) {
        $cached = hwLoadJson($ctx->out . '/journals.json', []);
        $map = [];
        foreach ($cached as $j) {
            $url = hwNormalizeJournalUrl($j['url'] ?? '');
            if ($url !== '') {
                $map[$url] = $j;
            }
        }
        foreach ($selected as $url => &$j) {
            if (isset($map[$url])) {
                $j['title'] = $map[$url]['title'] ?? $j['title'];
                $j['publisher'] = $map[$url]['publisher'] ?? $j['publisher'];
                $j['feeds'] = array_values(array_unique(array_merge($j['feeds'] ?? [], $map[$url]['feeds'] ?? [])));
            }
        }
        unset($j);
    }

    $journals = array_values($selected);
    if ((int) $ctx->opts['max-journals'] > 0) {
        $journals = array_slice($journals, 0, (int) $ctx->opts['max-journals']);
    }
    return $journals;
}

function hwCrawlJournal(HwContext $ctx, array $journal): void
{
    $base = hwNormalizeJournalUrl($journal['url'] ?? '');
    if ($base === '') {
        return;
    }

    $ctx->stats['journals']++;
    hwLog($ctx, 'journal ' . ($journal['title'] ?? $base) . " ($base)", 'ok');

    $verified = hwVerifyJournal($ctx, $base);
    if ($verified === false) {
        if (!empty($ctx->opts['require-highwire'])) {
            hwLog($ctx, "not a HighWire site, skipping: $base", 'warn');
            $ctx->stats['journals_skipped']++;
            $ctx->state['journals'][$base] = [
                'title' => $journal['title'] ?? null,
                'status' => 'not_highwire',
                'updated' => date('c'),
            ];
            hwSaveState($ctx, true);
            return;
        }
        hwLog($ctx, "site does not look like HighWire, continuing because --allow-non-highwire was used", 'warn');
    } elseif ($verified === null) {
        hwLog($ctx, "HighWire check inconclusive (Cloudflare or HTTP error); trying discovery anyway", 'warn');
    }

    $ctx->state['journals'][$base] = array_merge($ctx->state['journals'][$base] ?? [], [
        'title' => $journal['title'] ?? null,
        'publisher' => $journal['publisher'] ?? null,
        'url' => $base,
        'lastCrawled' => date('c'),
    ]);

    $issues = [];
    $articles = [];
    $filtered = !empty($ctx->opts['year'])
        || !empty($ctx->opts['volume'])
        || !empty($ctx->opts['issue'])
        || !empty($ctx->opts['latest']);

    try {
        if (!empty($ctx->opts['issue'])) {
            $issue = trim((string) $ctx->opts['issue'], '/');
            $issueUrl = $base . '/content/' . $issue;
            $c = hwClassifyContentUrl($issueUrl);
            if ($c !== null && $c['type'] === 'issue') {
                $issues[$c['url']] = true;
            }
        } elseif (!empty($ctx->opts['year'])) {
            hwDiscoverByYear($ctx, $base, true, $issues);
        } elseif (!empty($ctx->opts['latest'])) {
            // The current-issue page and RSS feeds are enough here, and avoid
            // downloading a large sitemap just to find the newest issue.
        } else {
            if (!empty($ctx->opts['sitemap'])) {
                hwDiscoverSitemaps($ctx, $base, !$filtered, $issues, $articles);
            }
            if (empty($issues) || !empty($ctx->opts['by-year']) || !empty($ctx->opts['deep'])) {
                hwDiscoverByYear($ctx, $base, !empty($ctx->opts['deep']) || !empty($ctx->opts['by-year']) || empty($issues), $issues);
            } elseif (empty($ctx->opts['latest'])) {
                // Still pick up issues that are newer than the sitemap.
                hwDiscoverByYear($ctx, $base, false, $issues);
            }
        }

        if (!empty($ctx->opts['rss'])) {
            hwDiscoverRss($ctx, $base, $journal, $issues, $articles);
        }

        if (empty($ctx->opts['issue']) && (empty($ctx->opts['year']) || !empty($ctx->opts['latest']))) {
            hwDiscoverCurrent($ctx, $base, !empty($ctx->opts['deep']), $issues, $articles);
        }
    } catch (HwRateLimitedException $e) {
        hwLog($ctx, "host cooling down, skipping rest of journal: " . $e->getMessage(), 'warn');
        $ctx->state['journals'][$base]['status'] = 'rate_limited';
        $ctx->state['journals'][$base]['reason'] = $e->getMessage();
        $ctx->stats['journals_skipped']++;
        hwSaveState($ctx, true);
        return;
    } catch (Throwable $e) {
        hwLogError($ctx, $base, $e->getMessage());
        hwLog($ctx, "discovery failed: " . $e->getMessage(), 'error');
    }

    // Apply simple filters.
    if (!empty($ctx->opts['volume'])) {
        $issues = array_filter($issues, function ($url) use ($ctx) {
            $c = hwClassifyContentUrl($url);
            return $c !== null && ($c['volume'] ?? '') === (string) $ctx->opts['volume'];
        }, ARRAY_FILTER_USE_KEY);
    }
    if (!empty($ctx->opts['issue'])) {
        $want = trim((string) $ctx->opts['issue'], '/');
        $issues = array_filter($issues, function ($url) use ($ctx, $want) {
            $c = hwClassifyContentUrl($url);
            return $c !== null && (($c['volume'] ?? '') . '/' . ($c['issue'] ?? '')) === $want;
        }, ARRAY_FILTER_USE_KEY);
    }

    if (!empty($ctx->opts['latest'])) {
        // Keep only the current issue(s) (usually one) plus recent articles.
        $issues = array_slice($issues, 0, 3, true);
    }

    $issueUrls = array_keys($issues);
    usort($issueUrls, function ($a, $b) use ($ctx) {
        $cmp = hwIssueSortKey($a) <=> hwIssueSortKey($b);
        return $ctx->opts['order'] === 'asc' ? $cmp : -$cmp;
    });

    hwLog($ctx, 'discovered ' . count($issueUrls) . ' issues and ' . count($articles) . ' article URLs', 'verbose');

    $issueCount = 0;
    foreach ($issueUrls as $issueUrl) {
        if (hwLimitReached($ctx) || hwCountersReached($ctx, 'issues', (int) $ctx->opts['max-issues'])) {
            if (hwCountersReached($ctx, 'issues', (int) $ctx->opts['max-issues'])) {
                break;
            }
        }
        if ((int) $ctx->opts['max-issues'] > 0 && $issueCount >= (int) $ctx->opts['max-issues']) {
            break;
        }
        $issueCount++;
        try {
            hwProcessIssue($ctx, $base, $issueUrl);
        } catch (HwRateLimitedException $e) {
            hwLog($ctx, "host cooling down, stopping this journal: " . $e->getMessage(), 'warn');
            $ctx->state['journals'][$base]['status'] = 'rate_limited';
            $ctx->state['journals'][$base]['reason'] = $e->getMessage();
            hwSaveState($ctx, true);
            return;
        }
    }

    if (!empty($ctx->opts['articles']) && (!$filtered || !empty($ctx->opts['latest']))) {
        foreach (array_keys($articles) as $articleUrl) {
            if (hwLimitReached($ctx)) {
                break;
            }
            try {
                hwProcessArticle($ctx, $base, $articleUrl);
            } catch (HwRateLimitedException $e) {
                hwLog($ctx, "host cooling down, stopping this journal: " . $e->getMessage(), 'warn');
                $ctx->state['journals'][$base]['status'] = 'rate_limited';
                $ctx->state['journals'][$base]['reason'] = $e->getMessage();
                hwSaveState($ctx, true);
                return;
            }
        }
    }

    $ctx->state['journals'][$base]['status'] = 'done';
    $ctx->state['journals'][$base]['lastCompleted'] = date('c');
    $ctx->state['journals'][$base]['issue_count'] = count($issueUrls);
    hwSaveState($ctx, true);
    hwLog($ctx, "finished $base", 'ok');
}

function hwCheckUrl(HwContext $ctx, string $url): void
{
    $url = hwNormalizeJournalUrl($url);
    if ($url === '') {
        fwrite(STDERR, "Invalid URL\n");
        exit(2);
    }
    try {
        $response = hwFetch($ctx, $url);
    } catch (Throwable $e) {
        fwrite(STDERR, "Request failed: " . $e->getMessage() . "\n");
        exit(1);
    }
    $isHighWire = $response['status'] === 200 && hwIsHighWireHtml($response['body']);
    printf("%s: HTTP %d, highwire=%s, final=%s\n",
        $url,
        $response['status'],
        $isHighWire ? 'yes' : ($response['status'] === 200 ? 'no' : 'unknown'),
        $response['url']
    );
    if ($response['status'] === 200 && hwIsCloudflareChallenge($response['body'])) {
        echo "Cloudflare challenge detected.\n";
    }
}

function hwMain(array $argv): int
{
    [$command, $opts] = hwParseArgs($argv);

    if ($command === 'help' || !empty($opts['help'])) {
        hwPrintHelp();
        return 0;
    }

    $ctx = new HwContext($opts);
    $lock = hwAcquireLock($ctx);
    hwLoadState($ctx);
    hwLoadHosts($ctx);

    try {
        if ($command === 'discover') {
            $journals = hwDiscoverJournals($ctx);
            hwLog($ctx, 'discovered ' . count($journals) . ' journals', 'ok');
            if (empty($ctx->opts['quiet'])) {
                foreach ($journals as $j) {
                    printf("%-70s %s\n", mb_substr($j['title'] ?? '', 0, 70), $j['url']);
                }
            }
            return 0;
        }

        if ($command === 'list') {
            $journals = hwLoadJournals($ctx);
            if (!$journals) {
                fwrite(STDERR, "No cached journal list. Run: php highwire.php discover\n");
                return 1;
            }
            foreach ($journals as $j) {
                printf("%-70s %s\n", mb_substr($j['title'] ?? '', 0, 70), $j['url']);
            }
            return 0;
        }

        if ($command === 'check') {
            $url = $ctx->opts['check-url'] ?? ($ctx->opts['journal'][0] ?? null);
            if (!$url) {
                fwrite(STDERR, "Usage: php highwire.php check URL\n");
                return 2;
            }
            hwCheckUrl($ctx, $url);
            return 0;
        }

        // Direct article URLs can be processed without a journal record.
        foreach ($ctx->opts['article'] as $articleUrl) {
            if (hwLimitReached($ctx)) {
                break;
            }
            $base = hwOrigin($articleUrl);
            try {
                hwProcessArticle($ctx, $base, $articleUrl);
            } catch (HwRateLimitedException $e) {
                hwLog($ctx, "host cooling down, skipping article: " . $e->getMessage(), 'warn');
            } catch (Throwable $e) {
                hwLogError($ctx, $articleUrl, $e->getMessage());
                hwLog($ctx, 'article failed: ' . $e->getMessage(), 'error');
            }
        }

        // crawl
        $journals = hwSelectJournals($ctx);
        if (!$journals && empty($ctx->opts['article'])) {
            fwrite(STDERR, "No journals selected. Use --journal=URL, --journals-file=FILE, --article=URL, or --all.\n");
            return 2;
        }
        if (!$journals) {
            // --article was used on its own; print the summary below.
            $journals = [];
        }

        foreach ($journals as $journal) {
            if (hwLimitReached($ctx)) {
                hwLog($ctx, 'article limit reached, stopping', 'warn');
                break;
            }
            try {
                hwCrawlJournal($ctx, $journal);
            } catch (HwRateLimitedException $e) {
                hwLog($ctx, "host cooling down, skipping journal: " . $e->getMessage(), 'warn');
                $ctx->stats['journals_skipped']++;
            } catch (Throwable $e) {
                hwLogError($ctx, $journal['url'] ?? 'unknown', $e->getMessage());
                hwLog($ctx, 'journal failed: ' . $e->getMessage(), 'error');
            }
            hwSaveState($ctx, true);
        }

        if (!empty($ctx->opts['verbose']) || empty($ctx->opts['quiet'])) {
            echo "\nSummary:\n";
            foreach ($ctx->stats as $key => $value) {
                if ($value !== 0) {
                    printf("  %-20s %d\n", $key, $value);
                }
            }
        }
        return 0;
    } finally {
        hwSaveState($ctx, true);
        hwSaveHosts($ctx);
        if (is_resource($lock)) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

exit(hwMain($argv));
