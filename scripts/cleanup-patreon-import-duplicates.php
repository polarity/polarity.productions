<?php

/**
 * One-off cleanup for duplicate/bad rows created by the Patreon import.
 *
 * Dry-run is the default. Pass --apply to merge blank metadata into the kept row
 * and delete the duplicate/bad link rows.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script can only be run from the command line.\n");
    exit(1);
}

$appRoot = dirname(__DIR__);
require_once $appRoot . '/dispenser/lib/src/auth.php';
require_once $appRoot . '/dispenser/lib/src/db.php';

function cleanupParseArgs(array $argv, string $appRoot): array {
    $options = [
        'apply' => false,
        'report' => $appRoot . '/scripts/cleanup-patreon-import-duplicates.report.csv',
    ];

    for ($i = 1; $i < count($argv); $i++) {
        $arg = $argv[$i];
        if ($arg === '--apply') {
            $options['apply'] = true;
        } elseif ($arg === '--help' || $arg === '-h') {
            cleanupPrintHelp();
            exit(0);
        } elseif (str_starts_with($arg, '--report=')) {
            $options['report'] = cleanupResolvePath(substr($arg, 9), $appRoot);
        } elseif ($arg === '--report' && isset($argv[$i + 1])) {
            $options['report'] = cleanupResolvePath($argv[++$i], $appRoot);
        } else {
            throw new InvalidArgumentException('Unknown argument: ' . $arg);
        }
    }

    return $options;
}

function cleanupPrintHelp(): void {
    echo "Usage: php scripts/cleanup-patreon-import-duplicates.php [--apply] [--report PATH]\n";
    echo "\n";
    echo "Dry-run is the default. The report lists duplicate/bad rows and the row kept for each duplicate group.\n";
}

function cleanupResolvePath(string $path, string $baseDir): string {
    $path = trim($path, "\"' ");
    if (preg_match('/^[A-Za-z]:[\/\\\\]/', $path) || str_starts_with($path, '/') || str_starts_with($path, '\\\\')) {
        return $path;
    }

    return rtrim($baseDir, '/\\') . '/' . str_replace('\\', '/', $path);
}

function cleanupComparableUrlKey(string $url): string {
    $url = trim(html_entity_decode(rawurldecode($url), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($url === '') {
        return '';
    }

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

function cleanupIsMalformedImportedUrl(string $url): bool {
    $decoded = rawurldecode($url);
    return (bool)preg_match('/\.(zip|rar|7z|pdf|psd|ai|aep|prproj|c4d|blend|obj|fbx|ma|mb|lrtemplate|xmp|dng|preset|wav|mp3|ogg|flac|bwproject|bwpreset|bwsound|als|alp)[A-Za-z0-9_-]+(?:$|[?#])/i', $decoded);
}

function cleanupLoadLinks(): array {
    $pdo = get_pdo();
    return $pdo->query('SELECT * FROM links ORDER BY id')->fetchAll();
}

function cleanupFindDuplicateRows(array $links): array {
    $groups = [];
    foreach ($links as $link) {
        $key = cleanupComparableUrlKey((string)($link['url'] ?? ''));
        if ($key === '') {
            continue;
        }
        $groups[$key][] = $link;
    }

    $actions = [];
    foreach ($groups as $key => $group) {
        if (count($group) < 2) {
            continue;
        }

        usort($group, 'cleanupCompareKeepPriority');
        $keep = $group[0];
        foreach (array_slice($group, 1) as $delete) {
            $actions[(int)$delete['id']] = cleanupActionRow($delete, $keep, 'duplicate_download_url', $key);
        }
    }

    return $actions;
}

function cleanupFindMalformedRows(array $links, array $existingActions): array {
    $actions = [];
    foreach ($links as $link) {
        $id = (int)$link['id'];
        if (isset($existingActions[$id])) {
            continue;
        }

        if (cleanupIsMalformedImportedUrl((string)($link['url'] ?? ''))) {
            $actions[$id] = cleanupActionRow($link, null, 'malformed_imported_url', cleanupComparableUrlKey((string)$link['url']));
        }
    }

    return $actions;
}

function cleanupCompareKeepPriority(array $a, array $b): int {
    $created = strcmp((string)$a['created_at'], (string)$b['created_at']);
    if ($created !== 0) {
        return $created;
    }

    return (int)$a['id'] <=> (int)$b['id'];
}

function cleanupActionRow(array $delete, ?array $keep, string $reason, string $matchKey): array {
    return [
        'action' => 'delete',
        'reason' => $reason,
        'match_key' => $matchKey,
        'delete_id' => (int)$delete['id'],
        'delete_title' => (string)$delete['title'],
        'delete_url' => (string)$delete['url'],
        'delete_youtube_url' => (string)($delete['youtube_url'] ?? ''),
        'delete_patreon_post_url' => (string)($delete['patreon_post_url'] ?? ''),
        'delete_shortlink_id' => (string)($delete['shortlink_id'] ?? ''),
        'delete_short_code' => (string)($delete['short_code'] ?? ''),
        'delete_short_url' => (string)($delete['short_url'] ?? ''),
        'delete_created_at' => (string)$delete['created_at'],
        'keep_id' => $keep ? (int)$keep['id'] : '',
        'keep_title' => $keep ? (string)$keep['title'] : '',
        'keep_url' => $keep ? (string)$keep['url'] : '',
        'keep_youtube_url' => $keep ? (string)($keep['youtube_url'] ?? '') : '',
        'keep_patreon_post_url' => $keep ? (string)($keep['patreon_post_url'] ?? '') : '',
        'keep_shortlink_id' => $keep ? (string)($keep['shortlink_id'] ?? '') : '',
        'keep_short_code' => $keep ? (string)($keep['short_code'] ?? '') : '',
        'keep_short_url' => $keep ? (string)($keep['short_url'] ?? '') : '',
        'keep_created_at' => $keep ? (string)$keep['created_at'] : '',
        'metadata_note' => $keep ? cleanupMetadataNote($keep, $delete) : '',
    ];
}

function cleanupMetadataNote(array $keep, array $delete): string {
    $notes = [];
    foreach (['youtube_url', 'patreon_post_url', 'blog_post_url', 'description', 'content_date'] as $field) {
        $keepValue = trim((string)($keep[$field] ?? ''));
        $deleteValue = trim((string)($delete[$field] ?? ''));
        if ($keepValue === '' && $deleteValue !== '') {
            $notes[] = 'fill_' . $field;
        } elseif ($keepValue !== '' && $deleteValue !== '' && $keepValue !== $deleteValue) {
            $notes[] = 'conflict_' . $field;
        }
    }

    return implode('; ', $notes);
}

function cleanupApplyActions(array $actions): array {
    $pdo = get_pdo();
    $stats = [
        'deleted' => 0,
        'merged' => 0,
        'shortlinks_deleted' => 0,
        'failed' => 0,
    ];

    foreach ($actions as $action) {
        $deleteId = (int)$action['delete_id'];
        $keepId = (int)$action['keep_id'];
        $deleteShortlinkId = (int)($action['delete_shortlink_id'] ?? 0);
        $keepShortlinkId = (int)($action['keep_shortlink_id'] ?? 0);

        try {
            $pdo->beginTransaction();

            if ($keepId > 0) {
                cleanupMergeBlankMetadata($pdo, $keepId, $deleteId);
                $stats['merged']++;
            }

            $stmt = $pdo->prepare('DELETE FROM links WHERE id = ?');
            $stmt->execute([$deleteId]);
            $pdo->commit();
            $stats['deleted']++;

            if ($deleteShortlinkId > 0 && $deleteShortlinkId !== $keepShortlinkId) {
                cleanupDeleteShortlink($deleteShortlinkId);
                $stats['shortlinks_deleted']++;
            }
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            fwrite(STDERR, 'Could not delete link #' . $deleteId . ': ' . $error->getMessage() . "\n");
            $stats['failed']++;
        }
    }

    return $stats;
}

function cleanupDeleteShortlink(int $shortlinkId): void {
    try {
        delete_shortlink($shortlinkId);
    } catch (Throwable $error) {
        fwrite(STDERR, 'Could not delete shortlink #' . $shortlinkId . ': ' . $error->getMessage() . "\n");
    }
}

function cleanupMergeBlankMetadata(PDO $pdo, int $keepId, int $deleteId): void {
    $stmt = $pdo->prepare('SELECT * FROM links WHERE id IN (?, ?) ORDER BY id');
    $stmt->execute([$keepId, $deleteId]);
    $rows = $stmt->fetchAll();
    $keep = null;
    $delete = null;

    foreach ($rows as $row) {
        if ((int)$row['id'] === $keepId) {
            $keep = $row;
        } elseif ((int)$row['id'] === $deleteId) {
            $delete = $row;
        }
    }

    if (!$keep || !$delete) {
        throw new RuntimeException('Could not load keep/delete rows for merge.');
    }

    $fields = [
        'youtube_url',
        'patreon_post_url',
        'blog_post_url',
        'description',
        'content_date',
    ];
    $sets = [];
    $params = [];

    foreach ($fields as $field) {
        $keepValue = $keep[$field] ?? null;
        $deleteValue = $delete[$field] ?? null;
        if (($keepValue === null || $keepValue === '') && !($deleteValue === null || $deleteValue === '')) {
            $sets[] = '`' . $field . '` = ?';
            $params[] = $deleteValue;
        }
    }

    if (!$sets) {
        return;
    }

    $params[] = $keepId;
    $update = $pdo->prepare('UPDATE links SET ' . implode(', ', $sets) . ' WHERE id = ?');
    $update->execute($params);
}

function cleanupWriteReport(string $path, array $actions): void {
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
        throw new RuntimeException('Could not create report directory: ' . $dir);
    }

    $handle = fopen($path, 'w');
    if (!$handle) {
        throw new RuntimeException('Could not write report: ' . $path);
    }

    $headers = [
        'action',
        'reason',
        'match_key',
        'delete_id',
        'delete_title',
        'delete_url',
        'delete_youtube_url',
        'delete_patreon_post_url',
        'delete_shortlink_id',
        'delete_short_code',
        'delete_short_url',
        'delete_created_at',
        'keep_id',
        'keep_title',
        'keep_url',
        'keep_youtube_url',
        'keep_patreon_post_url',
        'keep_shortlink_id',
        'keep_short_code',
        'keep_short_url',
        'keep_created_at',
        'metadata_note',
    ];

    fputcsv($handle, $headers);
    foreach ($actions as $action) {
        fputcsv($handle, array_map(static fn ($header) => $action[$header] ?? '', $headers));
    }

    fclose($handle);
}

try {
    $options = cleanupParseArgs($argv, $appRoot);
    $links = cleanupLoadLinks();
    $actions = cleanupFindDuplicateRows($links);
    $actions += cleanupFindMalformedRows($links, $actions);
    uasort($actions, static fn ($a, $b) => (int)$a['delete_id'] <=> (int)$b['delete_id']);

    $applyStats = [
        'deleted' => 0,
        'merged' => 0,
        'failed' => 0,
    ];
    if ($options['apply']) {
        $applyStats = cleanupApplyActions($actions);
    }

    cleanupWriteReport($options['report'], $actions);
    echo ($options['apply'] ? 'Apply complete.' : 'Dry run complete.') . "\n";
    echo 'Actions found: ' . count($actions) . "\n";
    if ($options['apply']) {
        echo 'Deleted rows: ' . $applyStats['deleted'] . "\n";
        echo 'Metadata merges attempted: ' . $applyStats['merged'] . "\n";
        echo 'Shortlinks deleted: ' . $applyStats['shortlinks_deleted'] . "\n";
        echo 'Failures: ' . $applyStats['failed'] . "\n";
    }
    echo 'Report: ' . $options['report'] . "\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Cleanup failed: ' . $error->getMessage() . "\n");
    exit(1);
}
