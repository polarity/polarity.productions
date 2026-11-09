<?php
require_once __DIR__ . '/lib/src/auth.php';
require_once __DIR__ . '/lib/src/auth_google.php';
require_once __DIR__ . '/lib/src/meta.php';

$user = current_user();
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
<html>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <?= render_meta_tags([
      'title' => 'Login - Polarity Dispenser',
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
    <style>
        .login-container {
            max-width: 400px;
            margin: 50px auto;
            text-align: center;
            padding: 20px;
        }
        .btn {
            display: block;
            width: 100%;
            padding: 10px;
            margin: 10px 0;
            text-decoration: none;
            color: white;
            border-radius: 4px;
            font-weight: bold;
            box-sizing: border-box;
        }
        .btn-patreon {
            background-color: #f96854;
        }
        .btn-patreon:hover {
            background-color: #e05d4b;
        }
        .btn-youtube {
            background-color: #ff0000;
        }
        .btn-youtube:hover {
            background-color: #cc0000;
        }
    </style>
</head>
<body>
    <div class="login-container panel">
        <h1>Welcome</h1>
        <p>Please sign in to access downloads.</p>
        <p>I only want your <b>membership status</b> to verify your access and your <b>email adress</b>. No data is stored beyond that. trust me lol.</p>
        
        <a href="<?php echo htmlspecialchars($patreonUrl); ?>" class="btn btn-patreon">Login with Patreon</a>
        <a href="<?php echo htmlspecialchars($googleUrl); ?>" class="btn btn-youtube">Login with YouTube</a>
        
        <div style="margin-top: 20px; font-size: 0.8em; color: #666;">
            <a href="privacy.php" style="color: #666;">Privacy Policy</a> | 
            <a href="terms.php" style="color: #666;">Terms of Use</a>
        </div>
    </div>
</body>
</html>
