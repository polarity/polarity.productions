<?php $page_name = basename($_SERVER['SCRIPT_NAME'] ?? ''); ?>
<header class="mast">
  <div>
    <h1><a href="<?= catalog_path() ?>"><img src="<?= h(asset_url('assets/polarity.svg')) ?>" width="33" height="43" alt=""> Polarity Productions</a></h1>
    <p>Music · Bitwig Studio · Audio plugins</p>
  </div>
  <div class="account">
    <?php if ($user): ?>
      <span><?= h($user['name'] ?? 'Member') ?> · <?= h(tier_label($user['tier'] ?? 'Free')) ?></span>
      <a class="btn" href="./logout.php">Log out</a>
    <?php elseif ($page_name === 'login.php'): ?>
      <span class="btn" aria-current="page">Log in</span>
    <?php else: ?>
      <a class="btn" href="./login.php">Log in</a>
    <?php endif; ?>
  </div>
</header>
<nav class="site-nav">
  <a href="<?= catalog_path() ?>"<?= in_array($page_name, ['index.php', 'link.php'], true) ? ' aria-current="page"' : '' ?>>Explore</a>
  <a href="./bandcamp-codes.php"<?= $page_name === 'bandcamp-codes.php' ? ' aria-current="page"' : '' ?>>Bandcamp Codes</a>
  <a href="https://polarity.me">Blog ↗</a>
  <a href="https://www.youtube.com/@PolarityMusic">YouTube ↗</a>
  <a href="https://polarity.bandcamp.com">Music ↗</a>
  <a href="https://www.patreon.com/polarity_music">Patreon ↗</a>
</nav>
