# Bandcamp Code Dispenser - Copilot Instructions

## Project Overview
This is a vanilla PHP application that uses Patreon OAuth to provide tiered access to Bandcamp codes and other downloadable content. It's built without any frameworks or a Composer dependency manager.

## Architecture & Data Flow
The application is self-contained under `dispenser`, with `dispenser/lib` holding the application logic.

1.  **Authentication Flow**:
    - Unauthenticated users are directed to `dispenser/login.php`, which initiates the Patreon OAuth2 flow.
    - After Patreon authorization, the user is redirected to `dispenser/callback.php`.
    - `callback.php` exchanges the auth code for an access token, fetches the user's profile and tier using functions from `dispenser/lib/src/auth.php`, and stores the user in the `users` table via `dispenser/lib/src/db.php`.
    - The user's session is created, and they are redirected to the main content pages.

2.  **Content Access**:
    - `dispenser/index.php` displays general downloadable links.
    - `dispenser/bandcamp-codes.php` handles the claiming of Bandcamp codes for specific releases.
    - Access to content is controlled by a tier hierarchy defined in the PHP files (e.g., `index.php`). This is a critical business logic point.

## Key Files & Directories
- `dispenser/`: The web root for the application.
- `dispenser/lib/src/auth.php`: Manages all Patreon OAuth logic, session handling, and API communication.
- `dispenser/lib/src/db.php`: Contains all database interaction logic, using PDO for queries. It includes functions for creating users, claiming codes, and fetching content.
- `dispenser/lib/db/schema.sql`: The single source of truth for the database schema. The application automatically creates tables on first run using `ensure_schema()`.
- `dispenser/admin/index.php`: A unified, basic-auth-protected admin panel for managing releases, codes (via CSV upload), and links.
- `dispenser/lib/src/config.sample.php`: The template for the application's configuration. The actual configuration is in `dispenser/lib/src/config.php` (which is git-ignored).

## Developer Workflow
- **Running the application**: Use the PHP built-in web server. The command is in `README.md`:
  ```bash
  php -S localhost:8000 -t dispenser
  ```
- **Debugging**: Set `'debug' => true` in `dispenser/lib/src/config.php` to enable detailed error messages, particularly for OAuth issues.
- **Environment Check**: The `dispenser/diag.php` script can be used to diagnose issues with PHP extensions (`curl`, `openssl`, `pdo_mysql`) and connectivity to Patreon.

## Project-Specific Patterns
- **No Composer**: This is a vanilla PHP project. Do not suggest adding or using Composer packages.
- **Tier Hierarchy**: Access control is based on a hardcoded numeric tier hierarchy. When adding or checking content access, refer to the existing implementation, like in `dispenser/index.php`, to see how tier levels are compared.
  ```php
  $tier_hierarchy = ['free' => 0, 'basic support' => 1, 'Polarity Squad' => 3, 'premium' => 4, 'gold' => 5];
  $is_unlocked = (isset($tier_hierarchy[$user_tier]) && ...);
  ```
- **Database Management**: The schema is managed entirely by `dispenser/lib/db/schema.sql`. To make schema changes, edit this file. The application will apply it. All database functions are located in `dispenser/lib/src/db.php` and use prepared statements.
- **Admin Area**: The admin panel at `dispenser/admin/index.php` is protected by HTTP Basic Authentication, configured in `dispenser/lib/src/config.php`. It's the central place for all content management.
