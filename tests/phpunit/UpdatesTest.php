<?php

use Tangible\Licensing\Licensing;
use Tangible\Licensing\Status;

/** Everything here goes through WordPress's own update check. */
class UpdatesTest extends LicensingTestCase {
	private const LINK = 'https://api.tangible.one/api/v1/downloads/first';

	public function set_up(): void {
		parent::set_up();
		$this->answers['updates/check'] = [
			'update'       => true,
			'version'      => '1.1.0',
			'download_url' => self::LINK,
			'release'      => [ 'published_at' => '2026-12-01T00:00:00Z', 'changelog' => '<h4>1.1.0</h4><script>x</script>' ],
		];
	}

	private function check_for_updates(): object {
		wp_cache_delete( 'plugins', 'plugins' );
		delete_site_transient( 'update_plugins' );
		// wordpress.org is asked first, about everything else.
		$this->answers['https://api.wordpress.org/plugins/update-check/1.1/'] = [ 'plugins' => [], 'no_update' => [], 'translations' => [] ];
		wp_update_plugins();
		return get_site_transient( 'update_plugins' );
	}

	private function blocked( string $reason ): array {
		return [ 'download_url' => null, 'download_allowed' => false, 'download_blocked_reason' => $reason ] + $this->answers['updates/check'];
	}

	private function explanation( Licensing $licensing, object $update ): string {
		ob_start();
		do_action( 'in_plugin_update_message-' . $licensing->plugin->basename(), [], $update );
		return ob_get_clean();
	}

	public function test_wordpress_offers_the_update() {
		$licensing = $this->licensed();
		$update    = $this->check_for_updates()->response[ $licensing->plugin->basename() ];
		$this->assertSame( '1.1.0', $update->new_version );
		$this->assertSame( self::LINK, $update->package );
		$sent = end( $this->requests );
		$this->assertSame( '1.0.0', $sent['body']['current_version'] );
		$this->assertSame( PHP_VERSION, $sent['body']['requirements']['php_version'] );
	}

	public function test_no_update_is_reported_as_such() {
		$licensing = $this->licensed();
		$this->answers['updates/check'] = [ 'update' => false ];
		$found = $this->check_for_updates();
		$this->assertArrayNotHasKey( $licensing->plugin->basename(), $found->response );
		$this->assertArrayHasKey( $licensing->plugin->basename(), $found->no_update );
	}

	public function test_an_outage_offers_nothing_and_changes_nothing() {
		$licensing = $this->licensed();
		$this->outage();
		$this->assertArrayNotHasKey( $licensing->plugin->basename(), $this->check_for_updates()->response );
		$this->assertSame( Status::Active, $licensing->status() );
	}

	public function test_a_blocked_download_shows_the_version_and_why() {
		$licensing = $this->licensed( [ 'license_page' => 'https://example.org/license' ] );
		$this->answers['updates/check'] = $this->blocked( 'license_expired' );
		$update = $this->check_for_updates()->response[ $licensing->plugin->basename() ];
		$this->assertSame( '', $update->package );
		$this->assertSame( Status::Expired, $licensing->status() );
		$this->assertStringContainsString( 'Your license has expired.', $this->explanation( $licensing, $update ) );
		$this->assertStringContainsString( 'https://example.org/license', $this->explanation( $licensing, $update ) );
	}

	public function test_without_a_key_the_update_says_a_key_is_missing() {
		$licensing = $this->register();
		$this->answers['updates/check'] = $this->blocked( 'license_invalid' );
		$update = $this->check_for_updates()->response[ $licensing->plugin->basename() ];
		$this->assertStringContainsString( 'No license key has been entered.', $this->explanation( $licensing, $update ) );
		$this->assertSame( Status::None, $licensing->status() );
		$this->assertNull( end( $this->requests )['key'] );
	}

