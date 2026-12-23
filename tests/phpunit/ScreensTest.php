<?php

use Tangible\Licensing\Licensing;
use Tangible\Licensing\Status;

/** The form, the key on Welcome, and the notice. */
class ScreensTest extends LicensingTestCase {
	public function tear_down(): void {
		$_POST = [];
		$_GET  = [];
		$_REQUEST = [];
		unset( $GLOBALS['current_screen'] );
		parent::tear_down();
	}

	private function form( Licensing $licensing ): string {
		return get_echo( [ $licensing, 'printForm' ] );
	}

	private function welcome( Licensing $licensing ): string {
		return get_echo( 'do_action', [ 'tangible_onboarder_welcome_form', $licensing->plugin ] );
	}

	private function submit_welcome( Licensing $licensing, string $key ) {
		$_POST['license_key'] = $key;
		return apply_filters( 'tangible_onboarder_welcome_submit', true, $licensing->plugin );
	}

	private function notice(): string {
		set_current_screen( 'plugins' );
		return get_echo( 'do_action', [ 'admin_notices' ] );
	}

	private function send( Licensing $licensing, array $post ): string {
		$action   = 'tangible_licensing_' . $licensing->plugin->slug;
		$_POST    = $post;
		$_REQUEST = [ '_wpnonce' => wp_create_nonce( $action ), '_wp_http_referer' => '/wp-admin/options-general.php?page=demo' ];
		$to       = '';
		add_filter( 'wp_redirect', $stop = function ( $url ) use ( &$to ) {
			$to = $url;
			throw new Exception( 'redirected' );
		} );
		try {
			do_action( 'admin_post_' . $action );
		} catch ( Exception $e ) {
			if ( 'redirected' !== $e->getMessage() ) {
				throw $e;
			}
		} finally {
			remove_filter( 'wp_redirect', $stop );
		}
		return $to;
	}

	// ── the form ──────────────────────────────────────────────────────────

	public function test_the_saved_key_never_goes_back_to_the_browser() {
		$licensing = $this->licensed();
		foreach ( [ $this->form( $licensing ), $this->welcome( $licensing ) ] as $html ) {
			$this->assertStringNotContainsString( self::KEY, $html );
			$this->assertStringContainsString( 'ends in ABCD', $html );
		}
	}

	public function test_the_fields_work_inside_another_form() {
		$licensing = $this->licensed();
		$html      = $this->form( $licensing );
		$this->assertStringNotContainsString( '<form', $html );
		$id = 'tangible-license-' . $licensing->plugin->slug;
		$this->assertSame( substr_count( $html, '<button' ) + substr_count( $html, '<input' ), substr_count( $html, "form=\"{$id}\"" ) );
		$this->assertStringContainsString( "<form id=\"{$id}\"", get_echo( 'do_action', [ 'admin_footer', '' ] ) );
	}

	public function test_sending_the_form_saves_the_key_and_goes_back() {
		$licensing = $this->register();
		$to        = $this->send( $licensing, [ 'do' => 'enter', 'license_key' => self::KEY ] );
		$this->assertSame( self::KEY, $licensing->credential() );
		$this->assertStringEndsWith( 'options-general.php?page=demo', $to );
		$this->send( $licensing, [ 'do' => 'deactivate' ] );
		$this->assertSame( Status::Deactivated, $licensing->status() );
		$this->send( $licensing, [ 'do' => 'activate' ] );
		$this->assertSame( Status::Active, $licensing->status() );
		$this->send( $licensing, [ 'do' => 'remove' ] );
		$this->assertNull( $licensing->credential() );
	}

	public function test_what_went_wrong_is_shown_after_coming_back() {
		$licensing = $this->register();
		$this->answers['activations'] = $this->refusal( 'NO_ACTIVATIONS_LEFT' );
		$to = $this->send( $licensing, [ 'do' => 'enter', 'license_key' => self::KEY ] );
		$this->assertStringNotContainsString( self::KEY, $to );
		wp_parse_str( wp_parse_url( $to, PHP_URL_QUERY ), $_GET );
		$this->assertStringContainsString( 'as many sites as it allows', $this->form( $licensing ) );
	}

	public function test_someone_who_may_not_manage_it_sees_and_changes_nothing() {
		$licensing = $this->licensed();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertStringNotContainsString( '<input', $this->form( $licensing ) );
		$this->assertSame( '', $this->welcome( $licensing ) );
		$this->assertStringNotContainsString( $licensing->plugin->slug, $this->notice() );
		$this->expectException( WPDieException::class );
		$this->send( $licensing, [ 'do' => 'remove' ] );
	}

	public function test_a_forged_request_is_refused() {
		$licensing = $this->licensed();
		$_POST     = [ 'do' => 'remove' ];
		$_REQUEST  = [ '_wpnonce' => 'forged' ];
		try {
			do_action( 'admin_post_tangible_licensing_' . $licensing->plugin->slug );
			$this->fail( 'It was accepted.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( self::KEY, $licensing->credential() );
		}
	}

	// ── Welcome ───────────────────────────────────────────────────────────

	public function test_welcome_asks_for_the_key_and_stays_open_without_one() {
		$licensing = $this->register();
		$this->assertStringContainsString( 'name="license_key"', $this->welcome( $licensing ) );
		$this->assertWPError( $this->submit_welcome( $licensing, '' ) );
		$this->answers['activations'] = $this->refusal( 'LICENSE_INVALID', 401 );
		$this->assertWPError( $this->submit_welcome( $licensing, 'TEST-TYPO' ) );
	}

	public function test_a_good_key_continues_and_so_does_an_empty_field_afterwards() {
		$licensing = $this->register();
		$this->assertTrue( $this->submit_welcome( $licensing, self::KEY ) );
		$this->requests = [];
		$this->assertTrue( $this->submit_welcome( $licensing, '' ) );
		$this->assertSame( [], $this->requests );
	}

	public function test_our_outage_does_not_stop_setup() {
		$this->outage();
		$this->assertTrue( $this->submit_welcome( $this->register(), self::KEY ) );
	}

	public function test_another_plugins_welcome_is_left_alone() {
		$licensing = $this->register();
		$other     = $this->plugin();
		$this->assertSame( '', get_echo( 'do_action', [ 'tangible_onboarder_welcome_form', $other ] ) );
		$this->assertTrue( apply_filters( 'tangible_onboarder_welcome_submit', true, $other ) );
		$this->assertNull( $licensing->credential() );
	}

	public function test_setup_can_leave_the_key_out() {
		$this->assertSame( '', $this->welcome( $this->register( [ 'setup' => false ] ) ) );
	}

	// ── the notice ────────────────────────────────────────────────────────

	public function test_one_notice_while_the_key_is_missing_and_none_afterwards() {
		$licensing = $this->register();
		$mark      = "data-tangible-license-notice=\"{$licensing->plugin->slug}\"";
		$this->assertSame( 1, substr_count( $this->notice(), $mark ) );
		$licensing->enterKey( self::KEY );
		$this->assertStringNotContainsString( $mark, $this->notice() );
	}

	public function test_it_stays_quiet_while_the_setup_notice_speaks() {
		$licensing = $this->register();
		$notice    = apply_filters( 'tangible_onboarder_notice', [ 'steps' => 2, 'sticky' => false, 'text' => null ], $licensing->plugin->slug );
		$this->assertTrue( $notice['sticky'] );
		$this->assertStringContainsString( 'license key', $notice['text'] );
		$this->assertStringNotContainsString( "data-tangible-license-notice=\"{$licensing->plugin->slug}\"", $this->notice() );
	}
}
