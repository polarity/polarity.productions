<?php

/**
 * Minimal session + Patreon OAuth placeholders
 * Loads root config.php or falls back to root config.sample.php
 * @return array The application configuration.
 */
function app_config(): array {
  static $c = null; if ($c) return $c;
  $configDir = dirname(__DIR__, 2);
  $path = $configDir . '/config.php';
  if (file_exists($path)) {
    $c = require $path;
  } else {
    $c = require $configDir . '/config.sample.php';
  }
  return $c;
}

/**
 * Starts the application session if not already started.
 * Sets secure cookie parameters.
 */
function start_app_session() {
  if (session_status() === PHP_SESSION_ACTIVE) return;
  
  $cfg = app_config();
  session_name('bcd_sess');
  session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => false,
    'httponly' => true,
    'samesite' => 'Lax',
  ]);
  session_start();
}

function relative_url_from_current_script(string $targetPath): string {
  $targetPath = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $targetPath);
  $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
  if (!$scriptFilename) return basename($targetPath);

  $from = explode(DIRECTORY_SEPARATOR, trim(dirname($scriptFilename), DIRECTORY_SEPARATOR));
  $to = explode(DIRECTORY_SEPARATOR, trim($targetPath, DIRECTORY_SEPARATOR));

  while ($from && $to && strcasecmp($from[0], $to[0]) === 0) {
    array_shift($from);
    array_shift($to);
  }

  $relative = array_merge(array_fill(0, count($from), '..'), $to);
  return $relative ? implode('/', $relative) : './';
}

function asset_url(string $path): string {
  $path = ltrim($path, '/');
  $fullPath = dirname(__DIR__, 2) . '/' . $path;
  $version = is_file($fullPath) ? (string)filemtime($fullPath) : '1';
  return (defined('POLARITY_HOME') ? $path : relative_url_from_current_script($fullPath)) . '?v=' . rawurlencode($version);
}

function require_login() {
  start_app_session();
  if (!isset($_SESSION['user'])) {
    $loginUrl = relative_url_from_current_script(dirname(__DIR__, 2) . '/login.php');
    header('Location: ' . $loginUrl);
    exit;
  }
}

function current_user() {
  start_app_session();
  return $_SESSION['user'] ?? null;
}

function set_user(array $user) {
  start_app_session();
  $_SESSION['user'] = $user;
}

function post_login_location(string $default = 'index.php'): string {
  start_app_session();
  $link_id = $_SESSION['login_return_link_id'] ?? null;
  unset($_SESSION['login_return_link_id']);
  return is_int($link_id) && $link_id > 0 ? 'link.php?id=' . $link_id : $default;
}

function logout() {
  start_app_session();
  $_SESSION = [];
  if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'] ?? '', $params['secure'], $params['httponly']);
  }
  session_destroy();
}

function last_http_response_headers(): array {
  if (function_exists('http_get_last_response_headers')) {
    $headers = http_get_last_response_headers();
    return is_array($headers) ? $headers : [];
  }

  return isset($GLOBALS['http_response_header']) && is_array($GLOBALS['http_response_header'])
    ? $GLOBALS['http_response_header']
    : [];
}

function extract_http_status_from_headers(array $headers): ?int {
  return isset($headers[0]) && preg_match('/\s(\d{3})\s/', $headers[0], $m)
    ? (int)$m[1]
    : null;
}

/**
 * Generates the Patreon OAuth2 authorization URL with a random state parameter.
 * The state is stored in the session for later verification.
 * @return string The full authorization URL.
 */
function patreon_oauth_authorize_url(): string {
  $cfg = app_config();
  $state = bin2hex(random_bytes(16));
  start_app_session();
  $_SESSION['oauth_state'] = $state;
  $params = http_build_query([
    'response_type' => 'code',
    'client_id' => $cfg['patreon']['client_id'],
    'redirect_uri' => $cfg['patreon']['redirect_uri'],
    'scope' => 'identity identity[email] identity.memberships',
    'state' => $state,
  ]);
  return 'https://www.patreon.com/oauth2/authorize?' . $params;
}

