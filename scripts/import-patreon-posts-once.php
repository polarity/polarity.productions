<?php

/**
 * One-off Patreon posts.csv backfill importer for Polarity Dispenser.
 *
 * Dry-run is the default. Pass --apply to create dispenser links.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script can only be run from the command line.\n");
    exit(1);
}

$appRoot = dirname(__DIR__);
require_once $appRoot . '/dispenser/lib/src/auth.php';
require_once $appRoot . '/dispenser/lib/src/db.php';

const PATREON_IMPORT_DEFAULT_CSV = 'F:\\GitHub\\patreon-crawl\\posts.csv';
const PATREON_IMPORT_PATREON_BASE = 'https://www.patreon.com';

function patreonImportAllowedTiers(): array {
    return [
        'free' => 'Free',
        'basic support' => 'Basic Support',
        'polarity squad' => 'Polarity Squad',
        'premium' => 'Premium',
        'gold' => 'Gold',
        'gold club' => 'Gold Club',
    ];
}

function patreonImportTierRanks(): array {
    return [
        'free' => 0,
        'basic support' => 1,
        'polarity squad' => 3,
        'premium' => 4,
        'gold' => 5,
        'gold club' => 5,
    ];
}

function patreonImportParseArgs(array $argv, string $appRoot): array {
    $options = [
        'apply' => false,
        'csv' => PATREON_IMPORT_DEFAULT_CSV,
        'report' => $appRoot . '/scripts/import-patreon-posts.report.csv',
        'tier_map' => $appRoot . '/scripts/patreon-tier-map.json',
        'limit' => null,
        'resolve' => true,
    ];

    for ($i = 1; $i < count($argv); $i++) {
        $arg = $argv[$i];
        if ($arg === '--apply') {
            $options['apply'] = true;
        } elseif ($arg === '--no-resolve') {
            $options['resolve'] = false;
        } elseif ($arg === '--help' || $arg === '-h') {
            patreonImportPrintHelp();
            exit(0);
        } elseif (str_starts_with($arg, '--csv=')) {
            $options['csv'] = substr($arg, 6);
        } elseif ($arg === '--csv' && isset($argv[$i + 1])) {
            $options['csv'] = $argv[++$i];
        } elseif (str_starts_with($arg, '--report=')) {
            $options['report'] = substr($arg, 9);
        } elseif ($arg === '--report' && isset($argv[$i + 1])) {
            $options['report'] = $argv[++$i];
        } elseif (str_starts_with($arg, '--tier-map=')) {
            $options['tier_map'] = substr($arg, 11);
        } elseif ($arg === '--tier-map' && isset($argv[$i + 1])) {
            $options['tier_map'] = $argv[++$i];
        } elseif (str_starts_with($arg, '--limit=')) {
            $options['limit'] = max(1, (int)substr($arg, 8));
        } elseif ($arg === '--limit' && isset($argv[$i + 1])) {
            $options['limit'] = max(1, (int)$argv[++$i]);
        } else {
            throw new InvalidArgumentException('Unknown argument: ' . $arg);
        }
    }

    $options['csv'] = patreonImportResolvePath($options['csv'], $appRoot);
    $options['report'] = patreonImportResolvePath($options['report'], $appRoot);
    $options['tier_map'] = patreonImportResolvePath($options['tier_map'], $appRoot);

    return $options;
}

function patreonImportPrintHelp(): void {
    echo "Usage: php scripts/import-patreon-posts-once.php [--apply] [options]\n\n";
    echo "Options:\n";
    echo "  --csv PATH       posts.csv path. Defaults to F:\\GitHub\\patreon-crawl\\posts.csv\n";
    echo "  --report PATH    Report CSV path. Defaults to scripts/import-patreon-posts.report.csv\n";
    echo "  --tier-map PATH  Tier map JSON path. Defaults to scripts/patreon-tier-map.json\n";
    echo "  --limit N        Process only the first N posts.\n";
    echo "  --no-resolve     Do not resolve shortener redirects.\n";
    echo "  --apply          Create dispenser links. Default is dry-run.\n";
}

function patreonImportResolvePath(string $path, string $baseDir): string {
    $path = trim($path, "\"' ");
    if (preg_match('/^[A-Za-z]:[\/\\\\]/', $path) || str_starts_with($path, '/') || str_starts_with($path, '\\\\')) {
        return $path;
    }

    return rtrim($baseDir, '/\\') . '/' . str_replace('\\', '/', $path);
}

function patreonImportLoadTierMap(string $path): array {
    if (!is_file($path)) {
        return [];
    }

    $decoded = json_decode((string)file_get_contents($path), true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Tier map is not valid JSON: ' . $path);
    }

    $map = [];
    foreach ($decoded as $id => $tier) {
        if (str_starts_with((string)$id, '_')) {
            continue;
        }
        $map[trim((string)$id)] = trim((string)$tier);
    }

    return $map;
}

function patreonImportReadCsv(string $path, ?int $limit): array {
    if (!is_file($path)) {
        throw new RuntimeException('CSV file not found: ' . $path);
    }

    $handle = fopen($path, 'r');
    if (!$handle) {
        throw new RuntimeException('Could not open CSV file: ' . $path);
    }

    $headers = fgetcsv($handle);
    if (!$headers) {
        fclose($handle);
        throw new RuntimeException('CSV file has no header row.');
    }

    $rows = [];
    while (($data = fgetcsv($handle)) !== false) {
        $row = [];
        foreach ($headers as $index => $header) {
            $row[(string)$header] = $data[$index] ?? '';
        }
        $rows[] = $row;

        if ($limit !== null && count($rows) >= $limit) {
            break;
        }
    }

    fclose($handle);
    return $rows;
}

function patreonImportExistingLinks(): array {
    $pdo = get_pdo();
    $stmt = $pdo->query('SELECT id, title, url, shortlink_id, short_url, patreon_post_url FROM links');
    $links = $stmt->fetchAll();
    $known = [
        'patreon' => [],
        'url' => [],
        'warnings' => [],
    ];

    foreach ($links as $link) {
        foreach (patreonImportUrlKeys((string)($link['patreon_post_url'] ?? '')) as $key) {
            $known['patreon'][$key] = $link;
        }

        foreach (patreonImportUrlKeys((string)($link['url'] ?? '')) as $key) {
            $known['url'][$key] = $link;
        }

        foreach (patreonImportUrlKeys((string)($link['short_url'] ?? '')) as $key) {
            $known['url'][$key] = $link;
        }
    }

    try {
        if (shortener_is_enabled()) {
            foreach ($links as $link) {
                $shortlinkId = (int)($link['shortlink_id'] ?? 0);
                if ($shortlinkId <= 0) {
                    continue;
                }

                $shortlink = find_shortlink_by_id($shortlinkId);
                if (!$shortlink || empty($shortlink['target_url'])) {
                    continue;
                }

                foreach (patreonImportUrlKeys((string)$shortlink['target_url']) as $key) {
                    $known['url'][$key] = $link;
                }
            }
        }
    } catch (Throwable $error) {
        $known['warnings'][] = 'Could not inspect shortener targets: ' . $error->getMessage();
    }

    return $known;
}

function patreonImportResolveTier(string $value, array $tierMap): array {
    $value = trim($value);
    if ($value === '') {
        return [
            'tier' => 'Free',
            'unknown' => [],
        ];
    }

    $allowed = patreonImportAllowedTiers();
    $ranks = patreonImportTierRanks();
    $resolved = [];
    $unknown = [];
    $parts = preg_split('/\s*,\s*/', $value) ?: [];

    foreach ($parts as $part) {
        $part = trim($part);
        if ($part === '') {
            continue;
        }

        $lower = strtolower($part);
        if (isset($allowed[$lower])) {
            $resolved[] = $allowed[$lower];
            continue;
        }

        $mapped = $tierMap[$part] ?? null;
        $mappedLower = strtolower(trim((string)$mapped));
        if ($mappedLower !== '' && isset($allowed[$mappedLower])) {
            $resolved[] = $allowed[$mappedLower];
            continue;
        }

        $unknown[] = $part;
    }

    if ($unknown) {
        return [
            'tier' => '',
            'unknown' => array_values(array_unique($unknown)),
        ];
    }

    if (!$resolved) {
        return [
            'tier' => '',
            'unknown' => $parts,
        ];
    }

    $best = null;
    $bestRank = null;
    foreach (array_unique($resolved) as $tier) {
        $rank = $ranks[strtolower($tier)] ?? 999;
        if ($bestRank === null || $rank < $bestRank) {
            $best = $tier;
            $bestRank = $rank;
        }
    }

    return [
        'tier' => $best ?: '',
        'unknown' => [],
    ];
}

