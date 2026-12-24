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
      'title' => 'Privacy Policy - Polarity Productions',
      'description' => 'Privacy details for Polarity Productions supporter login, membership checks, and Bandcamp code claims.',
      'canonical' => 'privacy.php',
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
  <article class="legal-content">
    <h2>Privacy Policy</h2>
    <p class="legal-date">Last updated <time datetime="2026-12-24">December 24, 2026</time></p>
    <p>You can browse Polarity Productions without signing in. This page explains what happens when you browse the catalog, verify your membership or claim a Bandcamp code.</p>

    <h3>Browsing and playback</h3>
    <p>Hetzner hosts this site. When you visit, your browser sends the server your IP address and the requested page. We use a session cookie (<code>bcd_sess</code>) to keep track of your login. The catalog also saves your last results URL and scroll position in this tab’s session storage so you can return to the same place.</p>
    <p>Some video thumbnails load directly from YouTube when you browse. When you press play, the embedded player loads from <code>youtube-nocookie.com</code>. These requests send your IP address to Google.</p>

    <h3>Supporter login</h3>
    <p>When you sign in, we use information from your chosen provider to identify your account and check which downloads you can access.</p>
    <ul>
      <li><strong>Patreon</strong> provides your profile ID, name, email address when available, and membership information.</li>
      <li><strong>Google and YouTube</strong> provide your channel ID, channel name and email address when available. We check your channel ID against an imported membership list and may also use the YouTube API to verify your tier.</li>
    </ul>

    <h3>Downloads and Bandcamp codes</h3>
    <p>Some links pass through our short-link service at <a href="https://polarity.me/">polarity.me</a>, which records clicks. When you claim a Bandcamp code, we associate it with your account and the release so you can find it again and avoid duplicate claims.</p>

    <h3>Stored information</h3>
    <p>We keep your profile, membership tier and code claims in our database for future visits. Logging out ends your session and leaves these records in place. We do not sell or rent your personal data.</p>

    <h3>Contact</h3>
    <p>For privacy questions or requests about your data, contact us through the <a href="https://www.youtube.com/@PolarityMusic">Polarity Music channel</a>.</p>
  </article>
</main>

<footer class="stack">
  <div class="muted">
    &copy; <?= date('Y') ?> Polarity Productions |
    <a href="privacy.php" aria-current="page">Privacy Policy</a> |
    <a href="terms.php">Terms of Use</a>
  </div>
</footer>
</body>
</html>