/**
 * Exchanges an OAuth authorization code for an access token.
 * @return array|null The token data, or null on failure.
 */
function patreon_exchange_code_for_token(string $code): ?array {
  $cfg = app_config();
  $post = http_build_query([
    'grant_type' => 'authorization_code',
    'code' => $code,
    'client_id' => $cfg['patreon']['client_id'],
    'client_secret' => $cfg['patreon']['client_secret'],
    'redirect_uri' => $cfg['patreon']['redirect_uri'],
  ]);
  $url = 'https://www.patreon.com/api/oauth2/token';

  if (function_exists('curl_init')) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
      CURLOPT_POST => true,
      CURLOPT_POSTFIELDS => $post,
      CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_TIMEOUT => 15,
    ]);
    $body = curl_exec($ch);
    $err = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($body === false) return app_config()['debug'] ? ['error' => 'curl_error', 'message' => $err] : null;
    $data = json_decode($body, true);
    if ($code >= 400 && app_config()['debug']) {
      $data = $data ?: [];
      $data['http_status'] = $code;
    }
    return $data;
  } else {
    // Fallback to file_get_contents
    $opts = [
      'http' => [
        'method' => 'POST',
        'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
        'content' => $post,
        'timeout' => 15,
        // Allow reading body even on 4xx/5xx to surface API error messages
        'ignore_errors' => true,
      ]
    ];
    $ctx = stream_context_create($opts);
    $res = @file_get_contents($url, false, $ctx);
    if ($res === false) {
      if (app_config()['debug']) {
        $err = error_get_last();
        return [
          'error' => 'http_error',
          'message' => $err['message'] ?? null,
          'headers' => last_http_response_headers(),
          'allow_url_fopen' => (bool)ini_get('allow_url_fopen'),
          'openssl_loaded' => extension_loaded('openssl'),
        ];
      }
      return null;
    }
    $data = json_decode($res, true);
    // Attach HTTP status when possible
    $http_status = extract_http_status_from_headers(last_http_response_headers());
    if ((app_config()['debug'] ?? false) && $http_status !== null) {
      $data = $data ?: [];
      $data['http_status'] = $http_status;
    }
    return $data;
  }
}

/**
 * Fetches the user's identity from Patreon using the provided access token.
 * Requests the user's memberships and their currently entitled tiers.
 * @return array|null The identity data, or null on failure.
 */
function patreon_fetch_identity(string $accessToken): ?array {
  // Request memberships, their tiers, and the campaign associated with the membership
  $url = 'https://www.patreon.com/api/oauth2/v2/identity'
    . '?include=memberships.campaign,memberships.currently_entitled_tiers'
    . '&fields%5Buser%5D=full_name,email'
    . '&fields%5Bmember%5D=patron_status'
    . '&fields%5Btier%5D=title';
  if (function_exists('curl_init')) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
      CURLOPT_HTTPHEADER => ["Authorization: Bearer $accessToken"],
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_TIMEOUT => 15,
    ]);
    $body = curl_exec($ch);
    $err = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($body === false) return app_config()['debug'] ? ['error' => 'curl_error', 'message' => $err] : null;
    $data = json_decode($body, true);
    if ($code >= 400 && app_config()['debug']) {
      $data = $data ?: [];
      $data['http_status'] = $code;
    }
    return $data;
  } else {
    $opts = [
      'http' => [
        'method' => 'GET',
        'header' => "Authorization: Bearer $accessToken\r\n",
        'timeout' => 15,
        'ignore_errors' => true,
      ]
    ];
    $ctx = stream_context_create($opts);
    $res = @file_get_contents($url, false, $ctx);
    if ($res === false) {
      if (app_config()['debug']) {
        $err = error_get_last();
        return [
          'error' => 'http_error',
          'message' => $err['message'] ?? null,
          'headers' => last_http_response_headers(),
          'allow_url_fopen' => (bool)ini_get('allow_url_fopen'),
          'openssl_loaded' => extension_loaded('openssl'),
        ];
      }
      return null;
    }
    $data = json_decode($res, true);
    $http_status = extract_http_status_from_headers(last_http_response_headers());
    if ((app_config()['debug'] ?? false) && $http_status !== null) {
      $data = $data ?: [];
      $data['http_status'] = $http_status;
    }
    return $data;
  }
}

