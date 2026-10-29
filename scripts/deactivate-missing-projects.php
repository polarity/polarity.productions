<?php
// Guarded operation for the two missing projects; invoked over SSH stdin.
ini_set('display_errors', '0');
try {
    $config = require $migrationConfigPath;
    $db = $config['db'];
    $pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $db['host'], $db['port'], $db['database']), $db['user'], $db['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $paths = ['lib/db/schema.sql', 'lib/src/db.php', 'admin/index.php'];
    if ($migrationRequest['phase'] === 'admin_check') {
        $context = stream_context_create(['http' => ['header' => 'Authorization: Basic ' . base64_encode($config['admin']['username'] . ':' . $config['admin']['password']), 'timeout' => 30, 'ignore_errors' => true]]);
        $html = file_get_contents('https://polarity.productions/dispenser/admin/index.php?tab=links', false, $context);
        if ($html === false || !str_contains($http_response_header[0] ?? '', '200')) throw new RuntimeException('Admin page failed');
        preg_match_all('/<script\b(?![^>]*type="application\/json")[^>]*>(.*?)<\/script>/s', $html, $scripts);
        echo json_encode(['ok' => true, 'inactive_titles_visible' => str_contains($html, 'Echos of Silence (Inactive)') && str_contains($html, 'The Weight (Inactive)'), 'activate_buttons' => substr_count($html, '>Activate</button>'), 'scripts' => $scripts[1]]);
        exit;
    }
    $snapshot = function () use ($pdo, $paths, $migrationAppPath) {
        $files = [];
        foreach ($paths as $path) {
            $bytes = file_get_contents($migrationAppPath . '/' . $path);
            $files[$path] = ['sha256' => hash('sha256', $bytes), 'base64' => base64_encode($bytes)];
        }
        return ['rows' => $pdo->query('SELECT * FROM links ORDER BY id')->fetchAll(), 'link_tags' => $pdo->query('SELECT * FROM link_tags ORDER BY link_id, tag_id')->fetchAll(), 'files' => $files];
    };
    if ($migrationRequest['phase'] === 'deploy') {
        foreach ($paths as $path) {
            if (!hash_equals($migrationRequest['before']['files'][$path]['sha256'], hash_file('sha256', $migrationAppPath . '/' . $path))) throw new RuntimeException('Remote file changed: ' . $path);
        }
        // Additive migration keeps the old application working during deployment.
        $column = $pdo->query("SHOW COLUMNS FROM links LIKE 'is_active'")->fetch();
        if (!$column) $pdo->exec('ALTER TABLE links ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER url');
        foreach ($paths as $path) {
            $target = $migrationAppPath . '/' . $path;
            $bytes = base64_decode($migrationRequest['files'][$path], true);
            if ($bytes === false) throw new RuntimeException('Invalid file content');
            $temp = $target . '.status-update-' . bin2hex(random_bytes(6));
            file_put_contents($temp, $bytes);
            chmod($temp, fileperms($target) & 0777);
            if (str_ends_with($path, '.php')) {
                exec('php -l ' . escapeshellarg($temp) . ' 2>&1', $output, $code);
                if ($code !== 0) { unlink($temp); throw new RuntimeException('Remote PHP lint failed'); }
            }
            if (!rename($temp, $target)) throw new RuntimeException('Atomic deployment failed');
        }
    } elseif ($migrationRequest['phase'] === 'deactivate') {
        $pdo->beginTransaction();
        $rows = $pdo->query('SELECT * FROM links WHERE id IN (14,41) ORDER BY id FOR UPDATE')->fetchAll();
        $expected = array_values(array_filter($migrationRequest['before']['rows'], static fn($row) => in_array((int)$row['id'], [14,41], true)));
        if (count($rows) !== 2 || $rows !== $expected) throw new RuntimeException('Project rows changed since backup');
        if ($rows[0]['title'] !== 'Echos of Silence' || $rows[1]['title'] !== 'The Weight') throw new RuntimeException('Project identity mismatch');
        $pdo->exec('UPDATE links SET is_active = 0 WHERE id IN (14,41)');
        $pdo->commit();
    }
    $data = $snapshot();
    if ($migrationRequest['phase'] === 'verify') {
        require $migrationAppPath . '/lib/src/db.php';
        $checks = [];
        foreach ([14,41] as $id) {
            $row = get_link_by_id($id);
            $checks[$id] = ['admin_retained' => (bool)$row, 'inactive' => (int)$row['is_active'] === 0, 'id_hidden' => get_public_link(null, $id) === false, 'slug_hidden' => get_public_link($row['slug'], null) === false, 'search_hidden' => !in_array($id, array_map('intval', array_column(get_links_page($row['title'])['links'], 'id')), true)];
        }
        $data['checks'] = $checks;
        $data['public_total'] = get_links_page()['total'];
    }
    echo json_encode(['ok' => true] + $data, JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}
