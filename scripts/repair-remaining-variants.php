<?php
// Four guarded updates and three tier-preserving variant entries. No migrations.
ini_set('display_errors', '0');
$pdo = null;
$committed = false;
$shortAttempts = [];
try {
    $migrationConfig = require $migrationConfigPath;
    function app_config(): array { return $GLOBALS['migrationConfig']; }
    require $migrationAppPath . '/lib/src/db.php';
    if (!shortener_uses_api()) throw new RuntimeException('Expected shortener API mode.');
    $db = $migrationConfig['db'];
    $pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $db['host'], $db['port'], $db['database']), $db['user'], $db['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $updates = $migrationRequest['updates'];
    $children = $migrationRequest['children'];
    $ids = array_map(static fn($row) => (int)$row['id'], $updates);
    sort($ids);
    if ($ids !== [22, 23, 24, 25]) throw new RuntimeException('Unexpected update scope.');
    $slugs = array_column($children, 'slug');
    sort($slugs);
    if ($slugs !== ['dawless-part-2-quick-mix', 'dawless-part-3-arrangement', 'step-sequencer-v1']) throw new RuntimeException('Unexpected variant scope.');
    foreach ($updates as $update) {
        $expectedHost = (int)$update['id'] === 22 ? 'raw.githubusercontent.com' : 'polaritymusic.s3.eu-central-1.amazonaws.com';
        if (parse_url($update['new_url'], PHP_URL_HOST) !== $expectedHost || parse_url($update['old_url'], PHP_URL_HOST) !== 'cloud.polarity.me') throw new RuntimeException('Unexpected URL host.');
    }
    foreach ($children as $child) {
        if (!in_array((int)$child['source_id'], [24,25], true) || parse_url($child['url'], PHP_URL_HOST) !== 'polaritymusic.s3.eu-central-1.amazonaws.com') throw new RuntimeException('Unexpected variant target.');
    }
    $snapshot = function () use ($pdo): array {
        $rows = $pdo->query('SELECT * FROM links ORDER BY id')->fetchAll();
        $tags = $pdo->query('SELECT link_id, tag_id FROM link_tags ORDER BY link_id, tag_id')->fetchAll();
        return ['rows' => $rows, 'link_tags' => $tags];
    };
    $getShortlinks = function (array $rows) use ($updates): array {
        $shortlinks = [];
        foreach ($updates as $update) {
            $row = array_values(array_filter($rows, static fn($row) => (int)$row['id'] === (int)$update['id']))[0] ?? null;
            if (!$row) throw new RuntimeException('Required entry missing.');
            if (!empty($row['shortlink_id'])) {
                $short = find_shortlink_by_id((int)$row['shortlink_id']);
                if (!$short || $short['short_code'] !== $row['short_code'] || $short['target_url'] !== $row['url']) throw new RuntimeException('Shortlink mismatch.');
                $aliases = array_filter($rows, static fn($other) => (int)($other['shortlink_id'] ?? 0) === (int)$row['shortlink_id'] && (int)$other['id'] !== (int)$row['id']);
                if ($aliases) throw new RuntimeException('Shared shortlink requires review.');
                $shortlinks[(string)$row['shortlink_id']] = $short;
            }
        }
        return $shortlinks;
    };
    if (in_array($migrationRequest['phase'], ['preflight','verify'], true)) {
        $pdo->exec('SET TRANSACTION READ ONLY');
        $pdo->beginTransaction();
        $data = $snapshot();
        $pdo->rollBack();
        foreach ($updates as $update) {
            $row = array_values(array_filter($data['rows'], static fn($row) => (int)$row['id'] === (int)$update['id']))[0] ?? null;
            $expectedUrl = $migrationRequest['phase'] === 'verify' ? $update['new_url'] : $update['old_url'];
            if (!$row || $row['url'] !== $expectedUrl) throw new RuntimeException('Unexpected current URL: ' . $update['id']);
        }
        if ($migrationRequest['phase'] === 'preflight') {
            foreach ($children as $child) {
                if (array_filter($data['rows'], static fn($row) => $row['slug'] === $child['slug'] || $row['url'] === $child['url'] || $row['title'] === $child['title'])) throw new RuntimeException('Variant already exists; refusing duplicate.');
            }
        }
        $data['shortlinks'] = $getShortlinks($data['rows']);
        echo json_encode(['ok' => true, 'phase' => $migrationRequest['phase']] + $data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
    if ($migrationRequest['phase'] !== 'apply') throw new RuntimeException('Unknown phase.');
    $before = $migrationRequest['before'];
    $pdo->beginTransaction();
    $select = $pdo->prepare('SELECT * FROM links WHERE id = ? FOR UPDATE');
    $sources = [];
    foreach ($updates as $update) {
        $select->execute([$update['id']]);
        $current = $select->fetch();
        $old = array_values(array_filter($before['rows'], static fn($row) => (int)$row['id'] === (int)$update['id']))[0] ?? null;
        if (!$old || $old != $current) throw new RuntimeException('Entry changed since backup: ' . $update['id']);
        $sources[(int)$update['id']] = $current;
    }
    $currentTags = $pdo->query('SELECT link_id, tag_id FROM link_tags ORDER BY link_id, tag_id')->fetchAll();
    if ($currentTags != $before['link_tags']) throw new RuntimeException('Tags changed since backup.');
    foreach ($updates as $update) {
        $row = $sources[(int)$update['id']];
        if (empty($row['shortlink_id'])) continue;
        $id = (int)$row['shortlink_id'];
        $old = $before['shortlinks'][(string)$id];
        if (find_shortlink_by_id($id) != $old) throw new RuntimeException('Shortlink changed since backup.');
        $shortAttempts[$id] = ['before' => $old, 'new_url' => $update['new_url']];
        update_shortlink($id, $update['new_url'], (string)($old['title'] ?? ''), $old['delivery_type'], $old['short_code']);
        $checked = find_shortlink_by_id($id);
        foreach (['short_code','title','delivery_type'] as $field) if (($checked[$field] ?? null) !== ($old[$field] ?? null)) throw new RuntimeException('Unexpected shortlink field change.');
        if ($checked['target_url'] !== $update['new_url']) throw new RuntimeException('Shortlink verification failed.');
    }
    $updateSql = $pdo->prepare('UPDATE links SET url = ?, description = ? WHERE id = ? AND url = ?');
    foreach ($updates as $update) {
        $updateSql->execute([$update['new_url'], $update['new_description'], $update['id'], $update['old_url']]);
        if ($updateSql->rowCount() !== 1) throw new RuntimeException('Guarded update failed.');
    }
    $created = [];
    foreach ($children as $child) {
        $source = $sources[(int)$child['source_id']];
        $check = $pdo->prepare('SELECT id FROM links WHERE slug = ? OR url = ? OR title = ? LIMIT 1');
        $check->execute([$child['slug'], $child['url'], $child['title']]);
        if ($check->fetch()) throw new RuntimeException('Variant appeared since backup.');
        unset($source['id'], $source['created_at']);
        $source['title'] = $child['title'];
        $source['slug'] = $child['slug'];
        $source['url'] = $child['url'];
        $source['description'] = $child['description'];
        $source['shortlink_id'] = $source['short_code'] = $source['short_url'] = null;
        $columns = array_keys($source);
        foreach ($columns as $column) if (!preg_match('/^[a-z_]+$/', $column)) throw new RuntimeException('Unexpected schema column.');
        $insert = $pdo->prepare('INSERT INTO links (`' . implode('`,`', $columns) . '`) VALUES (' . implode(',', array_fill(0, count($columns), '?')) . ')');
        $insert->execute(array_values($source));
        $id = (int)$pdo->lastInsertId();
        $copyTags = $pdo->prepare('INSERT INTO link_tags (link_id, tag_id) SELECT ?, tag_id FROM link_tags WHERE link_id = ?');
        $copyTags->execute([$id, $child['source_id']]);
        $created[] = ['id' => $id, 'source_id' => $child['source_id'], 'slug' => $child['slug']];
    }
    $pdo->commit();
    $committed = true;
    $data = $snapshot();
    $data['shortlinks'] = $getShortlinks($data['rows']);
    echo json_encode(['ok' => true, 'committed' => true, 'created' => $created] + $data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $error) {
    if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
    $recovery = [];
    if (!$committed) foreach ($shortAttempts as $id => $attempt) {
        try {
            $old = $attempt['before'];
            $current = find_shortlink_by_id($id);
            if ($current && $current['target_url'] === $attempt['new_url']) update_shortlink($id, $old['target_url'], (string)($old['title'] ?? ''), $old['delivery_type'], $old['short_code']);
            $checked = find_shortlink_by_id($id);
            $recovery[] = ['id' => $id, 'restored' => $checked && $checked['target_url'] === $old['target_url']];
        } catch (Throwable $failure) { $recovery[] = ['id' => $id, 'restored' => false]; }
    }
    echo json_encode(['ok' => false, 'committed' => $committed, 'error' => $error->getMessage(), 'shortlink_recovery' => $recovery], JSON_INVALID_UTF8_SUBSTITUTE);
    exit(1);
}
