<?php

use Tangible\Foundation\Plugin;
use Tangible\Licensing\Licensing;

/**
 * A stand-in for tangible.one: each test says what it answers, and reads what
 * it was sent. Nothing leaves the machine.
 */
abstract class LicensingTestCase extends WP_UnitTestCase {
	protected const KEY = 'TEST-KEY1-GOOD-ABCD';

	/** @var array<string, mixed> path => body, WP_Error, or a callable( $request ) */
	protected array $answers = [];

	/** @var list<array{path: string, key: ?string, body: array, url: string, args: array}> */
	protected array $requests = [];

	private static int $count = 0;

	public function set_up(): void {
		parent::set_up();
		$this->requests = [];
		$this->answers  = [
			'licenses/validate' => [ 'valid' => true, 'status' => 'active', 'expires' => '2030-01-02T00:00:00.000Z' ],
			'activations'       => [ 'status' => 'active', 'connection' => [ 'state' => 'approved' ] ],
			'updates/check'     => [ 'update' => false ],
		];
		add_filter( 'pre_http_request', [ $this, 'answer_request' ], 10, 3 );
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
	}

	public function answer_request( $pre, $args, $url ) {
		$path = explode( '/api/v1/', $url )[1] ?? $url;
		$auth = $args['headers']['Authorization'] ?? null;
		$request = [
			'path' => $path,
			'key'  => null !== $auth ? substr( $auth, strlen( 'License ' ) ) : ( $args['headers']['X-License-Key'] ?? null ),
			'body' => is_string( $args['body'] ) ? json_decode( $args['body'], true ) : [],
			'url'  => $url,
			'args' => $args,
		];
		$this->requests[] = $request;
		$answer = $this->answers[ $path ] ?? new WP_Error( 'unexpected', $url );
		if ( is_callable( $answer ) ) {
			$answer = $answer( $request );
		}
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		return [
			'headers'  => [],
			'cookies'  => [],
			'filename' => null,
			'response' => [ 'code' => is_string( $answer ) ? 502 : ( $answer['error']['status'] ?? 200 ), 'message' => '' ],
			'body'     => is_string( $answer ) ? $answer : wp_json_encode( $answer ),
		];
	}

	protected function refusal( string $code, int $status = 403 ): array {
		return [ 'error' => [ 'code' => $code, 'message' => $code, 'status' => $status ] ];
	}

	protected function outage(): void {
		$this->answers = array_fill_keys( array_keys( $this->answers ), new WP_Error( 'http_request_failed', 'timed out' ) );
	}

	/** Every plugin gets its own slug: registrations last for the whole run. */
	protected function plugin( string $header = 'Update URI: https://updater.example.test/demo' ): Plugin {
		$slug = 'licensed-' . ++self::$count;
		$dir  = WP_PLUGIN_DIR . "/{$slug}";
		wp_mkdir_p( $dir );
		file_put_contents( "{$dir}/{$slug}.php", "<?php\n/**\n * Plugin Name: Licensed Demo\n * Description: A demo.\n * Version: 1.0.0\n * Author: Tangible\n * {$header}\n */\n" );
		return new Plugin( slug: $slug, title: 'Licensed Demo', version: '1.0.0', file: "{$dir}/{$slug}.php" );
	}

	protected function register( array $args = [] ): Licensing {
		return Licensing::register( $this->plugin(), $args );
	}

	protected function licensed( array $args = [] ): Licensing {
		$licensing = $this->register( $args );
		$this->assertTrue( $licensing->enterKey( self::KEY ) );
		$this->requests = [];
		return $licensing;
	}

	/** @return list<string> */
	protected function paths(): array {
		return array_column( $this->requests, 'path' );
	}

	public static function tear_down_after_class(): void {
		foreach ( glob( WP_PLUGIN_DIR . '/licensed-*' ) as $dir ) {
			array_map( 'unlink', glob( "{$dir}/*" ) );
			rmdir( $dir );
		}
		parent::tear_down_after_class();
	}
}
