<?php
// Remote CLI helper. Input/config paths are supplied in memory over SSH.
// Does not call application bootstrap, get_pdo(), or ensure_schema().
ini_set('display_errors', '0');
$pdo = null;
$committed = false;
$attemptedShortlinks = [];
try {
    $migrationConfig = require $migrationConfigPath;
    function app_config(): array { return $GLOBALS['migrationConfig']; }
    require $migrationAppPath . '/lib/src/db.php';
    if (!shortener_uses_api()) {
        throw new RuntimeException('Expected production shortener API mode.');
    }
    $db = $migrationConfig['db'];
    $pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $db['host'], $db['port'], $db['database']), $db['user'], $db['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $updates = $migrationRequest['updates'];
    $expectedIds = [1, 3, 4, 15, 19, 21, 26, 27, 28];
    $ids = array_map(static fn($row) => (int)$row['id'], $updates);
    sort($ids);
    if ($ids !== $expectedIds) throw new RuntimeException('Unexpected repair scope.');
    foreach ($updates as $update) {
        if (parse_url($update['new_url'], PHP_URL_HOST) !== 'polaritymusic.s3.eu-central-1.amazonaws.com' || parse_url($update['old_url'], PHP_URL_HOST) !== 'cloud.polarity.me') {
            throw new RuntimeException('Unexpected repair URL host.');
        }
    }
    if (in_array($migrationRequest['phase'], ['preflight', 'verify'], true)) {
        $pdo->exec('SET TRANSACTION READ ONLY');
        $pdo->beginTransaction();
        $rows = $pdo->query('SELECT * FROM links ORDER BY id')->fetchAll();
        $pdo->rollBack();
        $shortlinks = [];
        foreach ($updates as $update) {
            $expectedUrl = $migrationRequest['phase'] === 'verify' ? $update['new_url'] : $update['old_url'];
            $found = array_values(array_filter($rows, static fn($row) => (int)$row['id'] === (int)$update['id']));
            if (count($found) !== 1 || $found[0]['url'] !== $expectedUrl) throw new RuntimeException('Live URL differs from expected value: ' . $update['id']);
            $row = $found[0];
            if (!empty($row['shortlink_id'])) {
                $short = find_shortlink_by_id((int)$row['shortlink_id']);
                if (!$short || $short['target_url'] !== $expectedUrl || $short['short_code'] !== $row['short_code']) throw new RuntimeException('Shortlink differs from expected link: ' . $row['id']);
                $aliases = array_filter($rows, static fn($other) => (int)($other['shortlink_id'] ?? 0) === (int)$row['shortlink_id'] && (int)$other['id'] !== (int)$row['id']);
                if ($aliases) throw new RuntimeException('Shortlink shared with other entries; repair requires review.');
                $shortlinks[(string)$row['shortlink_id']] = $short;
            }
        }
        echo json_encode(['ok' => true, 'phase' => $migrationRequest['phase'], 'rows' => $rows, 'shortlinks' => $shortlinks], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
    if ($migrationRequest['phase'] !== 'apply') throw new RuntimeException('Unknown repair phase.');
    $before = $migrationRequest['before'];
    $pdo->beginTransaction();
    $select = $pdo->prepare('SELECT * FROM links WHERE id = ? FOR UPDATE');
    $locked = [];
    foreach ($updates as $update) {
        $select->execute([$update['id']]);
        $current = $select->fetch();
        $old = array_values(array_filter($before['rows'], static fn($row) => (int)$row['id'] === (int)$update['id']))[0] ?? null;
        if (!$old || $current != $old) throw new RuntimeException('Entry changed since preflight: ' . $update['id']);
        $locked[(int)$update['id']] = $current;
    }
    foreach ($updates as $update) {
        $row = $locked[(int)$update['id']];
        if (empty($row['shortlink_id'])) continue;
        $shortId = (int)$row['shortlink_id'];
        $old = $before['shortlinks'][(string)$shortId];
        $current = find_shortlink_by_id($shortId);
        if ($current != $old) throw new RuntimeException('Shortlink changed since preflight: ' . $shortId);
        // Record the attempt BEFORE the call, so an uncertain timeout is covered.
        $attemptedShortlinks[$shortId] = ['before' => $old, 'new_url' => $update['new_url']];
        update_shortlink($shortId, $update['new_url'], (string)($old['title'] ?? ''), $old['delivery_type'], $old['short_code']);
        $checked = find_shortlink_by_id($shortId);
        foreach (['short_code', 'title', 'delivery_type'] as $field) {
            if (($checked[$field] ?? null) !== ($old[$field] ?? null)) throw new RuntimeException('Unexpected shortlink field change: ' . $field);
        }
        if ($checked['target_url'] !== $update['new_url']) throw new RuntimeException('Shortlink target verification failed.');
    }
    $statement = $pdo->prepare('UPDATE links SET url = ? WHERE id = ? AND url = ?');
    foreach ($updates as $update) {
        $statement->execute([$update['new_url'], $update['id'], $update['old_url']]);
        if ($statement->rowCount() !== 1) throw new RuntimeException('Guarded URL update failed: ' . $update['id']);
    }
    $rows = $pdo->query('SELECT * FROM links ORDER BY id')->fetchAll();
    foreach ($rows as $row) {
        if (!isset($locked[(int)$row['id']])) continue;
        $old = $locked[(int)$row['id']];
        unset($old['url']);
        $nonUrl = $row;
        unset($nonUrl['url']);
        if ($old != $nonUrl) throw new RuntimeException('Unexpected non-URL field change.');
    }
    $pdo->commit();
    $committed = true;
    $shortlinks = [];
    foreach ($attemptedShortlinks as $id => $_) $shortlinks[(string)$id] = find_shortlink_by_id($id);
    echo json_encode(['ok' => true, 'phase' => 'applied', 'committed' => true, 'rows' => $rows, 'shortlinks' => $shortlinks], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $error) {
    if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
    $restored = [];
    $restoreErrors = [];
    if (!$committed) {
        foreach ($attemptedShortlinks as $id => $attempt) {
            try {
                $current = find_shortlink_by_id($id);
                $old = $attempt['before'];
                if (!$current) throw new RuntimeException('Shortlink missing during recovery.');
                if ($current['target_url'] === $attempt['new_url']) {
                    update_shortlink($id, $old['target_url'], (string)($old['title'] ?? ''), $old['delivery_type'], $old['short_code']);
                    $current = find_shortlink_by_id($id);
                }
                if ($current['target_url'] !== $old['target_url']) throw new RuntimeException('Shortlink recovery target mismatch.');
                $restored[] = $id;
            } catch (Throwable $restoreError) { $restoreErrors[] = ['id' => $id, 'error' => get_class($restoreError)]; }
        }
    }
    echo json_encode(['ok' => false, 'committed' => $committed, 'error' => $error->getMessage(), 'shortlinks_restored' => $restored, 'restore_errors' => $restoreErrors], JSON_INVALID_UTF8_SUBSTITUTE);
    exit(1);
}
