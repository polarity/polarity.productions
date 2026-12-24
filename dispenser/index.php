<?php
if (!defined('POLARITY_HOME') && is_file(__DIR__ . '/home.enabled')) {
    $query = $_SERVER['QUERY_STRING'] ?? '';
    header('Location: /' . ($query === '' ? '' : '?' . $query), true, 302);
    exit;
}
require __DIR__ . '/lib/src/auth.php';
require __DIR__ . '/lib/src/db.php';
require __DIR__ . '/lib/src/link_render.php';
require __DIR__ . '/lib/src/meta.php';
ensure_schema();
$cfg = app_config();
$user = current_user();
header('Cache-Control: private, no-store');

const LINKS_PER_PAGE = 24;

function get_search_param(): string {
    return trim(substr((string)($_GET['q'] ?? ''), 0, 120));
}

function get_page_param(): int {
    $page = filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    return $page ? (int)$page : 1;
}

$search = get_search_param();
$page = get_page_param();
$category = is_string($_GET['category'] ?? null) ? trim(substr($_GET['category'], 0, 40)) : '';
$page_data = get_links_page($search, $page, LINKS_PER_PAGE, $category);

if (($_GET['partial'] ?? '') === 'links') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'html' => render_links_fragment($page_data, $user, $cfg),
        'page' => $page_data['page'],
        'total_pages' => $page_data['total_pages'],
        'total' => $page_data['total'],
        'search' => $page_data['search'],
    ]);
    exit;
}
?>

<!doctype html>
<html lang="en">
<head>
  <?php if (defined('POLARITY_HOME')): ?><base href="/dispenser/"><?php endif; ?>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <?= render_meta_tags([
      'title' => 'Polarity Productions',
      'description' => META_DEFAULT_DESCRIPTION,
      'canonical' => defined('POLARITY_HOME') ? current_origin() . '/' : 'index.php',
      'image' => defined('POLARITY_HOME') ? 'dispenser/' . META_DEFAULT_IMAGE : META_DEFAULT_IMAGE,
      'type' => 'website',
  ]) ?>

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
<body class="catalog" data-home="<?= catalog_path() ?>">
<?php require __DIR__ . '/lib/src/catalog_header.php'; ?>

<main class="stack" id="appContent">
  <?= render_links_fragment($page_data, $user, $cfg) ?>
</main>

<?= render_video_modal() ?>

<footer class="stack">
  <div class="muted">
    &copy; <?= date('Y') ?> Polarity Productions |
    <a href="privacy.php">Privacy Policy</a> |
    <a href="terms.php">Terms of Use</a>
  </div>
</footer>

<script src="<?= h(asset_url('assets/app.js')) ?>"></script>

</body>
</html>
