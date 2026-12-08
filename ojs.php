<?php
/**
 * ojs.php - download article PDFs from an OJS 2/3 host whose files_dir is
 * exposed under /files/.
 *
 * The normal OJS download endpoints are often behind a login or paywall.  On
 * some installations, however, the private files directory is served directly:
 *
 *   /files/journals/<journalId>/articles/<articleId>/public/<articleId>-<fileId>-<revision>-PB.pdf
 *
 * This script harvests article metadata from OAI-PMH, reads the article page for
 * direct /files/ links and open-access galley URLs, then tries the direct
 * /files/ path.  Supplementary file IDs from OAI-MARCXML (field 787) are used as
 * anchors for the published PDF's file ID, because the public galley is usually
 * created immediately before the supplementary files.
 *
 * Everything is resumable.  Progress is kept in
 * downloads/<host>/.ojs-state.json.  For every PDF, a gzipped metadata sidecar
 * (the same basename with .txt.gz) is written next to it.
 *
 * Examples:
 *   php ojs.php
 *   php ojs.php --journal=1234-5678 --max-articles=20
 *   php ojs.php --article=12345
 *   php ojs.php harvest --journal=1234-5678
 *   php ojs.php download --journal=1234-5678 --max-articles=100
 *   php ojs.php stats
 *   php ojs.php --dry-run --journal=1234-5678 --max-articles=5
 *
 * The script deliberately sleeps between requests.  Increase --delay and
 * --probe-delay when the server is busy.
 */

require_once __DIR__ . '/booktools.php';

const OJS_VERSION = '1.0';
const OJS_USER_AGENT = 'Booktools-OJS/1.0 (journal archiving; local script)';

final class OjsContext
{
    public array $opts;
    public string $host;
    public string $base;
    public string $out;
    public string $statePath;
    public string $lockPath;
    public string $cacheDir;
    public string $articleDir;
    public bool $articlesSharded = false;
    public array $journalArticles = [];
    public array $dirtyArticleJournals = [];
    public array $state;
    public array $anchors = ['article' => [], 'galley' => [], 'date' => []];
    public array $stats = [
        'journals' => 0,
        'articles_seen' => 0,
        'articles_attempted' => 0,
        'downloaded' => 0,
        'already_present' => 0,
        'restricted' => 0,
        'not_found' => 0,
        'errors' => 0,
        'probes' => 0,
        'would_download' => 0,
    ];
    public int $requests = 0;
    public int $articlesSinceSave = 0;
    public float $lastSave = 0.0;
    public $lock = null;

    public function __construct(array $opts)
    {
        $this->opts = $opts;
        $this->host = ojsNormalizeHost($opts['host']);
        $this->base = 'https://' . $this->host;

        $out = $opts['out'] ?: getSiteDirectory($this->host);
        $this->out = rtrim($out, '/');
        if (!is_dir($this->out) && !mkdir($this->out, 0777, true) && !is_dir($this->out)) {
            throw new RuntimeException("Cannot create output directory: {$this->out}");
        }

        $this->statePath = $opts['state'] ?: $this->out . '/.ojs-state.json';
        $this->lockPath = $this->statePath . '.lock';
        $this->cacheDir = $this->out . '/.cache';
        $this->articleDir = $this->out . '/.ojs-articles';
        foreach ([$this->cacheDir, $this->articleDir] as $dir) {
            if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
                throw new RuntimeException("Cannot create directory: $dir");
            }
        }

        $this->state = ojsLoadState($this->statePath, $this->host);
        $this->articlesSharded = !empty($this->state['articles_sharded']);
        if ($this->articlesSharded) {
            $this->state['articles'] = [];
            $this->loadArticleShards();
        } else {
            $this->indexArticles();
        }
        $this->lastSave = microtime(true);
    }

    public function indexArticles(): void
    {
        $this->journalArticles = [];
        foreach ($this->state['articles'] as $aid => $art) {
            $journal = (string) ($art['journal'] ?? '');
            if ($journal === '') {
                $journal = 'unknown';
            }
            $this->journalArticles[$journal][(int) $aid] = true;
        }
    }

    public function loadArticleShards(): void
    {
        $this->journalArticles = [];
        $files = glob($this->articleDir . '/*.json') ?: [];
        foreach ($files as $file) {
            $raw = file_get_contents($file);
            if ($raw === false || $raw === '') {
                continue;
            }
            $data = json_decode($raw, true);
            if (!is_array($data)) {
                fwrite(STDERR, "Warning: cannot parse article shard $file\n");
                continue;
            }
            $journal = (string) ($data['journal'] ?? '');
            foreach (($data['articles'] ?? []) as $aid => $art) {
                if (!is_array($art)) {
                    continue;
                }
                $aid = (int) $aid;
                $art['aid'] = $aid;
                if ($journal === '') {
                    $journal = (string) ($art['journal'] ?? 'unknown');
                }
                $this->state['articles'][$aid] = $art;
                $this->journalArticles[$journal][$aid] = true;
            }
        }
    }

    public function shardPath(string $journal): string
    {
        $safe = preg_replace('~[^0-9A-Za-z._-]+~', '_', $journal);
        if ($safe === '') {
            $safe = 'unknown';
        }
        return $this->articleDir . '/' . $safe . '-' . substr(sha1($journal), 0, 10) . '.json';
    }

    public function markArticleJournalDirty(string $journal): void
    {
        if ($journal === '') {
            $journal = 'unknown';
        }
        $this->dirtyArticleJournals[$journal] = true;
    }

    public function markArticleDirty(int $aid): void
    {
        $journal = (string) ($this->state['articles'][$aid]['journal'] ?? 'unknown');
        $this->markArticleJournalDirty($journal);
    }
}

function ojsDefaults(): array
{
    return [
        'command' => 'crawl',
        'host' => null,
        'out' => null,
        'state' => null,
        'journal' => [],
        'article' => [],
        'delay' => 1.5,
        'probe-delay' => 0.6,
        'jitter' => 0.3,
        'timeout' => 60,
        'retries' => 3,
        'limit' => 0,
        'max-articles' => 0,
        'max-journals' => 0,
        'supp-radius' => 120,
        'estimate-radius' => 300,
        'max-probes' => 400,
        'cold-probes' => 120,
        'journal-fail-limit' => 3,
        'revisions' => '1-4',
        'harvest' => true,
        'download' => true,
        'refresh' => false,
        'force' => false,
        'retry-failed' => false,
        'dry-run' => false,
        'list' => false,
        'verbose' => false,
        'quiet' => false,
        'save-html' => false,
        'include-supp' => false,
        'no-guess' => false,
        'from' => null,
        'max-journal-id' => 500,
        'user-agent' => OJS_USER_AGENT,
        'state-save-every' => 20,
    ];
}

function ojsParseArgs(array $argv): array
{
    $opts = ojsDefaults();
    $positionals = [];
    $boolKeys = [
        'refresh', 'force', 'retry-failed', 'dry-run', 'list', 'verbose', 'quiet',
        'save-html', 'include-supp', 'no-guess',
    ];
    $knownCommands = ['crawl', 'harvest', 'download', 'journals', 'stats'];

    for ($i = 1; $i < count($argv); $i++) {
        $arg = $argv[$i];
        if ($arg === '-h' || $arg === '--help') {
            $opts['help'] = true;
            continue;
        }
        if ($arg === '--no-harvest') {
            $opts['harvest'] = false;
            continue;
        }
        if ($arg === '--no-download') {
            $opts['download'] = false;
            continue;
        }
        if ($arg === '--harvest-only') {
            $opts['download'] = false;
            continue;
        }
        if ($arg === '--download-only') {
            $opts['harvest'] = false;
            continue;
        }
        if (str_starts_with($arg, '--')) {
            $eq = strpos($arg, '=');
            if ($eq !== false) {
                $key = substr($arg, 2, $eq - 2);
                $value = substr($arg, $eq + 1);
            } else {
                $key = substr($arg, 2);
                $value = null;
            }
            $key = str_replace('_', '-', $key);

            if (in_array($key, $boolKeys, true)) {
                $opts[$key] = true;
                continue;
            }
            if ($value === null) {
                if ($i + 1 < count($argv) && !str_starts_with($argv[$i + 1], '-')) {
                    $value = $argv[++$i];
                } else {
                    $value = '';
                }
            }

            if ($key === 'journal') {
                $opts['journal'][] = $value;
            } elseif ($key === 'article') {
                $opts['article'][] = (string) (int) $value;
            } elseif (array_key_exists($key, $opts) || $key === 'help') {
                $opts[$key] = $value;
            } else {
                fwrite(STDERR, "Warning: unknown option --$key\n");
            }
            continue;
        }

        if (in_array($arg, $knownCommands, true) && empty($positionals)) {
            $opts['command'] = $arg;
        } else {
            $positionals[] = $arg;
        }
    }

    if (!empty($positionals) && $opts['command'] === 'crawl') {
        $opts['command'] = $positionals[0];
    }

    foreach (['delay', 'probe-delay', 'jitter', 'timeout', 'max-journal-id'] as $name) {
        $opts[$name] = (float) $opts[$name];
    }
    foreach (['retries', 'limit', 'max-articles', 'max-journals', 'supp-radius', 'estimate-radius', 'max-probes', 'cold-probes', 'journal-fail-limit', 'state-save-every'] as $name) {
        $opts[$name] = (int) $opts[$name];
    }
    $opts['delay'] = max(0.0, $opts['delay']);
    $opts['probe-delay'] = max(0.0, $opts['probe-delay']);
    $opts['jitter'] = max(0.0, min(1.0, $opts['jitter']));
    $opts['supp-radius'] = max(0, $opts['supp-radius']);
    $opts['estimate-radius'] = max(0, $opts['estimate-radius']);
    $opts['max-probes'] = max(0, $opts['max-probes']);
    $opts['cold-probes'] = max(0, $opts['cold-probes']);
    $opts['journal-fail-limit'] = max(0, $opts['journal-fail-limit']);

    return $opts;
}

function ojsPrintHelp(): void
{
    echo <<<'TXT'
ojs.php - download PDFs from an OJS host whose /files/ directory is exposed

Usage:
  php ojs.php [command] [options]

Commands:
  crawl       Harvest OAI metadata and download PDFs (default)
  harvest     Harvest article metadata only
  download    Process already harvested articles
  journals    Discover/print the OAI journal sets
  stats       Show state statistics

Options:
  --host=HOST              OJS host
  --out=DIR                Output directory (default: downloads/<host>)
  --state=FILE             State file (default: OUT/.ojs-state.json)
  --journal=PATH           Only this journal path; may be repeated
  --article=ID             Only this article ID; may be repeated
  --from=YYYY-MM-DD        Initial OAI harvesting start date
  --refresh                Re-harvest journals from the beginning
  --force                  Re-check articles even when state says they are done
  --retry-failed           Retry previously failed/restricted articles sooner

  --delay=SECONDS          Delay after pages/OAI/downloads (default: 1.5)
  --probe-delay=SECONDS    Delay after small /files/ probes (default: 0.6)
  --jitter=FRACTION        Random extra delay, 0..1 (default: 0.3)
  --timeout=SECONDS        HTTP timeout (default: 60)
  --retries=N              Retries for transient HTTP errors (default: 3)
  --limit=N                Stop after N successful downloads (0 = no limit)
  --max-articles=N         Stop after N article attempts (0 = no limit)
  --max-journals=N         Stop after N journals in this run
  --state-save-every=N     Save state after N articles (default: 20)

  --supp-radius=N          File IDs before/after supplementary anchors (default: 120)
  --estimate-radius=N      File IDs around an interpolated estimate (default: 300)
  --max-probes=N           Maximum direct-file probes per article (default: 400)
  --cold-probes=N          Probes for journals with no success yet (default: 120)
  --journal-fail-limit=N   Disable guessing in a journal after N failures with no
                           success (default: 3; use --retry-failed to override)
  --revisions=LIST         Revisions to try, e.g. 1-4 or 1,2,3 (default: 1-4)
  --max-journal-id=N       Highest numeric journal ID for fallback discovery (default: 500)

  --dry-run                Do not download or write PDFs; still harvest metadata
  --list                   Show pending work, do not harvest/download
  --verbose                Print each article and probe result
  --quiet                  Only warnings/errors
  --save-html              Save the article HTML page next to the PDF
  --include-supp           Download directly linked supplementary PDFs too
  --no-guess               Skip direct /files/ file-ID guessing (OA/direct links only)

  -h, --help               Show this help

Output:
  OUT/<journal>/<articleId> <title>.pdf
  OUT/<journal>/<articleId> <title>.txt.gz       gzipped metadata (text + JSON)
  OUT/.ojs-state.json                             small resumable state (journals/OAI tokens)
  OUT/.ojs-articles/<journal>-<hash>.json         per-journal article metadata shards
  OUT/.cache/                                     small cached OAI/MARC responses

How file IDs are found:
  1. Direct /files/... links on the article page are used as-is.
  2. Open-access download/galley URLs are tried; Content-Disposition gives the
     exact generated filename when the article is not login-protected.
  3. OAI-MARCXML 787 relations provide supplementary file IDs.  The public PDF
     is usually created just before those IDs, so the script searches around
     them first.
  4. If an article has no supplementary anchor, file IDs are interpolated from
     previously discovered PDFs (by article ID, galley ID and publication date).
     The resulting search is cached in the state file, so later runs continue
     where the previous one stopped.

TXT;
}

function ojsNormalizeHost(string $host): string
{
    $host = trim($host);
    if (str_contains($host, '://')) {
        $host = (string) parse_url($host, PHP_URL_HOST);
    }
    $host = rtrim($host, '/');
    if ($host === '') {
        throw new InvalidArgumentException('Empty host');
    }
    return $host;
}

