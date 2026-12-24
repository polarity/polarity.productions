<?php
// Simple PDO helper with auto DB creation and config fallback

function load_config(): array {
  $configDir = dirname(__DIR__, 2);
  $path = $configDir . '/config.php';
  if (file_exists($path)) return require $path;
  // Fallback to sample to improve first-run experience
  return require $configDir . '/config.sample.php';
}

/**
 * Get a PDO instance connected to the application's database.
 */
function get_pdo(): PDO {
  static $pdo = null;
  if ($pdo) return $pdo;
  $config = load_config();
  $dbName = $config['db']['database'];
  $baseDsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $config['db']['host'], $config['db']['port']);
  $dsnWithDb = $baseDsn . ';dbname=' . $dbName;
  try {
    $pdo = new PDO($dsnWithDb, $config['db']['user'], $config['db']['password'], [
      PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
      PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
  } catch (PDOException $e) {
    // 1049: Unknown database
    if (strpos($e->getMessage(), 'Unknown database') !== false || $e->getCode() == 1049) {
      $tmp = new PDO($baseDsn, $config['db']['user'], $config['db']['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
      ]);
      $tmp->exec('CREATE DATABASE IF NOT EXISTS `' . str_replace('`', '``', $dbName) . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
      $pdo = new PDO($dsnWithDb, $config['db']['user'], $config['db']['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
      ]);
    } else {
      throw $e;
    }
  }
  return $pdo;
}

function table_has_column(PDO $pdo, string $table, string $column): bool {
  try {
    $pdo->query(sprintf('SELECT `%s` FROM `%s` LIMIT 1', $column, $table));
    return true;
  } catch (PDOException $e) {
    return false;
  }
}

function table_has_index(PDO $pdo, string $table, string $index): bool {
  try {
    $stmt = $pdo->prepare('SHOW INDEX FROM `' . str_replace('`', '``', $table) . '` WHERE Key_name = ?');
    $stmt->execute([$index]);
    return (bool)$stmt->fetch();
  } catch (PDOException $e) {
    return false;
  }
}

function ensure_schema() {
  $pdo = get_pdo();
  $sql = file_get_contents(__DIR__ . '/../db/schema.sql');
  $pdo->exec($sql);

  if (!table_has_column($pdo, 'links', 'is_active')) {
    $pdo->exec("ALTER TABLE links ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER url");
  }

  foreach ([
    ['links', 'featured_order', 'ALTER TABLE links ADD COLUMN featured_order SMALLINT UNSIGNED'],
    ['links', 'version_label', 'ALTER TABLE links ADD COLUMN version_label VARCHAR(40)'],
    ['links', 'bumped_at', 'ALTER TABLE links ADD COLUMN bumped_at DATETIME'],
    ['links', 'direct_link', 'ALTER TABLE links ADD COLUMN direct_link TINYINT(1) NOT NULL DEFAULT 0'],
    ['links', 'video_required_tier', 'ALTER TABLE links ADD COLUMN video_required_tier VARCHAR(255) DEFAULT NULL AFTER youtube_url'],
    ['links', 'download_label', 'ALTER TABLE links ADD COLUMN download_label VARCHAR(120) DEFAULT NULL AFTER url'],
    ['links', 'additional_downloads', 'ALTER TABLE links ADD COLUMN additional_downloads JSON AFTER download_label'],
    ['users', 'updated_at', 'ALTER TABLE users ADD COLUMN updated_at TIMESTAMP NULL DEFAULT NULL AFTER created_at'],
  ] as [$table, $column, $migration]) {
    if (table_has_column($pdo, $table, $column)) continue;
    try {
      $pdo->exec($migration);
    } catch (PDOException $e) {
      if ((int)($e->errorInfo[1] ?? 0) !== 1060) throw $e;
    }
  }

  $url_column = $pdo->query("SHOW COLUMNS FROM links LIKE 'url'")->fetch();
  if ($url_column['Null'] === 'NO') {
    $pdo->exec("ALTER TABLE links MODIFY url VARCHAR(2048) DEFAULT NULL");
  }

  // Migration: Add content_date to links if it doesn't exist
  if (!table_has_column($pdo, 'links', 'slug')) {
    $pdo->exec("ALTER TABLE links ADD COLUMN slug VARCHAR(191) DEFAULT NULL AFTER title");
  } else {
    try { $pdo->exec("ALTER TABLE links MODIFY slug VARCHAR(191) DEFAULT NULL"); } catch (Exception $e) {}
  }

  if (!table_has_column($pdo, 'links', 'content_date')) {
    $pdo->exec("ALTER TABLE links ADD COLUMN content_date DATE DEFAULT NULL AFTER release_id");
  }

  $category_type = "enum('Link','Course','Project','Preset','Samples','Scripts','Video','Software','Plugin','Music','Tool')";
  $category_column = $pdo->query("SHOW COLUMNS FROM links LIKE 'category'")->fetch();
  if ($category_column['Type'] !== $category_type) {
    $pdo->exec("ALTER TABLE links MODIFY category $category_type NOT NULL DEFAULT 'Link'");
  }

  if (!table_has_column($pdo, 'links', 'blog_post_url')) {
    $pdo->exec("ALTER TABLE links ADD COLUMN blog_post_url VARCHAR(2048) DEFAULT NULL AFTER patreon_post_url");
  }

  if (!table_has_column($pdo, 'links', 'shortlink_id')) {
    $pdo->exec("ALTER TABLE links ADD COLUMN shortlink_id INT DEFAULT NULL AFTER content_date");
  }

  if (!table_has_column($pdo, 'links', 'short_code')) {
    $pdo->exec("ALTER TABLE links ADD COLUMN short_code VARCHAR(32) DEFAULT NULL AFTER shortlink_id");
  }

  if (!table_has_column($pdo, 'links', 'short_url')) {
    $pdo->exec("ALTER TABLE links ADD COLUMN short_url VARCHAR(2048) DEFAULT NULL AFTER short_code");
  }

  if (!table_has_column($pdo, 'links', 'image_path')) {
    $pdo->exec("ALTER TABLE links ADD COLUMN image_path VARCHAR(512) DEFAULT NULL AFTER short_url");
  }

  if (!table_has_column($pdo, 'links', 'image_thumb_path')) {
    $pdo->exec("ALTER TABLE links ADD COLUMN image_thumb_path VARCHAR(512) DEFAULT NULL AFTER image_path");
  }

  if (!table_has_column($pdo, 'links', 'image_original_name')) {
    $pdo->exec("ALTER TABLE links ADD COLUMN image_original_name VARCHAR(255) DEFAULT NULL AFTER image_thumb_path");
  }

  if (!table_has_index($pdo, 'links', 'content_date')) {
    try { $pdo->exec("ALTER TABLE links ADD INDEX content_date (content_date)"); } catch (Exception $e) {}
  }

  backfill_link_slugs($pdo);

  if (!table_has_index($pdo, 'links', 'slug')) {
    try { $pdo->exec("ALTER TABLE links ADD UNIQUE KEY slug (slug)"); } catch (Exception $e) {}
  }

  $pdo->exec("CREATE TABLE IF NOT EXISTS tags (
    id INT NOT NULL AUTO_INCREMENT,
    name VARCHAR(100) NOT NULL,
    slug VARCHAR(120) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY slug (slug)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

  $pdo->exec("CREATE TABLE IF NOT EXISTS link_tags (
    link_id INT NOT NULL,
    tag_id INT NOT NULL,
    PRIMARY KEY (link_id, tag_id),
    KEY tag_id (tag_id),
    CONSTRAINT link_tags_ibfk_1 FOREIGN KEY (link_id) REFERENCES links (id) ON DELETE CASCADE,
    CONSTRAINT link_tags_ibfk_2 FOREIGN KEY (tag_id) REFERENCES tags (id) ON DELETE CASCADE
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

  // Migration: Add YouTube support to users
  try {
    $pdo->query("SELECT youtube_channel_id FROM users LIMIT 1");
  } catch (PDOException $e) {
    // If youtube_channel_id doesn't exist, we assume we need to migrate the table
    // We use try-catch blocks for each alter to be safe if partial migrations happened
    // Note: The column is likely named 'patreon_id' based on previous code, though schema said 'patreon_user_id'
    try { $pdo->exec("ALTER TABLE users MODIFY patreon_id varchar(255) NULL"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE users ADD COLUMN youtube_channel_id varchar(255) DEFAULT NULL AFTER patreon_id"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE users ADD COLUMN auth_provider varchar(50) DEFAULT 'patreon' AFTER youtube_channel_id"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE users ADD UNIQUE KEY youtube_channel_id (youtube_channel_id)"); } catch (Exception $e) {}
  }
}

function shortener_config(): array {
  $cfg = app_config();
  $shortener = $cfg['shortener'] ?? [];
  $db = $shortener['db'] ?? [];
  $mode = strtolower(trim((string)($shortener['mode'] ?? 'db')));
  if (!in_array($mode, ['api', 'db'], true)) {
    $mode = 'db';
  }

  return [
    'enabled' => (bool)($shortener['enabled'] ?? false),
    'mode' => $mode,
    'base_url' => $shortener['base_url'] ?? 'https://polarity.me/go.php?c=',
    'api_url' => $shortener['api_url'] ?? '',
    'api_token' => $shortener['api_token'] ?? '',
    'db' => [
      'host' => $db['host'] ?? null,
      'port' => (int)($db['port'] ?? 3306),
      'database' => $db['database'] ?? null,
      'user' => $db['user'] ?? null,
      'password' => $db['password'] ?? '',
    ],
  ];
}

function shortener_is_enabled(): bool {
  $cfg = shortener_config();
  return $cfg['enabled'];
}

function shortener_uses_api(): bool {
  $cfg = shortener_config();
  return $cfg['enabled'] && $cfg['mode'] === 'api';
}

function shortener_api_request(string $action, array $payload = []): array {
  $cfg = shortener_config();
  if (!$cfg['enabled']) {
    throw new RuntimeException('Shortener integration is disabled.');
  }
  if ($cfg['mode'] !== 'api') {
    throw new RuntimeException('Shortener is not configured for API mode.');
  }
  if (!function_exists('curl_init')) {
    throw new RuntimeException('Shortener API mode requires the PHP curl extension.');
  }

  $apiUrl = trim((string)$cfg['api_url']);
  $apiToken = trim((string)$cfg['api_token']);
  if ($apiUrl === '' || $apiToken === '') {
    throw new RuntimeException('Shortener API config is incomplete.');
  }

  $body = json_encode(['action' => $action] + $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  if (!is_string($body)) {
    throw new RuntimeException('Could not encode shortener API request.');
  }

  $ch = curl_init($apiUrl);
  if (!$ch) {
    throw new RuntimeException('Could not initialize shortener API request.');
  }

  curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $body,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 8,
    CURLOPT_TIMEOUT => 20,
    CURLOPT_HTTPHEADER => [
      'Authorization: Bearer ' . $apiToken,
      'Content-Type: application/json',
      'Accept: application/json',
    ],
  ]);

  $raw = curl_exec($ch);
  $curlError = curl_error($ch);
  $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  curl_close($ch);

  if ($raw === false) {
    throw new RuntimeException('Shortener API request failed. ' . $curlError);
  }

  $decoded = json_decode((string)$raw, true);
  $message = is_array($decoded) && isset($decoded['message']) ? (string)$decoded['message'] : trim((string)$raw);
  if ($status === 401) {
    throw new RuntimeException('Shortener API rejected the request. Check api_token.');
  }
  if ($status < 200 || $status >= 300) {
    throw new RuntimeException('Shortener API error. ' . ($message !== '' ? $message : 'HTTP ' . $status));
  }
  if (!is_array($decoded)) {
    throw new RuntimeException('Shortener API returned invalid JSON.');
  }
  if (($decoded['ok'] ?? false) !== true) {
    throw new RuntimeException('Shortener API error. ' . ($message !== '' ? $message : 'Request failed.'));
  }

  return $decoded;
}

function get_shortener_pdo(): PDO {
  static $pdo = null;
  if ($pdo) return $pdo;

  $cfg = shortener_config();
  if (!$cfg['enabled']) {
    throw new RuntimeException('Shortener integration is disabled.');
  }

  $db = $cfg['db'];
  foreach (['host', 'database', 'user'] as $requiredKey) {
    if (empty($db[$requiredKey])) {
      throw new RuntimeException('Shortener DB config is incomplete.');
    }
  }

  $dsn = sprintf(
    'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
    $db['host'],
    $db['port'],
    $db['database']
  );

  $pdo = new PDO($dsn, $db['user'], $db['password'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
  ]);

  return $pdo;
}

function ensure_shortener_tables_available(PDO $pdo): void {
  static $verified = false;
  if ($verified) return;

  $pdo->query('SELECT id, short_code, target_url, title, delivery_type, created_at FROM shortlinks LIMIT 1');
  $pdo->query('SELECT id, shortlink_id, clicked_at FROM shortlink_clicks LIMIT 1');
  $verified = true;
}

function generate_short_code(int $length = 7): string {
  $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
  $code = '';
  $maxIndex = strlen($alphabet) - 1;

  for ($i = 0; $i < $length; $i++) {
    $code .= $alphabet[random_int(0, $maxIndex)];
  }

  return $code;
}

function generate_unique_short_code(PDO $pdo, int $length = 7): string {
  do {
    $code = generate_short_code($length);
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM shortlinks WHERE short_code = ?');
    $stmt->execute([$code]);
  } while ((int)$stmt->fetchColumn() > 0);

  return $code;
}

function build_short_url(string $shortCode): string {
  $cfg = shortener_config();
  return $cfg['base_url'] . rawurlencode($shortCode);
}

function normalize_shortlink_delivery_type(?string $deliveryType): string {
  $deliveryType = strtolower(trim((string)$deliveryType));
  return in_array($deliveryType, ['redirect', 'download'], true) ? $deliveryType : 'redirect';
}

function normalize_short_code_value(?string $shortCode): ?string {
  $shortCode = trim((string)$shortCode);
  if ($shortCode === '') return null;

  if (preg_match('#^https?://#i', $shortCode)) {
    $query = parse_url($shortCode, PHP_URL_QUERY);
    if (is_string($query)) {
      parse_str($query, $params);
      if (!empty($params['c']) && is_string($params['c'])) {
        $shortCode = $params['c'];
      }
    }
  }

  $shortCode = trim(rawurldecode($shortCode));
  if (!preg_match('/^[A-Za-z0-9_-]{1,32}$/', $shortCode)) {
    throw new InvalidArgumentException('Short code must be 1-32 letters, numbers, underscores, or hyphens.');
  }
  return $shortCode;
}

function find_shortlink_by_id(int $shortlinkId): ?array {
  if (shortener_uses_api()) {
    $response = shortener_api_request('get_by_id', ['id' => $shortlinkId]);
    return !empty($response['shortlink']) && is_array($response['shortlink']) ? $response['shortlink'] : null;
  }

  $pdo = get_shortener_pdo();
  ensure_shortener_tables_available($pdo);

  $stmt = $pdo->prepare('SELECT * FROM shortlinks WHERE id = ? LIMIT 1');
  $stmt->execute([$shortlinkId]);
  $row = $stmt->fetch();
  return $row ?: null;
}

function find_shortlink_by_short_code(string $shortCode): ?array {
  if (shortener_uses_api()) {
    $response = shortener_api_request('get_by_code', ['short_code' => $shortCode]);
    return !empty($response['shortlink']) && is_array($response['shortlink']) ? $response['shortlink'] : null;
  }

  $pdo = get_shortener_pdo();
  ensure_shortener_tables_available($pdo);

  $stmt = $pdo->prepare('SELECT * FROM shortlinks WHERE short_code = ? LIMIT 1');
  $stmt->execute([$shortCode]);
  $row = $stmt->fetch();
  return $row ?: null;
}

function find_shortlink_by_target_url(string $targetUrl): ?array {
  if (shortener_uses_api()) {
    $response = shortener_api_request('get_by_target_url', ['target_url' => $targetUrl]);
    return !empty($response['shortlink']) && is_array($response['shortlink']) ? $response['shortlink'] : null;
  }

  $pdo = get_shortener_pdo();
  ensure_shortener_tables_available($pdo);

  $stmt = $pdo->prepare('SELECT * FROM shortlinks WHERE target_url = ? ORDER BY id ASC LIMIT 1');
  $stmt->execute([$targetUrl]);
  $row = $stmt->fetch();
  return $row ?: null;
}

function shortlink_meta_from_row(array $row, bool $created = false): array {
  $shortCode = (string)($row['short_code'] ?? '');
  return [
    'shortlink_id' => (int)($row['id'] ?? $row['shortlink_id'] ?? 0),
    'short_code' => $shortCode,
    'short_url' => (string)($row['short_url'] ?? build_short_url($shortCode)),
    'delivery_type' => normalize_shortlink_delivery_type($row['delivery_type'] ?? null),
    'created' => (bool)($row['created'] ?? $created),
  ];
}

function assert_short_code_available(string $shortCode, ?int $excludeShortlinkId = null): void {
  $existing = find_shortlink_by_short_code($shortCode);
  if ($existing && ($excludeShortlinkId === null || (int)$existing['id'] !== $excludeShortlinkId)) {
    throw new InvalidArgumentException('That short code is already in use.');
  }
}

function create_shortlink(string $targetUrl, string $title, string $deliveryType = 'redirect', ?string $shortCode = null): array {
  $deliveryType = normalize_shortlink_delivery_type($deliveryType);
  $shortCode = normalize_short_code_value($shortCode);

  if (shortener_uses_api()) {
    $response = shortener_api_request('create', [
      'target_url' => $targetUrl,
      'title' => $title,
      'delivery_type' => $deliveryType,
      'short_code' => $shortCode,
    ]);
    if (empty($response['shortlink']) || !is_array($response['shortlink'])) {
      throw new RuntimeException('Shortener API did not return a shortlink.');
    }
    return shortlink_meta_from_row($response['shortlink']);
  }

  $pdo = get_shortener_pdo();
  ensure_shortener_tables_available($pdo);

  $existing = find_shortlink_by_target_url($targetUrl);
  if ($existing) {
    return update_shortlink((int)$existing['id'], $targetUrl, $title, $deliveryType, $shortCode, false);
  }

  if ($shortCode === null) {
    $shortCode = generate_unique_short_code($pdo);
  } else {
    assert_short_code_available($shortCode);
  }

  $stmt = $pdo->prepare(
    'INSERT INTO shortlinks (short_code, target_url, title, delivery_type, created_at) VALUES (?, ?, ?, ?, ?)'
  );
  $stmt->execute([
    $shortCode,
    $targetUrl,
    $title !== '' ? $title : null,
    $deliveryType,
    date('Y-m-d H:i:s'),
  ]);

  return shortlink_meta_from_row([
    'id' => (int)$pdo->lastInsertId(),
    'short_code' => $shortCode,
    'delivery_type' => $deliveryType,
  ], true);
}

function update_shortlink(int $shortlinkId, string $targetUrl, string $title, string $deliveryType = 'redirect', ?string $shortCode = null, bool $created = false): array {
  $deliveryType = normalize_shortlink_delivery_type($deliveryType);
  $shortCode = normalize_short_code_value($shortCode);

  if (shortener_uses_api()) {
    $response = shortener_api_request('update', [
      'id' => $shortlinkId,
      'target_url' => $targetUrl,
      'title' => $title,
      'delivery_type' => $deliveryType,
      'short_code' => $shortCode,
    ]);
    if (empty($response['shortlink']) || !is_array($response['shortlink'])) {
      throw new RuntimeException('Shortener API did not return a shortlink.');
    }
    return shortlink_meta_from_row($response['shortlink'], $created);
  }

  $pdo = get_shortener_pdo();
  ensure_shortener_tables_available($pdo);

  if ($shortCode !== null) {
    assert_short_code_available($shortCode, $shortlinkId);
  } else {
    $existing = find_shortlink_by_id($shortlinkId);
    if (!$existing) {
      throw new RuntimeException('Shortlink record was not found.');
    }
    $shortCode = $existing['short_code'];
  }

  $stmt = $pdo->prepare('UPDATE shortlinks SET short_code = ?, target_url = ?, title = ?, delivery_type = ? WHERE id = ?');
  $stmt->execute([
    $shortCode,
    $targetUrl,
    $title !== '' ? $title : null,
    $deliveryType,
    $shortlinkId,
  ]);

  $existing = find_shortlink_by_id($shortlinkId);
  if (!$existing) {
    throw new RuntimeException('Shortlink record was not found after update.');
  }

  return shortlink_meta_from_row($existing, $created);
}

function delete_shortlink(int $shortlinkId): void {
  if (shortener_uses_api()) {
    shortener_api_request('delete', ['id' => $shortlinkId]);
    return;
  }

  $pdo = get_shortener_pdo();
  ensure_shortener_tables_available($pdo);

  $stmt = $pdo->prepare('DELETE FROM shortlinks WHERE id = ?');
  $stmt->execute([$shortlinkId]);
}

function ensure_link_shortlink(array $link, string $title, string $targetUrl, string $deliveryType = 'redirect', ?string $shortCode = null): array {
  $shortlinkId = isset($link['shortlink_id']) ? (int)$link['shortlink_id'] : 0;
  $deliveryType = normalize_shortlink_delivery_type($deliveryType);
  $shortCode = normalize_short_code_value($shortCode);

  if ($shortlinkId > 0) {
    $existing = find_shortlink_by_id($shortlinkId);
    if ($existing) {
      return update_shortlink($shortlinkId, $targetUrl, $title, $deliveryType, $shortCode);
    }
  }

  return create_shortlink($targetUrl, $title, $deliveryType, $shortCode);
}

function find_or_create_user(array $profile, string $provider = 'patreon') {
  $pdo = get_pdo();
  
  if ($provider === 'youtube') {
      $stmt = $pdo->prepare('SELECT * FROM users WHERE youtube_channel_id = ?');
      $stmt->execute([$profile['id']]);
  } else {
      // Note: Schema uses patreon_user_id but actual DB seems to use patreon_id
      $stmt = $pdo->prepare('SELECT * FROM users WHERE patreon_id = ?');
      $stmt->execute([$profile['id']]);
  }
  
  $user = $stmt->fetch();
  if ($user) return $user;

  if ($provider === 'youtube') {
      $stmt = $pdo->prepare('INSERT INTO users (youtube_channel_id, auth_provider, email, name, tier) VALUES (?, ?, ?, ?, ?)');
      $stmt->execute([$profile['id'], 'youtube', $profile['email'] ?? null, $profile['name'] ?? null, $profile['tier'] ?? null]);
  } else {
      $stmt = $pdo->prepare('INSERT INTO users (patreon_id, auth_provider, email, name, tier) VALUES (?, ?, ?, ?, ?)');
      $stmt->execute([$profile['id'], 'patreon', $profile['email'] ?? null, $profile['name'] ?? null, $profile['tier'] ?? null]);
  }
  
  $id = (int)$pdo->lastInsertId();
  $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
  $stmt->execute([$id]);
  return $stmt->fetch();
}

function update_user_tier(int $userId, ?string $tier) {
  $pdo = get_pdo();
  $stmt = $pdo->prepare('UPDATE users SET tier = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
  $stmt->execute([$tier, $userId]);
}

function claim_code_for_user(int $userId): ?string {
  $pdo = get_pdo();
  // First check if user already claimed a code
  $stmt = $pdo->prepare('SELECT code FROM codes WHERE claimed_by = ? AND status = "claimed" ORDER BY claimed_at DESC LIMIT 1');
  $stmt->execute([$userId]);
  $row = $stmt->fetch();
  if ($row) return $row['code'];

  // Atomically claim one available code
  $pdo->beginTransaction();
  try {
    $row = $pdo->query("SELECT id, code FROM codes WHERE status = 'available' LIMIT 1 FOR UPDATE")->fetch();
    if (!$row) {
      $pdo->rollBack();
      return null;
    }
    $stmt = $pdo->prepare("UPDATE codes SET status='claimed', claimed_by=?, claimed_at=NOW() WHERE id=?");
    $stmt->execute([$userId, $row['id']]);
    $pdo->commit();
    return $row['code'];
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
  }
}

function soft_delete_code(string $code) {
  $pdo = get_pdo();
  $stmt = $pdo->prepare("UPDATE codes SET status='deleted', deleted_at=NOW() WHERE code = ?");
  $stmt->execute([$code]);
}

/**
 * Imports codes from a CSV file for a specific release.
 * Each line in the CSV should contain a single code.
 * Returns an array with counts of inserted, skipped, and errors.
 * @param string $filepath Path to the CSV file.
 * @param int $release_id The release ID to associate the codes with.
 */
function import_codes_from_csv(string $filepath, int $release_id): array {
  $pdo = get_pdo();
  $handle = fopen($filepath, 'r');
  if (!$handle) {
    return ['inserted' => 0, 'skipped' => 0, 'errors' => 1];
  }

  $stmt = $pdo->prepare("INSERT IGNORE INTO codes (code, release_id, status) VALUES (?, ?, 'available')");
  $inserted = 0;
  $skipped = 0;

  $pdo->beginTransaction();
  while (($line = fgetcsv($handle)) !== false) {
    $code = trim($line[0] ?? '');
    if (empty($code)) continue;
    $stmt->execute([$code, $release_id]);
    if ($stmt->rowCount() > 0) {
      $inserted++;
    } else {
      $skipped++;
    }
  }
  $pdo->commit();
  fclose($handle);

  return ['inserted' => $inserted, 'skipped' => $skipped, 'errors' => 0];
}

/**
 * Atomically finds an available code for a given release, assigns it to the user,
 * and returns the code. If the user has already claimed a code for this release,
 * it returns their existing code.
 *
 * @param int $user_id The user's ID.
 * @param int $release_id The release ID.
 * @return string|null The claimed code, or null if none are available.
 */
function claim_code_for_user_and_release(int $user_id, int $release_id): ?string {
  $pdo = get_pdo();
  try {
    $pdo->beginTransaction();

    // 1. Check if user already has a code for this release.
    $stmt = $pdo->prepare("SELECT code FROM codes WHERE claimed_by = ? AND release_id = ?");
    $stmt->execute([$user_id, $release_id]);
    $existing_code = $stmt->fetchColumn();
    if ($existing_code) {
      $pdo->commit();
      return $existing_code;
    }

    // 2. Find an available code for this release and lock the row.
    $stmt = $pdo->prepare("SELECT id, code FROM codes WHERE status = 'available' AND release_id = ? LIMIT 1 FOR UPDATE");
    $stmt->execute([$release_id]);
    $code_row = $stmt->fetch();

    // 3. If found, assign it to the user.
    if ($code_row) {
      // 3. Assign the code to the user.
      $update_stmt = $pdo->prepare("UPDATE codes SET status = 'claimed', claimed_by = ?, claimed_at = NOW() WHERE id = ?");
      $update_stmt->execute([$user_id, $code_row['id']]);
      $pdo->commit();
      return $code_row['code'];
    } else {
      // No codes available for this release.
      $pdo->rollBack();
      return null;
    }
  } catch (PDOException $e) {
    $pdo->rollBack();
    // In a real app, you'd log this error.
    if (app_config()['debug']) {
      error_log("Code claim failed: " . $e->getMessage());
    }
    return null;
  }
}

/**
 * Fetches all releases along with the user's claimed code for each, if any.
 *
 * @param int $user_id
 * @return array
 */
function get_releases_with_user_claims(int $user_id): array {
    $pdo = get_pdo();
    $sql = "
        SELECT
            r.id,
            r.name,
            r.description,
            r.bandcamp_url,
            (SELECT code FROM codes c WHERE c.claimed_by = ? AND c.release_id = r.id) as claimed_code,
            (SELECT COUNT(*) FROM codes c WHERE c.release_id = r.id AND c.status = 'available') as available_codes_count
        FROM releases r
        ORDER BY r.created_at DESC
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$user_id]);
    return $stmt->fetchAll();
}

/**
 * Fetches all links, ordered by content date (newest first), then creation date.
 * @return array
 */
function get_all_links(): array {
    $pdo = get_pdo();
    $sql = "SELECT l.*, r.name as release_name FROM links l LEFT JOIN releases r ON l.release_id = r.id ORDER BY l.content_date DESC, l.created_at DESC";
    return $pdo->query($sql)->fetchAll();
}

function normalize_tag_slug(string $name): string {
    $slug = strtolower(trim($name));
    if (function_exists('iconv')) {
        $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $slug);
        if (is_string($converted)) {
            $slug = $converted;
        }
    }
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
    $slug = trim($slug, '-');
    return substr($slug !== '' ? $slug : 'tag', 0, 120);
}

function find_or_create_tag(string $name): int {
    $pdo = get_pdo();
    $name = trim(preg_replace('/\s+/', ' ', $name) ?? $name);
    if ($name === '') {
        throw new InvalidArgumentException('Tag name cannot be empty.');
    }

    $name = substr($name, 0, 100);
    $slug = normalize_tag_slug($name);
    $stmt = $pdo->prepare('SELECT id FROM tags WHERE slug = ? LIMIT 1');
    $stmt->execute([$slug]);
    $existing = $stmt->fetchColumn();
    if ($existing) return (int)$existing;

    $stmt = $pdo->prepare('INSERT INTO tags (name, slug) VALUES (?, ?)');
    try {
        $stmt->execute([$name, $slug]);
    } catch (PDOException $e) {
        $stmt = $pdo->prepare('SELECT id FROM tags WHERE slug = ? LIMIT 1');
        $stmt->execute([$slug]);
        $existing = $stmt->fetchColumn();
        if ($existing) return (int)$existing;
        throw $e;
    }

    return (int)$pdo->lastInsertId();
}

function sync_link_tags(int $link_id, array $tag_names): void {
    $pdo = get_pdo();
    $tag_ids = [];
    $seen = [];

    foreach ($tag_names as $name) {
        $name = trim((string)$name);
        if ($name === '') continue;
        $slug = normalize_tag_slug($name);
        if (isset($seen[$slug])) continue;
        $seen[$slug] = true;
        $tag_ids[] = find_or_create_tag($name);
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('DELETE FROM link_tags WHERE link_id = ?');
        $stmt->execute([$link_id]);

        if ($tag_ids) {
            $insert = $pdo->prepare('INSERT IGNORE INTO link_tags (link_id, tag_id) VALUES (?, ?)');
            foreach ($tag_ids as $tag_id) {
                $insert->execute([$link_id, $tag_id]);
            }
        }

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function get_link_tag_names(int $link_id): array {
    $pdo = get_pdo();
    $stmt = $pdo->prepare('
        SELECT t.name
        FROM tags t
        INNER JOIN link_tags lt ON lt.tag_id = t.id
        WHERE lt.link_id = ?
        ORDER BY t.name
    ');
    $stmt->execute([$link_id]);
    return array_column($stmt->fetchAll(), 'name');
}

function get_all_tags(): array {
    $pdo = get_pdo();
    return $pdo->query('SELECT id, name, slug FROM tags ORDER BY name')->fetchAll();
}

function get_admin_links(string $search = '', string $sort = 'content_desc', string $tag_slug = '', string $category = '', string $tier = ''): array {
    $pdo = get_pdo();
    $search = trim(substr($search, 0, 120));
    $tag_slug = trim(substr($tag_slug, 0, 120));
    $category = trim(substr($category, 0, 120));
    $tier = trim(substr($tier, 0, 120));

    $where = [];
    $params = [];

    if ($search !== '') {
        $like = '%' . escape_like_term($search) . '%';
        $where[] = "(
            l.title LIKE ? ESCAPE '\\\\'
            OR l.description LIKE ? ESCAPE '\\\\'
            OR l.url LIKE ? ESCAPE '\\\\'
            OR l.youtube_url LIKE ? ESCAPE '\\\\'
            OR l.patreon_post_url LIKE ? ESCAPE '\\\\'
            OR l.blog_post_url LIKE ? ESCAPE '\\\\'
            OR l.category LIKE ? ESCAPE '\\\\'
            OR l.required_tier LIKE ? ESCAPE '\\\\'
            OR l.content_date LIKE ? ESCAPE '\\\\'
            OR l.created_at LIKE ? ESCAPE '\\\\'
            OR l.short_code LIKE ? ESCAPE '\\\\'
            OR l.short_url LIKE ? ESCAPE '\\\\'
            OR r.name LIKE ? ESCAPE '\\\\'
            OR EXISTS (
                SELECT 1 FROM link_tags slt
                INNER JOIN tags st ON st.id = slt.tag_id
                WHERE slt.link_id = l.id AND st.name LIKE ? ESCAPE '\\\\'
            )
        )";
        $params = array_fill(0, 14, $like);
    }

    if ($tag_slug !== '') {
        $where[] = "EXISTS (
            SELECT 1 FROM link_tags flt
            INNER JOIN tags ft ON ft.id = flt.tag_id
            WHERE flt.link_id = l.id AND ft.slug = ?
        )";
        $params[] = $tag_slug;
    }

    if ($category !== '') {
        $where[] = "l.category = ?";
        $params[] = $category;
    }

    if ($tier !== '') {
        $where[] = "l.required_tier = ?";
        $params[] = $tier;
    }

    $orderOptions = [
        'content_desc' => 'l.content_date IS NULL ASC, l.content_date DESC, l.created_at DESC',
        'content_asc' => 'l.content_date IS NULL ASC, l.content_date ASC, l.created_at ASC',
        'entry_desc' => 'l.created_at DESC, l.id DESC',
        'entry_asc' => 'l.created_at ASC, l.id ASC',
    ];
    $orderBy = $orderOptions[$sort] ?? $orderOptions['content_desc'];
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $sql = "SELECT
            l.*,
            r.name as release_name,
            (
                SELECT GROUP_CONCAT(t.name ORDER BY t.name SEPARATOR ', ')
                FROM link_tags lt
                INNER JOIN tags t ON t.id = lt.tag_id
                WHERE lt.link_id = l.id
            ) as tag_names
        FROM links l
        LEFT JOIN releases r ON l.release_id = r.id
        $whereSql
        ORDER BY $orderBy";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function slugify_link_title(string $title): string {
    $slug = strtolower(trim($title));
    if (function_exists('iconv')) {
        $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $slug);
        if (is_string($converted)) {
            $slug = $converted;
        }
    }
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
    $slug = trim($slug, '-');
    return substr($slug !== '' ? $slug : 'download', 0, 160);
}

function generate_unique_link_slug(string $title, ?int $excludeId = null): string {
    $pdo = get_pdo();
    $base = slugify_link_title($title);
    $slug = $base;
    $suffix = 2;

    while (true) {
        $sql = 'SELECT id FROM links WHERE slug = ?';
        $params = [$slug];
        if ($excludeId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $excludeId;
        }
        $sql .= ' LIMIT 1';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        if (!$stmt->fetch()) {
            return $slug;
        }

        $suffixText = '-' . $suffix++;
        $slug = substr($base, 0, 160 - strlen($suffixText)) . $suffixText;
    }
}

function backfill_link_slugs(PDO $pdo): void {
    $stmt = $pdo->query("SELECT id, title FROM links WHERE slug IS NULL OR slug = '' ORDER BY id");
    $links = $stmt->fetchAll();
    if (!$links) return;

    $update = $pdo->prepare('UPDATE links SET slug = ? WHERE id = ?');
    foreach ($links as $link) {
        $slug = generate_unique_link_slug((string)$link['title'], (int)$link['id']);
        $update->execute([$slug, (int)$link['id']]);
    }
}

function public_link_path(array $link): string {
    if (!empty($link['slug'])) {
        return 'link.php?slug=' . rawurlencode((string)$link['slug']);
    }
    return 'link.php?id=' . rawurlencode((string)$link['id']);
}

function link_additional_downloads(array $link): array {
    $downloads = json_decode($link['additional_downloads'] ?? '[]', true);
    return is_array($downloads) && array_is_list($downloads) ? $downloads : [];
}

function escape_like_term(string $term): string {
    return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
}

/**
 * Fetches links for the public list with server-side search and pagination.
 */
function get_links_page(string $search = '', int $page = 1, int $per_page = 24, string $category = ''): array {
    $pdo = get_pdo();
    $page = max(1, $page);
    $per_page = min(100, max(1, $per_page));
    $offset = ($page - 1) * $per_page;

    $where = 'WHERE l.is_active = 1';
    $params = [];
    $search = trim(substr($search, 0, 120));

    if ($search !== '') {
        $like = '%' . escape_like_term($search) . '%';
        $where .= " AND (
            l.title LIKE ? ESCAPE '\\\\'
            OR l.description LIKE ? ESCAPE '\\\\'
            OR l.category LIKE ? ESCAPE '\\\\'
            OR l.required_tier LIKE ? ESCAPE '\\\\'
            OR l.content_date LIKE ? ESCAPE '\\\\'
            OR (l.video_required_tier IS NULL AND l.youtube_url LIKE ? ESCAPE '\\\\')
            OR l.patreon_post_url LIKE ? ESCAPE '\\\\'
            OR l.blog_post_url LIKE ? ESCAPE '\\\\'
            OR r.name LIKE ? ESCAPE '\\\\'
        )";
        $params = array_fill(0, 9, $like);
    }

    if ($category !== '') {
        $where .= ' AND l.category = ?';
        $params[] = $category;
    }
    $categories = $pdo->query('SELECT DISTINCT category FROM links WHERE is_active = 1 ORDER BY CAST(category AS CHAR)')->fetchAll(PDO::FETCH_COLUMN);

    $countSql = "SELECT COUNT(*) FROM links l LEFT JOIN releases r ON l.release_id = r.id $where";
    $countStmt = $pdo->prepare($countSql);
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();
    $total_pages = max(1, (int)ceil($total / $per_page));
    if ($page > $total_pages) {
        $page = $total_pages;
        $offset = ($page - 1) * $per_page;
    }

    $sql = "SELECT l.*, r.name as release_name
        FROM links l
        LEFT JOIN releases r ON l.release_id = r.id
        $where
        ORDER BY l.featured_order IS NULL, l.featured_order,
            COALESCE(l.bumped_at, IF(l.content_date = DATE(l.created_at), l.created_at, l.content_date)) DESC,
            l.created_at DESC, l.id DESC
        LIMIT ? OFFSET ?";
    $stmt = $pdo->prepare($sql);
    $paramIndex = 1;
    foreach ($params as $param) {
        $stmt->bindValue($paramIndex++, $param, PDO::PARAM_STR);
    }
    $stmt->bindValue($paramIndex++, $per_page, PDO::PARAM_INT);
    $stmt->bindValue($paramIndex, $offset, PDO::PARAM_INT);
    $stmt->execute();

    return [
        'links' => $stmt->fetchAll(),
        'category' => $category,
        'categories' => $categories,
        'total' => $total,
        'page' => $page,
        'per_page' => $per_page,
        'total_pages' => $total_pages,
        'search' => $search,
    ];
}

/**
 * Fetches a single link by ID.
 * @param int $id
 * @return array|false
 */
function get_link_by_id(int $id) {
    $pdo = get_pdo();
    $stmt = $pdo->prepare("SELECT * FROM links WHERE id = ?");
    $stmt->execute([$id]);
    return $stmt->fetch();
}

function get_link_by_url_with_shortlink(string $url) {
    $pdo = get_pdo();
    $stmt = $pdo->prepare("SELECT * FROM links WHERE url = ? AND shortlink_id IS NOT NULL ORDER BY id ASC LIMIT 1");
    $stmt->execute([$url]);
    return $stmt->fetch();
}

function sync_links_for_shortlink(int $shortlinkId, string $shortCode, string $shortUrl): void {
    $pdo = get_pdo();
    $stmt = $pdo->prepare("UPDATE links SET short_code = ?, short_url = ? WHERE shortlink_id = ?");
    $stmt->execute([$shortCode, $shortUrl, $shortlinkId]);
}

function get_link_by_slug(string $slug) {
    $pdo = get_pdo();
    $stmt = $pdo->prepare("SELECT l.*, r.name as release_name FROM links l LEFT JOIN releases r ON l.release_id = r.id WHERE l.slug = ? LIMIT 1");
    $stmt->execute([$slug]);
    return $stmt->fetch();
}

function get_public_link(?string $slug, ?int $id) {
    if ($slug !== null && $slug !== '') {
        $link = get_link_by_slug($slug);
        return $link && (int)$link['is_active'] === 1 ? $link : false;
    }
    if ($id !== null && $id > 0) {
        $pdo = get_pdo();
        $stmt = $pdo->prepare("SELECT l.*, r.name as release_name FROM links l LEFT JOIN releases r ON l.release_id = r.id WHERE l.id = ? AND l.is_active = 1 LIMIT 1");
        $stmt->execute([$id]);
        return $stmt->fetch();
    }
    return false;
}

function release_exists(int $id): bool {
    $pdo = get_pdo();
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM releases WHERE id = ?");
    $stmt->execute([$id]);
    return (int)$stmt->fetchColumn() > 0;
}

/**
 * Creates a new link in the database.
 * @param string $title
 * @param string $description
 * @param string|null $url
 * @param string $required_tier
 * @param int|null $release_id
 * @param string|null $content_date
 * @return bool
 */
function create_link(string $title, string $description, ?string $url, ?string $youtube_url, ?string $patreon_post_url, ?string $blog_post_url, string $category, string $required_tier, ?int $release_id, ?string $content_date = null, ?int $shortlink_id = null, ?string $short_code = null, ?string $short_url = null, ?string $image_path = null, ?string $image_thumb_path = null, ?string $image_original_name = null, ?string $slug = null, ?string $video_required_tier = null, ?string $download_label = null, array $additional_downloads = [], array $home = []) {
    $pdo = get_pdo();
    $slug = $slug !== null && $slug !== '' ? $slug : generate_unique_link_slug($title);
    $downloads_json = $additional_downloads ? json_encode($additional_downloads, JSON_THROW_ON_ERROR) : null;
    $sql = "INSERT INTO links (title, slug, description, url, youtube_url, patreon_post_url, blog_post_url, category, required_tier, release_id, content_date, shortlink_id, short_code, short_url, image_path, image_thumb_path, image_original_name, video_required_tier, download_label, additional_downloads, featured_order, version_label, direct_link, bumped_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, IF(?, NOW(), NULL))";
    $stmt = $pdo->prepare($sql);
    $ok = $stmt->execute([$title, $slug, $description, $url, $youtube_url, $patreon_post_url, $blog_post_url, $category, $required_tier, $release_id, $content_date, $shortlink_id, $short_code, $short_url, $image_path, $image_thumb_path, $image_original_name, $video_required_tier, $download_label, $downloads_json, $home['featured_order'] ?? null, $home['version_label'] ?? null, (int)!empty($home['direct_link']), (int)!empty($home['bump'])]);
    return $ok ? (int)$pdo->lastInsertId() : false;
}

/**
 * Updates an existing link.
 * @param int $id
 * @param string $title
 * @param string $description
 * @param string|null $url
 * @param string|null $youtube_url
 * @param string|null $patreon_post_url
 * @param string $category
 * @param string $required_tier
 * @param int|null $release_id
 * @param string|null $content_date
 * @return bool
 */
function update_link(int $id, string $title, string $description, ?string $url, ?string $youtube_url, ?string $patreon_post_url, ?string $blog_post_url, string $category, string $required_tier, ?int $release_id, ?string $content_date = null, ?int $shortlink_id = null, ?string $short_code = null, ?string $short_url = null, ?string $image_path = null, ?string $image_thumb_path = null, ?string $image_original_name = null, ?string $video_required_tier = null, ?string $download_label = null, array $additional_downloads = [], array $home = []): bool {
    $pdo = get_pdo();
    $downloads_json = $additional_downloads ? json_encode($additional_downloads, JSON_THROW_ON_ERROR) : null;
    $sql = "UPDATE links SET title=?, description=?, url=?, youtube_url=?, patreon_post_url=?, blog_post_url=?, category=?, required_tier=?, release_id=?, content_date=?, shortlink_id=?, short_code=?, short_url=?, image_path=?, image_thumb_path=?, image_original_name=?, video_required_tier=?, download_label=?, additional_downloads=?, featured_order=?, version_label=?, direct_link=?, bumped_at=IF(?, NOW(), bumped_at) WHERE id=?";
    $stmt = $pdo->prepare($sql);
    return $stmt->execute([$title, $description, $url, $youtube_url, $patreon_post_url, $blog_post_url, $category, $required_tier, $release_id, $content_date, $shortlink_id, $short_code, $short_url, $image_path, $image_thumb_path, $image_original_name, $video_required_tier, $download_label, $downloads_json, $home['featured_order'] ?? null, $home['version_label'] ?? null, (int)!empty($home['direct_link']), (int)!empty($home['bump']), $id]);
}

function update_empty_link_blog_post_url(int $id, string $blog_post_url): bool {
    $pdo = get_pdo();
    $stmt = $pdo->prepare("UPDATE links SET blog_post_url = ? WHERE id = ? AND video_required_tier IS NULL AND (blog_post_url IS NULL OR blog_post_url = '')");
    return $stmt->execute([$blog_post_url, $id]) && $stmt->rowCount() > 0;
}

/**
 * Deletes a link from the database.
 * @param int $link_id
 * @return bool
 */
function delete_link(int $link_id): bool {
    $pdo = get_pdo();
    $sql = "DELETE FROM links WHERE id = ?";
    $stmt = $pdo->prepare($sql);
    return $stmt->execute([$link_id]);
}

/**
 * Imports YouTube members from CSV data.
 * @param array $members Array of ['channel_id' => ..., 'name' => ..., 'tier' => ...]
 * @return int Number of members imported
 */
function import_youtube_members(array $members): int {
    $pdo = get_pdo();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("INSERT INTO youtube_members (channel_id, name, tier) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE name = VALUES(name), tier = VALUES(tier), last_updated = CURRENT_TIMESTAMP");
        
        $count = 0;
        foreach ($members as $member) {
            if ($stmt->execute([$member['channel_id'], $member['name'], $member['tier']])) {
                $count++;
            }
        }
        $pdo->commit();
        return $count;
    } catch (Exception $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * Checks the local database for a YouTube member's tier.
 * @param string $channelId
 * @return string|null The tier name or null if not found.
 */
function get_local_youtube_membership(string $channelId): ?string {
    $pdo = get_pdo();
    $stmt = $pdo->prepare("SELECT tier FROM youtube_members WHERE channel_id = ?");
    $stmt->execute([$channelId]);
    $result = $stmt->fetch();
    return $result ? $result['tier'] : null;
}
