# WP Toolkit integration

## Features

- Use `wptoolkit:login <domain> --redirect=<full URL or path>` for one combined login-and-destination link in `links.wordpress.url`, with the resolved `target`. Full URLs must be on the same site. Root-relative paths target the front end or admin; bare paths retain legacy admin-relative behavior. Append `&redirect_to=<URL-encoded URL or path>` at click time to override the baked destination. WordPress validates it and restricts it to the same site, falling back to the baked target and then the dashboard. WordPress links are single-use and expire after 12 hours by default.

- Recovers eligible external WordPress automation profiles using the existing protected credential binding, with one protected re-login attempt per agent lease.
- Reuses protected WHM connections to inventory WordPress installations and their owning accounts.
- Generates one-click WordPress login links as the saved Toolkit administrator, falling back to the administrator with the lowest user ID. Explicitly requested users must be administrators. Successful results identify the selected account in `wp_user`.
- Provides WP-CLI reads and writes, plugin/theme operations, media and taxonomy operations, backups and exact-site login generation.
- Resolves native plugin-loaded WP-CLI commands under the installation owner and preserves a CLI PHP interpreter.
- Caches installation and native command metadata through the existing persistent state owner.
- Returns execution status and output to the shared WordPress package; callers retain their own action authorization and mutation checks.

## Login link lifetime

The package setting `wptoolkit.login_ttl_seconds` controls both the temporary WordPress login file’s expiry and `links.wordpress.expires_in` in the JSON response. The default is 43,200 seconds (12 hours). To change it for new links, set `WPTOOLKIT_LOGIN_TTL_SECONDS` to a positive number of seconds and refresh Laravel’s configuration cache if enabled. The file deletes itself on use or when WordPress next loads after expiry.

The WHM package sets the lifetime of cPanel and WHM links. Changing the WordPress link lifetime does not change those links or any signed-in session.

## Nightly active-plugin count check

Code runs `wptoolkit:check-active-plugin-counts` through Cron Manager at 03:00 EST. Scheduling is opt-in per consuming app through the `wptoolkit_active_plugin_monitor_enabled` Core setting. The command inventories every active WHM server and reads each WP Toolkit installation’s stored `active_plugins` option before WordPress loads. It saves successful counts in `wptoolkit_active_plugin_counts` for today and the previous seven days.

The command compares today’s count with the most recent successful count from the previous seven days. A drop of at least five plugins or more than half the earlier count sends one digest through the configured system email route. Invalid or unreadable counts appear as command errors and are excluded from comparisons. Each installation can alert once per observation date. The first successful read establishes a baseline.

Run a sweep from Code with `hexa-run code -- php artisan wptoolkit:check-active-plugin-counts`. For a focused read, add `--server=<WHM server ID> --installation=<WP Toolkit installation ID>`.

## Local execution

On a same-host application, the existing noninteractive privilege bridge executes local Toolkit commands when available. Runtime probes use that same context, so root-only vendor launchers do not force an unnecessary SSH fallback. Native commands reuse the installation-owner and CLI-PHP resolver, verifying the local application PHP installation before shell PATH and caching only commands with an explicit CLI interpreter; failed author commands are never cached as empty success. No vendor permissions or stored SSH credentials are changed; an unavailable bridge or failed probe remains a failure.

## Native installation paths

Toolkit versions may return fullPath or a home-relative path from --info. Native evaluation uses fullPath when supplied; otherwise it resolves the exact installation ID through the existing full-inventory parser, which returns the absolute installation path. A relative /public_html value is never treated as a global filesystem root. Unknown IDs fail rather than borrowing another installation's path.

## Tests

The focused NativeInstallPathTest and NativeWpCliCacheTest run through the consuming Laravel app's PHPUnit runner. They use fixtures and issue no site writes or emails.

### Native plugin commands

`wpCliRaw` uses the installation owner's native WP-CLI bootstrap, including plugin command registration for `help hws`. Invoke plugin commands directly through this method instead of nesting `WP_CLI::runcommand` in eval (which can require unavailable proc_open). Timeout overrides are restored after each call.