	public function test_a_site_removed_on_tangible_one_is_noticed() {
		$licensing = $this->licensed();
		$this->answers['updates/check'] = $this->blocked( 'activation_required' );
		$this->check_for_updates();
		$this->assertSame( Status::Deactivated, $licensing->status() );
	}

	public function test_clicking_update_downloads_from_a_fresh_link() {
		$licensing = $this->licensed();
		$this->answers['updates/check']['download_url'] = 'https://api.tangible.one/api/v1/downloads/second';
		$extra   = [ 'plugin' => $licensing->plugin->basename() ];
		$options = apply_filters( 'upgrader_package_options', [ 'package' => self::LINK, 'hook_extra' => $extra ] );
		$this->assertSame( 'https://api.tangible.one/api/v1/downloads/second', $options['package'] );
		$this->assertFalse( apply_filters( 'upgrader_pre_download', false, $options['package'], null, $extra ) );
	}

	public function test_a_license_that_ran_out_since_the_check_stops_the_download_and_says_why() {
		$licensing = $this->licensed();
		$this->answers['updates/check'] = $this->blocked( 'license_expired' );
		$extra = [ 'plugin' => $licensing->plugin->basename() ];
		apply_filters( 'upgrader_package_options', [ 'package' => self::LINK, 'hook_extra' => $extra ] );
		$reply = apply_filters( 'upgrader_pre_download', false, self::LINK, null, $extra );
		$this->assertWPError( $reply );
		$this->assertSame( 'Your license has expired.', $reply->get_error_message() );
	}

	public function test_an_outage_at_that_moment_keeps_the_link_wordpress_has() {
		$licensing = $this->licensed();
		$this->outage();
		$extra   = [ 'plugin' => $licensing->plugin->basename() ];
		$options = apply_filters( 'upgrader_package_options', [ 'package' => self::LINK, 'hook_extra' => $extra ] );
		$this->assertSame( self::LINK, $options['package'] );
		$this->assertFalse( apply_filters( 'upgrader_pre_download', false, self::LINK, null, $extra ) );
	}

	public function test_another_plugins_update_is_left_alone() {
		$this->licensed();
		$options = [ 'package' => 'https://example.org/other.zip', 'hook_extra' => [ 'plugin' => 'other/other.php' ] ];
		$this->assertSame( $options, apply_filters( 'upgrader_package_options', $options ) );
		$this->assertSame( [], $this->requests );
	}

	public function test_view_details_is_ours_and_never_wordpress_orgs() {
		$licensing = $this->licensed();
		$this->check_for_updates();
		$this->requests = [];
		require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		$details = plugins_api( 'plugin_information', [ 'slug' => $licensing->plugin->slug ] );
		$this->assertSame( '1.1.0', $details->version );
		$this->assertStringContainsString( '<h4>1.1.0</h4>', $details->sections['changelog'] );
		$this->assertStringNotContainsString( '<script>', $details->sections['changelog'] );
		delete_site_transient( 'update_plugins' );
		$this->assertSame( '1.0.0', plugins_api( 'plugin_information', [ 'slug' => $licensing->plugin->slug ] )->version );
		$this->assertSame( [], $this->requests );
	}

	public function test_the_license_is_checked_again_after_a_day() {
		$licensing = $this->licensed();
		$this->check_for_updates();
		$this->assertNotContains( 'licenses/validate', $this->paths() );
		$record = get_site_option( 'tangible_license__' . $licensing->plugin->slug );
		update_site_option( 'tangible_license__' . $licensing->plugin->slug, [ 'checked_at' => time() - DAY_IN_SECONDS - 1 ] + $record );
		$this->requests = [];
		$this->check_for_updates();
		$this->assertContains( 'licenses/validate', $this->paths() );
	}

	public function test_a_plugin_without_an_update_uri_is_told() {
		$this->setExpectedIncorrectUsage( 'Tangible\Licensing\Updates::join' );
		Licensing::register( $this->plugin( 'Text Domain: demo' ) );
		$this->check_for_updates();
	}
}
