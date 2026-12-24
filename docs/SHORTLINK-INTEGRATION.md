# Shortlink Integration

Dispenser creates public short URLs on `polarity.me` for links managed in `/admin/`.

After the Uberspace migration, `polarity.me` and `polarity.productions` run in separate Uberspace accounts. The blog MySQL database is local to the `polarity` account, so Dispenser must not connect directly to it from the `poliprod` account.

## Production Mode

Use API mode:

```php
'shortener' => [
  'enabled' => true,
  'mode' => 'api',
  'base_url' => 'https://polarity.me/go.php?c=',
  'api_url' => 'https://polarity.me/shortlink-api.php',
  'api_token' => 'same-secret-as-blog-SHORTLINK_API_TOKEN',
],
```

The token must match `SHORTLINK_API_TOKEN` in the blog runtime config. Do not commit it.

The blog remains the source of truth for:

- `shortlinks`
- `shortlink_clicks`
- redirect/download behavior in `go.php`
- click analytics

Dispenser stores only the returned `shortlink_id`, `short_code`, and `short_url` on its local `links` rows.

## Legacy Local DB Mode

DB mode still exists for local or same-server setups:

```php
'shortener' => [
  'enabled' => true,
  'mode' => 'db',
  'base_url' => 'https://polarity.me/go.php?c=',
  'db' => [
    'host' => '127.0.0.1',
    'port' => 3306,
    'database' => 'polarity_blog',
    'user' => 'root',
    'password' => '',
  ],
],
```

Do not use DB mode between separate Uberspace accounts.

## Admin Behavior

The admin panel keeps using the same helper functions:

- `create_shortlink`
- `update_shortlink`
- `find_shortlink_by_id`
- `find_shortlink_by_short_code`
- `find_shortlink_by_target_url`
- `delete_shortlink`

Those helpers route to API mode or DB mode based on config. API failures are surfaced as admin save errors.
