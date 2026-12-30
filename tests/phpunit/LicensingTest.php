<?php

use Tangible\Foundation\Identity;
use Tangible\Foundation\Plugin;
use Tangible\Licensing\Licensing;
use Tangible\Licensing\Status;

class LicensingTest extends LicensingTestCase {
	public function test_registering_again_gives_the_same_license_and_another_plugin_is_refused() {
		$plugin    = $this->plugin();
		$licensing = Licensing::register( $plugin );
		$this->assertSame( $licensing, Licensing::register( $plugin ) );
		$this->expectException( LogicException::class );
		Licensing::register( new Plugin( slug: $plugin->slug, title: 'Other', version: '1', file: '/other.php' ) );
	}

	public function test_a_misspelt_argument_is_refused() {
		$this->expectException( InvalidArgumentException::class );
		$this->register( [ 'licence_page' => 'x' ] );
	}

	public function test_registering_contacts_nobody() {
		$this->register();
		$this->assertSame( [], $this->requests );
	}

	public function test_it_is_the_plugins_identity() {
		$licensing = $this->register();
		$this->assertInstanceOf( Identity::class, $licensing );
		$this->assertNull( $licensing->credential() );
		$licensing->enterKey( self::KEY );
		$this->assertSame( self::KEY, $licensing->credential() );
	}

	public function test_a_good_key_activates_the_site() {
		$licensing = $this->register();
		$this->assertTrue( $licensing->enterKey( '  ' . self::KEY . ' ' ) );
		$this->assertSame( Status::Active, $licensing->status() );
		$this->assertSame( strtotime( '2030-01-02' ), $licensing->expires() );
		$this->assertSame( 'ABCD', $licensing->keyEnding() );
		$first = $this->requests[0];
		$this->assertSame( 'activate', $first['body']['action'] );
		$this->assertSame( $licensing->plugin->slug, $first['body']['asset']['slug'] );
		$this->assertSame( home_url(), $first['body']['site_url'] );
		$this->assertCount( 1, array_unique( array_map( fn( $r ) => $r['body']['install_id'], $this->requests ) ) );
	}

	public function test_the_key_is_only_ever_sent_in_a_header() {
		$this->register()->enterKey( self::KEY );
		foreach ( $this->requests as $request ) {
			$this->assertSame( self::KEY, $request['key'] );
			$this->assertStringNotContainsString( self::KEY, $request['url'] . $request['args']['body'] );
			$this->assertSame( 0, $request['args']['redirection'] );
		}
	}

	/** @dataProvider refusals */
	public function test_a_key_that_is_turned_down_is_not_saved( string $code, Status $status ) {
		$this->answers['activations'] = $this->refusal( $code );
		$licensing = $this->register();
		$error     = $licensing->enterKey( self::KEY );
		$this->assertWPError( $error );
		$this->assertSame( $status->value, $error->get_error_code() );
		$this->assertNull( $licensing->credential() );
	}

	public function refusals(): array {
		return [
			[ 'LICENSE_INVALID', Status::Invalid ],
			[ 'LICENSE_EXPIRED', Status::Expired ],
			[ 'LICENSE_REVOKED', Status::Revoked ],
			[ 'NO_ENTITLEMENT', Status::WrongProduct ],
			[ 'NO_ACTIVATIONS_LEFT', Status::NoActivationsLeft ],
			[ 'CONNECTION_REJECTED', Status::SiteRefused ],
		];
	}

	public function test_a_bad_key_does_not_replace_a_working_one() {
		$licensing = $this->licensed();
		$this->answers['activations'] = $this->refusal( 'LICENSE_INVALID', 401 );
		$this->assertWPError( $licensing->enterKey( 'TEST-TYPO' ) );
		$this->assertSame( self::KEY, $licensing->credential() );
		$this->assertSame( Status::Active, $licensing->status() );
	}

	public function test_a_new_key_gives_the_old_ones_activation_back() {
		$licensing = $this->licensed();
		$licensing->enterKey( 'TEST-KEY2-GOOD-WXYZ' );
		$given_back = array_values( array_filter( $this->requests, fn( $r ) => 'deactivate' === ( $r['body']['action'] ?? '' ) ) );
		$this->assertCount( 1, $given_back );
		$this->assertSame( self::KEY, $given_back[0]['key'] );
		$this->assertSame( 'TEST-KEY2-GOOD-WXYZ', $licensing->credential() );
	}

	public function test_a_site_awaiting_approval_keeps_its_key_until_it_is_approved() {
		$this->answers['activations'] = $this->refusal( 'CONNECTION_PENDING' );
		$licensing = $this->register();
		$this->assertTrue( $licensing->enterKey( self::KEY ) );
		$this->assertSame( Status::AwaitingApproval, $licensing->status() );
		$this->answers['activations'] = [ 'connection' => [ 'state' => 'approved' ] ];
		$licensing->refresh();
		$this->assertSame( Status::Active, $licensing->status() );
	}

