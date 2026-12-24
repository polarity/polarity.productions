<?php
// CLI only. Run against an isolated destination after restoring the Dispenser DB.
if (PHP_SAPI !== 'cli') exit;
$dir = $argv[1] ?? '';
if (!$dir || !is_file("$dir/www/dispenser/home.enabled") || !is_file("$dir/www/dispenser/config.php")) {
    exit("Usage: php import-home.php <directory containing cards.json and configured www> [--apply]\n");
}
require "$dir/www/dispenser/lib/src/db.php";
$cards = json_decode(file_get_contents("$dir/cards.json"), true, flags: JSON_THROW_ON_ERROR);
$apply = ($argv[2] ?? '') === '--apply';
$pdo = get_pdo();
if ($apply) ensure_schema();
$find = $pdo->prepare("SELECT id FROM links WHERE TRIM(TRAILING '/' FROM url) = TRIM(TRAILING '/' FROM ?) OR title = ? LIMIT 1");
$pdo->beginTransaction();
foreach (array_reverse($cards) as $card) {
    $title = html_entity_decode($card['title']);
    $url = $card['url'];
    if (!str_starts_with($url, 'https://') || !is_file("$dir/www/dispenser/" . $card['cover'])) {
        throw new RuntimeException("Invalid legacy card: $title");
    }
    $find->execute([$url, $title]);
    if ($id = $find->fetchColumn()) {
        echo "Skip existing #$id: $title\n";
        continue;
    }
    echo ($apply ? 'Import ' : 'Would import ') . $title . PHP_EOL;
    if ($apply) {
        create_link($title, html_entity_decode(strip_tags($card['description'])), $url, null, null, null,
            $card['category'], 'Free', null, image_path: $card['cover'], image_thumb_path: $card['cover'],
            download_label: $card['category'] === 'Plugin' ? 'View plugin' : 'Visit',
            home: ['direct_link' => true]);
    }
}
$pdo->commit();