function ojsJson(mixed $value): string
{
    $json = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        throw new RuntimeException('Cannot encode JSON: ' . json_last_error_msg());
    }
    return $json;
}

function ojsEmptyState(string $host): array
{
    return [
        'version' => 1,
        'host' => $host,
        'createdAt' => date('c'),
        'updatedAt' => date('c'),
        'journals' => [],
        'articles' => [],
        'hostState' => [
            'nextAllowedAt' => 0,
            'failures' => 0,
        ],
        'journalsDiscoveredAt' => null,
        'maxJournalId' => 0,
        'lastRun' => null,
    ];
}

function ojsLoadState(string $path, string $host): array
{
    if (!is_file($path)) {
        return ojsEmptyState($host);
    }

    $data = json_decode((string) file_get_contents($path), true);
    if (!is_array($data)) {
        fwrite(STDERR, "Warning: cannot parse state file $path; starting with an empty state.\n");
        return ojsEmptyState($host);
    }

    $data += ojsEmptyState($host);
    foreach (['journals', 'articles'] as $key) {
        if (!is_array($data[$key])) {
            $data[$key] = [];
        }
    }
    if (!is_array($data['hostState'] ?? null)) {
        $data['hostState'] = ['nextAllowedAt' => 0, 'failures' => 0];
    }
    if (!empty($data['host']) && $data['host'] !== $host) {
        fwrite(STDERR, "Warning: state file belongs to {$data['host']}, continuing with $host.\n");
    }
    $data['host'] = $host;
    return $data;
}

function ojsWriteJsonAtomic(string $path, array $data, bool $pretty = false): bool
{
    $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
    if ($pretty) {
        $flags |= JSON_PRETTY_PRINT;
    }
    $json = json_encode($data, $flags);
    if ($json === false) {
        fwrite(STDERR, "Cannot encode JSON for $path: " . json_last_error_msg() . "\n");
        return false;
    }
    $tmp = $path . '.tmp.' . getmypid();
    if (file_put_contents($tmp, $json) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    @chmod($path, 0644);
    return true;
}

function ojsWriteMainState(OjsContext $ctx): bool
{
    $main = $ctx->state;
    if ($ctx->articlesSharded) {
        unset($main['articles']);
        $main['articles_sharded'] = true;
    }
    $main['updatedAt'] = date('c');
    return ojsWriteJsonAtomic($ctx->statePath, $main, true);
}

function ojsWriteArticleShards(OjsContext $ctx, array $journals): bool
{
    $ok = true;
    foreach ($journals as $journal) {
        $journal = (string) $journal;
        $articles = [];
        foreach (array_keys($ctx->journalArticles[$journal] ?? []) as $aid) {
            if (isset($ctx->state['articles'][$aid])) {
                $articles[$aid] = $ctx->state['articles'][$aid];
            }
        }
        $data = [
            'journal' => $journal,
            'updatedAt' => date('c'),
            'articles' => $articles,
        ];
        if (!ojsWriteJsonAtomic($ctx->shardPath($journal), $data, false)) {
            fwrite(STDERR, "Cannot write article shard for journal $journal\n");
            $ok = false;
            continue;
        }
        unset($ctx->dirtyArticleJournals[$journal]);
    }
    return $ok;
}

function ojsSaveState(OjsContext $ctx, bool $force = false): void
{
    $now = microtime(true);
    if (!$force && $now - $ctx->lastSave < 10.0 && $ctx->articlesSinceSave < (int) $ctx->opts['state-save-every']) {
        return;
    }

    if (!$ctx->articlesSharded) {
        // Legacy single-file state.  ojsMigrateStateToShards() normally runs
        // before any command, but keep this fallback for safety.
        $ctx->state['updatedAt'] = date('c');
        $tmp = $ctx->statePath . '.tmp.' . getmypid();
        $json = ojsJson($ctx->state);
        if (file_put_contents($tmp, $json) === false || !rename($tmp, $ctx->statePath)) {
            @unlink($tmp);
            fwrite(STDERR, "Cannot write state file: {$ctx->statePath}\n");
            return;
        }
    } else {
        // Write changed article shards first, then the small main state.  That
        // way a crash cannot advance OAI tokens past records that were not
        // persisted in a shard.
        $shardsOk = true;
        if (!empty($ctx->dirtyArticleJournals)) {
            $shardsOk = ojsWriteArticleShards($ctx, array_keys($ctx->dirtyArticleJournals));
        }
        if ($shardsOk) {
            if (!ojsWriteMainState($ctx)) {
                fwrite(STDERR, "Cannot write state file: {$ctx->statePath}\n");
            }
        }
    }

    $ctx->lastSave = $now;
    $ctx->articlesSinceSave = 0;
}

function ojsCompactArticle(array $art): array
{
    // Only keep fields used for downloading, searching, and the metadata
    // sidecar.  Relation URLs are consumed when the record is merged, and
    // abstracts/identifiers/types made the old single JSON state enormous.
    $keep = [
        'aid', 'journal', 'journal_id', 'journal_title', 'oai_identifier',
        'datestamp', 'titles', 'authors', 'dates', 'doi', 'sources',
        'languages', 'rights', 'supp_ids', 'galley_ids', 'direct_files',
        'pdf_urls', 'pdf', 'other_files', 'marc_file_ids', 'galley_file_ids',
        'pdfGalleyId', 'galleyProbed', 'search', 'oa_tried', 'pageFetched',
        'pageFetchedAt', 'pageStatus', 'last_error', 'last_error_at', 'updatedAt',
    ];
    $out = [];
    foreach ($keep as $key) {
        if (array_key_exists($key, $art)) {
            $out[$key] = $art[$key];
        }
    }
    if (isset($out['titles']) && is_array($out['titles'])) {
        $out['titles'] = array_slice(array_values(array_unique($out['titles'])), 0, 3);
    }
    if (isset($out['sources']) && is_array($out['sources'])) {
        $out['sources'] = array_slice(array_values(array_unique($out['sources'])), 0, 2);
    }
    if (isset($out['rights']) && is_array($out['rights'])) {
        $out['rights'] = array_slice(array_values(array_unique($out['rights'])), 0, 2);
    }
    if (isset($out['authors']) && is_array($out['authors'])) {
        $out['authors'] = array_values(array_unique($out['authors']));
    }
    return $out;
}

function ojsMigrateStateToShards(OjsContext $ctx): void
{
    if ($ctx->articlesSharded) {
        return;
    }
    $count = count($ctx->state['articles']);
    ojsLog($ctx, "Migrating $count article records to per-journal state shards...");

    foreach ($ctx->state['articles'] as $aid => &$art) {
        if (!is_array($art)) {
            unset($ctx->state['articles'][$aid]);
            continue;
        }
        $art['aid'] = (int) $aid;
        if (empty($art['journal'])) {
            $art['journal'] = 'unknown';
        }
        $art = ojsCompactArticle($art);
    }
    unset($art);

    $ctx->indexArticles();
    $journals = array_keys($ctx->journalArticles);
    $ctx->dirtyArticleJournals = array_fill_keys($journals, true);

    // Write the shards first.  Only after they are all on disk do we mark the
    // main state as sharded and remove the articles from it.
    if (!ojsWriteArticleShards($ctx, $journals) || !empty($ctx->dirtyArticleJournals)) {
        ojsLog($ctx, 'Shard migration incomplete; keeping the legacy state file for now.', 'error');
        return;
    }

    $ctx->articlesSharded = true;
    if (!ojsWriteMainState($ctx)) {
        $ctx->articlesSharded = false;
        ojsLog($ctx, 'Cannot write migrated main state file.', 'error');
        return;
    }
    ojsLog($ctx, "Migrated $count records into " . count($journals) . ' journal shard(s).');
}

function ojsAcquireLock(OjsContext $ctx)
{
    $handle = fopen($ctx->lockPath, 'c');
    if ($handle === false) {
        return false;
    }
    if (!flock($handle, LOCK_EX | LOCK_NB)) {
        fclose($handle);
        return false;
    }
    return $handle;
}

function ojsLog(OjsContext $ctx, string $message, string $level = 'info'): void
{
    if ($level === 'info' && $ctx->opts['quiet']) {
        return;
    }
    if ($level === 'debug' && !$ctx->opts['verbose']) {
        return;
    }
    $prefix = match ($level) {
        'warn' => 'warning: ',
        'error' => 'error: ',
        'debug' => 'debug: ',
        default => '',
    };
    fwrite($level === 'error' ? STDERR : STDOUT, $prefix . $message . "\n");
}

function ojsResolveUrl(string $base, string $location): string
{
    if (preg_match('~^https?://~i', $location)) {
        return $location;
    }
    $parts = parse_url($base);
    if ($parts === false) {
        return $location;
    }
    $scheme = $parts['scheme'] ?? 'https';
    $host = $parts['host'] ?? '';
    $port = isset($parts['port']) ? ':' . $parts['port'] : '';
    if (str_starts_with($location, '//')) {
        return $scheme . ':' . $location;
    }
    if (str_starts_with($location, '/')) {
        return $scheme . '://' . $host . $port . $location;
    }
    $path = $parts['path'] ?? '/';
    $dir = substr($path, 0, (int) strrpos($path, '/') + 1);
    return $scheme . '://' . $host . $port . $dir . $location;
}

function ojsIsLoginUrl(string $url): bool
{
    $path = (string) parse_url($url, PHP_URL_PATH);
    return (bool) preg_match('~/(login|purchase|subscribe|payment)(/|$|\?)~i', $path);
}

function ojsThrottleBefore(OjsContext $ctx): void
{
    $next = (float) ($ctx->state['hostState']['nextAllowedAt'] ?? 0);
    $now = microtime(true);
    if ($next > $now) {
        usleep((int) (($next - $now) * 1000000));
    }
}

function ojsThrottleAfter(OjsContext $ctx, bool $probe): void
{
    $delay = $probe ? (float) $ctx->opts['probe-delay'] : (float) $ctx->opts['delay'];
    $jitter = $delay * (float) $ctx->opts['jitter'] * (mt_rand() / mt_getrandmax());
    $ctx->state['hostState']['nextAllowedAt'] = microtime(true) + $delay + $jitter;
}

/**
 * Small HTTP client with manual redirects, throttling and HEAD support.
 *
 * The helpers in booktools.php are convenient, but httpGet() does not follow
 * redirects and always downloads the body.  OJS login redirects are important
 * here, so this function keeps them visible instead of following them.
 */
function ojsFetch(OjsContext $ctx, string $url, array $options = []): array
{
    $method = strtoupper($options['method'] ?? 'GET');
    $probe = (bool) ($options['probe'] ?? ($method === 'HEAD'));
    $retries = (int) ($options['retries'] ?? $ctx->opts['retries']);
    $maxRedirects = (int) ($options['max-redirects'] ?? 8);
    $timeout = (int) ($options['timeout'] ?? $ctx->opts['timeout']);
    $attempt = 0;
    $redirects = [];
    $current = $url;

    while (true) {
        ojsThrottleBefore($ctx);

        $headers = [];
        $ch = curl_init($current);
        $requestHeaders = [
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,application/pdf;q=0.9,*/*;q=0.8',
            'Accept-Language: en-US,en;q=0.9,ru;q=0.7',
        ];
        if (!empty($options['referer'])) {
            $requestHeaders[] = 'Referer: ' . $options['referer'];
        }
        if (!empty($options['headers'])) {
            $requestHeaders = array_merge($requestHeaders, $options['headers']);
        }

        curl_setopt_array($ch, [
            CURLOPT_URL => $current,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_CONNECTTIMEOUT => min(15, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_LOW_SPEED_LIMIT => 10,
            CURLOPT_LOW_SPEED_TIME => max(30, $timeout),
            CURLOPT_ENCODING => '',
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_USERAGENT => $options['user-agent'] ?? $ctx->opts['user-agent'],
            CURLOPT_HTTPHEADER => $requestHeaders,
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
        if ($method === 'HEAD') {
            curl_setopt($ch, CURLOPT_NOBODY, true);
        }

        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $contentType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $effective = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);

        $ctx->requests++;
        if ($body === false) {
            $body = '';
        }
        if ($effective !== '') {
            $current = $effective;
        }

        ojsThrottleAfter($ctx, $probe);

        if ($errno !== 0) {
            if ($attempt < $retries) {
                $attempt++;
                continue;
            }
            return [
                'url' => $current,
                'status' => 0,
                'headers' => $headers,
                'body' => '',
                'content_type' => $contentType,
                'redirects' => $redirects,
                'restricted' => false,
                'error' => "$error ($errno)",
            ];
        }

        $location = $headers['location'] ?? null;
        if ($status >= 300 && $status < 400 && $location !== null) {
            $next = ojsResolveUrl($current, $location);
            if (ojsIsLoginUrl($next)) {
                return [
                    'url' => $next,
                    'status' => $status,
                    'headers' => $headers,
                    'body' => '',
                    'content_type' => $contentType,
                    'redirects' => $redirects,
                    'restricted' => true,
                    'error' => null,
                ];
            }
            if (count($redirects) < $maxRedirects) {
                $redirects[] = ['from' => $current, 'to' => $next, 'status' => $status];
                $current = $next;
                continue;
            }
            return [
                'url' => $current,
                'status' => $status,
                'headers' => $headers,
                'body' => '',
                'content_type' => $contentType,
                'redirects' => $redirects,
                'restricted' => false,
                'error' => 'too many redirects',
            ];
        }

        $retryable = in_array($status, [429, 500, 502, 503, 504], true);
        if ($retryable && $attempt < $retries) {
            $retryAfter = isset($headers['retry-after']) ? (int) $headers['retry-after'] : 0;
            $wait = max($retryAfter, min(60, 5 * (2 ** min(4, $attempt))));
            $ctx->state['hostState']['nextAllowedAt'] = microtime(true) + $wait;
            $attempt++;
            continue;
        }

        return [
            'url' => $current,
            'status' => $status,
            'headers' => $headers,
            'body' => (string) $body,
            'content_type' => $contentType,
            'redirects' => $redirects,
            'restricted' => false,
            'error' => null,
        ];
    }
}

function ojsLoadXml(string $xml): ?DOMDocument
{
    // OAI records on some OJS sites contain stray NUL/control bytes in
    // abstracts.  DOMDocument refuses those, so remove them before parsing.
    $xml = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $xml);
    if ($xml === null || trim($xml) === '') {
        return null;
    }
    $doc = new DOMDocument();
    $old = libxml_use_internal_errors(true);
    $ok = $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    libxml_use_internal_errors($old);
    return $ok ? $doc : null;
}

function ojsXPath(DOMDocument $doc): DOMXPath
{
    $xpath = new DOMXPath($doc);
    $xpath->registerNamespace('o', 'http://www.openarchives.org/OAI/2.0/');
    $xpath->registerNamespace('dc', 'http://purl.org/dc/elements/1.1/');
    $xpath->registerNamespace('oai_dc', 'http://www.openarchives.org/OAI/2.0/oai_dc/');
    return $xpath;
}

function ojsOaiUrl(OjsContext $ctx, array $params): string
{
    return $ctx->base . '/index/oai?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

function ojsFetchOai(OjsContext $ctx, array $params): array
{
    $url = ojsOaiUrl($ctx, $params);
    $response = ojsFetch($ctx, $url, [
        'headers' => ['Accept: application/xml,text/xml;q=0.9,*/*;q=0.5'],
    ]);
    if ($response['status'] !== 200) {
        throw new RuntimeException("OAI request failed: HTTP {$response['status']} $url");
    }
    $doc = ojsLoadXml($response['body']);
    if ($doc === null) {
        throw new RuntimeException("Cannot parse OAI XML from $url");
    }
    $xpath = ojsXPath($doc);
    $errorNode = $xpath->query('//o:error')->item(0);
    if ($errorNode !== null) {
        $code = $errorNode->getAttribute('code') ?: 'unknown';
        return ['error' => $code, 'message' => trim($errorNode->textContent), 'doc' => $doc, 'xpath' => $xpath];
    }
    return ['error' => null, 'doc' => $doc, 'xpath' => $xpath];
}

function ojsOaiToken(DOMXPath $xpath): array
{
    $node = $xpath->query('//o:resumptionToken')->item(0);
    if ($node === null) {
        return ['token' => null, 'expires' => null, 'size' => null, 'cursor' => null];
    }
    $token = trim($node->textContent);
    return [
        'token' => $token === '' ? null : $token,
        'expires' => $node->getAttribute('expirationDate') ?: null,
        'size' => $node->getAttribute('completeListSize') ?: null,
        'cursor' => $node->getAttribute('cursor') ?: null,
    ];
}

function ojsDiscoverJournalsFromIndex(OjsContext $ctx): int
{
    $blacklist = array_flip([
        'index', 'login', 'logout', 'search', 'about', 'announcement', 'gateway',
        'lib', 'styles', 'plugins', 'public', 'files', 'api', 'oai', 'user',
        'notification', 'issue', 'article', 'rt', 'workflow', 'management',
        'author', 'reviewer', 'payment', 'feed', 'help', 'site', 'donate',
        'register', 'profile', 'subscriptions', 'cart', 'checkout', 'secure',
    ]);

    $baseUrl = $ctx->base . '/index/index';
    $queue = [1];
    $seenPages = [];
    $maxPage = 1;
    $found = 0;

    while (!empty($queue) && count($seenPages) < 200) {
        $page = (int) array_shift($queue);
        if ($page < 1 || isset($seenPages[$page])) {
            continue;
        }
        $seenPages[$page] = true;
        $url = $baseUrl . ($page > 1 ? '?journalsPage=' . $page : '');
        try {
            $response = ojsFetch($ctx, $url);
        } catch (Throwable $e) {
            ojsLog($ctx, 'Journal index discovery: ' . $e->getMessage(), 'debug');
            continue;
        }
        if ($response['status'] !== 200 || $response['body'] === '') {
            continue;
        }
        $html = $response['body'];

        if (preg_match_all('~journalsPage=(\d+)~i', $html, $m)) {
            foreach ($m[1] as $p) {
                $maxPage = max($maxPage, (int) $p);
            }
        }
        for ($p = 2; $p <= $maxPage; $p++) {
            if (!isset($seenPages[$p]) && !in_array($p, $queue, true)) {
                $queue[] = $p;
            }
        }

        if (preg_match_all('~<a\b[^>]*href\s*=\s*["\']([^"\']+)["\'][^>]*>(.*?)</a>~is', $html, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $href = html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5);
                $absolute = ojsResolveUrl($ctx->base . '/index/index', $href);
                $path = trim((string) parse_url($absolute, PHP_URL_PATH), '/');
                if ($path === '' || str_contains($path, '/')) {
                    continue;
                }
                $path = rawurldecode($path);
                if (isset($blacklist[strtolower($path)])) {
                    continue;
                }
                if (!preg_match('~^[0-9A-Za-z][0-9A-Za-z._-]*$~', $path)) {
                    continue;
                }
                if (preg_match('~\.(css|js|png|jpe?g|gif|ico|xml|pdf|html?)$~i', $path)) {
                    continue;
                }
                $name = trim(html_entity_decode(strip_tags($match[2]), ENT_QUOTES | ENT_HTML5));
                $name = preg_replace('~\s+~u', ' ', $name);
                if (!isset($ctx->state['journals'][$path])) {
                    $ctx->state['journals'][$path] = [];
                }
                $found++;
                if ($name !== '') {
                    $ctx->state['journals'][$path]['name'] = $name;
                }
                $ctx->state['journals'][$path]['discoveredAt'] = date('c');
            }
        }

        ojsLog($ctx, sprintf(
            'Journal index page %d/%d: %d journals so far',
            $page,
            max($maxPage, $page),
            count($ctx->state['journals'])
        ));
        ojsSaveState($ctx, true);
    }

    return $found;
}

