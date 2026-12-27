# What this package owns

The WP Toolkit integration: the inventory of WordPress installations and one-click WordPress login links.

- `Schema::create('wptoolkit_active_plugin_counts'`: its own table `wptoolkit_active_plugin_counts`.
- `wptoolkit_execution_mode`: the setting that says how commands reach a server.
- `class WpToolkitService`: the one place WP Toolkit is run.

## How to call it

- Call `hexa_package_wptoolkit\Services\WpToolkitService`: lists sites, makes login links and runs WordPress commands on them.
- Call `hexa_package_wptoolkit\Contracts\AccountAccessPolicy`: implement it to let people other than administrators in.
- Call `hexa_package_wptoolkit\Contracts\SiteCatalog`: implement it to show the app's own saved sites.
