# laravel-hexa-package-wptoolkit

Finds every WordPress site on our hosting servers through WP Toolkit, makes login links to them, and runs WordPress's own commands on them. It adds the servers' side only: which site to change, and whether it may, is decided by the caller.

## Identity

- Kind: Laravel package
- Package slug: `wptoolkit`
- Composer name: `hexawebsystems/laravel-hexa-package-wptoolkit`
- PHP namespace: `hexa_package_wptoolkit`
- Version: `3.3.31`
- Installed on: Billing, Code, Publish

## Required packages and tools

- PHP `^8.2`.
- `hexawebsystems/laravel-hexa-package-whm`, any version: the servers, the hosting accounts and the connection to them.
- `hexawebsystems/laravel-hexa-package-browser-worker`, any version: signs a browser session in to a WordPress site again.
- `hexawebsystems/laravel-hexa-core` `^11.5.28`: settings, encrypted credentials, guarded web requests (`SafeOutboundHttpClient`), scheduled jobs, email, sign-in checks, page scripts, documentation page and the package list.
- `phpseclib/phpseclib` `^3.0`: the connection to a server.
- WP Toolkit and WP-CLI on the hosting servers.

## Features

### Finding sites

`WpToolkitService`, in `src/Services/WpToolkitService.php`, is the entry point; its parts are in `src/Services/Concerns`. `getAllInstalls($server)` and `getInstallsForAccount($server, $username)` list the WordPress sites with their owning accounts. `registerUnlistedSites()` adds sites WP Toolkit never listed, such as those on added and sub domains.

### Login links

`generateWordPressLoginUrlForInstall()` makes a login link as the saved WP Toolkit administrator, or else the administrator with the lowest user ID. A user asked for by name must be an administrator. The answer names the account in `wp_user`. A link works once. `generateCpanelLoginUrl()` and `generateWhmResellerLoginUrl()` ask WHM for its own links.

The package setting `wptoolkit.login_ttl_seconds` controls both the temporary WordPress login file’s expiry and `links.wordpress.expires_in` in the JSON response. The default is 43,200 seconds (12 hours). To change it for new links, set `WPTOOLKIT_LOGIN_TTL_SECONDS` to a positive number of seconds and refresh Laravel’s configuration cache if enabled. The file deletes itself on use or when WordPress next loads after expiry.

The WHM package sets the lifetime of cPanel and WHM links. Changing the WordPress link lifetime does not change those links or any signed-in session.

### Commands on a site

Reads and writes posts, media, categories and tags, checks and installs plugins, installs, copies, registers and removes WordPress, resets a password, and updates a plugin from GitHub. Status and output go back to the caller, which keeps its own permission checks.

`wpCliRaw()` runs a command as the site's owner with the site's plugins loaded, including the commands a plugin adds (`help hws`). Call a plugin's command directly with it; do not nest `WP_CLI::runcommand` in eval, which can need `proc_open`. A longer time limit is put back after each call.

### On this server or another

On a same-host application, the existing noninteractive privilege bridge executes local Toolkit commands when available. Runtime probes use that same context, so root-only vendor launchers do not force an unnecessary SSH fallback. Native commands reuse the installation-owner and CLI-PHP resolver, verifying the local application PHP installation before shell PATH and caching only commands with an explicit CLI interpreter; failed author commands are never cached as empty success. No vendor permissions or stored SSH credentials are changed; an unavailable bridge or failed probe remains a failure.

Toolkit versions may return fullPath or a home-relative path from --info. Native evaluation uses fullPath when supplied; otherwise it resolves the exact installation ID through the existing full-inventory parser, which returns the absolute installation path. A relative /public_html value is never treated as a global filesystem root. Unknown IDs fail rather than borrowing another installation's path.

### Signing in to sites WP Toolkit does not manage

`bindExternalSiteAuthentication()`, `externalAuthenticationDisposition()` and `authenticateExternalSite()` keep a site's login encrypted and sign an automation browser in again, once for each time an agent holds the browser.

### Nightly count of active plugins

Code runs `wptoolkit:check-active-plugin-counts` through Cron Manager at 03:00 EST. Each app turns it on or off on the settings page. Main file: `src/Services/ActivePluginCountSchedule.php`. The command inventories every active WHM server and reads each WP Toolkit installation’s stored `active_plugins` option before WordPress loads. It saves successful counts in `wptoolkit_active_plugin_counts` for today and the previous seven days.

The command compares today’s count with the most recent successful count from the previous seven days. A drop of at least five plugins or more than half the earlier count sends one digest through the configured system email route. Invalid or unreadable counts appear as command errors and are excluded from comparisons. Each installation can alert once per observation date. The first successful read establishes a baseline.

Run a sweep from Code with `hexa-run code -- php artisan wptoolkit:check-active-plugin-counts`. For a focused read, add `--server=<WHM server ID> --installation=<WP Toolkit installation ID>`.

## How it is used

Every route needs a signed-in user whose role allows that route name (`web`, `auth`, `locked`, `system_lock`, `two_factor`, `role`).