function ojsDiscoverJournals(OjsContext $ctx): void
{
    $foundInIndex = ojsDiscoverJournalsFromIndex($ctx);
    if ($foundInIndex > 0) {
        $ctx->state['journalsDiscoveredAt'] = date('c');
        $ctx->state['sets_token'] = null;
        $ctx->state['sets_token_expires'] = null;
        ojsSaveState($ctx, true);
        ojsLog($ctx, 'Discovered ' . count($ctx->state['journals']) . ' journal set(s) from the journal index.');
        return;
    }

    ojsLog($ctx, 'Falling back to OAI ListSets for journal discovery...');
    $refresh = (bool) $ctx->opts['refresh'];
    $tokenExpires = (int) ($ctx->state['sets_token_expires'] ?? 0);
    if (!$refresh && !empty($ctx->state['sets_token']) && $tokenExpires > time()) {
        $params = ['verb' => 'ListSets', 'resumptionToken' => $ctx->state['sets_token']];
        ojsLog($ctx, 'Resuming OAI ListSets discovery');
    } else {
        $params = ['verb' => 'ListSets'];
        $ctx->state['sets_token'] = null;
        $ctx->state['sets_token_expires'] = null;
    }
    $saw = 0;
    $pages = 0;

    while (true) {
        $pages++;
        try {
            $result = ojsFetchOai($ctx, $params);
        } catch (Throwable $e) {
            ojsLog($ctx, $e->getMessage(), 'error');
            return;
        }
        if ($result['error'] !== null) {
            ojsLog($ctx, "OAI ListSets error: {$result['error']} {$result['message']}", 'error');
            return;
        }

        $xpath = $result['xpath'];
        foreach ($xpath->query('//o:ListSets/o:set') as $set) {
            $spec = trim($xpath->query('./o:setSpec', $set)->item(0)?->textContent ?? '');
            $name = trim($xpath->query('./o:setName', $set)->item(0)?->textContent ?? '');
            if ($spec === '') {
                continue;
            }
            // Section/issue sets have a colon.  Journal sets do not.
            if (str_contains($spec, ':')) {
                continue;
            }
            if (!isset($ctx->state['journals'][$spec])) {
                $ctx->state['journals'][$spec] = [];
            }
            $ctx->state['journals'][$spec]['name'] = $name ?: ($ctx->state['journals'][$spec]['name'] ?? $spec);
            $ctx->state['journals'][$spec]['discoveredAt'] = date('c');
            $saw++;
        }

        $token = ojsOaiToken($xpath);
        if (!empty($token['token'])) {
            $ctx->state['sets_token'] = $token['token'];
            $ctx->state['sets_token_expires'] = $token['expires'] ? strtotime($token['expires']) : time() + 3600;
            $ctx->state['sets_cursor'] = $token['cursor'];
            $ctx->state['sets_size'] = $token['size'];
            ojsLog($ctx, sprintf(
                'ListSets page %d: cursor %s / %s, %d journals so far',
                $pages,
                $token['cursor'] ?? '?',
                $token['size'] ?? '?',
                count($ctx->state['journals'])
            ));
            ojsSaveState($ctx, true);
            $params = ['verb' => 'ListSets', 'resumptionToken' => $token['token']];
            continue;
        }

        $ctx->state['sets_token'] = null;
        $ctx->state['sets_token_expires'] = null;
        break;
    }

    $ctx->state['journalsDiscoveredAt'] = date('c');
    ojsSaveState($ctx, true);
    ojsLog($ctx, 'Discovered ' . count($ctx->state['journals']) . " journal set(s), $saw set entries in this run.");
}

function ojsDcValues(DOMXPath $xpath, DOMNode $meta, string $name): array
{
    $values = [];
    foreach ($xpath->query('.//*[local-name()="' . $name . '"]', $meta) as $node) {
        $text = trim($node->textContent);
        if ($text !== '') {
            $values[] = $text;
        }
    }
    return $values;
}

function ojsParseFileName(string $name): ?array
{
    $name = rawurldecode(basename(trim($name, " \t\n\r\0\x0B\"'")));
    if (!preg_match('~^(\d+)-(\d+)-(\d+)-(SM|RV|ED|CE|LE|SP|PB|NT|AT)\.([A-Za-z0-9]+)$~i', $name, $m)) {
        return null;
    }
    return [
        'article_id' => (int) $m[1],
        'file_id' => (int) $m[2],
        'revision' => (int) $m[3],
        'stage' => strtoupper($m[4]),
        'extension' => strtolower($m[5]),
        'filename' => $name,
    ];
}

function ojsParseFileUrl(string $url): ?array
{
    $path = (string) parse_url($url, PHP_URL_PATH);
    if ($path === '' || !preg_match('~/files/journals/(\d+)/articles/(\d+)/~', $path, $m)) {
        return null;
    }
    $info = ojsParseFileName($path);
    if ($info === null) {
        return null;
    }
    $info['journal_id'] = (int) $m[1];
    $info['url'] = $url;
    return $info;
}

function ojsRecordFromNode(DOMXPath $xpath, DOMNode $record): ?array
{
    $header = $xpath->query('./o:header', $record)->item(0);
    $metadata = $xpath->query('./o:metadata/*[local-name()="dc"]', $record)->item(0);
    if ($header === null || $metadata === null) {
        return null;
    }

    $identifier = trim($xpath->query('./o:identifier', $header)->item(0)?->textContent ?? '');
    if (!preg_match('~[:/]article/(\d+)$~', $identifier, $m)) {
        return null;
    }
    $aid = (int) $m[1];

    $setSpecs = [];
    foreach ($xpath->query('./o:setSpec', $header) as $node) {
        $spec = trim($node->textContent);
        if ($spec !== '') {
            $setSpecs[] = $spec;
        }
    }
    $journal = '';
    if (!empty($setSpecs)) {
        $journal = explode(':', $setSpecs[0], 2)[0];
    }

    $data = [
        'aid' => $aid,
        'oai_identifier' => $identifier,
        'datestamp' => trim($xpath->query('./o:datestamp', $header)->item(0)?->textContent ?? ''),
        'set_specs' => $setSpecs,
        'journal' => $journal,
        'titles' => ojsDcValues($xpath, $metadata, 'title'),
        'authors' => ojsDcValues($xpath, $metadata, 'creator'),
        'subjects' => [],
        'descriptions' => ojsDcValues($xpath, $metadata, 'description'),
        'publishers' => array_slice(ojsDcValues($xpath, $metadata, 'publisher'), 0, 1),
        'dates' => ojsDcValues($xpath, $metadata, 'date'),
        'types' => array_slice(ojsDcValues($xpath, $metadata, 'type'), 0, 3),
        'identifiers' => ojsDcValues($xpath, $metadata, 'identifier'),
        'sources' => ojsDcValues($xpath, $metadata, 'source'),
        'languages' => ojsDcValues($xpath, $metadata, 'language'),
        'rights' => ojsDcValues($xpath, $metadata, 'rights'),
        'relations' => ojsDcValues($xpath, $metadata, 'relation'),
    ];

    // Abstracts can be very long.  The state file has to hold every harvested
    // article, so keep only one truncated abstract for the metadata sidecar.
    if (!empty($data['descriptions'])) {
        $data['descriptions'] = [mb_substr($data['descriptions'][0], 0, 2000)];
    }

    $rels = array_merge($data['identifiers'], $data['relations']);
    $doi = null;
    foreach ($data['identifiers'] as $value) {
        $doi = cleanDoi($value);
        if ($doi !== null) {
            break;
        }
    }
    if ($doi === null) {
        foreach ($data['relations'] as $value) {
            $doi = cleanDoi($value);
            if ($doi !== null) {
                break;
            }
        }
    }
    $data['doi'] = $doi;

    $supp = [];
    $galleys = [];
    $direct = [];
    foreach ($rels as $relation) {
        if (preg_match('~/article/downloadSuppFile/(\d+)/(\d+)~', $relation, $sm)) {
            $supp[(int) $sm[2]] = $relation;
        }
        if (preg_match('~/article/view/(\d+)/(\d+)~', $relation, $gm)) {
            $galleys[(int) $gm[2]] = $relation;
        }
        $fileInfo = ojsParseFileUrl($relation);
        if ($fileInfo !== null && $fileInfo['article_id'] === $aid) {
            $direct[$fileInfo['file_id']] = $fileInfo;
        }
    }
    $data['supp_ids'] = $supp;
    $data['galley_ids'] = $galleys;
    $data['direct_files'] = $direct;
    $data['titles'] = array_values(array_unique($data['titles']));
    $data['authors'] = array_values(array_unique($data['authors']));
    $data['relations'] = array_values(array_unique($data['relations']));
    $data['identifiers'] = array_values(array_unique($data['identifiers']));

    return $data;
}

