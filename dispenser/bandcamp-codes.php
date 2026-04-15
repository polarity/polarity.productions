<?php
require __DIR__ . '/lib/src/auth.php';
require __DIR__ . '/lib/src/db.php';
require __DIR__ . '/lib/src/meta.php';
ensure_schema();
$cfg = app_config();
$user = current_user();

// Handle a claim request
if ($user && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['claim_release_id'])) {
    $release_id_to_claim = (int)$_POST['claim_release_id'];
    // The function will handle checking eligibility and availability
    claim_code_for_user_and_release((int)$user['id'], $release_id_to_claim);
    // Redirect to prevent form re-submission on refresh
    header("Location: " . $_SERVER['PHP_SELF']);
    exit;
}

$releases = [];
if ($user) {
    $releases = get_releases_with_user_claims((int)$user['id']);
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <?= render_meta_tags([
      'title' => 'Bandcamp Codes - Polarity Dispenser',
      'description' => 'Claim your Bandcamp redemption codes after logging in with Patreon or YouTube supporter access.',
      'canonical' => 'bandcamp-codes.php',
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
<body>

<header>
  <div class="hero">
    <h1>Polarity Dispenser</h1>
    <p class="muted">Patreon-gated Bandcamp Codes & Downloads for Projects, Presets and Samples. All in one place, so you dont need to search Patreon!</p>
  </div>

  <div class="login">
    <?php if ($user): ?>
      <p class="muted">Hello, <?= htmlspecialchars($user['name'] ?? 'Patron') ?> <br>Your Tier (<strong><?= htmlspecialchars($user['tier'] ?? 'None') ?></strong>)</p>
      <a class="btn" href="./logout.php">Logout</a>
    <?php else: ?>
      <a class="btn" href="./login.php">Login</a>
    <?php endif; ?>
  </nav>
</header>

<!-- navigation lol -->
<nav>
  <a href="./index.php">Links & Downloads</a>
  <a href="./bandcamp-codes.php" class="active">Bandcamp Codes</a>
</nav>

<!-- Main Content -->
<main class="stack">
  <section class="panel">
    <h2>Get your Bandcamp codes</h2>
    <p>Here you can claim your Bandcamp codes if you're a verified patron. You can then use the codes on Bandcamp's Redeem page.</p>
    <?php if (!$user): ?>
      <p>Please log in to verify your membership and claim your codes.</p>
      <a class="btn" href="./login.php">Login</a>
    <?php else: ?>
      <?php
        // check if user tier meets or exceeds required tier
        // the problem is, each tier included all previous tiers
        // so we need to define a hierarchy
        // 1. "Free"
        // 2. "Basic Support"
        // 3. "Polarity Squad"
        // 3. "Premium"
        // 4. "Gold"
        $eligible = true;
        $requiredTier = $cfg['patreon']['required_tier'] ?? null;

        // Check if user tier meets or exceeds required tier
        if ($requiredTier) {
            $user_tier = strtolower($user['tier'] ?? 'Free');
            $requiredTier = strtolower($requiredTier);
            // Add YouTube tier names here if they differ from Patreon
            $tier_hierarchy = [
                'free' => 0, 
                'basic support' => 1, 
                'polarity squad' => 3, 
                'premium' => 4, 
                'gold' => 5
            ];
            $eligible = (isset($tier_hierarchy[$user_tier]) && isset($tier_hierarchy[$requiredTier]) && $tier_hierarchy[$user_tier] >= $tier_hierarchy[$requiredTier]);
        }

        if (!$eligible): ?>
          <p class="muted">Your Patreon tier (<strong><?= htmlspecialchars($user['tier'] ?? 'None') ?></strong>) doesn't meet the requirement to claim codes. Required: <strong><?= htmlspecialchars($requiredTier) ?></strong>.</p>
        <?php elseif (empty($releases)): ?>
            <p class="muted">There are no releases available at the moment.</p>
        <?php else: ?>
            <div class="stack">
            <?php foreach ($releases as $release): ?>
                <div class="release-item">
                    <div>

                        <!-- Title -->
                        <?php if (!empty($release['bandcamp_url'])): ?>
                          <h3 class="no-margin"><a href="<?= htmlspecialchars($release['bandcamp_url']) ?>" class="link" target="_blank" rel="noopener noreferrer" title="View on Bandcamp"><?= htmlspecialchars($release['name']) ?></a></h3>
                        <?php else: ?>
                          <h3 class="no-margin"><?= htmlspecialchars($release['name']) ?></h3>
                        <?php endif; ?>

                        <!--<p class="muted no-margin"><?= htmlspecialchars($release['description'] ?? '') ?></p>-->
                        <?php if ($release['claimed_code']): ?>
                            <p class="no-margin">Your code: <code><?= htmlspecialchars($release['claimed_code']) ?></code></p>
                        <?php elseif ($release['available_codes_count'] > 0): ?>
                            <p class="muted no-margin">A code is available for you.</p>
                        <?php else: ?>
                            <p class="muted no-margin">No codes left for this release. Check back later.</p>
                        <?php endif; ?>
                    </div>
                    <div>
                        <?php if ($release['claimed_code']): ?>
                            <span class="btn">Claimed</span>
                        <?php elseif ($release['available_codes_count'] > 0): ?>
                            <form method="post">
                                <input type="hidden" name="claim_release_id" value="<?= $release['id'] ?>">
                                <button type="submit" class="btn">Claim Code</button>
                            </form>
                        <?php else: ?>
                            <span class="btn">None Left</span>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
            <p class="muted">Use this on Bandcamp's Redeem page.: <a href="https://polarity.bandcamp.com/yum">https://polarity.bandcamp.com/yum</a></p>
          </div>
        <?php endif; ?>
    <?php endif; ?>
  </section>
</main>

<footer class="stack">
  <div class="muted">&copy; <?= date('Y') ?> Polarity Dispenser</div>
</footer>

</body>
</html>