| Route | Name | What it does |
| --- | --- | --- |
| `GET /raw-wp-toolkit` | `wptoolkit.raw` | A page to try every call |
| `GET /wp-toolkit` | `wptoolkit.index` | The dashboard and settings |
| `POST /wp-toolkit/cpanel-login` | `wptoolkit.cpanel-login` | Makes a cPanel login link |
| `POST /wp-toolkit/diagnostics/server` | `wptoolkit.diagnostics.server` | Checks how commands run on a server |
| `POST /wp-toolkit/diagnostics/site-test` | `wptoolkit.diagnostics.site-test` | Runs a test command on a site |
| `POST /wp-toolkit/get-all-installs` | `wptoolkit.get-all-installs` | Every site of a server |
| `POST /wp-toolkit/get-credentials` | `wptoolkit.get-credentials` | A site's users and login address |
| `POST /wp-toolkit/get-installs` | `wptoolkit.get-installs` | The sites of one account |
| `POST /wp-toolkit/media-selector` | `wptoolkit.media-selector` | Searches a site's media |
| `POST /wp-toolkit/reset-password` | `wptoolkit.reset-password` | Sets a new password for a WordPress user |
| `POST /wp-toolkit/settings` | `wptoolkit.settings.save` | Saves the settings |
| `POST /wp-toolkit/test-login` | `wptoolkit.test-login` | Tests a WordPress password |
| `POST /wp-toolkit/whm-reseller-login` | `wptoolkit.whm-reseller-login` | Makes a WHM login link for a reseller |
| `POST /wp-toolkit/wp-login` | `wptoolkit.wp-login` | Makes a WordPress login link |

Commands:

- `wptoolkit:login <domain> [--system=wordpress|cpanel|both|whm] [--redirect=<address or path>] [--wp-user=] [--reseller=] [--binding=<JSON>]`: login links as JSON. `links.wordpress.url` signs in and opens the page in one step, and `target` names that page. A full address must be on the same site; a path from the root is a page of the site or its admin; a bare path is under the admin. Adding `&redirect_to=<address>` to the link when opening it wins over the built-in page; WordPress allows only the same site and falls back to the built-in page, then the dashboard.
- `wptoolkit:media-scan <domain> [--search=*] [--mime=image] [--limit=100] [--server=] [--json]`: searches a site's media library, reading only.
- `wptoolkit:register-unlisted [--domain=] [--server=] [--if-due]`: adds sites WP Toolkit does not list. The app's schedule runs it every day with `--if-due`, which does the full work at most once every 14 days.
- `wptoolkit:check-active-plugin-counts [--server=] [--installation=]`: the nightly count above.

## Settings

Changed on the dashboard, `/wp-toolkit`:

- `wptoolkit_execution_mode`: `auto`, `ssh` or `local`; how commands reach a server.
- `wptoolkit_local_hosts`: the addresses that are this server itself.
- `wptoolkit_local_binary_path`, `wptoolkit_remote_binary_path`: where WP Toolkit is, when it is not found by itself.
- `wptoolkit_probe_timeout`: how long a check may take.
- `wptoolkit_active_plugin_monitor_enabled`: whether this app runs the nightly count of active plugins. Default: off. Turn it on in one app only. The alert goes to Core's `system_email_recipients`.

`config/wptoolkit.php` holds `version`, `login_ttl_seconds`, `clone_timeout` (900 seconds: the longest a copy of a site may take), and the defaults of the settings above:

- `ssh`: `WPTOOLKIT_SSH_TIMEOUT` (120) and `WPTOOLKIT_SSH_PORT` (22).
- `execution`: `WPTOOLKIT_EXECUTION_MODE`, `WPTOOLKIT_LOCAL_HOSTS`, `WPTOOLKIT_FORCE_LOCAL_IN_PRODUCTION` and `WPTOOLKIT_REQUIRE_PRIVILEGE_BRIDGE`.
- `cli`: the paths of WP Toolkit and WP-CLI: `WPTOOLKIT_BINARY_PATH`, `WPTOOLKIT_LOCAL_BINARY_PATH`, `WPTOOLKIT_REMOTE_BINARY_PATH`, `WPTOOLKIT_LOCAL_WP_BINARY_PATH`, and the places searched, under the same names with `_CANDIDATES`.
- `diagnostics`: `WPTOOLKIT_PROBE_TIMEOUT` (8).

## Stored data

- `wptoolkit_active_plugin_counts`: one row per site and day, with its number of active plugins and when an alert was sent. The migration is in `database/migrations/`.

Found sites, paths and commands are in the app's cache.

## Extension points

Two contracts an app can fill:

- `AccountAccessPolicy`: `canAccess($user, $accountId)`; without it only administrators may use the pages.
- `SiteCatalog`: `sites()` and `findOrFail($id)`, the app's own saved sites for the dashboard.

## What it calls

- The hosting servers, by SSH or on this server itself, and through them WP Toolkit and WP-CLI.
- `WhmService`, `WhmServer` and `HostingAccount` of WHM; `BrowserWorkerBridgeContract` of Browser Worker.
- Hexa Core: `Setting`, `ActivityLog`, `CredentialService`, `SafeOutboundHttpClient`, `EmailService`, `CronManagerService`, `GenericService`, `PackageAssetRegistry`, `PackageRegistryService` and `DocumentationService`.

## Code layout

- `src/Services`: the entry point, one file per job in `src/Services/Concerns`, and the plugin count.
- `src/Support`: running a command here, choosing a site, and what is remembered.
- `src/Console/Commands`, `src/Http/Controllers`: commands and pages.
- `src/Contracts`: what an app can fill.
- `resources/js`, `resources/views`: the pages and their scripts.
- `BUGLOG.md`: the bug log.

## Tests

Covered: installation paths, remembered commands, login links and their page, the plugin count, running on this server, and signing in to unmanaged sites. No site is changed and no email is sent.

Run from the application root: `php scripts/test-packages.php --package=laravel-hexa-package-wptoolkit`