function ojsMergeArticle(OjsContext $ctx, array $record): void
{
    $aid = (int) $record['aid'];
    $existing = $ctx->state['articles'][$aid] ?? [];
    $oldJournal = (string) ($existing['journal'] ?? '');

    $merged = array_merge($existing, $record);
    foreach (['titles', 'authors', 'dates', 'sources', 'languages', 'rights'] as $key) {
        if (empty($merged[$key]) || !is_array($merged[$key])) {
            $merged[$key] = [];
        }
        if (!empty($existing[$key]) && is_array($existing[$key])) {
            $merged[$key] = array_values(array_unique(array_merge($existing[$key], $merged[$key])));
        }
    }
    foreach (['supp_ids', 'galley_ids', 'direct_files'] as $key) {
        if (empty($merged[$key]) || !is_array($merged[$key])) {
            $merged[$key] = [];
        }
        if (!empty($existing[$key]) && is_array($existing[$key])) {
            $merged[$key] = array_replace($existing[$key], $merged[$key]);
        }
    }
    if (empty($merged['journal']) && !empty($existing['journal'])) {
        $merged['journal'] = $existing['journal'];
    }
    if (empty($merged['oai_identifier']) && !empty($existing['oai_identifier'])) {
        $merged['oai_identifier'] = $existing['oai_identifier'];
    }
    $merged['updatedAt'] = date('c');

    $stored = ojsCompactArticle($merged);
    $newJournal = (string) ($stored['journal'] ?? 'unknown');
    $ctx->state['articles'][$aid] = $stored;
    if ($oldJournal !== '' && $oldJournal !== $newJournal) {
        unset($ctx->journalArticles[$oldJournal][$aid]);
        $ctx->markArticleJournalDirty($oldJournal);
    }
    $ctx->journalArticles[$newJournal][$aid] = true;
    $ctx->markArticleJournalDirty($newJournal);
}

function ojsParseRecordResponse(array $result): array
{
    $records = [];
    $xpath = $result['xpath'];
    foreach ($xpath->query('//o:record') as $record) {
        $parsed = ojsRecordFromNode($xpath, $record);
        if ($parsed !== null) {
            $records[] = $parsed;
        }
    }
    return [
        'records' => $records,
        'token' => ojsOaiToken($xpath),
        'error' => null,
    ];
}

function ojsFetchRecord(OjsContext $ctx, int $aid, ?string $journal = null): ?array
{
    $existing = $ctx->state['articles'][$aid] ?? [];
    $identifier = $existing['oai_identifier'] ?? ('oai:' . $ctx->host . ':article/' . $aid);

    $attempts = $journal ? [$journal, null] : [null];
    foreach ($attempts as $jpath) {
        $params = [
            'verb' => 'GetRecord',
            'identifier' => $identifier,
            'metadataPrefix' => 'oai_dc',
        ];
        try {
            if ($jpath) {
                $url = $ctx->base . '/' . $jpath . '/oai?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
                $response = ojsFetch($ctx, $url);
                if ($response['status'] !== 200) {
                    continue;
                }
                $doc = ojsLoadXml($response['body']);
                if ($doc === null) {
                    continue;
                }
                $xpath = ojsXPath($doc);
                $errorNode = $xpath->query('//o:error')->item(0);
                $result = ['error' => $errorNode?->getAttribute('code'), 'xpath' => $xpath, 'doc' => $doc];
            } else {
                $result = ojsFetchOai($ctx, $params);
            }
        } catch (Throwable $e) {
            ojsLog($ctx, $e->getMessage(), 'debug');
            continue;
        }
        if (($result['error'] ?? null) !== null) {
            continue;
        }
        $parsed = ojsParseRecordResponse($result);
        if (!empty($parsed['records'])) {
            ojsMergeArticle($ctx, $parsed['records'][0]);
            return $ctx->state['articles'][$aid] ?? null;
        }
    }
    return null;
}

function ojsHarvestJournal(OjsContext $ctx, string $path): void
{
    if (!isset($ctx->state['journals'][$path])) {
        $ctx->state['journals'][$path] = [];
    }
    $j = &$ctx->state['journals'][$path];
    $now = time();
    $refresh = (bool) $ctx->opts['refresh'];

    $params = null;
    if (!$refresh && !empty($j['token']) && (int) ($j['token_expires'] ?? 0) > $now) {
        $params = ['verb' => 'ListRecords', 'resumptionToken' => $j['token']];
        ojsLog($ctx, "[$path] resuming OAI harvest");
    } elseif (!$refresh && !empty($j['complete']) && !empty($j['last_datestamp'])) {
        $from = gmdate('Y-m-d', strtotime($j['last_datestamp']) - 86400);
        $params = [
            'verb' => 'ListRecords',
            'metadataPrefix' => 'oai_dc',
            'set' => $path,
            'from' => $from,
        ];
        ojsLog($ctx, "[$path] incremental OAI harvest from $from");
    } else {
        $params = ['verb' => 'ListRecords', 'metadataPrefix' => 'oai_dc', 'set' => $path];
        if (!empty($ctx->opts['from'])) {
            $params['from'] = $ctx->opts['from'];
        }
        $j['complete'] = false;
        $j['token'] = null;
        ojsLog($ctx, "[$path] starting OAI harvest");
    }

    $j['harvest_started'] = $j['harvest_started'] ?? date('c');
    $pages = 0;
    $added = 0;

    while (true) {
        $pages++;
        try {
            $result = ojsFetchOai($ctx, $params);
        } catch (Throwable $e) {
            ojsLog($ctx, "[$path] " . $e->getMessage(), 'error');
            $ctx->stats['errors']++;
            break;
        }

        if (($result['error'] ?? null) !== null) {
            if ($result['error'] === 'noRecordsMatch') {
                $j['complete'] = true;
                $j['completed_at'] = date('c');
                break;
            }
            ojsLog($ctx, "[$path] OAI error: {$result['error']} {$result['message']}", 'warn');
            $ctx->stats['errors']++;
            break;
        }

        $parsed = ojsParseRecordResponse($result);
        foreach ($parsed['records'] as $record) {
            ojsMergeArticle($ctx, $record);
            $added++;
            if (!empty($record['datestamp']) && ($record['datestamp'] > ($j['last_datestamp'] ?? ''))) {
                $j['last_datestamp'] = $record['datestamp'];
            }
        }

        $token = $parsed['token'];
        if (!empty($token['token'])) {
            $j['token'] = $token['token'];
            $j['token_expires'] = $token['expires'] ? strtotime($token['expires']) : time() + 3600;
            $j['cursor'] = $token['cursor'];
            $j['size'] = $token['size'];
        } else {
            $j['token'] = null;
            $j['token_expires'] = null;
            $j['complete'] = true;
            $j['completed_at'] = date('c');
        }

        ojsSaveState($ctx, $pages % 5 === 0);
        ojsLog($ctx, "[$path] harvest page $pages: " . count($parsed['records']) . " records" . (empty($token['token']) ? ' (complete)' : ''), 'debug');

        if (empty($token['token'])) {
            break;
        }
        $params = ['verb' => 'ListRecords', 'resumptionToken' => $token['token']];
    }

    unset($j);
    $ctx->stats['journals']++;
    ojsSaveState($ctx, true);
}

function ojsHarvestAll(OjsContext $ctx): void
{
    if (empty($ctx->state['journals']) || $ctx->opts['refresh'] || empty($ctx->state['journalsDiscoveredAt'])) {
        if (empty($ctx->opts['journal']) || $ctx->opts['refresh']) {
            ojsDiscoverJournals($ctx);
        }
    }

    $paths = array_keys($ctx->state['journals']);
    if (!empty($ctx->opts['journal'])) {
        $wanted = array_map('trim', $ctx->opts['journal']);
        foreach ($wanted as $path) {
            if (!isset($ctx->state['journals'][$path])) {
                $ctx->state['journals'][$path] = ['name' => $path];
            }
        }
        $paths = array_values(array_intersect($paths, $wanted));
        foreach ($wanted as $path) {
            if (!in_array($path, $paths, true)) {
                $paths[] = $path;
            }
        }
    }

    if (empty($paths)) {
        ojsLog($ctx, 'No journals to harvest. Use --journal=PATH or run journals discovery.', 'warn');
        return;
    }

    $done = 0;
    foreach ($paths as $path) {
        if ((int) $ctx->opts['max-journals'] > 0 && $done >= (int) $ctx->opts['max-journals']) {
            break;
        }
        ojsHarvestJournal($ctx, $path);
        $done++;
    }
}

function ojsArticleTitle(array $art): string
{
    foreach ($art['titles'] ?? [] as $title) {
        $title = trim((string) $title);
        if ($title !== '') {
            return $title;
        }
    }
    return 'Article ' . ($art['aid'] ?? '');
}

function ojsArticleAuthors(array $art): string
{
    $authors = $art['authors'] ?? [];
    if (!is_array($authors)) {
        $authors = [$authors];
    }
    return implode('; ', array_filter(array_map('trim', array_map('strval', $authors))));
}

function ojsArticleYear(array $art): ?string
{
    $date = (string) ($art['dates'][0] ?? '');
    if (preg_match('~\b(1[89]\d{2}|20\d{2})\b~', $date, $m)) {
        return $m[1];
    }
    if (!empty($art['datestamp']) && preg_match('~^(1[89]\d{2}|20\d{2})~', $art['datestamp'], $m)) {
        return $m[1];
    }
    return null;
}

function ojsPrimaryPath(OjsContext $ctx, array $art): string
{
    $journal = $art['journal'] ?: 'unknown';
    $journalDir = $ctx->out . '/' . filenameCleanup($journal, '_');

    $base = (int) $art['aid'] . ' ' . ojsArticleTitle($art);
    $base = preg_replace('~\s+~u', ' ', filenameCleanup($base, ' '));
    $base = trim((string) $base, " .\t\n\r\0\x0B");
    if (mb_strlen($base) > 180) {
        $base = rtrim(mb_substr($base, 0, 180), " .");
    }
    // filenames are limited by bytes, not characters; Cyrillic titles can be
    // twice as long as their character count.
    if (strlen($base) > 190) {
        $base = rtrim(mb_strcut($base, 0, 190, 'UTF-8'), " .");
    }
    if ($base === '' || $base === (string) $art['aid']) {
        $base = 'article-' . $art['aid'];
    }
    return $journalDir . '/' . $base . '.pdf';
}

function ojsSupplementPath(OjsContext $ctx, array $art, array $file): string
{
    $primary = ojsPrimaryPath($ctx, $art);
    $base = remove_extension($primary);
    return $base . ' - ' . $file['stage'] . '-' . $file['file_id'] . '.pdf';
}

function ojsWriteFileAtomic(string $path, string $data): bool
{
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
        return false;
    }
    $tmp = $path . '.part.' . getmypid();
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

function ojsSidecarPath(string $pdfPath): string
{
    return replace_extension($pdfPath, 'txt.gz');
}

function ojsBuildMetadata(OjsContext $ctx, array $art, array $file, string $sourceUrl): array
{
    $meta = [
        'title' => ojsArticleTitle($art),
        'titles' => $art['titles'] ?? [],
        'authors' => ojsArticleAuthors($art),
        'journal' => $art['journal'] ?? '',
        'journal_id' => $art['journal_id'] ?? null,
        'article_id' => (int) $art['aid'],
        'doi' => $art['doi'] ?? null,
        'date' => $art['dates'][0] ?? null,
        'year' => ojsArticleYear($art),
        'source' => $art['sources'][0] ?? null,
        'sources' => $art['sources'] ?? [],
        'language' => $art['languages'][0] ?? null,
        'rights' => $art['rights'] ?? [],
        'type' => $art['types'] ?? [],
        'abstract' => $art['descriptions'][0] ?? null,
        'article_url' => $ctx->base . '/' . ($art['journal'] ?? '') . '/article/view/' . $art['aid'],
        'oai_identifier' => $art['oai_identifier'] ?? null,
        'file_id' => $file['file_id'] ?? null,
        'revision' => $file['revision'] ?? null,
        'stage' => $file['stage'] ?? null,
        'extension' => $file['extension'] ?? null,
        'file_url' => $sourceUrl,
        'direct_url' => $file['url'] ?? null,
        'download_source' => $art['pdf']['source'] ?? null,
        'downloaded_at' => date('c'),
        'relations' => $art['relations'] ?? [],
    ];

    if (!empty($meta['source']) && preg_match('~;\s*Vol\.?\s*([^,;]+),\s*No\.?\s*([^\(;]+)(?:\(([12]\d{3})\))?(?:;\s*([^;]+))?~i', $meta['source'], $m)) {
        $meta['volume'] = trim($m[1]);
        $meta['issue'] = trim($m[2]);
        $meta['pages'] = isset($m[4]) ? trim($m[4]) : null;
    }

    return $meta;
}

