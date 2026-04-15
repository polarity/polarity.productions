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
      'title' => 'Privacy Policy - Polarity Dispenser',
      'description' => 'Privacy details for Polarity Dispenser supporter login, membership checks, and Bandcamp code claims.',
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
  <style>
      .legal-content { max-width: 800px; margin: 0 auto; }
      .legal-content h3 { margin-top: 1.5em; }
  </style>
</head>
<body>

<header>
  <div class="hero">
    <h1>Privacy Policy</h1>
    <p class="muted">Last updated: <?= date('F j, Y') ?></p>
  </div>
</header>

<nav>
  <a href="./index.php">Back to Home</a>
</nav>

<main class="stack">
  <section class="panel legal-content">
    <h2>Privacy Policy</h2>
    <p>This Privacy Policy describes Our policies and procedures on the collection, use and disclosure of Your information when You use the Service and tells You about Your privacy rights and how the law protects You.</p>
    
    <h3>Collecting and Using Your Personal Data</h3>
    <p>We collect the following information when you log in with Patreon or YouTube (Google):</p>
    <ul>
        <li><strong>Email Address:</strong> To identify your account.</li>
        <li><strong>Profile Information:</strong> Your name and profile ID to verify your identity.</li>
        <li><strong>Membership Status:</strong> We query the Patreon and YouTube APIs to check if you are an active supporter of the channel.</li>
    </ul>

    <h3>How We Use Your Data</h3>
    <p>We use this data solely for the purpose of:</p>
    <ul>
        <li>Verifying your eligibility to access exclusive content.</li>
        <li>Tracking claimed Bandcamp codes to prevent duplicate claims.</li>
    </ul>

    <h3>Data Retention</h3>
    <p>We retain your user profile in our database to facilitate future logins and to maintain a record of claimed content.</p>

    <h3>Disclosure of Your Personal Data</h3>
    <p>We do not share, sell, or rent your personal data to any third parties.</p>
    
    <h3>Contact Us</h3>
    <p>If you have any questions about this Privacy Policy, You can contact us via the Polarity Music channel.</p>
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
