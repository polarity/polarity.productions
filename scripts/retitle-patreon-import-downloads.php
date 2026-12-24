<?php

/**
 * One-off retitle helper for Patreon import rows that used repeated post titles.
 *
 * Dry-run is the default. Pass --apply to update link titles and attached shortlink
 * titles for safe repeated-title groups.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script can only be run from the command line.\n");
    exit(1);
}

$appRoot = dirname(__DIR__);
require_once $appRoot . '/dispenser/lib/src/auth.php';
require_once $appRoot . '/dispenser/lib/src/db.php';

function retitleParseArgs(array $argv, string $appRoot): array {
    $options = [
        'apply' => false,
        'report' => $appRoot . '/scripts/retitle-patreon-import-downloads.report.csv',
    ];

    for ($i = 1; $i < count($argv); $i++) {
        $arg = $argv[$i];
        if ($arg === '--apply') {
            $options['apply'] = true;
        } elseif ($arg === '--help' || $arg === '-h') {
            retitlePrintHelp();
            exit(0);
        } elseif (str_starts_with($arg, '--report=')) {
            $options['report'] = retitleResolvePath(substr($arg, 9), $appRoot);
        } elseif ($arg === '--report' && isset($argv[$i + 1])) {
            $options['report'] = retitleResolvePath($argv[++$i], $appRoot);
        } else {
            throw new InvalidArgumentException('Unknown argument: ' . $arg);
        }
    }

    return $options;
}

function retitlePrintHelp(): void {
    echo "Usage: php scripts/retitle-patreon-import-downloads.php [--apply] [--report PATH]\n";
    echo "\n";
    echo "Dry-run is the default. Only groups where every title shares the same imported base are retitled.\n";
}

function retitleResolvePath(string $path, string $baseDir): string {
    $path = trim($path, "\"' ");
    if (preg_match('/^[A-Za-z]:[\/\\\\]/', $path) || str_starts_with($path, '/') || str_starts_with($path, '\\\\')) {
        return $path;
    }

    return rtrim($baseDir, '/\\') . '/' . str_replace('\\', '/', $path);
}

function retitleDownloadExtensionPattern(): string {
    return 'zip|rar|7z|pdf|psd|ai|aep|prproj|c4d|blend|obj|fbx|ma|mb|lrtemplate|xmp|dng|bwpreset|bwproject|bwsound|preset|wav|mp3|ogg|flac|als|alp';
}

function retitleBaseTitle(string $title): string {
    return trim(preg_replace('/\s+-\s+\d+$/', '', $title) ?? $title);
}

function retitleTitleKey(string $title): string {
    $title = strtolower(retitleBaseTitle($title));
    return trim(preg_replace('/\s+/', ' ', $title) ?? $title);
}

function retitleTitleFromUrl(string $url): string {
    $path = (string)(parse_url($url, PHP_URL_PATH) ?? '');
    $basename = rawurldecode(basename($path));
    $basename = preg_replace('/\.(?:' . retitleDownloadExtensionPattern() . ')$/i', '', $basename) ?? $basename;
    $basename = preg_replace('/[_-]+/', ' ', $basename) ?? $basename;
    $basename = preg_replace('/\s+/', ' ', $basename) ?? $basename;
    return trim($basename, " \t\n\r\0\x0B-_.");
}

function retitleLoadGroups(): array {
    $pdo = get_pdo();
    $stmt = $pdo->query("SELECT * FROM links WHERE patreon_post_url IS NOT NULL AND patreon_post_url <> '' ORDER BY patreon_post_url, id");
    $groups = [];
    foreach ($stmt->fetchAll() as $link) {
        $groups[(string)$link['patreon_post_url']][] = $link;
    }

    return array_filter($groups, static fn (array $group): bool => count($group) > 1);
}

function retitleBuildActions(array $groups): array {
    $actions = [];
    foreach ($groups as $patreonUrl => $links) {
        $baseKeys = [];
        foreach ($links as $link) {
            $baseKeys[retitleTitleKey((string)$link['title'])] = true;
        }

        if (count($baseKeys) !== 1) {
            continue;
        }

        $usedTitles = [];
        foreach ($links as $link) {
            $newTitle = retitleTitleFromUrl((string)$link['url']);
            if ($newTitle === '' || strcasecmp($newTitle, (string)$link['title']) === 0) {
                continue;
            }

            $uniqueTitle = retitleUniqueTitle($newTitle, $usedTitles);
            $usedTitles[strtolower($uniqueTitle)] = true;

            $actions[] = [
                'link_id' => (int)$link['id'],
                'old_title' => (string)$link['title'],
                'new_title' => $uniqueTitle,
                'url' => (string)$link['url'],
                'patreon_post_url' => $patreonUrl,
                'shortlink_id' => (string)($link['shortlink_id'] ?? ''),
                'short_code' => (string)($link['short_code'] ?? ''),
                'short_url' => (string)($link['short_url'] ?? ''),
            ];
        }
    }

    return $actions;
}

function retitleUniqueTitle(string $title, array $usedTitles): string {
    $candidate = substr($title, 0, 255);
    $base = $candidate;
    $suffix = 2;
    while (isset($usedTitles[strtolower($candidate)])) {
        $suffixText = ' ' . $suffix++;
        $candidate = substr($base, 0, 255 - strlen($suffixText)) . $suffixText;
    }

    return $candidate;
}

function retitleApplyActions(array $actions): array {
    $pdo = get_pdo();
    $stats = [
        'links_updated' => 0,
        'shortlinks_updated' => 0,
        'failed' => 0,
    ];

    foreach ($actions as $action) {
        try {
            $stmt = $pdo->prepare('UPDATE links SET title = ? WHERE id = ?');
            $stmt->execute([$action['new_title'], $action['link_id']]);
            $stats['links_updated']++;

            $shortlinkId = (int)$action['shortlink_id'];
            if ($shortlinkId > 0) {
                retitleUpdateShortlinkTitle($shortlinkId, $action['new_title']);
                $stats['shortlinks_updated']++;
            }
        } catch (Throwable $error) {
            fwrite(STDERR, 'Could not retitle link #' . $action['link_id'] . ': ' . $error->getMessage() . "\n");
            $stats['failed']++;
        }
    }

    return $stats;
}

function retitleUpdateShortlinkTitle(int $shortlinkId, string $title): void {
    $pdo = get_shortener_pdo();
    ensure_shortener_tables_available($pdo);
    $stmt = $pdo->prepare('UPDATE shortlinks SET title = ? WHERE id = ?');
    $stmt->execute([$title, $shortlinkId]);
}

function retitleWriteReport(string $path, array $actions): void {
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
        throw new RuntimeException('Could not create report directory: ' . $dir);
    }

    $handle = fopen($path, 'w');
    if (!$handle) {
        throw new RuntimeException('Could not write report: ' . $path);
    }

    $headers = [
        'link_id',
        'old_title',
        'new_title',
        'url',
        'patreon_post_url',
        'shortlink_id',
        'short_code',
        'short_url',
    ];
    fputcsv($handle, $headers);
    foreach ($actions as $action) {
        fputcsv($handle, array_map(static fn ($header) => $action[$header] ?? '', $headers));
    }
    fclose($handle);
}

try {
    $options = retitleParseArgs($argv, $appRoot);
    $actions = retitleBuildActions(retitleLoadGroups());
    $stats = [
        'links_updated' => 0,
        'shortlinks_updated' => 0,
        'failed' => 0,
    ];

    if ($options['apply']) {
        $stats = retitleApplyActions($actions);
    }

    retitleWriteReport($options['report'], $actions);
    echo ($options['apply'] ? 'Apply complete.' : 'Dry run complete.') . "\n";
    echo 'Retitle actions: ' . count($actions) . "\n";
    if ($options['apply']) {
        echo 'Links updated: ' . $stats['links_updated'] . "\n";
        echo 'Shortlink titles updated: ' . $stats['shortlinks_updated'] . "\n";
        echo 'Failures: ' . $stats['failed'] . "\n";
    }
    echo 'Report: ' . $options['report'] . "\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Retitle failed: ' . $error->getMessage() . "\n");
    exit(1);
}
