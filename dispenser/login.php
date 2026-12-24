<?php
require_once __DIR__ . '/lib/src/auth.php';
require_once __DIR__ . '/lib/src/auth_google.php';
require_once __DIR__ . '/lib/src/link_render.php';
require_once __DIR__ . '/lib/src/meta.php';

$user = current_user();
header('Cache-Control: private, no-store');
$link_id = filter_input(INPUT_GET, 'link_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$_SESSION['login_return_link_id'] = $link_id ?: null;

if ($user) {
    header('Location: ' . post_login_location());
    exit;
}

$patreonUrl = patreon_oauth_authorize_url();
$googleUrl = google_get_login_url();

?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <?= render_meta_tags([
      'title' => 'Log in - Polarity Productions',
      'description' => 'Sign in with Patreon or YouTube to access supporter downloads and Bandcamp redemption codes.',
      'canonical' => 'login.php',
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

  <link rel="stylesheet" href="<?= htmlspecialchars(asset_url('assets/styles.css'), ENT_QUOTES, 'UTF-8') ?>">
</head>
<body class="catalog">
<?php require __DIR__ . '/lib/src/catalog_header.php'; ?>

<main>
  <section class="member-login" aria-labelledby="login-title">
    <h2 id="login-title">Supporter login</h2>
    <p>Choose the platform where you support Polarity to unlock your downloads and Bandcamp codes.</p>
    <div class="login-options">
      <a href="<?= h($patreonUrl) ?>" class="btn btn-patreon">
        <svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="currentColor"><path d="M2 3h4v18H2z"/><circle cx="15.5" cy="10" r="7"/></svg>
        Log in with Patreon
      </a>
      <a href="<?= h($googleUrl) ?>" class="btn btn-youtube">
        <svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="currentColor"><path fill-rule="evenodd" d="M12 4C2 4 1 4 1 12s1 8 11 8 11 0 11-8S22 4 12 4Zm-2.5 4 7 4-7 4Z"/></svg>
        Log in with YouTube
      </a>
    </div>
    <p class="muted">We use your account details to verify your membership. <a href="privacy.php">How we use your data</a></p>
  </section>
</main>

<footer class="stack">
  <div class="muted">
    &copy; <?= date('Y') ?> Polarity Productions |
    <a href="privacy.php">Privacy Policy</a> |
    <a href="terms.php">Terms of Use</a>
  </div>
</footer>
</body>
</html>
