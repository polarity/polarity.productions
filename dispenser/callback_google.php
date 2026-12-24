<?php
require_once __DIR__ . '/lib/src/auth.php';
require_once __DIR__ . '/lib/src/auth_google.php';
require_once __DIR__ . '/lib/src/db.php';

ensure_schema();
start_app_session();

$code = $_GET['code'] ?? null;
$error = $_GET['error'] ?? null;

if ($error) {
    die("Google Login Error: " . htmlspecialchars($error));
}

if (!$code) {
    header('Location: login.php');
    exit;
}

// Exchange code for token
$tokenData = google_exchange_code($code);
if (!isset($tokenData['access_token'])) {
    die("Failed to get access token from Google. Response: " . htmlspecialchars(print_r($tokenData, true)));
}

$accessToken = $tokenData['access_token'];

// Get User Channel ID
$channel = google_get_user_channel($accessToken);
if (!$channel) {
    die("Failed to get YouTube channel information.");
}

$channelId = $channel['id'];
$channelTitle = $channel['snippet']['title'];
$email = google_get_user_email($accessToken);

// Check Membership
// 1. Check Local DB (CSV Import) first - Fastest and most reliable
$tierName = get_local_youtube_membership($channelId);

if ($tierName) {
    error_log("Google Auth Debug - User: $channelTitle ($channelId). Found in Local DB: $tierName");
} else {
    // 2. Fallback to API (only if Owner Token is configured)
    $tierName = google_check_membership($channelId);
    error_log("Google Auth Debug - User: $channelTitle ($channelId). API Result: " . ($tierName ?? 'NULL'));
}

$tierName = $tierName ?? 'Free';

// Create/Update User
$userProfile = [
    'id' => $channelId,
    'name' => $channelTitle,
    'email' => $email,
    'tier' => $tierName
];

$user = find_or_create_user($userProfile, 'youtube');

// Update tier if it changed
if ($user['tier'] !== $tierName) {
    update_user_tier($user['id'], $tierName);
    $user['tier'] = $tierName;
}

// Set Session
set_user($user);

header('Location: ' . post_login_location());
exit;