function ojsMetadataText(array $meta): string
{
    $lines = [];
    $add = function (string $label, mixed $value) use (&$lines): void {
        if ($value === null || $value === false || $value === '') {
            return;
        }
        if (is_array($value)) {
            $value = implode('; ', array_filter(array_map('strval', $value), fn($v) => trim($v) !== ''));
        }
        $value = trim((string) $value);
        if ($value !== '') {
            $lines[] = $label . ': ' . $value;
        }
    };
    $add('Title', $meta['title'] ?? null);
    $add('Authors', $meta['authors'] ?? null);
    $add('Journal', $meta['journal'] ?? null);
    $add('ISSN', $meta['sources'] ?? null);
    $add('Volume', $meta['volume'] ?? null);
    $add('Issue', $meta['issue'] ?? null);
    $add('Pages', $meta['pages'] ?? null);
    $add('Date', $meta['date'] ?? null);
    $add('Year', $meta['year'] ?? null);
    $add('DOI', $meta['doi'] ?? null);
    $add('Language', $meta['language'] ?? null);
    $add('Rights', $meta['rights'] ?? null);
    $add('Article URL', $meta['article_url'] ?? null);
    $add('PDF URL', $meta['file_url'] ?? null);
    $add('OAI identifier', $meta['oai_identifier'] ?? null);
    $add('File ID', $meta['file_id'] ?? null);
    $add('Revision', $meta['revision'] ?? null);
    $add('Stage', $meta['stage'] ?? null);
    $add('Downloaded', $meta['downloaded_at'] ?? null);
    $add('Abstract', $meta['abstract'] ?? null);

    $text = implode("\n", $lines);
    if ($text !== '') {
        $text .= "\n";
    }
    return $text . "\n--- JSON ---\n" . ojsJson($meta);
}

function ojsWriteSidecar(string $pdfPath, array $meta): bool
{
    $gzip = gzencode(ojsMetadataText($meta));
    if ($gzip === false) {
        return false;
    }
    return ojsWriteFileAtomic(ojsSidecarPath($pdfPath), $gzip);
}

function ojsIsPdfResponse(array $response): bool
{
    $body = (string) ($response['body'] ?? '');
    if (str_starts_with($body, '%PDF-')) {
        return true;
    }
    $type = strtolower((string) ($response['content_type'] ?? ''));
    if (str_contains($type, 'application/pdf')) {
        return true;
    }
    $disp = strtolower((string) ($response['headers']['content-disposition'] ?? ''));
    return str_contains($disp, '.pdf');
}

function ojsHeadersLookPdf(array $response): bool
{
    $type = strtolower((string) ($response['content_type'] ?? ''));
    $disp = strtolower((string) ($response['headers']['content-disposition'] ?? ''));
    $path = strtolower((string) parse_url($response['url'] ?? '', PHP_URL_PATH));
    return str_contains($type, 'pdf') || str_contains($disp, '.pdf') || str_ends_with($path, '.pdf');
}

function ojsContentDispositionFilename(array $response): ?string
{
    $disp = (string) ($response['headers']['content-disposition'] ?? '');
    if ($disp === '') {
        return null;
    }
    if (preg_match('~filename\*=(?:UTF-8\'\')?([^;]+)~i', $disp, $m)) {
        return trim($m[1], " \t\"'");
    }
    if (preg_match('~filename="([^"]+)"~i', $disp, $m)) {
        return $m[1];
    }
    if (preg_match('~filename=([^;]+)~i', $disp, $m)) {
        return trim($m[1], " \t\"'");
    }
    return null;
}

function ojsSaveDownloadedPdf(OjsContext $ctx, array &$art, array $file, string $body, string $sourceUrl, string $sourceKind): bool
{
    if (!str_starts_with($body, '%PDF-')) {
        return false;
    }

    $isPrimary = ($file['stage'] ?? '') === 'PB';
    $target = $isPrimary ? ojsPrimaryPath($ctx, $art) : ojsSupplementPath($ctx, $art, $file);

    if (!empty($ctx->opts['dry-run'])) {
        $ctx->stats['would_download']++;
        ojsLog($ctx, "would save " . basename($target) . " (file {$file['file_id']})");
        return true;
    }

    if (!ojsWriteFileAtomic($target, $body)) {
        ojsLog($ctx, "cannot write $target", 'error');
        $ctx->stats['errors']++;
        return false;
    }

    $stored = [
        'path' => $target,
        'file_id' => $file['file_id'] ?? null,
        'revision' => $file['revision'] ?? null,
        'stage' => $file['stage'] ?? null,
        'extension' => $file['extension'] ?? 'pdf',
        'url' => $sourceUrl,
        'source' => $sourceKind,
        'downloaded_at' => date('c'),
        'bytes' => strlen($body),
    ];

    if ($isPrimary) {
        $art['pdf'] = $stored;
        if (empty($art['pdfGalleyId']) && !empty($file['galley_id'])) {
            $art['pdfGalleyId'] = (int) $file['galley_id'];
        }
    } else {
        $key = (string) ($file['file_id'] ?? sha1($target));
        $art['other_files'][$key] = $stored;
    }

    $meta = ojsBuildMetadata($ctx, $art, $file, $sourceUrl);
    if (!$isPrimary) {
        $meta['download_source'] = $sourceKind;
    }
    if (!ojsWriteSidecar($target, $meta)) {
        ojsLog($ctx, "cannot write metadata sidecar for $target", 'warn');
    }

    if ($isPrimary) {
        $ctx->stats['downloaded']++;
    }
    ojsLog($ctx, "saved " . basename($target) . " (file {$file['file_id']}, {$sourceKind})");
    return true;
}

function ojsDownloadDirectFile(OjsContext $ctx, array &$art, array $file): bool
{
    if (($file['extension'] ?? '') !== 'pdf') {
        return false;
    }
    if (!empty($art['pdf']['path']) && is_file($art['pdf']['path'])) {
        return true;
    }
    if (!empty($ctx->opts['dry-run'])) {
        $ctx->stats['would_download']++;
        ojsLog($ctx, "would download direct " . basename($file['url'] ?? ''));
        return true;
    }

    $response = ojsFetch($ctx, $file['url'], [
        'headers' => ['Accept: application/pdf,*/*;q=0.8'],
        'referer' => $ctx->base . '/' . ($art['journal'] ?? '') . '/article/view/' . $art['aid'],
    ]);
    if ($response['restricted']) {
        $ctx->stats['restricted']++;
        return false;
    }
    if ($response['status'] !== 200 || !ojsIsPdfResponse($response)) {
        ojsLog($ctx, "direct file not available: HTTP {$response['status']} {$file['url']}", 'debug');
        return false;
    }
    $file['url'] = $response['url'];
    return ojsSaveDownloadedPdf($ctx, $art, $file, $response['body'], $response['url'], 'direct');
}

function ojsParseRevisions(string $spec): array
{
    $revisions = [];
    foreach (preg_split('~\s*,\s*~', trim($spec)) as $part) {
        if ($part === '') {
            continue;
        }
        if (preg_match('~^(\d+)\s*-\s*(\d+)$~', $part, $m)) {
            $a = (int) $m[1];
            $b = (int) $m[2];
            if ($a > $b) {
                [$a, $b] = [$b, $a];
            }
            for ($i = $a; $i <= $b && $i <= $a + 20; $i++) {
                $revisions[] = $i;
            }
        } elseif (ctype_digit($part)) {
            $revisions[] = (int) $part;
        }
    }
    $revisions = array_values(array_unique(array_filter($revisions, fn($v) => $v > 0)));
    return $revisions ?: [1, 2, 3, 4];
}

function ojsFetchArticlePage(OjsContext $ctx, array &$art): bool
{
    $journal = $art['journal'] ?? '';
    if ($journal === '') {
        return false;
    }
    $aid = (int) $art['aid'];
    $url = $ctx->base . '/' . $journal . '/article/view/' . $aid;

    $response = ojsFetch($ctx, $url);
    if ($response['status'] !== 200 || stripos((string) $response['content_type'], 'html') === false) {
        $alt = $ctx->base . '/index.php/' . $journal . '/article/view/' . $aid;
        $response = ojsFetch($ctx, $alt);
    }

    $art['pageFetched'] = true;
    $art['pageFetchedAt'] = date('c');
    $art['pageStatus'] = $response['status'];
    if ($response['status'] !== 200) {
        return false;
    }

    $html = $response['body'];
    if (!empty($ctx->opts['save-html'])) {
        $target = remove_extension(ojsPrimaryPath($ctx, $art)) . '.html';
        ojsWriteFileAtomic($target, $html);
    }

    if (preg_match('~/(?:public|files)/journals/(\d+)~', $html, $m)) {
        $art['journal_id'] = (int) $m[1];
        $ctx->state['maxJournalId'] = max((int) ($ctx->state['maxJournalId'] ?? 0), (int) $m[1]);
        if (!empty($journal)) {
            $ctx->state['journals'][$journal]['id'] = (int) $m[1];
        }
    }

    // Direct private-file links (some themes inline supplementary images/PDFs).
    if (preg_match_all('~(/files/journals/\d+/articles/\d+/[^"\'\s<>]+)~i', $html, $matches)) {
        foreach (array_unique($matches[1]) as $relative) {
            $relative = html_entity_decode($relative, ENT_QUOTES | ENT_HTML5);
            $fileUrl = ojsResolveUrl($ctx->base . '/', $relative);
            $info = ojsParseFileUrl($fileUrl);
            if ($info === null || $info['article_id'] !== $aid) {
                continue;
            }
            $art['direct_files'][$info['file_id']] = $info;
        }
    }

    if (preg_match_all('~<meta\b[^>]*>~i', $html, $matches)) {
        foreach ($matches[0] as $tag) {
            if (!preg_match('~\b(?:name|property)\s*=\s*["\']([^"\']+)["\']~i', $tag, $nm)) {
                continue;
            }
            if (!preg_match('~\bcontent\s*=\s*["\']([^"\']*)["\']~i', $tag, $cm)) {
                continue;
            }
            $name = strtolower(trim($nm[1]));
            $content = html_entity_decode($cm[1], ENT_QUOTES | ENT_HTML5);
            if ($name === 'citation_pdf_url' && $content !== '') {
                $art['pdf_urls'][$content] = ['kind' => 'citation', 'url' => $content];
            }
            if ($name === 'citation_doi' && empty($art['doi'])) {
                $art['doi'] = cleanDoi($content);
            }
            if ($name === 'citation_title' && empty($art['titles'])) {
                $art['titles'] = [$content];
            }
            if ($name === 'citation_author') {
                $art['authors'][] = $content;
                $art['authors'] = array_values(array_unique($art['authors']));
            }
            if ($name === 'citation_date' && empty($art['dates'])) {
                $art['dates'] = [$content];
            }
            if ($name === 'citation_journal_title') {
                $art['journal_title'] = $content;
            }
        }
    }

    // Galley view URLs can be turned into download URLs.  On open-access
    // articles the download endpoint gives us the exact generated filename.
    if (preg_match_all('~/' . preg_quote($journal, '~') . '/article/view/' . $aid . '/(\d+)~', $html, $matches)) {
        foreach (array_unique($matches[1]) as $galleyId) {
            $downloadUrl = $ctx->base . '/' . $journal . '/article/download/' . $aid . '/' . $galleyId;
            $art['pdf_urls'][$downloadUrl] = [
                'kind' => 'galley',
                'url' => $downloadUrl,
                'galley_id' => (int) $galleyId,
            ];
        }
    }
    if (preg_match_all('~/' . preg_quote($journal, '~') . '/article/download/' . $aid . '/(\d+)~', $html, $matches)) {
        foreach (array_unique($matches[1]) as $galleyId) {
            $downloadUrl = $ctx->base . '/' . $journal . '/article/download/' . $aid . '/' . $galleyId;
            $art['pdf_urls'][$downloadUrl] = [
                'kind' => 'galley',
                'url' => $downloadUrl,
                'galley_id' => (int) $galleyId,
            ];
        }
    }

    return true;
}

