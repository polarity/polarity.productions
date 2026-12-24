<?php
// Copy to config.php and fill in secrets
return [
  // Enable to show detailed errors on callback
  'debug' => false,
  'db' => [
    'host' => '127.0.0.1',
    'port' => 3306,
    'database' => 'bandcamp_dispenser',
    'user' => 'root',
    'password' => ''
  ],
  'shortener' => [
    'enabled' => false,
    'mode' => 'api', // api for cross-account Uberspace, db for legacy same-server/local access
    'base_url' => 'https://polarity.me/go.php?c=',
    'api_url' => 'https://polarity.me/shortlink-api.php',
    'api_token' => '',
    'db' => [
      'host' => '127.0.0.1',
      'port' => 3306,
      'database' => 'polarity_blog',
      'user' => 'root',
      'password' => ''
    ]
  ],
  'blog' => [
    'base_url' => 'https://polarity.me',
    'post_sources' => [
      [
        'path' => '/Users/polarity/Documents/GitHub/polarity-blog/src/posts/polarity-music',
        'url_path' => '/posts/polarity-music'
      ],
      [
        'path' => '/Users/polarity/Documents/GitHub/polarity-blog/src/posts/music-videos',
        'url_path' => '/posts/music-videos'
      ]
    ]
  ],
  // Generate a long random string
  'app_secret' => 'CHANGE_ME_LONG_RANDOM',
  // OAuth - create a Patreon OAuth client
  'patreon' => [
    'client_id' => 'PATREON_CLIENT_ID',
    'client_secret' => 'PATREON_CLIENT_SECRET',
    'redirect_uri' => 'http://localhost:8080/callback.php',
    'required_tier' => 'Gold' // the minimum tier name to be eligible
  ],
  // OAuth - create a Google Cloud Project with YouTube Data API v3
  'google' => [
    'client_id' => 'GOOGLE_CLIENT_ID',
    'client_secret' => 'GOOGLE_CLIENT_SECRET',
    'redirect_uri' => 'http://localhost:8080/callback_google.php',
    'channel_id' => 'YOUR_YOUTUBE_CHANNEL_ID', // The channel ID of the creator
  ],
  // Admin basic auth for CSV upload
  'admin' => [
    'username' => 'admin',
    'password' => 'adminpass'
  ]
];
