<?php
require __DIR__ . '/lib/src/auth.php';
require __DIR__ . '/lib/src/meta.php';
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <?= render_meta_tags([
      'title' => 'Terms of Use - Polarity Dispenser',
      'description' => 'Terms for using Polarity Dispenser downloads, supporter access, and Bandcamp redemption codes.',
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

<style>
      .legal-content { max-width: 800px; margin: 0 auto; }
      .legal-content h3 { margin-top: 1.5em; }
  </style>
</head>
<body>

<header>
  <div class="hero">
    <h1>Terms of Use</h1>
    <p class="muted">Last updated: <?= date('F j, Y') ?></p>
  </div>
</header>

<nav>
  <a href="./index.php">Back to Home</a>
</nav>

<main class="stack">
  <section class="panel legal-content">
    <h2>Terms of Use</h2>
    <p>Please read these terms and conditions carefully before using Our Service.</p>
    
    <h3>Access to Content</h3>
    <p>Access to certain downloads, presets, and Bandcamp codes is restricted to active supporters of Polarity Music on Patreon or YouTube. We reserve the right to modify, suspend, or revoke access to any content at any time without prior notice.</p>

    <h3>User Accounts</h3>
    <p>When You create an account with Us, You must provide information that is accurate, complete, and current at all times. Failure to do so constitutes a breach of the Terms, which may result in immediate termination of Your account on Our Service.</p>

    <h3>Intellectual Property</h3>
    <p>The Service and its original content (excluding Content provided by You or other users), features and functionality are and will remain the exclusive property of Polarity Music and its licensors.</p>
    <p>Downloads provided are for your personal use only. You may not redistribute, resell, or repackage the content without explicit permission.</p>

    <h3>Termination</h3>
    <p>We may terminate or suspend Your access immediately, without prior notice or liability, for any reason whatsoever, including without limitation if You breach these Terms of Use.</p>

    <h3>Changes to These Terms</h3>
    <p>We reserve the right, at Our sole discretion, to modify or replace these Terms at any time.</p>
    
    <h3>Contact Us</h3>
    <p>If you have any questions about these Terms of Use, You can contact us via the Polarity Music channel.</p>
  </section>
</main>

<footer class="stack">
  <div class="muted">
    &copy; <?= date('Y') ?> Polarity Dispenser | 
    <a href="privacy.php">Privacy Policy</a> | 
    <a href="terms.php">Terms of Use</a>
  </div>
</footer>

</body>
</html>