function ojsFetchMarcFileIds(OjsContext $ctx, array &$art): void
{
    if (!empty($art['marc_file_ids']) && !$ctx->opts['force']) {
        return;
    }
    if (empty($art['supp_ids'])) {
        return;
    }
    $aid = (int) $art['aid'];
    $identifier = $art['oai_identifier'] ?? ('oai:' . $ctx->host . ':article/' . $aid);
    $params = [
        'verb' => 'GetRecord',
        'identifier' => $identifier,
        'metadataPrefix' => 'marcxml',
    ];
    $urls = [];
    if (!empty($art['journal'])) {
        $urls[] = $ctx->base . '/' . $art['journal'] . '/oai?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        $urls[] = $ctx->base . '/index.php/' . $art['journal'] . '/oai?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }
    $urls[] = ojsOaiUrl($ctx, $params);

    $xpath = null;
    foreach (array_unique($urls) as $url) {
        try {
            $response = ojsFetch($ctx, $url, [
                'headers' => ['Accept: application/xml,text/xml;q=0.9,*/*;q=0.5'],
            ]);
        } catch (Throwable $e) {
            ojsLog($ctx, "[$aid] " . $e->getMessage(), 'debug');
            continue;
        }
        if ($response['status'] !== 200) {
            ojsLog($ctx, "[$aid] MARCXML HTTP {$response['status']} $url", 'debug');
            continue;
        }
        $doc = ojsLoadXml($response['body']);
        if ($doc === null) {
            continue;
        }
        $candidateXpath = ojsXPath($doc);
        $errorNode = $candidateXpath->query('//o:error')->item(0);
        if ($errorNode !== null) {
            ojsLog($ctx, "[$aid] MARCXML error: " . $errorNode->getAttribute('code'), 'debug');
            continue;
        }
        $xpath = $candidateXpath;
        break;
    }
    if ($xpath === null) {
        return;
    }

    $ids = [];
    foreach ($xpath->query('//*[local-name()="datafield"][@tag="787"]//*[local-name()="subfield"]') as $node) {
        $value = trim($node->textContent);
        if (preg_match('~/article/download/' . $aid . '/(\d+)~', $value, $m)) {
            $ids[] = (int) $m[1];
        }
        $info = ojsParseFileUrl($value);
        if ($info !== null && $info['article_id'] === $aid) {
            $ids[] = $info['file_id'];
            $art['direct_files'][$info['file_id']] = $info;
        }
    }
    // Some MARCXML variants put the relation in 856 or another field.
    foreach ($xpath->query('//*[local-name()="subfield"]') as $node) {
        $value = trim($node->textContent);
        if (preg_match('~/article/download/' . $aid . '/(\d+)~', $value, $m)) {
            $ids[] = (int) $m[1];
        }
        $info = ojsParseFileUrl($value);
        if ($info !== null && $info['article_id'] === $aid) {
            $ids[] = $info['file_id'];
            $art['direct_files'][$info['file_id']] = $info;
        }
    }

    $ids = array_values(array_unique(array_filter($ids, fn($v) => $v > 0)));
    sort($ids);
    if (!empty($ids)) {
        $art['marc_file_ids'] = $ids;
    }
}

function ojsEnsureJournalId(OjsContext $ctx, array &$art): ?int
{
    foreach ([$art['journal_id'] ?? null, $ctx->state['journals'][$art['journal'] ?? '']['id'] ?? null] as $candidate) {
        if (!empty($candidate)) {
            return (int) $candidate;
        }
    }

    $journal = $art['journal'] ?? '';
    if ($journal !== '') {
        foreach ([$ctx->base . '/' . $journal, $ctx->base . '/index.php/' . $journal] as $url) {
            $response = ojsFetch($ctx, $url);
            if ($response['status'] === 200 && preg_match('~/(?:public|files)/journals/(\d+)~', $response['body'], $m)) {
                $id = (int) $m[1];
                $art['journal_id'] = $id;
                $ctx->state['journals'][$journal]['id'] = $id;
                $ctx->state['maxJournalId'] = max((int) ($ctx->state['maxJournalId'] ?? 0), $id);
                return $id;
            }
        }
    }

    // Last resort: look for an existing article directory under each numeric
    // journal ID.  Existing directories usually answer 403/301/200 rather than
    // 404.  This is slow, so it is only used when the journal ID was not found
    // on the homepage or article page.
    $max = max(1, (int) $ctx->opts['max-journal-id']);
    for ($id = 1; $id <= $max; $id++) {
        $url = $ctx->base . '/files/journals/' . $id . '/articles/' . (int) $art['aid'] . '/';
        $response = ojsFetch($ctx, $url, ['method' => 'HEAD', 'probe' => true]);
        if ($response['status'] !== 404 && $response['status'] !== 0 && !$response['restricted']) {
            $art['journal_id'] = $id;
            if ($journal !== '') {
                $ctx->state['journals'][$journal]['id'] = $id;
            }
            $ctx->state['maxJournalId'] = max((int) ($ctx->state['maxJournalId'] ?? 0), $id);
            return $id;
        }
    }
    return null;
}

function ojsProbeGalleyFileId(OjsContext $ctx, array &$art, array $entry): void
{
    $url = (string) ($entry['url'] ?? '');
    if ($url === '') {
        return;
    }
    $galleyId = !empty($entry['galley_id']) ? (int) $entry['galley_id'] : 0;
    if ($galleyId > 0 && !empty($art['galley_file_ids'][$galleyId])) {
        return;
    }
    if (!empty($art['oa_tried'][$url]) && ($art['oa_tried'][$url]['status'] ?? '') !== 'downloaded') {
        $when = strtotime((string) ($art['oa_tried'][$url]['at'] ?? ''));
        if ($when !== false && $when > time() - 7 * 86400 && !$ctx->opts['retry-failed']) {
            return;
        }
    }

    $head = ojsFetch($ctx, $url, [
        'method' => 'HEAD',
        'probe' => true,
        'referer' => $ctx->base . '/' . ($art['journal'] ?? '') . '/article/view/' . $art['aid'],
    ]);
    $art['oa_tried'][$url] = [
        'at' => date('c'),
        'status' => $head['restricted'] ? 'restricted' : (string) $head['status'],
    ];
    if ($head['restricted'] || $head['status'] !== 200) {
        return;
    }
    $filename = ojsContentDispositionFilename($head);
    if ($filename === null) {
        return;
    }
    $file = ojsParseFileName($filename);
    if ($file === null || $file['article_id'] !== (int) $art['aid']) {
        return;
    }
    $file['galley_id'] = $galleyId ?: null;
    $file['url'] = $url;
    $file['journal_id'] = $art['journal_id'] ?? null;
    $art['direct_files'][$file['file_id']] = $file;
    if ($galleyId > 0) {
        $art['galley_file_ids'][$galleyId] = $file['file_id'];
    }
    ojsLog($ctx, '[' . $art['aid'] . "] galley $galleyId -> file {$file['file_id']}", 'debug');
}

function ojsTryOpenAccess(OjsContext $ctx, array &$art): bool
{
    if (!empty($art['pdf']['path']) && is_file($art['pdf']['path'])) {
        return true;
    }
    $urls = $art['pdf_urls'] ?? [];
    if (empty($urls)) {
        return false;
    }

    foreach ($urls as $entry) {
        $url = $entry['url'];
        $tried = $art['oa_tried'][$url] ?? null;
        if (!$ctx->opts['retry-failed'] && !$ctx->opts['force'] && is_array($tried)) {
            $when = strtotime($tried['at'] ?? '');
            $status = (string) ($tried['status'] ?? '');
            $isHardFailure = $status === 'restricted' || $status === 'downloaded'
                || (ctype_digit($status) && (int) $status >= 400);
            if ($isHardFailure && $when !== false && $when > time() - 7 * 86400) {
                continue;
            }
        }

        $head = ojsFetch($ctx, $url, ['method' => 'HEAD', 'probe' => true, 'referer' => $ctx->base . '/' . ($art['journal'] ?? '') . '/article/view/' . $art['aid']]);
        $art['oa_tried'][$url] = ['at' => date('c'), 'status' => $head['restricted'] ? 'restricted' : (string) $head['status']];

        if ($head['restricted']) {
            $ctx->stats['restricted']++;
            ojsLog($ctx, "[" . $art['aid'] . "] download restricted: $url", 'debug');
            continue;
        }
        if ($head['status'] !== 200 && !in_array($head['status'], [405, 501], true)) {
            continue;
        }

        // Even if we already have the article's main PDF, the galley headers
        // are a useful source of exact file IDs for the anchor table.
        $filenameFromHead = ojsContentDispositionFilename($head);
        if ($filenameFromHead !== null && !empty($entry['galley_id'])) {
            $headFile = ojsParseFileName($filenameFromHead);
            if ($headFile !== null && $headFile['article_id'] === (int) $art['aid']) {
                $headFile['galley_id'] = (int) $entry['galley_id'];
                $headFile['url'] = $url;
                $headFile['journal_id'] = $art['journal_id'] ?? null;
                $art['direct_files'][$headFile['file_id']] = $headFile;
                $art['galley_file_ids'][(int) $entry['galley_id']] = $headFile['file_id'];
            }
        }

        if ($head['status'] === 200 && !ojsHeadersLookPdf($head)) {
            // A 200 HTML page is not a PDF.  Do not download the body unless
            // the headers are inconclusive (HEAD is not supported).
            continue;
        }

        $response = ojsFetch($ctx, $url, [
            'headers' => ['Accept: application/pdf,*/*;q=0.8'],
            'referer' => $ctx->base . '/' . ($art['journal'] ?? '') . '/article/view/' . $art['aid'],
        ]);
        if ($response['restricted']) {
            $ctx->stats['restricted']++;
            continue;
        }
        if ($response['status'] !== 200 || !ojsIsPdfResponse($response)) {
            continue;
        }

        $filename = ojsContentDispositionFilename($response);
        $file = $filename ? ojsParseFileName($filename) : null;
        if ($file === null) {
            $file = [
                'article_id' => (int) $art['aid'],
                'file_id' => null,
                'revision' => null,
                'stage' => 'PB',
                'extension' => 'pdf',
                'filename' => basename((string) parse_url($response['url'], PHP_URL_PATH)),
            ];
        }
        if ($file['article_id'] !== (int) $art['aid']) {
            $file['article_id'] = (int) $art['aid'];
        }
        if (!empty($entry['galley_id'])) {
            $file['galley_id'] = (int) $entry['galley_id'];
        }
        $art['pdfGalleyId'] = $file['galley_id'] ?? ($art['pdfGalleyId'] ?? null);
        if (!empty($file['file_id'])) {
            $file['url'] = $response['url'];
            $art['direct_files'][$file['file_id']] = $file;
            if (!empty($file['galley_id'])) {
                $art['galley_file_ids'][(int) $file['galley_id']] = $file['file_id'];
            }
        }
        if (ojsSaveDownloadedPdf($ctx, $art, $file, $response['body'], $response['url'], 'open-access')) {
            $art['oa_tried'][$url] = ['at' => date('c'), 'status' => 'downloaded'];
            if (($file['stage'] ?? '') !== 'PB') {
                continue;
            }
            // Probe the remaining galley(s) for their file IDs, but do not
            // download every language/version unless it is needed.
            foreach ($urls as $other) {
                if (($other['url'] ?? '') !== $url) {
                    ojsProbeGalleyFileId($ctx, $art, $other);
                }
            }
            return true;
        }
    }

    return false;
}

function ojsKnownArticleFileIds(array $art): array
{
    $ids = [];
    foreach (['marc_file_ids'] as $key) {
        foreach (($art[$key] ?? []) as $id) {
            if ((int) $id > 0) {
                $ids[] = (int) $id;
            }
        }
    }
    foreach (($art['direct_files'] ?? []) as $info) {
        if (!empty($info['file_id'])) {
            $ids[] = (int) $info['file_id'];
        }
    }
    foreach (($art['other_files'] ?? []) as $info) {
        if (!empty($info['file_id'])) {
            $ids[] = (int) $info['file_id'];
        }
    }
    if (!empty($art['pdf']['file_id'])) {
        $ids[] = (int) $art['pdf']['file_id'];
    }
    $ids = array_values(array_unique($ids));
    sort($ids);
    return $ids;
}

function ojsEstimateFromPairs(array $pairs, float $x): ?int
{
    if (empty($pairs)) {
        return null;
    }
    usort($pairs, fn($a, $b) => $a[0] <=> $b[0]);
    $before = null;
    $beforePrev = null;
    $after = null;
    $afterNext = null;
    foreach ($pairs as $pair) {
        if ($pair[0] <= $x) {
            $beforePrev = $before;
            $before = $pair;
        } else {
            $after = $pair;
            break;
        }
    }
    if ($before !== null && $after !== null && $after[0] != $before[0]) {
        return (int) round($before[1] + ($after[1] - $before[1]) * (($x - $before[0]) / ($after[0] - $before[0])));
    }
    // Extrapolate a short distance beyond the newest/oldest anchor using the
    // slope of the last two points.  This is useful for recent articles that
    // have no supplementary files but whose galley ID is close to a known one.
    if ($before !== null && $after === null) {
        if ($beforePrev !== null && $before[0] != $beforePrev[0]) {
            $slope = ($before[1] - $beforePrev[1]) / ($before[0] - $beforePrev[0]);
            $distance = $x - $before[0];
            if (abs($distance) <= max(2000000, abs($before[0] - $beforePrev[0]) * 3)) {
                return (int) round($before[1] + $slope * $distance);
            }
        }
        return (int) $before[1];
    }
    if ($before === null && $after !== null) {
        // Find the second point after the target.
        foreach ($pairs as $pair) {
            if ($pair[0] > $after[0]) {
                $afterNext = $pair;
                break;
            }
        }
        if ($afterNext !== null && $afterNext[0] != $after[0]) {
            $slope = ($afterNext[1] - $after[1]) / ($afterNext[0] - $after[0]);
            $distance = $x - $after[0];
            if (abs($distance) <= max(2000000, abs($afterNext[0] - $after[0]) * 3)) {
                return (int) round($after[1] + $slope * $distance);
            }
        }
        return (int) $after[1];
    }
    return null;
}

