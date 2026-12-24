<?php
require __DIR__ . '/lib/src/auth.php';
require __DIR__ . '/lib/src/link_render.php';
require __DIR__ . '/lib/src/meta.php';
$user = current_user();
header('Cache-Control: private, no-store');
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <?= render_meta_tags([
      'title' => 'Terms of Use - Polarity Productions',
      'description' => 'Terms for using Polarity Productions downloads, supporter access, and Bandcamp redemption codes.',
      'canonical' => 'terms.php',
      'type' => 'website',
  ]) ?>
  <link rel="stylesheet" href="<?= htmlspecialchars(asset_url('assets/styles.css'), ENT_QUOTES, 'UTF-8') ?>">

  <!-- Favicons -->
  <link rel="apple-touch-icon" sizes="180x180" href="./favicons/apple-touch-icon.png">
  <link rel="icon" type="image/png" sizes="32x32" href="./favicons/favicon-32x32.png">
  <link rel="icon" type="image/png" sizes="16x16" href="./favicons/favicon-16x16.png">
  <link rel="manifest" href="./favicons/site.webmanifest">
  <link rel="mask-icon" href="./favicons/safari-pinned-tab.svg" color="#56d364">
  <meta name="msapplication-TileColor" content="#0e0f13">
  <meta name="theme-color" content="#0e0f13">
</head>
<body class="catalog">
<?php require __DIR__ . '/lib/src/catalog_header.php'; ?>

<main>
  <article class="legal-content">
    <h2>Terms of Use</h2>
    <p class="legal-date">Last updated <time datetime="2026-12-24">December 24, 2026</time></p>
    <p>These terms cover the Polarity Productions catalog, downloads, supporter access and Bandcamp codes.</p>

    <h3>Access to Content</h3>
    <p>You can browse the catalog and access free downloads without signing in. For supporter content, log in with Patreon or YouTube. The tier shown on each download indicates the membership required.</p>
    <p>Access to certain downloads, presets, and Bandcamp codes is restricted to active supporters of Polarity Music on Patreon or YouTube. We reserve the right to modify, suspend, or revoke access to any content at any time without prior notice.</p>

    <h3>User Accounts</h3>
    <p>When you create an account with us, you must provide information that is accurate, complete, and current at all times. Failure to do so constitutes a breach of the Terms, which may result in immediate termination of your account on our service.</p>

    <h3>Intellectual Property</h3>
    <p>The Service and its original content (excluding Content provided by you or other users), features and functionality are and will remain the exclusive property of Polarity Music and its licensors.</p>
    <p>Downloads provided are for your personal use only. You may not redistribute, resell, or repackage the content without explicit permission.</p>

    <h3>Termination</h3>
    <p>We may terminate or suspend your access immediately, without prior notice or liability, for any reason whatsoever, including without limitation if you breach these Terms of Use.</p>

    <h3>Changes to These Terms</h3>
    <p>We reserve the right, at our sole discretion, to modify or replace these Terms at any time.</p>

    <h3>Contact</h3>
    <p>For questions about these terms, contact us through the <a href="https://www.youtube.com/@PolarityMusic">Polarity Music channel</a>.</p>
  </article>
</main>

<footer class="stack">
  <div class="muted">
    &copy; <?= date('Y') ?> Polarity Productions |
    <a href="privacy.php">Privacy Policy</a> |
    <a href="terms.php" aria-current="page">Terms of Use</a>
  </div>
</footer>
</body>
</html>
