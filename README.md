# wp-licensing

`tangible/wp-licensing` connects a paid WordPress plugin to tangible.one: it keeps the customer's license, activates the site, and installs updates. It replaces [`tangible/updater`](https://github.com/TangibleInc/updater) for plugins that have left `tangible/framework`.

**Status: first version, in review. There's no release yet, and no plugin ships it.** The reasons behind it are in [docs/design.md](docs/design.md).

Only for plugins that tangible.one serves. A plugin on wordpress.org must never include it: the directory forbids plugins that take updates from elsewhere, and Plugin Check rejects them.

This repo is private for now. No license keys or customer data go in it; tests use made-up ones.

## What a plugin writes

One line in its header:

```
Update URI: https://tangible.one/plugins/example-plugin
```

WordPress needs it to leave the plugin's updates to this package. It is only a name, never visited, so any host works.

And, when its main file loads:

```php
$plugin = new \Tangible\Foundation\Plugin(
    slug: 'example-plugin',
    title: 'Example Plugin',
    version: '1.2.0',
    file: __FILE__,
);
$licensing = \Tangible\Licensing\Licensing::register($plugin, [
    'license_page' => admin_url('options-general.php?page=example-plugin&tab=license'),
    'old_settings' => 'example_plugin_settings', // only if it used tangible/updater
]);
```

Then, wherever its license settings go:

```php
$licensing->printForm();
```

The form works inside a settings page's own form.

## What the plugin gets

- **Updates** on the Plugins screen, through automatic updates and WP-CLI. A new download link is asked for at the moment of updating, because links expire.
- **The key on the first page of setup,** if it uses `tangible/wp-onboarder`. `'setup' => false` leaves it out.
- **One notice** when the key is missing or no longer valid.
- **Its identity** for tangible.one: `$licensing` implements foundation's `Identity`.

`$licensing->status()` says how the license stands. It is for display: don't switch features off because of it. When tangible.one can't be reached the last known status stays.

## Development

Needs PHP 8.2+, Composer and a MySQL or MariaDB server with an empty database, `wp_licensing_test` by default. Every table in it is dropped on each run.

```sh
composer install
WP_TESTS_DB_HOST=127.0.0.1 WP_TESTS_DB_USER=root WP_TESTS_DB_PASSWORD= composer test
composer check      # structural rules for what ships
composer cs-check   # composer cs-fix to apply
composer phan
```

`tests/fixtures/licensing-demo` is a plugin that bundles the package the way a real one does. Run `composer update` in it and copy it to a site. With `define('TANGIBLE_CLOUD_API', 'https://api.staging.tangible.one');` in `wp-config.php` it uses a test product on staging.

## License

GPL-2.0-or-later.