function ojsBuildAnchors(OjsContext $ctx): void
{
    $article = [];
    $galley = [];
    $date = [];
    foreach ($ctx->state['articles'] as $aid => $art) {
        $fids = [];
        $pdfFid = !empty($art['pdf']['file_id']) ? (int) $art['pdf']['file_id'] : null;
        if ($pdfFid !== null) {
            $fids[] = $pdfFid;
        }
        foreach (['marc_file_ids'] as $key) {
            foreach (($art[$key] ?? []) as $id) {
                if ((int) $id > 0) {
                    $fids[] = (int) $id;
                }
            }
        }
        foreach (($art['direct_files'] ?? []) as $info) {
            if (!empty($info['file_id'])) {
                $fids[] = (int) $info['file_id'];
            }
        }
        foreach (($art['other_files'] ?? []) as $info) {
            if (!empty($info['file_id'])) {
                $fids[] = (int) $info['file_id'];
            }
        }
        $fids = array_values(array_unique($fids));
        if (empty($fids)) {
            continue;
        }
        // The public PDF is the best reference.  If it has not been found yet,
        // a nearby supplementary/direct file ID is still a useful anchor.
        $referenceFid = $pdfFid ?? min($fids);

        $galleyId = !empty($art['pdfGalleyId']) ? (int) $art['pdfGalleyId'] : null;
        if (empty($galleyId) && !empty($art['galley_ids'])) {
            $galleyId = (int) array_key_first($art['galley_ids']);
        }
        foreach (($art['galley_file_ids'] ?? []) as $gid => $gfileId) {
            if ((int) $gid > 0 && (int) $gfileId > 0) {
                $galley[] = [(int) $gid, (int) $gfileId];
            }
        }
        if (!empty($galleyId)) {
            $galley[] = [$galleyId, $referenceFid];
        }
        $time = strtotime((string) ($art['dates'][0] ?? $art['datestamp'] ?? ''));
        if ($time !== false && $time > 0) {
            $date[] = [$time, $referenceFid];
        }

        foreach ($fids as $fid) {
            $article[] = [(int) $aid, $fid];
        }
    }

    $dedupe = function (array $pairs): array {
        $seen = [];
        $out = [];
        foreach ($pairs as $pair) {
            $key = $pair[0] . ':' . $pair[1];
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $out[] = $pair;
            }
        }
        usort($out, fn($a, $b) => $a[0] <=> $b[0]);
        return $out;
    };

    $ctx->anchors = [
        'article' => $dedupe($article),
        'galley' => $dedupe($galley),
        'date' => $dedupe($date),
    ];
}

function ojsCandidateHash(array $art, array $estimates, array $known): string
{
    return sha1(ojsJson([
        'known' => $known,
        'supp' => array_values($art['supp_ids'] ?? []),
        'galley' => array_values($art['galley_ids'] ?? []),
        'estimates' => $estimates,
    ]));
}

function ojsBuildPdfCandidates(OjsContext $ctx, array $art, array &$estimates = []): array
{
    $candidates = [];
    $add = function (int $fid, int $priority, string $reason, array $known) use (&$candidates): void {
        if ($fid <= 0 || in_array($fid, $known, true)) {
            return;
        }
        if (!isset($candidates[$fid]) || $priority < $candidates[$fid][0]) {
            $candidates[$fid] = [$priority, $reason];
        }
    };

    $known = ojsKnownArticleFileIds($art);
    $supp = $known;
    $radius = max(0, (int) $ctx->opts['supp-radius']);
    $estimates = [];

    if (!empty($supp)) {
        $min = min($supp);
        $max = max($supp);

        // Published galleys are usually created before the supplementary files
        // that belong to the same article.  Start just below the HIGHEST known
        // supplementary ID and walk downwards, then do the same below the
        // lowest ID.  This matters for records whose supplementary IDs span a
        // large range (e.g. 242093..255531 with the PDF at 255461).
        for ($d = 1; $d <= $radius; $d++) {
            $add($max - $d, $d, 'below highest supplementary file ' . $max, $known);
        }
        for ($d = 1; $d <= $radius; $d++) {
            $add($min - $d, 2000 + $d, 'below lowest supplementary file ' . $min, $known);
        }
        for ($d = 1; $d <= $radius; $d++) {
            $add($max + $d, 4000 + $d, 'above highest supplementary file ' . $max, $known);
        }
        for ($d = 1; $d <= $radius; $d++) {
            $add($min + $d, 6000 + $d, 'above lowest supplementary file ' . $min, $known);
        }
    }

    $articleEstimate = ojsEstimateFromPairs($ctx->anchors['article'], (float) $art['aid']);
    if ($articleEstimate !== null) {
        $estimates['article'] = $articleEstimate;
    }
    $galleyId = $art['pdfGalleyId'] ?? null;
    if (empty($galleyId) && !empty($art['galley_ids'])) {
        $galleyId = (int) array_key_first($art['galley_ids']);
    }
    if (!empty($galleyId)) {
        $galleyEstimate = ojsEstimateFromPairs($ctx->anchors['galley'], (float) $galleyId);
        if ($galleyEstimate !== null) {
            $estimates['galley'] = $galleyEstimate;
        }
    }
    $timestamp = strtotime((string) ($art['dates'][0] ?? $art['datestamp'] ?? ''));
    if ($timestamp !== false && $timestamp > 0) {
        $dateEstimate = ojsEstimateFromPairs($ctx->anchors['date'], (float) $timestamp);
        if ($dateEstimate !== null) {
            $estimates['date'] = $dateEstimate;
        }
    }

    $estimateRadius = max(0, (int) $ctx->opts['estimate-radius']);
    $basePriority = ['galley' => 10000, 'date' => 15000, 'article' => 20000];
    foreach ($estimates as $kind => $center) {
        $rad = $supp ? min($estimateRadius, 120) : $estimateRadius;
        for ($d = 0; $d <= $rad; $d++) {
            $priority = ($basePriority[$kind] ?? 50000) + $d;
            if ($d === 0) {
                $add($center, $priority, "$kind estimate $center", $known);
            } else {
                $add($center - $d, $priority, "$kind estimate $center", $known);
                $add($center + $d, $priority, "$kind estimate $center", $known);
            }
        }
    }

    uasort($candidates, fn($a, $b) => $a[0] <=> $b[0]);
    return array_keys($candidates);
}

function ojsGuessPublishedPdf(OjsContext $ctx, array &$art): bool
{
    $journalPath = (string) ($art['journal'] ?? 'unknown');
    if (!isset($ctx->state['journals'][$journalPath])) {
        $ctx->state['journals'][$journalPath] = [];
    }
    $journalState = &$ctx->state['journals'][$journalPath];
    $override = $ctx->opts['force'] || $ctx->opts['retry-failed'];
    if (!$override && !empty($journalState['guess_disabled_at'])) {
        $art['search']['skipped'] = 'journal guessing disabled';
        ojsLog($ctx, '[' . $art['aid'] . '] public PDF guessing disabled for ' . $journalPath, 'debug');
        unset($journalState);
        return false;
    }

    $journalId = ojsEnsureJournalId($ctx, $art);
    $aid = (int) $art['aid'];
    if (empty($journalId)) {
        ojsLog($ctx, "[$aid] cannot determine numeric journal ID", 'debug');
        unset($journalState);
        return false;
    }

    $publicDir = $ctx->base . '/files/journals/' . $journalId . '/articles/' . $aid . '/public/';
    $dirResponse = ojsFetch($ctx, $publicDir, ['method' => 'HEAD', 'probe' => true]);
    $dirStatus = $dirResponse['restricted'] ? 'restricted' : (string) $dirResponse['status'];
    $art['search']['public_dir'] = $dirStatus;
    if ($dirResponse['status'] === 404) {
        ojsLog($ctx, "[$aid] no public/ directory under journal $journalId", 'debug');
        $art['search']['complete'] = true;
        $art['search']['at'] = date('c');
        unset($journalState);
        return false;
    }

    $estimates = [];
    $candidates = ojsBuildPdfCandidates($ctx, $art, $estimates);
    $known = ojsKnownArticleFileIds($art);
    $hash = ojsCandidateHash($art, $estimates, $known);

    $previous = $art['search'] ?? [];
    if (empty($art['pdf']['path']) && !$ctx->opts['force'] && !$ctx->opts['retry-failed']
        && !empty($previous['complete']) && ($previous['hash'] ?? null) === $hash) {
        ojsLog($ctx, "[$aid] public PDF search already exhausted for these anchors", 'debug');
        unset($journalState);
        return false;
    }

    if (empty($candidates)) {
        $art['search'] = [
            'at' => date('c'),
            'hash' => $hash,
            'complete' => false,
            'probes' => 0,
            'candidates' => 0,
            'reason' => 'no anchors yet',
            'public_dir' => $dirStatus,
        ];
        ojsLog($ctx, "[$aid] no file-ID anchors available; will retry after more anchors are found", 'debug');
        unset($journalState);
        return false;
    }

    $revisions = ojsParseRevisions((string) $ctx->opts['revisions']);
    $maxProbes = (int) $ctx->opts['max-probes'];
    $successes = (int) ($journalState['guess_successes'] ?? 0);
    $consecutiveFailures = (int) ($journalState['guess_consecutive_failures'] ?? 0);
    if (!$override && ($successes === 0 || $consecutiveFailures >= 5)) {
        $maxProbes = min($maxProbes, (int) $ctx->opts['cold-probes']);
    }

    // Revision 1 is by far the most common.  Give it a wide search first,
    // then spend smaller budgets on revisions 2, 3 and 4.  This covers file IDs
    // that are dozens of positions away from the supplementary anchor, not
    // just the immediate neighbours.
    $revisionWeights = [1 => 70, 2 => 20, 3 => 7, 4 => 3, 5 => 2];
    $budgets = [];
    if ($maxProbes > 0) {
        $sum = 0;
        foreach ($revisions as $revision) {
            $sum += $revisionWeights[$revision] ?? 5;
        }
        $remaining = $maxProbes;
        foreach ($revisions as $i => $revision) {
            if ($i === count($revisions) - 1) {
                $budgets[$revision] = $remaining;
            } else {
                $weight = $revisionWeights[$revision] ?? 5;
                $budget = (int) floor($maxProbes * $weight / max(1, $sum));
                $budgets[$revision] = $budget;
                $remaining -= $budget;
            }
        }
    }

    $probes = 0;
    $found = null;

    $tryCandidate = function (int $fid, int $revision) use ($ctx, &$art, $journalId, $aid, &$probes, &$found): bool {
        $url = $ctx->base . '/files/journals/' . $journalId . '/articles/' . $aid . '/public/'
            . $aid . '-' . $fid . '-' . $revision . '-PB.pdf';
        $response = ojsFetch($ctx, $url, ['method' => 'HEAD', 'probe' => true]);
        $probes++;
        $ctx->stats['probes']++;

        if ($response['status'] === 200) {
            $file = [
                'article_id' => $aid,
                'file_id' => $fid,
                'revision' => $revision,
                'stage' => 'PB',
                'extension' => 'pdf',
                'filename' => $aid . '-' . $fid . '-' . $revision . '-PB.pdf',
                'url' => $url,
                'journal_id' => $journalId,
            ];
            if (ojsDownloadDirectFile($ctx, $art, $file)) {
                $found = $fid;
                return true;
            }
        }
        return false;
    };

    // First, try the nearest few candidates with every revision.  This catches
    // nearby revision-2/3 galleys without making the wide revision-1 scan slow.
    $hot = min(10, count($candidates));
    $stop = false;
    for ($i = 0; $i < $hot && !$stop; $i++) {
        foreach ($revisions as $revision) {
            if ($maxProbes > 0 && $probes >= $maxProbes) {
                $stop = true;
                break;
            }
            if ($tryCandidate($candidates[$i], $revision)) {
                $stop = true;
                break;
            }
        }
    }

    // Then do wide revision-by-revision passes.  Revision 1 gets the largest
    // budget because most public galleys are revision 1.
    if ($found === null) {
        $remainingCandidates = array_slice($candidates, $hot);
        foreach ($revisions as $revision) {
            $budget = $budgets[$revision] ?? 0;
            $revisionProbes = 0;
            foreach ($remainingCandidates as $fid) {
                if ($maxProbes > 0 && $probes >= $maxProbes) {
                    break 2;
                }
                if ($maxProbes > 0 && $budget > 0 && $revisionProbes >= $budget) {
                    break;
                }
                if ($tryCandidate($fid, $revision)) {
                    break 2;
                }
                $revisionProbes++;
            }
            if ($ctx->opts['verbose'] && $probes % 100 === 0) {
                ojsLog($ctx, "[$aid] probed $probes file IDs...", 'debug');
            }
        }
    }

    $complete = ($maxProbes <= 0 || $probes < $maxProbes);
    $art['search'] = [
        'at' => date('c'),
        'hash' => $hash,
        'complete' => $complete,
        'probes' => $probes,
        'candidates' => count($candidates),
        'revisions' => $revisions,
        'estimates' => $estimates,
        'found' => $found,
        'public_dir' => $dirStatus,
    ];
    if ($probes > 0) {
        $journalState['guess_attempts'] = (int) ($journalState['guess_attempts'] ?? 0) + 1;
        if ($found !== null) {
            $journalState['guess_successes'] = (int) ($journalState['guess_successes'] ?? 0) + 1;
            $journalState['guess_consecutive_failures'] = 0;
            unset($journalState['guess_disabled_at']);
        } else {
            $journalState['guess_failures'] = (int) ($journalState['guess_failures'] ?? 0) + 1;
            $journalState['guess_consecutive_failures'] = $consecutiveFailures + 1;
            $limit = (int) $ctx->opts['journal-fail-limit'];
            if (!$override && $limit > 0
                && (int) ($journalState['guess_successes'] ?? 0) === 0
                && (int) $journalState['guess_attempts'] >= $limit) {
                $journalState['guess_disabled_at'] = date('c');
                ojsLog($ctx, "[$journalPath] disabling public-PDF guessing after "
                    . $journalState['guess_attempts'] . ' failures; use --retry-failed to retry');
            }
        }
    }
    if ($found === null) {
        $ctx->stats['not_found']++;
        ojsLog($ctx, "[$aid] no public PDF found after $probes probes", 'debug');
    }
    unset($journalState);
    return $found !== null;
}