function patreonImportFullPatreonUrl(string $value): string {
    $value = trim(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($value === '') {
        return '';
    }

    if (str_starts_with($value, '/')) {
        return PATREON_IMPORT_PATREON_BASE . $value;
    }

    return $value;
}

function patreonImportContentDate(string $publishedAt): string {
    $publishedAt = trim($publishedAt);
    if (preg_match('/^\d{4}-\d{2}-\d{2}/', $publishedAt, $match)) {
        return $match[0];
    }

    return '';
}

function patreonImportLoadHtmlDocument(string $html): ?DOMDocument {
    if (!class_exists('DOMDocument')) {
        return null;
    }

    $doc = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $loaded = $doc->loadHTML('<!doctype html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>');
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    return $loaded ? $doc : null;
}

function patreonImportPlainText(string $html): string {
    $doc = patreonImportLoadHtmlDocument($html);
    if ($doc) {
        $body = $doc->getElementsByTagName('body')->item(0);
        if ($body) {
            return trim(preg_replace('/\s+/', ' ', html_entity_decode($body->textContent, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
        }
    }

    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
}

function patreonImportSplitUrlList(string $value): array {
    $value = trim($value);
    if ($value === '') {
        return [];
    }

    $parts = preg_split('/,\s+(?=https?:\/\/)/i', $value) ?: [];
    return array_values(array_filter(array_map('patreonImportCleanUrlText', $parts)));
}

function patreonImportCleanUrlText(string $value): string {
    $value = trim(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $value = preg_replace('/[\x00-\x1F\x7F]+/', '', $value) ?? $value;
    $value = trim($value, " \t\n\r\0\x0B\"'<>.,;)");

    return patreonImportTrimGluedDownloadSuffix($value);
}

function patreonImportDownloadExtensionPattern(): string {
    return 'zip|rar|7z|pdf|psd|ai|aep|prproj|c4d|blend|obj|fbx|ma|mb|lrtemplate|xmp|dng|bwpreset|bwproject|bwsound|preset|wav|mp3|ogg|flac|als|alp';
}

function patreonImportTrimGluedDownloadSuffix(string $url): string {
    $pattern = '/(\.(?:' . patreonImportDownloadExtensionPattern() . '))(?:[A-Za-z0-9_-]+)(?=$|[?#])/i';
    return preg_replace($pattern, '$1', $url, 1) ?? $url;
}

function patreonImportExtractAnchors(string $html): array {
    $doc = patreonImportLoadHtmlDocument($html);
    if (!$doc) {
        return [];
    }

    $anchors = [];
    foreach ($doc->getElementsByTagName('a') as $anchor) {
        $href = patreonImportCleanUrlText($anchor->getAttribute('href'));
        if ($href === '') {
            continue;
        }

        $label = trim(preg_replace('/\s+/', ' ', $anchor->textContent) ?? '');
        $parentText = '';
        if ($anchor->parentNode) {
            $parentText = trim(preg_replace('/\s+/', ' ', $anchor->parentNode->textContent) ?? '');
        }
        $context = $parentText;
        if ($label !== '' && $parentText !== '') {
            $position = strpos($parentText, $label);
            if ($position !== false) {
                $start = max(0, $position - 80);
                $context = substr($parentText, $start, strlen($label) + 160);
            }
        }

        $anchors[] = [
            'href' => $href,
            'label' => $label,
            'context' => trim($context),
        ];
    }

    return $anchors;
}

function patreonImportExtractPlainUrls(string $html): array {
    $text = patreonImportVisibleTextForUrlScan($html);
    preg_match_all('/https?:\/\/[^\s<>"\']+/i', $text, $matches);
    return array_values(array_unique(array_map('patreonImportCleanUrlText', $matches[0] ?? [])));
}

function patreonImportExtractPlainUrlMatches(string $html): array {
    $text = patreonImportVisibleTextForUrlScan($html);
    preg_match_all('/https?:\/\/[^\s<>"\']+/i', $text, $matches, PREG_OFFSET_CAPTURE);

    $results = [];
    foreach ($matches[0] ?? [] as $match) {
        $url = patreonImportCleanUrlText($match[0]);
        $position = (int)$match[1];
        $start = max(0, $position - 80);
        $context = substr($text, $start, strlen($match[0]) + 160);
        $results[] = [
            'url' => $url,
            'context' => trim($context),
        ];
    }

    return $results;
}

function patreonImportVisibleTextForUrlScan(string $html): string {
    $html = preg_replace('/<(br|\/p|\/div|\/li|\/h[1-6]|\/ul|\/ol)\b[^>]*>/i', ' ', $html) ?? $html;
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return preg_replace('/\s+/', ' ', $text) ?? $text;
}

function patreonImportHost(string $url): string {
    $host = parse_url($url, PHP_URL_HOST);
    return strtolower((string)$host);
}

function patreonImportPath(string $url): string {
    return (string)(parse_url($url, PHP_URL_PATH) ?? '');
}

function patreonImportIsShortenerUrl(string $url): bool {
    $host = preg_replace('/^www\./', '', patreonImportHost($url));
    return in_array($host, [
        'bit.ly',
        'goo.gl',
        'tinyurl.com',
        't.co',
        'ow.ly',
        'buff.ly',
        'shorturl.at',
    ], true);
}

function patreonImportUnwrapYoutubeRedirect(string $url): ?string {
    $host = patreonImportHost($url);
    $path = patreonImportPath($url);
    if (!str_ends_with($host, 'youtube.com') || $path !== '/redirect') {
        return null;
    }

    parse_str(html_entity_decode((string)(parse_url($url, PHP_URL_QUERY) ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $query);
    $target = $query['q'] ?? $query['url'] ?? null;
    if (!is_string($target) || !filter_var($target, FILTER_VALIDATE_URL)) {
        return null;
    }

    return patreonImportCleanUrlText($target);
}

function patreonImportIsYoutubeUrl(string $url): bool {
    $host = preg_replace('/^www\./', '', patreonImportHost($url));
    return in_array($host, ['youtube.com', 'youtu.be', 'm.youtube.com'], true);
}

function patreonImportCanonicalYoutubeUrl(string $url): string {
    $url = patreonImportCleanUrlText($url);
    if ($url === '' || !patreonImportIsYoutubeUrl($url)) {
        return '';
    }

    if (patreonImportUnwrapYoutubeRedirect($url)) {
        return '';
    }

    $host = preg_replace('/^www\./', '', patreonImportHost($url));
    $path = trim(patreonImportPath($url), '/');
    $videoId = '';

    if ($host === 'youtu.be') {
        $videoId = explode('/', $path)[0] ?? '';
    } elseif (preg_match('#^(embed|shorts)/([A-Za-z0-9_-]{11})#', $path, $match)) {
        $videoId = $match[2];
    } else {
        parse_str((string)(parse_url($url, PHP_URL_QUERY) ?? ''), $query);
        $videoId = is_string($query['v'] ?? null) ? $query['v'] : '';
    }

    if (!preg_match('/^[A-Za-z0-9_-]{11}$/', $videoId)) {
        return '';
    }

    return 'https://www.youtube.com/watch?v=' . $videoId;
}

function patreonImportExtractYoutubeUrl(array $post): string {
    $candidates = [];
    if (!empty($post['embed_url'])) {
        $candidates[] = $post['embed_url'];
    }

    foreach (patreonImportSplitUrlList((string)($post['youtube_links'] ?? '')) as $url) {
        $candidates[] = $url;
    }

    foreach (patreonImportExtractPlainUrls((string)($post['content'] ?? '')) as $url) {
        if (patreonImportIsYoutubeUrl($url)) {
            $candidates[] = $url;
        }
    }

    foreach ($candidates as $candidate) {
        $canonical = patreonImportCanonicalYoutubeUrl($candidate);
        if ($canonical !== '') {
            return $canonical;
        }
    }

    return '';
}

function patreonImportIsDirectDownloadUrl(string $url): bool {
    $path = patreonImportPath($url);
    return (bool)preg_match('/\.(' . patreonImportDownloadExtensionPattern() . ')(?:$|[?#])/i', $path);
}

function patreonImportIsAcceptedFileHost(string $url): bool {
    $host = preg_replace('/^www\./', '', patreonImportHost($url));
    $path = patreonImportPath($url);

    if ($host === 'raw.githubusercontent.com') {
        return patreonImportIsDirectDownloadUrl($url);
    }

    if ($host === 'github.com' && (str_contains($path, '/raw/') || str_contains($path, '/releases/download/'))) {
        return patreonImportIsDirectDownloadUrl($url);
    }

    return in_array($host, [
        'drive.google.com',
        'dropbox.com',
        'mega.nz',
        'mediafire.com',
        'we.tl',
        'wetransfer.com',
    ], true);
}

function patreonImportIsAcceptedDownloadTarget(string $url): bool {
    return filter_var($url, FILTER_VALIDATE_URL)
        && (patreonImportIsDirectDownloadUrl($url) || patreonImportIsAcceptedFileHost($url));
}

function patreonImportHasDownloadIntent(string $text): bool {
    return (bool)preg_match('/\b(download|preset|project\s*file|samples?|sample\s*pack|stems?|repository|repo|source\s*files?|flac|wav|zip)\b/i', $text);
}

function patreonImportShouldUseUrlAsCandidate(string $url, string $textContext, bool $fromFileLinks = false): bool {
    $url = patreonImportCleanUrlText($url);
    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        return false;
    }

    $target = patreonImportUnwrapYoutubeRedirect($url) ?: $url;

    if (patreonImportIsAcceptedDownloadTarget($target)) {
        return true;
    }

    if (patreonImportIsShortenerUrl($target) && ($fromFileLinks || patreonImportHasDownloadIntent($textContext))) {
        return true;
    }

    if (patreonImportIsAcceptedFileHost($target) && patreonImportHasDownloadIntent($textContext)) {
        return true;
    }

    return false;
}

function patreonImportExtractDownloadCandidates(array $post): array {
    $candidates = [];
    $seen = [];
    $plainText = patreonImportPlainText((string)($post['content'] ?? ''));

    $add = function (string $url, string $source, string $context = '', string $label = '') use (&$candidates, &$seen): void {
        $url = patreonImportCleanUrlText($url);
        $target = patreonImportUnwrapYoutubeRedirect($url) ?: $url;
        $keys = patreonImportUrlKeys($target);
        $key = $keys[0] ?? strtolower($target);
        if ($url === '' || isset($seen[$key])) {
            return;
        }

        $seen[$key] = true;
        $candidates[] = [
            'original_url' => $url,
            'target_url' => $target,
            'source' => $source,
            'context' => $context,
            'label' => $label,
        ];
    };

    foreach (patreonImportSplitUrlList((string)($post['file_links'] ?? '')) as $url) {
        if (patreonImportShouldUseUrlAsCandidate($url, $plainText, true)) {
            $add($url, 'file_links', $plainText);
        }
    }

    foreach (patreonImportExtractAnchors((string)($post['content'] ?? '')) as $anchor) {
        $context = trim($anchor['label'] . ' ' . $anchor['context']);
        if (patreonImportShouldUseUrlAsCandidate($anchor['href'], $context)) {
            $add($anchor['href'], 'content_link', $context, $anchor['label']);
        }
    }

    foreach (patreonImportExtractPlainUrlMatches((string)($post['content'] ?? '')) as $match) {
        if (patreonImportShouldUseUrlAsCandidate($match['url'], $match['context'])) {
            $add($match['url'], 'content_url', $match['context']);
        }
    }

    return $candidates;
}

function patreonImportResolveCandidateUrl(string $url, bool $resolve, string $resolverScript): array {
    $url = patreonImportUnwrapYoutubeRedirect($url) ?: $url;

    if (patreonImportIsAcceptedDownloadTarget($url)) {
        return [
            'url' => $url,
            'status' => 'direct',
            'warning' => '',
        ];
    }

    if (!$resolve) {
        return [
            'url' => $url,
            'status' => 'unresolved',
            'warning' => 'resolution_disabled',
        ];
    }

    if (!patreonImportIsShortenerUrl($url)) {
        return [
            'url' => $url,
            'status' => 'unresolved',
            'warning' => 'not_a_direct_download',
        ];
    }

    $resolved = patreonImportResolveWithNode($url, $resolverScript);
    if (!$resolved['ok']) {
        return [
            'url' => '',
            'status' => 'unresolved',
            'warning' => $resolved['error'],
        ];
    }

    $finalUrl = patreonImportUnwrapYoutubeRedirect($resolved['url']) ?: $resolved['url'];
    if (!patreonImportIsAcceptedDownloadTarget($finalUrl)) {
        return [
            'url' => $finalUrl,
            'status' => 'review',
            'warning' => 'resolved_url_is_not_a_known_download_target',
        ];
    }

    return [
        'url' => $finalUrl,
        'status' => 'resolved',
        'warning' => '',
    ];
}

function patreonImportResolveWithNode(string $url, string $resolverScript): array {
    if (!is_file($resolverScript)) {
        return [
            'ok' => false,
            'error' => 'resolver_script_missing',
        ];
    }

    $command = 'node ' . escapeshellarg($resolverScript) . ' ' . escapeshellarg($url);
    $output = shell_exec($command);
    if (!is_string($output) || trim($output) === '') {
        return [
            'ok' => false,
            'error' => 'resolver_returned_no_output',
        ];
    }

    $decoded = json_decode($output, true);
    if (!is_array($decoded) || empty($decoded['ok']) || empty($decoded['url'])) {
        return [
            'ok' => false,
            'error' => is_array($decoded) && !empty($decoded['error']) ? (string)$decoded['error'] : 'resolver_failed',
        ];
    }

    return [
        'ok' => true,
        'url' => patreonImportCleanUrlText((string)$decoded['url']),
    ];
}

function patreonImportUrlKeys(string $url): array {
    $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($url === '') {
        return [];
    }

    $parts = parse_url($url);
    if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
        return [strtolower(rtrim($url, '/'))];
    }

    $scheme = strtolower((string)$parts['scheme']);
    $host = strtolower((string)$parts['host']);
    $path = $parts['path'] ?? '';
    $query = isset($parts['query']) ? '?' . html_entity_decode((string)$parts['query'], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
    $base = $scheme . '://' . $host . rtrim($path, '/') . $query;
    $base = rtrim($base, '/');
    $decoded = rawurldecode($base);

    return array_values(array_unique(array_filter([
        strtolower($base),
        strtolower($decoded),
        patreonImportComparableUrlKey($url),
    ])));
}

function patreonImportComparableUrlKey(string $url): string {
    $url = trim(html_entity_decode(rawurldecode($url), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $parts = parse_url($url);
    if (!$parts || empty($parts['host'])) {
        return strtolower(rtrim($url, '/'));
    }

    $host = strtolower((string)$parts['host']);
    $path = (string)($parts['path'] ?? '');
    $query = isset($parts['query']) ? '?' . (string)$parts['query'] : '';

    if ($host === 'github.com') {
        $segments = explode('/', trim($path, '/'));
        $rawIndex = array_search('raw', $segments, true);
        if (count($segments) >= 5 && $rawIndex === 2) {
            $owner = $segments[0];
            $repo = $segments[1];
            $branch = $segments[3] ?? '';
            $fileSegments = array_slice($segments, 4);

            if ($branch === 'refs' && ($segments[4] ?? '') === 'heads') {
                $branch = $segments[5] ?? '';
                $fileSegments = array_slice($segments, 6);
            }

            return strtolower('raw.githubusercontent.com/' . $owner . '/' . $repo . '/' . $branch . '/' . implode('/', $fileSegments));
        }
    }

    if ($host === 'raw.githubusercontent.com') {
        $segments = explode('/', trim($path, '/'));
        if (count($segments) >= 5 && ($segments[2] ?? '') === 'refs' && ($segments[3] ?? '') === 'heads') {
            $segments = array_merge(array_slice($segments, 0, 2), [$segments[4] ?? ''], array_slice($segments, 5));
        }

        return strtolower($host . '/' . implode('/', $segments));
    }

    return strtolower($host . rtrim($path, '/') . $query);
}

function patreonImportDuplicateStatus(string $patreonUrl, string $downloadUrl, array $known, array $stagedUrls): string {
    $hasPatreon = false;
    foreach (patreonImportUrlKeys($patreonUrl) as $key) {
        if (isset($known['patreon'][$key])) {
            $hasPatreon = true;
            break;
        }
    }

    $hasUrl = false;
    foreach (patreonImportUrlKeys($downloadUrl) as $key) {
        if (isset($known['url'][$key]) || isset($stagedUrls[$key])) {
            $hasUrl = true;
            break;
        }
    }

    if ($hasPatreon && $hasUrl) {
        return 'duplicate_both';
    }
    if ($hasPatreon) {
        return 'duplicate_post';
    }
    if ($hasUrl) {
        return 'duplicate_url';
    }

    return '';
}

function patreonImportInferCategory(string $title, string $url, string $content): string {
    $haystack = strtolower($title . ' ' . $url . ' ' . $content);

    if (preg_match('/\b(sample|samples|drum\s*machine|one[-\s]*shot|wav|pack)\b/', $haystack)) {
        return 'Samples';
    }
    if (preg_match('/\b(course|masterclass|workshop)\b/', $haystack)) {
        return 'Course';
    }
    if (preg_match('/\b(project|template|\.bwproject|projects\/|full\s+bitwig)\b/', $haystack)) {
        return 'Project';
    }
    if (preg_match('/\b(preset|device|tool|bwpreset|bwsound|tools-bitwig)\b/', $haystack)) {
        return 'Preset';
    }
    if (preg_match('/\b(video|tutorial)\b/', $haystack)) {
        return 'Video';
    }

    return 'Link';
}

function patreonImportTitleForCandidate(string $title, array $candidate, int $index, int $total): string {
    $title = trim($title) !== '' ? trim($title) : 'Patreon Download';

    if ($total > 1) {
        $candidateTitle = patreonImportCandidateTitle($candidate);
        if ($candidateTitle !== '') {
            return substr($candidateTitle, 0, 255);
        }
    }

    if ($total <= 1 || $index === 0) {
        return substr($title, 0, 255);
    }

    return substr($title . ' - ' . ($index + 1), 0, 255);
}

function patreonImportCandidateTitle(array $candidate): string {
    $label = patreonImportCleanCandidateTitle((string)($candidate['label'] ?? ''));
    $url = (string)($candidate['target_url'] ?? $candidate['original_url'] ?? '');

    if ($label !== '' && !filter_var($label, FILTER_VALIDATE_URL) && !patreonImportIsGenericDownloadLabel($label)) {
        return $label;
    }

    return patreonImportTitleFromDownloadUrl($url);
}

function patreonImportTitleFromDownloadUrl(string $url): string {
    $path = (string)(parse_url($url, PHP_URL_PATH) ?? '');
    $basename = rawurldecode(basename($path));
    $basename = preg_replace('/\.(?:' . patreonImportDownloadExtensionPattern() . ')$/i', '', $basename) ?? $basename;
    return patreonImportCleanCandidateTitle($basename);
}

function patreonImportCleanCandidateTitle(string $value): string {
    $value = html_entity_decode(rawurldecode($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $value = preg_replace('/[_-]+/', ' ', $value) ?? $value;
    $value = preg_replace('/\s+/', ' ', $value) ?? $value;
    return trim($value, " \t\n\r\0\x0B-_.");
}

function patreonImportIsGenericDownloadLabel(string $label): bool {
    $normalized = strtolower(preg_replace('/[^a-z0-9]+/', ' ', $label) ?? $label);
    $normalized = trim($normalized);
    return $normalized === ''
        || in_array($normalized, [
            'download',
            'download here',
            'download preset',
            'download presets',
            'download project',
            'download bitwig project',
            'here',
            'link',
        ], true);
}

function patreonImportMentionsYoutubeDescription(string $text): bool {
    return (bool)preg_match('/download[^.]{0,80}(youtube|yt|video)\s+description|description\s+of\s+the\s+video/i', $text);
}

function patreonImportMarkdownDescription(string $html, array $downloadUrls): string {
    $doc = patreonImportLoadHtmlDocument($html);
    if (!$doc) {
        return patreonImportCleanMarkdown(strip_tags($html));
    }

    $removeKeys = [];
    foreach ($downloadUrls as $url) {
        foreach (patreonImportUrlKeys($url) as $key) {
            $removeKeys[$key] = true;
        }
        $unwrapped = patreonImportUnwrapYoutubeRedirect($url);
        if ($unwrapped) {
            foreach (patreonImportUrlKeys($unwrapped) as $key) {
                $removeKeys[$key] = true;
            }
        }
    }

    $body = $doc->getElementsByTagName('body')->item(0);
    if (!$body) {
        return '';
    }

    $markdown = '';
    foreach ($body->childNodes as $child) {
        $markdown .= patreonImportNodeToMarkdown($child, $removeKeys);
    }

    return patreonImportCleanMarkdown($markdown);
}

function patreonImportNodeToMarkdown(DOMNode $node, array $removeKeys): string {
    if ($node instanceof DOMText) {
        return $node->wholeText;
    }

    if (!$node instanceof DOMElement) {
        $text = '';
        foreach ($node->childNodes as $child) {
            $text .= patreonImportNodeToMarkdown($child, $removeKeys);
        }
        return $text;
    }

    $tag = strtolower($node->tagName);
    if ($tag === 'img') {
        return '';
    }

    if ($tag === 'br') {
        return "\n";
    }

    if ($tag === 'a') {
        $href = patreonImportCleanUrlText($node->getAttribute('href'));
        if (patreonImportShouldRemoveDescriptionLink($href, $removeKeys)) {
            return '';
        }

        $label = patreonImportCleanInlineMarkdown(patreonImportChildrenToMarkdown($node, $removeKeys));
        if ($label === '') {
            $label = $href;
        }

        if (filter_var($href, FILTER_VALIDATE_URL)) {
            return '[' . $label . '](' . $href . ')';
        }

        return $label;
    }

    $inner = patreonImportChildrenToMarkdown($node, $removeKeys);

    if (in_array($tag, ['strong', 'b'], true)) {
        $clean = patreonImportCleanInlineMarkdown($inner);
        return $clean !== '' ? '**' . $clean . '**' : '';
    }

    if (in_array($tag, ['em', 'i'], true)) {
        return patreonImportCleanInlineMarkdown($inner);
    }

    if (preg_match('/^h([1-3])$/', $tag, $match)) {
        $clean = patreonImportCleanInlineMarkdown($inner);
        return $clean !== '' ? str_repeat('#', (int)$match[1]) . ' ' . $clean . "\n\n" : '';
    }

    if ($tag === 'li') {
        $clean = patreonImportCleanInlineMarkdown($inner);
        return $clean !== '' ? '- ' . $clean . "\n" : '';
    }

    if (in_array($tag, ['ul', 'ol'], true)) {
        return trim($inner) !== '' ? trim($inner) . "\n\n" : '';
    }

    if (in_array($tag, ['p', 'div', 'blockquote'], true)) {
        $clean = trim($inner);
        return $clean !== '' ? $clean . "\n\n" : '';
    }

    return $inner;
}

function patreonImportChildrenToMarkdown(DOMNode $node, array $removeKeys): string {
    $text = '';
    foreach ($node->childNodes as $child) {
        $text .= patreonImportNodeToMarkdown($child, $removeKeys);
    }
    return $text;
}

function patreonImportShouldRemoveDescriptionLink(string $href, array $removeKeys): bool {
    foreach (patreonImportUrlKeys($href) as $key) {
        if (isset($removeKeys[$key])) {
            return true;
        }
    }

    $unwrapped = patreonImportUnwrapYoutubeRedirect($href);
    if ($unwrapped) {
        foreach (patreonImportUrlKeys($unwrapped) as $key) {
            if (isset($removeKeys[$key])) {
                return true;
            }
        }
    }

    return false;
}

function patreonImportCleanInlineMarkdown(string $text): string {
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/[ \t]+/', ' ', $text) ?? $text;
    $text = preg_replace('/\s*\n\s*/', ' ', $text) ?? $text;
    return trim($text);
}

function patreonImportCleanMarkdown(string $markdown): string {
    $markdown = html_entity_decode($markdown, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $markdown = str_replace(["\r\n", "\r"], "\n", $markdown);
    $markdown = preg_replace('/[ \t]+\n/', "\n", $markdown) ?? $markdown;
    $markdown = preg_replace('/\n{3,}/', "\n\n", $markdown) ?? $markdown;

    $lines = [];
    foreach (explode("\n", $markdown) as $line) {
        $line = trim(preg_replace('/[ \t]{2,}/', ' ', $line) ?? $line);
        $compact = preg_replace('/[^\p{L}\p{N}]+/u', '', $line);
        if ($compact === null) {
            $compact = preg_replace('/[^A-Za-z0-9]+/', '', $line) ?? '';
        }

        if ($compact === '') {
            continue;
        }

        if (preg_match('/^download\s*:?\s*$/i', $line)) {
            continue;
        }

        if (!str_contains($line, '[')
            && preg_match('/\bdownload\b/i', $line)
            && preg_match('/\b(here|link|links?)\b/i', $line)
            && strlen($line) < 140) {
            continue;
        }

        $lines[] = $line;
    }

    return trim(preg_replace('/\n{3,}/', "\n\n", implode("\n", $lines)) ?? '');
}

function patreonImportBuildReportRows(array $posts, array $tierMap, array $known, array $options, string $resolverScript): array {
    $reportRows = [];
    $stagedUrls = [];
    $stats = [
        'total_posts' => count($posts),
        'youtube_posts' => 0,
        'video_only_posts' => 0,
        'candidate_downloads' => 0,
        'resolved_downloads' => 0,
        'duplicates' => 0,
        'unknown_tiers' => 0,
        'unresolved_shortlinks' => 0,
        'importable_rows' => 0,
    ];

    foreach ($posts as $post) {
        $title = trim((string)($post['title'] ?? ''));
        $content = (string)($post['content'] ?? '');
        $plainText = patreonImportPlainText($content);
        $patreonUrl = patreonImportFullPatreonUrl((string)($post['patreon_url'] ?? ''));
        $youtubeUrl = patreonImportExtractYoutubeUrl($post);
        $contentDate = patreonImportContentDate((string)($post['published_at'] ?? ''));
        $tierResult = patreonImportResolveTier((string)($post['tiers'] ?? ''), $tierMap);
        $unknownTiers = $tierResult['unknown'];
        $candidates = patreonImportExtractDownloadCandidates($post);
        $candidateCount = count($candidates);
        $downloadUrlsForDescription = [];

        if ($youtubeUrl !== '') {
            $stats['youtube_posts']++;
        }

        foreach ($candidates as $candidate) {
            $downloadUrlsForDescription[] = $candidate['original_url'];
            $downloadUrlsForDescription[] = $candidate['target_url'];
        }

        if ($candidateCount === 0) {
            if ($youtubeUrl !== '') {
                $stats['video_only_posts']++;
                $warning = patreonImportMentionsYoutubeDescription($plainText)
                    ? 'video_only_no_download; mentions download in YouTube description'
                    : 'video_only_no_download';
                $reportRows[] = patreonImportReportRow($post, $title, $patreonUrl, $youtubeUrl, '', '', '', $tierResult['tier'], 'Video', $contentDate, '', 'skip', $warning);
            }
            continue;
        }

        if ($unknownTiers) {
            $stats['unknown_tiers'] += $candidateCount;
        }

        $description = patreonImportMarkdownDescription($content, $downloadUrlsForDescription);

        foreach ($candidates as $index => $candidate) {
            $stats['candidate_downloads']++;
            $resolution = patreonImportResolveCandidateUrl($candidate['target_url'], (bool)$options['resolve'], $resolverScript);
            $resolvedUrl = $resolution['url'];
            $resolutionStatus = $resolution['status'];
            $category = patreonImportInferCategory($title, $resolvedUrl !== '' ? $resolvedUrl : $candidate['target_url'], $plainText);
            $rowTitle = patreonImportTitleForCandidate($title, $candidate, $index, $candidateCount);
            $duplicateStatus = $resolvedUrl !== '' ? patreonImportDuplicateStatus($patreonUrl, $resolvedUrl, $known, $stagedUrls) : '';
            $decision = 'import';
            $reason = '';

            if ($unknownTiers) {
                $decision = 'skip';
                $reason = 'unknown_tier_ids: ' . implode(', ', $unknownTiers);
            } elseif ($resolutionStatus === 'unresolved') {
                $decision = 'review';
                $reason = $resolution['warning'] !== '' ? $resolution['warning'] : 'unresolved_url';
                $stats['unresolved_shortlinks']++;
            } elseif ($resolutionStatus === 'review') {
                $decision = 'review';
                $reason = $resolution['warning'];
            } elseif ($duplicateStatus !== '') {
                $decision = 'skip';
                $reason = $duplicateStatus;
                $stats['duplicates']++;
            } elseif ($resolvedUrl === '' || !patreonImportIsAcceptedDownloadTarget($resolvedUrl)) {
                $decision = 'review';
                $reason = 'not_a_known_download_target';
            } else {
                $stats['resolved_downloads']++;
                $stats['importable_rows']++;
                foreach (patreonImportUrlKeys($resolvedUrl) as $key) {
                    $stagedUrls[$key] = true;
                }
            }

            if ($reason === '' && $resolution['warning'] !== '') {
                $reason = $resolution['warning'];
            }

            $reportRows[] = patreonImportReportRow(
                $post,
                $rowTitle,
                $patreonUrl,
                $youtubeUrl,
                $candidate['original_url'],
                $resolvedUrl,
                $resolutionStatus,
                $tierResult['tier'],
                $category,
                $contentDate,
                $duplicateStatus,
                $decision,
                $reason,
                $description
            );
        }
    }

    return [
        'rows' => $reportRows,
        'stats' => $stats,
    ];
}

function patreonImportReportRow(array $post, string $title, string $patreonUrl, string $youtubeUrl, string $originalUrl, string $resolvedUrl, string $resolvedStatus, string $tier, string $category, string $contentDate, string $duplicateStatus, string $decision, string $reason, string $description = ''): array {
    return [
        'post_id' => (string)($post['id'] ?? ''),
        'title' => $title,
        'patreon_post_url' => $patreonUrl,
        'youtube_url' => $youtubeUrl,
        'original_download_url' => $originalUrl,
        'resolved_download_url' => $resolvedUrl,
        'resolved_status' => $resolvedStatus,
        'required_tier' => $tier,
        'category' => $category,
        'content_date' => $contentDate,
        'duplicate_status' => $duplicateStatus,
        'decision' => $decision,
        'reason' => $reason,
        'description' => $description,
    ];
}

function patreonImportApplyRows(array &$rows): array {
    ensure_schema();
    $shortenerEnabled = false;
    $stats = [
        'created' => 0,
        'failed' => 0,
        'skipped' => 0,
    ];

    try {
        $shortenerEnabled = shortener_is_enabled();
    } catch (Throwable) {
        $shortenerEnabled = false;
    }

    foreach ($rows as &$row) {
        if ($row['decision'] !== 'import') {
            $stats['skipped']++;
            continue;
        }

        $shortMeta = [
            'shortlink_id' => null,
            'short_code' => null,
            'short_url' => null,
        ];

        try {
            if ($shortenerEnabled) {
                $shortMeta = create_shortlink($row['resolved_download_url'], $row['title']);
            }

            $created = create_link(
                $row['title'],
                $row['description'],
                $row['resolved_download_url'],
                $row['youtube_url'] !== '' ? $row['youtube_url'] : null,
                $row['patreon_post_url'] !== '' ? $row['patreon_post_url'] : null,
                null,
                $row['category'] !== '' ? $row['category'] : 'Link',
                $row['required_tier'] !== '' ? $row['required_tier'] : 'Free',
                null,
                $row['content_date'] !== '' ? $row['content_date'] : null,
                $shortMeta['shortlink_id'],
                $shortMeta['short_code'],
                $shortMeta['short_url']
            );

            if (!$created) {
                throw new RuntimeException('create_link returned false');
            }

            $row['reason'] = 'created_link_id: ' . $created;
            $stats['created']++;
        } catch (Throwable $error) {
            if ($shortenerEnabled && !empty($shortMeta['shortlink_id']) && !empty($shortMeta['created'])) {
                try {
                    delete_shortlink((int)$shortMeta['shortlink_id']);
                } catch (Throwable) {
                }
            }

            $row['decision'] = 'skip';
            $row['reason'] = 'apply_failed: ' . $error->getMessage();
            $stats['failed']++;
        }
    }

    unset($row);
    return $stats;
}

function patreonImportWriteReport(string $path, array $rows): void {
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
        throw new RuntimeException('Could not create report directory: ' . $dir);
    }

    $handle = fopen($path, 'w');
    if (!$handle) {
        throw new RuntimeException('Could not write report: ' . $path);
    }

    $headers = [
        'post_id',
        'title',
        'patreon_post_url',
        'youtube_url',
        'original_download_url',
        'resolved_download_url',
        'resolved_status',
        'required_tier',
        'category',
        'content_date',
        'duplicate_status',
        'decision',
        'reason',
        'description',
    ];
    fputcsv($handle, $headers);

    foreach ($rows as $row) {
        fputcsv($handle, array_map(static fn ($header) => $row[$header] ?? '', $headers));
    }

    fclose($handle);
}

function patreonImportPrintSummary(array $stats, array $applyStats, array $knownWarnings, array $options): void {
    echo $options['apply'] ? "Apply complete.\n" : "Dry run complete.\n";
    echo 'Posts processed: ' . $stats['total_posts'] . "\n";
    echo 'YouTube posts found: ' . $stats['youtube_posts'] . "\n";
    echo 'Video-only posts reported: ' . $stats['video_only_posts'] . "\n";
    echo 'Candidate downloads: ' . $stats['candidate_downloads'] . "\n";
    echo 'Resolved importable downloads: ' . $stats['resolved_downloads'] . "\n";
    echo 'Duplicate skips: ' . $stats['duplicates'] . "\n";
    echo 'Unknown tier skips: ' . $stats['unknown_tiers'] . "\n";
    echo 'Unresolved/review URLs: ' . $stats['unresolved_shortlinks'] . "\n";
    echo 'Importable rows: ' . $stats['importable_rows'] . "\n";

    if ($options['apply']) {
        echo 'Created rows: ' . $applyStats['created'] . "\n";
        echo 'Apply failures: ' . $applyStats['failed'] . "\n";
        echo 'Skipped rows: ' . $applyStats['skipped'] . "\n";
    }

    foreach ($knownWarnings as $warning) {
        echo 'Warning: ' . $warning . "\n";
    }

    echo 'Report: ' . $options['report'] . "\n";
}

try {
    $options = patreonImportParseArgs($argv, $appRoot);
    $tierMap = patreonImportLoadTierMap($options['tier_map']);
    $posts = patreonImportReadCsv($options['csv'], $options['limit']);
    $known = patreonImportExistingLinks();
    $resolverScript = $appRoot . '/scripts/resolve-url-once.js';
    $result = patreonImportBuildReportRows($posts, $tierMap, $known, $options, $resolverScript);
    $applyStats = [
        'created' => 0,
        'failed' => 0,
        'skipped' => 0,
    ];

    if ($options['apply']) {
        $applyStats = patreonImportApplyRows($result['rows']);
    }

    patreonImportWriteReport($options['report'], $result['rows']);
    patreonImportPrintSummary($result['stats'], $applyStats, $known['warnings'], $options);
} catch (Throwable $error) {
    fwrite(STDERR, 'Import failed: ' . $error->getMessage() . "\n");
    exit(1);
}