/**
 * Extracts user profile information from the Patreon identity response.
 * Specifically, it retrieves the user's ID, email, full name, and the title of their membership tier.
 */
function extract_profile_from_identity(?array $identity): ?array {
  if (!$identity) return null;
  $user = $identity['data'] ?? null;
  if (!$user) return null;

  $cfg = app_config();

  // Get the campaign ID from the config
  $my_campaign_id = $cfg['patreon']['campaign_id'] ?? null;

  // If campaign_id is not set, we cannot reliably find the tier.
  if (empty($my_campaign_id)) {
    // If campaign_id is not set, we cannot reliably find the tier.
    // For security, return null tier to prevent accidental access.
    // You could also throw an exception here.
    error_log("Patreon Campaign ID is not configured. Cannot determine user tier.");
    // For security, return null tier to prevent accidental access.
    return [
      'id' => $user['id'],
      'email' => $user['attributes']['email'] ?? null,
      'name' => $user['attributes']['full_name'] ?? null,
      'tier' => null,
    ];
  }

  $id = $user['id'];
  $email = $user['attributes']['email'] ?? null;
  $name = $user['attributes']['full_name'] ?? null;
  $tier = null;

  $included = $identity['included'] ?? [];
  $included_by_id = [];

  // Index included resources by type+id for easy lookup
  foreach ($included as $inc) {
    if (isset($inc['type'], $inc['id'])) {
      $included_by_id[$inc['type'] . '-' . $inc['id']] = $inc;
    }
  }

  // Find the specific membership for OUR campaign
  $my_membership = null;
  foreach ($included as $inc) {
    if (($inc['type'] ?? '') !== 'member') continue;

    $campaign_rel = $inc['relationships']['campaign']['data'] ?? null;

    // Check if this membership is for our campaign
    if ($campaign_rel && $campaign_rel['type'] === 'campaign' && $campaign_rel['id'] === $my_campaign_id) {
      $my_membership = $inc;
      break;
    }
  }

    // Hardcoded override for testing
  // Replace 'your_email@example.com' with your actual email address
  if ($email === 'spam@scriptshit.de') {
      $tier = 'Polarity Squad';
  }

  // If we found a membership for our campaign, get its entitled tier
  if ($my_membership) {
    // Find the first entitled tier within that specific membership
    $tier_rels = $my_membership['relationships']['currently_entitled_tiers']['data'] ?? [];

    // A user is usually in one tier per campaign
    if (!empty($tier_rels)) {
      $first_tier_rel = $tier_rels[0]; // A user is usually in one tier per campaign
      $tier_key = $first_tier_rel['type'] . '-' . $first_tier_rel['id'];
      $tier_resource = $included_by_id[$tier_key] ?? null;
      if ($tier_resource) {
        $tier = $tier_resource['attributes']['title'] ?? null;
      }
    }
  }

  // The debug output is helpful, so I'll leave it but comment it out.
  // You can re-enable it if you need to inspect the API response again.
  /*
  if (app_config()['debug']) {
    echo('<pre>'.htmlspecialchars(json_encode($identity, JSON_PRETTY_PRINT, 10)).'</pre>');
  }
  */

   return [
    'id' => $id,
    'email' => $email,
    'name' => $name,
    'tier' => $tier,
  ];
}
