<?php

function google_get_login_url() {
    $config = app_config();
    $params = [
        'client_id' => $config['google']['client_id'],
        'redirect_uri' => $config['google']['redirect_uri'],
        'response_type' => 'code',
        'scope' => 'https://www.googleapis.com/auth/youtube.readonly email',
        'access_type' => 'online',
        'prompt' => 'consent'
    ];
    return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query($params);
}

function google_exchange_code($code) {
    $config = app_config();
    $params = [
        'client_id' => $config['google']['client_id'],
        'client_secret' => $config['google']['client_secret'],
        'code' => $code,
        'grant_type' => 'authorization_code',
        'redirect_uri' => $config['google']['redirect_uri']
    ];

    $ch = curl_init('https://oauth2.googleapis.com/token');
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    $response = curl_exec($ch);
    curl_close($ch);

    return json_decode($response, true);
}

function google_get_user_channel($accessToken) {
    $url = 'https://www.googleapis.com/youtube/v3/channels?part=id,snippet&mine=true';
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Authorization: Bearer ' . $accessToken]);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    $response = curl_exec($ch);
    curl_close($ch);
    
    $data = json_decode($response, true);
    if (isset($data['items'][0])) {
        return $data['items'][0];
    }
    return null;
}

function google_get_user_email($accessToken) {
    $url = 'https://www.googleapis.com/oauth2/v2/userinfo';
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Authorization: Bearer ' . $accessToken]);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    $response = curl_exec($ch);
    curl_close($ch);
    
    $data = json_decode($response, true);
    return $data['email'] ?? null;
}

// Get a fresh access token for the OWNER (to check memberships)
function google_get_owner_access_token() {
    $config = app_config();

    if (empty($config['google']['owner_refresh_token'])) {
        echo "<p style='color:red'><strong>Config Error:</strong> 'owner_refresh_token' is missing or empty in config.php</p>";
        return null;
    }

    $params = [
        'client_id' => $config['google']['client_id'],
        'client_secret' => $config['google']['client_secret'],
        'refresh_token' => $config['google']['owner_refresh_token'],
        'grant_type' => 'refresh_token'
    ];

    $ch = curl_init('https://oauth2.googleapis.com/token');
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    $response = curl_exec($ch);
    curl_close($ch);

    $data = json_decode($response, true);
    return $data['access_token'] ?? null;
}

function google_check_membership($userChannelId) {
    $ownerToken = google_get_owner_access_token();
    if (!$ownerToken) {
        // Silently fail if no owner token is configured (CSV-only mode)
        return null;
    }

    $url = 'https://www.googleapis.com/youtube/v3/members?part=snippet&filterByMemberChannelId=' . $userChannelId;
    
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Authorization: Bearer ' . $ownerToken]);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    $response = curl_exec($ch);
    curl_close($ch);

    error_log("Google Auth Debug - Checking membership for $userChannelId. Response: " . $response);

    $data = json_decode($response, true);
    
    // If items is not empty, they are a member
    if (!empty($data['items'])) {
        // Return the highest tier found (usually just one)
        // The structure is items[0].snippet.membershipsDetails.highestAccessibleLevelDisplayName
        return $data['items'][0]['snippet']['membershipsDetails']['highestAccessibleLevelDisplayName'] ?? 'Member';
    }
    
    return null;
}