function ojsProcessArticle(OjsContext $ctx, int $aid): string
{
    if (!isset($ctx->state['articles'][$aid])) {
        return 'missing';
    }
    $art = &$ctx->state['articles'][$aid];
    $ctx->markArticleDirty($aid);
    $ctx->stats['articles_attempted']++;

    if (!empty($art['pdf']['path']) && is_file($art['pdf']['path'])) {
        if (!is_file(ojsSidecarPath($art['pdf']['path']))) {
            $file = [
                'file_id' => $art['pdf']['file_id'] ?? null,
                'revision' => $art['pdf']['revision'] ?? null,
                'stage' => $art['pdf']['stage'] ?? 'PB',
                'extension' => $art['pdf']['extension'] ?? 'pdf',
                'url' => $art['pdf']['url'] ?? null,
            ];
            $meta = ojsBuildMetadata($ctx, $art, $file, (string) ($art['pdf']['url'] ?? ''));
            ojsWriteSidecar($art['pdf']['path'], $meta);
        }
        // Fill in exact file IDs for the other galleys once.  This improves the
        // galley-ID -> file-ID anchor table for articles without supplements.
        if (empty($art['galleyProbed'])) {
            foreach (($art['pdf_urls'] ?? []) as $entry) {
                ojsProbeGalleyFileId($ctx, $art, $entry);
            }
            $art['galleyProbed'] = true;
        }
        $ctx->stats['already_present']++;
        return 'seen';
    }

    if (empty($art['journal'])) {
        ojsLog($ctx, "[$aid] no journal path; skipping", 'warn');
        return 'failed';
    }

    // Supplementary IDs are the best anchor.  Fetch them before the page so a
    // failure to load the article page does not block the direct-file search.
    ojsFetchMarcFileIds($ctx, $art);

    if (empty($art['pageFetched']) || $ctx->opts['force']) {
        ojsFetchArticlePage($ctx, $art);
    }

    // 1. Exact direct /files/ links discovered on the page.
    foreach (($art['direct_files'] ?? []) as $info) {
        if (($info['extension'] ?? '') !== 'pdf') {
            continue;
        }
        if (!empty($art['pdf']['path']) && is_file($art['pdf']['path'])) {
            break;
        }
        if (($info['stage'] ?? '') === 'PB' || $ctx->opts['include-supp']) {
            ojsDownloadDirectFile($ctx, $art, $info);
        }
    }

    // 2. Open-access download endpoint.  This needs no guessing and also gives
    // the exact generated filename via Content-Disposition.
    if (empty($art['pdf']['path']) || !is_file($art['pdf']['path'])) {
        ojsTryOpenAccess($ctx, $art);
    }

    // 3. Direct /files/ guessing, using supplementary file IDs and already
    // discovered PDFs as anchors.
    if (!$ctx->opts['no-guess'] && (empty($art['pdf']['path']) || !is_file($art['pdf']['path']))) {
        ojsBuildAnchors($ctx);
        ojsGuessPublishedPdf($ctx, $art);
    }

    ojsSaveState($ctx);
    if (!empty($art['pdf']['path']) && is_file($art['pdf']['path'])) {
        return 'downloaded';
    }
    return 'not_found';
}

function ojsEnsureArticleRecords(OjsContext $ctx): void
{
    foreach ($ctx->opts['article'] as $aidString) {
        $aid = (int) $aidString;
        if ($aid <= 0) {
            continue;
        }
        if (!isset($ctx->state['articles'][$aid]) || empty($ctx->state['articles'][$aid]['journal'])) {
            ojsLog($ctx, "[$aid] fetching OAI record for targeted article");
            ojsFetchRecord($ctx, $aid);
        }
    }
}

function ojsInitializeJournalGuessStats(OjsContext $ctx): void
{
    $stats = [];
    foreach ($ctx->state['articles'] as $art) {
        $journal = (string) ($art['journal'] ?? 'unknown');
        if (!isset($stats[$journal])) {
            $stats[$journal] = ['attempts' => 0, 'successes' => 0, 'failures' => 0];
        }
        if (!empty($art['pdf']['path']) && is_file($art['pdf']['path'])) {
            $stats[$journal]['successes']++;
        } elseif (!empty($art['search']['probes']) && empty($art['search']['found'])) {
            $stats[$journal]['failures']++;
        }
    }

    $limit = (int) $ctx->opts['journal-fail-limit'];
    $override = $ctx->opts['force'] || $ctx->opts['retry-failed'];
    foreach ($stats as $journal => $counts) {
        if (!isset($ctx->state['journals'][$journal])) {
            $ctx->state['journals'][$journal] = [];
        }
        $j = &$ctx->state['journals'][$journal];
        $j['guess_attempts'] = $counts['attempts'];
        $j['guess_successes'] = $counts['successes'];
        $j['guess_failures'] = $counts['failures'];
        $j['guess_consecutive_failures'] = 0;
        if ($override) {
            unset($j['guess_disabled_at']);
        } elseif ($limit > 0 && $counts['successes'] === 0 && $counts['failures'] >= $limit) {
            $j['guess_disabled_at'] = $j['guess_disabled_at'] ?? date('c');
        } elseif ($counts['successes'] > 0) {
            unset($j['guess_disabled_at']);
        }
        unset($j);
    }
    ojsSaveState($ctx, true);
}

function ojsListArticles(OjsContext $ctx): array
{
    $journals = !empty($ctx->opts['journal']) ? array_map('trim', $ctx->opts['journal']) : [];
    $aids = array_map('intval', $ctx->opts['article']);
    $rows = [];

    foreach ($ctx->state['articles'] as $aid => $art) {
        $aid = (int) $aid;
        if (!empty($aids) && !in_array($aid, $aids, true)) {
            continue;
        }
        if (!empty($journals) && !in_array($art['journal'] ?? '', $journals, true)) {
            continue;
        }
        if (!empty($art['pdf']['path']) && is_file($art['pdf']['path'])) {
            continue;
        }
        $rows[] = $art;
    }

    usort($rows, function ($a, $b) use ($ctx) {
        $ja = (string) ($a['journal'] ?? '');
        $jb = (string) ($b['journal'] ?? '');
        $sa = (int) ($ctx->state['journals'][$ja]['guess_successes'] ?? 0);
        $sb = (int) ($ctx->state['journals'][$jb]['guess_successes'] ?? 0);
        if ($sa !== $sb) {
            return $sb <=> $sa;
        }
        $aAnchor = (!empty($a['supp_ids']) || !empty($a['marc_file_ids']) || !empty($a['direct_files'])) ? 0 : 1;
        $bAnchor = (!empty($b['supp_ids']) || !empty($b['marc_file_ids']) || !empty($b['direct_files'])) ? 0 : 1;
        if ($aAnchor !== $bAnchor) {
            return $aAnchor <=> $bAnchor;
        }
        $ag = (int) ($a['pdfGalleyId'] ?? 0);
        $bg = (int) ($b['pdfGalleyId'] ?? 0);
        if ($ag > 0 && $bg > 0 && $ag !== $bg) {
            return $ag <=> $bg;
        }
        return (int) $a['aid'] <=> (int) $b['aid'];
    });
    return $rows;
}

function ojsProcessAll(OjsContext $ctx): void
{
    if (!empty($ctx->opts['article'])) {
        ojsEnsureArticleRecords($ctx);
    }
    if (!empty($ctx->opts['list'])) {
        $rows = ojsListArticles($ctx);
        echo "Pending articles: " . count($rows) . "\n";
        foreach ($rows as $art) {
            $anchors = count(ojsKnownArticleFileIds($art));
            echo sprintf(
                "%d  %-18s supp=%d anchors=%d  %s\n",
                $art['aid'],
                $art['journal'] ?? '',
                count($art['supp_ids'] ?? []),
                $anchors,
                ojsArticleTitle($art)
            );
        }
        return;
    }

    ojsInitializeJournalGuessStats($ctx);
    ojsBuildAnchors($ctx);
    $rows = ojsListArticles($ctx);
    ojsLog($ctx, 'Pending articles: ' . count($rows));

    $done = 0;
    foreach ($rows as $art) {
        if ((int) $ctx->opts['limit'] > 0 && $ctx->stats['downloaded'] >= (int) $ctx->opts['limit']) {
            break;
        }
        if ((int) $ctx->opts['max-articles'] > 0 && $done >= (int) $ctx->opts['max-articles']) {
            break;
        }

        $aid = (int) $art['aid'];
        ojsLog($ctx, "[$aid] " . ojsArticleTitle($art));
        try {
            $result = ojsProcessArticle($ctx, $aid);
            $ctx->stats['articles_seen']++;
            if ($result === 'downloaded') {
                ojsLog($ctx, "[$aid] downloaded");
            } elseif ($result === 'seen') {
                ojsLog($ctx, "[$aid] already present", 'debug');
            } elseif ($result === 'not_found') {
                ojsLog($ctx, "[$aid] no PDF found", 'debug');
            }
        } catch (Throwable $e) {
            $ctx->stats['errors']++;
            ojsLog($ctx, "[$aid] " . $e->getMessage(), 'error');
            if (isset($ctx->state['articles'][$aid])) {
                $ctx->state['articles'][$aid]['last_error'] = $e->getMessage();
                $ctx->state['articles'][$aid]['last_error_at'] = date('c');
            }
        }

        $done++;
        $ctx->articlesSinceSave++;
        ojsSaveState($ctx);

        // Anchors from this article help the following articles.
        if ($done % 10 === 0) {
            ojsBuildAnchors($ctx);
        }
    }
}

function ojsPrintStats(OjsContext $ctx): void
{
    $state = $ctx->state;
    $journals = count($state['journals'] ?? []);
    $articles = count($state['articles'] ?? []);
    $downloaded = 0;
    $withSupp = 0;
    $withMarc = 0;
    $failed = 0;
    foreach ($state['articles'] as $art) {
        if (!empty($art['pdf']['path']) && is_file($art['pdf']['path'])) {
            $downloaded++;
        } elseif (!empty($art['search']['complete']) && empty($art['search']['found'])) {
            $failed++;
        }
        if (!empty($art['supp_ids'])) {
            $withSupp++;
        }
        if (!empty($art['marc_file_ids'])) {
            $withMarc++;
        }
    }
    echo "Host:       {$ctx->host}\n";
    echo "Output:     {$ctx->out}\n";
    echo "State:      {$ctx->statePath}\n";
    echo "Journals:   $journals\n";
    echo "Articles:   $articles\n";
    echo "Downloaded: $downloaded\n";
    echo "With supp:  $withSupp\n";
    echo "With MARC:  $withMarc\n";
    echo "Not found:  $failed\n";
}

function ojsMain(array $argv): int
{
    $opts = ojsParseArgs($argv);
    if (!empty($opts['help'])) {
        ojsPrintHelp();
        return 0;
    }

    try {
        $ctx = new OjsContext($opts);
    } catch (Throwable $e) {
        fwrite(STDERR, "error: " . $e->getMessage() . "\n");
        return 1;
    }

    $lock = ojsAcquireLock($ctx);
    if (!$lock) {
        fwrite(STDERR, "Another ojs.php run is already using {$ctx->statePath}\n");
        return 1;
    }
    $ctx->lock = $lock;

    try {
        ojsLog($ctx, "Host:   {$ctx->host}");
        ojsLog($ctx, "Output: {$ctx->out}");
        ojsLog($ctx, "State:  {$ctx->statePath}");
        ojsMigrateStateToShards($ctx);

        switch ($opts['command']) {
            case 'stats':
                ojsPrintStats($ctx);
                break;
            case 'journals':
                ojsDiscoverJournals($ctx);
                foreach ($ctx->state['journals'] as $path => $journal) {
                    echo $path . "\t" . ($journal['name'] ?? '') . "\n";
                }
                break;
            case 'harvest':
                ojsEnsureArticleRecords($ctx);
                ojsHarvestAll($ctx);
                break;
            case 'download':
                ojsProcessAll($ctx);
                break;
            case 'crawl':
            default:
                if ($opts['list']) {
                    ojsProcessAll($ctx);
                    break;
                }
                if ($opts['harvest']) {
                    ojsHarvestAll($ctx);
                }
                ojsEnsureArticleRecords($ctx);
                if ($opts['download']) {
                    ojsProcessAll($ctx);
                }
                break;
        }

        $ctx->state['lastRun'] = date('c');
        ojsSaveState($ctx, true);
        ojsLog($ctx, sprintf(
            'Done: %d downloaded, %d already present, %d restricted, %d not found, %d probes, %d errors.',
            $ctx->stats['downloaded'],
            $ctx->stats['already_present'],
            $ctx->stats['restricted'],
            $ctx->stats['not_found'],
            $ctx->stats['probes'],
            $ctx->stats['errors']
        ));
    } catch (Throwable $e) {
        ojsLog($ctx, $e->getMessage(), 'error');
        ojsSaveState($ctx, true);
        return 1;
    } finally {
        if ($ctx->lock) {
            flock($ctx->lock, LOCK_UN);
            fclose($ctx->lock);
        }
    }

    return 0;
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === realpath(__FILE__)) {
    exit(ojsMain($argv));
}
