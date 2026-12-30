<?php
/**
 * Plugin Name:       Licensing Demo
 * Description:       Test fixture for tangible/wp-licensing. Bundles the packages the way a real paid plugin does.
 * Version:           1.0.0
 * Requires at least: 6.7
 * Requires PHP:      8.2
 * Author:            Tangible
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       licensing-demo
 * Update URI:        https://tangible.one/plugins/licensing-demo
 */

defined( 'ABSPATH' ) || exit;

// The Jetpack autoloader: across every plugin on the site, the newest tagged copy of a package wins.
require_once __DIR__ . '/vendor/autoload_packages.php';

// Packages keep their own text domain; this plugin's language pack translates them.
\Tangible\PackageTranslations\PackageTranslations::register( __DIR__ . '/jetpack_vendor/i18n-map.php' );

// The plugin describes itself once, and hands that to each package it uses.
$licensing_demo = new \Tangible\Foundation\Plugin(
	slug: 'licensing-demo',
	title: 'Licensing Demo',
	version: '1.0.0',
	file: __FILE__,
);

$licensing_demo_license = \Tangible\Licensing\Licensing::register(
	$licensing_demo,
	array(
		// A test product on tangible.one's staging server.
		'product'      => 'updater-test',
		'license_page' => admin_url( 'options-general.php?page=licensing-demo&tab=license' ),
	)
);

\Tangible\Onboarder\Onboarder::register(
	$licensing_demo,
	array(
		'exit_url' => admin_url( 'options-general.php?page=licensing-demo&tab=license' ),
		'welcome'  => array(
			'headline' => 'Licensed,',
			'accent'   => 'in one step.',
			'bullets'  => array( 'One key', 'One activation', 'Normal WordPress updates' ),
		),
	)
);

// A settings screen that wraps its content in its own form, as most do.
add_action(
	'admin_menu',
	function () use ( $licensing_demo_license ) {
		add_options_page(
			'Licensing Demo',
			'Licensing Demo',
			'manage_options',
			'licensing-demo',
			function () use ( $licensing_demo_license ) {
				echo '<div class="wrap"><h1>Licensing Demo</h1><form method="post" action="options.php">';
				$licensing_demo_license->printForm();
				echo '</form></div>';
			}
		);
	}
);
