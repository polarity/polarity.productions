<?php
require __DIR__ . '/lib/src/auth.php';
require __DIR__ . '/lib/src/db.php';
require __DIR__ . '/lib/src/link_render.php';
require __DIR__ . '/lib/src/meta.php';
ensure_schema();
$cfg = app_config();
$user = current_user();
header('Cache-Control: private, no-store');

$slug = trim(substr((string)($_GET['slug'] ?? ''), 0, 191));
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$link = get_public_link($slug !== '' ? $slug : null, $id ? (int)$id : null);

if (!$link) {
    http_response_code(404);
}

if (($_GET['partial'] ?? '') === 'detail') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'html' => $link ? render_link_detail_fragment($link, $user, $cfg) : '<section class="panel"><h2>Link not found</h2><p class="muted">This download link is not available.</p><a href="./index.php" class="link" data-list-link>Back to all links</a></section>',
    ]);
    exit;
}

$thumb = $link ? link_thumbnail_url($link) : null;
$meta = $link ? [
    'title' => (string)$link['title'] . ' - Polarity Dispenser',
    'description' => meta_normalize_description($link['description'] ?? '', 'A Polarity Dispenser download link.'),
    'canonical' => public_link_path($link),
    'type' => 'article',
    'image' => $thumb,
] : [
    'title' => 'Link not found - Polarity Dispenser',
    'description' => 'This download link is not available.',
    'canonical' => 'link.php',
    'type' => 'website',
];
?>

<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <?= render_meta_tags($meta) ?>

  <!-- Favicons -->
  <link rel="apple-touch-icon" sizes="180x180" href="./favicons/apple-touch-icon.png">
  <link rel="icon" type="image/png" sizes="32x32" href="./favicons/favicon-32x32.png">
  <link rel="icon" type="image/png" sizes="16x16" href="./favicons/favicon-16x16.png">
  <link rel="manifest" href="./favicons/site.webmanifest">
  <link rel="mask-icon" href="./favicons/safari-pinned-tab.svg" color="#56d364">
  <meta name="msapplication-TileColor" content="#0e0f13">
  <meta name="theme-color" content="#0e0f13">

  <link rel="stylesheet" href="<?= h(asset_url('assets/styles.css')) ?>">
</head>
<body>

<header>
  <div class="hero">
    <h1>Polarity Dispenser</h1>
    <p class="muted">Patreon-gated Bandcamp Codes & Downloads for Projects, Presets and Samples. All in one place, so you dont need to search Patreon!</p>
  </div>

  <div class="login">
    <?php if ($user): ?>
      <p class="muted">Hello, <?= h($user['name'] ?? 'Patron') ?> <br>Your Tier (<strong><?= h($user['tier'] ?? 'None') ?></strong>)</p>
      <a class="btn" href="./logout.php">Logout</a>
    <?php else: ?>
      <a class="btn" href="./login.php">Login</a>
    <?php endif; ?>
  </div>
</header>

<nav>
  <a href="./index.php">Links & Downloads</a>
  <a href="./bandcamp-codes.php">Bandcamp Codes</a>
</nav>

<main class="stack" id="appContent">
  <?php if ($link): ?>
    <?= render_link_detail_fragment($link, $user, $cfg) ?>
  <?php else: ?>
    <section class="panel">
      <h2>Link not found</h2>
      <p class="muted">This download link is not available.</p>
      <a href="./index.php" class="link" data-list-link>Back to all links</a>
    </section>
  <?php endif; ?>
</main>

<?= render_video_modal() ?>

<footer class="stack">
  <div class="muted">
    &copy; <?= date('Y') ?> Polarity Dispenser |
    <a href="privacy.php">Privacy Policy</a> |
    <a href="terms.php">Terms of Use</a>
  </div>
</footer>

<script src="<?= h(asset_url('assets/app.js')) ?>"></script>

</body>
</html>
