<?php
require __DIR__ . '/lib/src/auth.php';
require __DIR__ . '/lib/src/db.php';
ensure_schema();

start_app_session();

// Validate state parameter to prevent CSRF
if (!isset($_GET['state']) || !isset($_SESSION['oauth_state']) || $_GET['state'] !== $_SESSION['oauth_state']) {
  http_response_code(400);
  echo 'Invalid state';
  exit;
}

// Ensure we have an authorization code
if (!isset($_GET['code'])) {
  http_response_code(400);
  echo 'Missing code';
  exit;
}

$cfg = app_config();
$token = patreon_exchange_code_for_token($_GET['code']);

// Basic validation of token response
if (!$token || !isset($token['access_token'])) {
  http_response_code(502);
  if ($cfg['debug'] ?? false) {
    echo '<pre>OAuth token exchange failed:\n' . htmlspecialchars(print_r($token, true)) . '</pre>';
  } else {
    echo 'OAuth error';
  }
  exit;
}

$identity = patreon_fetch_identity($token['access_token']);
$profile = extract_profile_from_identity(is_array($identity) ? $identity : null);

// Basic validation of profile data
if (!$profile) {
  http_response_code(502);
  if ($cfg['debug'] ?? false) {
    echo '<pre>Failed to read profile. Raw identity:\n' . htmlspecialchars(print_r($identity, true)) . '</pre>';
  } else {
    echo 'Failed to read profile';
  }
  exit;
}
// Create or update user record
$user = find_or_create_user($profile);
update_user_tier((int)$user['id'], $profile['tier'] ?? null);

// reflect latest tier in session immediately
$user['tier'] = $profile['tier'] ?? null;
set_user($user);

header('Location: ' . post_login_location('./'));
exit;