	// ── an outage is never a "no" ─────────────────────────────────────────

	public function test_during_an_outage_a_new_key_is_saved_and_confirmed_later() {
		$answers = $this->answers;
		$this->outage();
		$licensing = $this->register();
		$this->assertTrue( $licensing->enterKey( self::KEY ) );
		$this->assertSame( Status::Unconfirmed, $licensing->status() );
		$this->assertTrue( $licensing->activate() );
		$this->answers = $answers;
		$licensing->refresh();
		$this->assertSame( Status::Active, $licensing->status() );
	}

	/** @dataProvider non_answers */
	public function test_no_answer_never_changes_the_status( $answer ) {
		$licensing     = $this->licensed();
		$this->answers = array_fill_keys( array_keys( $this->answers ), $answer );
		$licensing->refresh();
		$this->assertSame( Status::Active, $licensing->status() );
		$this->assertWPError( $licensing->activate() );
		$this->assertWPError( $licensing->deactivate() );
		$this->assertSame( Status::Active, $licensing->status() );
		$this->assertSame( self::KEY, $licensing->credential() );
	}

	public function non_answers(): array {
		return [
			'timeout'      => [ new WP_Error( 'http_request_failed', 'timed out' ) ],
			'error page'   => [ '<html>Bad gateway</html>' ],
			'server fault' => [ [ 'error' => [ 'code' => 'INTERNAL_ERROR', 'status' => 500 ] ] ],
		];
	}

	// ── deactivating, removing, refreshing ────────────────────────────────

	public function test_a_deactivated_site_keeps_its_key_and_is_not_activated_again_by_itself() {
		$licensing = $this->licensed();
		$this->assertTrue( $licensing->deactivate() );
		$this->assertSame( Status::Deactivated, $licensing->status() );
		$this->assertSame( self::KEY, $licensing->credential() );
		$this->requests = [];
		$licensing->refresh();
		$this->assertSame( [], $this->requests );
		$this->assertTrue( $licensing->activate() );
		$this->assertSame( Status::Active, $licensing->status() );
	}

	public function test_removing_the_key_works_during_an_outage() {
		$licensing = $this->licensed();
		$this->outage();
		$licensing->removeKey();
		$this->assertNull( $licensing->credential() );
		$this->assertSame( Status::None, $licensing->status() );
	}

	public function test_an_expired_license_is_noticed_and_so_is_its_renewal() {
		$licensing = $this->licensed();
		$good      = $this->answers;
		$this->answers['licenses/validate'] = [ 'valid' => false, 'status' => 'expired', 'expires' => '2026-01-01T00:00:00Z' ];
		$licensing->refresh();
		$this->assertSame( Status::Expired, $licensing->status() );
		$this->answers = $good;
		$licensing->refresh();
		$this->assertSame( Status::Active, $licensing->status() );
	}

	public function test_a_host_that_strips_the_authorization_header_still_works() {
		$this->answers['activations'] = fn( $request ) => isset( $request['args']['headers']['X-License-Key'] )
			? [ 'status' => 'active' ]
			: $this->refusal( 'LICENSE_INVALID', 401 );
		$licensing = $this->register();
		$this->assertTrue( $licensing->enterKey( self::KEY ) );
		$this->assertSame( Status::Active, $licensing->status() );
	}

	// ── coming from tangible/updater ──────────────────────────────────────

	public function test_a_license_kept_by_the_old_updater_carries_over() {
		$old = [ 'license_key' => self::KEY, 'status_key' => 'valid', 'install_id' => 'old-install-id', 'other' => 'kept' ];
		update_site_option( 'demo_settings', $old );
		$licensing = $this->register( [ 'old_settings' => 'demo_settings' ] );
		$this->assertSame( self::KEY, $licensing->credential() );
		$this->assertSame( Status::Active, $licensing->status() );
		$licensing->activate();
		$this->assertSame( 'old-install-id', $this->requests[0]['body']['install_id'] );
		$this->assertSame( $old, get_site_option( 'demo_settings' ), 'the old version must still find its license' );
	}

	public function test_a_removed_key_is_not_carried_over_again() {
		update_site_option( 'demo_settings', [ 'license_key' => self::KEY, 'status_key' => 'valid', 'install_id' => 'old-install-id' ] );
		$licensing = $this->register( [ 'old_settings' => 'demo_settings' ] );
		$licensing->removeKey();
		$this->assertNull( $licensing->credential() );
		$licensing->enterKey( self::KEY );
		$this->assertSame( 'old-install-id', end( $this->requests )['body']['install_id'], 'the same site, so no second activation' );
	}

	public function test_a_license_someone_deactivated_in_the_old_version_stays_deactivated() {
		update_site_option( 'demo_settings', [ 'license_key' => self::KEY, 'status_key' => 'deactivated' ] );
		$this->assertSame( Status::Deactivated, $this->register( [ 'old_settings' => 'demo_settings' ] )->status() );
	}
}
