<?php
namespace FormTheory\Tests;

use Brain\Monkey\Functions;

/** reCAPTCHA tokens are single use: a submit must call siteverify exactly once. */
class RecaptchaOnceTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['wpdb'] = new class() {
			public $prefix    = 'wp_';
			public $insert_id = 0;
			public function insert( $table, $data ) {
				$this->insert_id++;
				return 1;
			}
		};
		Functions\when( 'wp_verify_nonce' )->alias( function ( $n ) {
			return 'good' === $n ? 1 : false;
		} );
		Functions\when( 'wp_hash' )->alias( 'md5' );
		Functions\when( 'is_wp_error' )->alias( function ( $x ) {
			return $x instanceof \WP_Error;
		} );
		Functions\when( 'get_option' )->alias( function ( $k, $d = false ) {
			if ( 'formtheory_recaptcha' === $k ) {
				return array( 'version' => 'v3', 'site_key' => 'site', 'secret_key' => 'secret', 'threshold' => 0.5 );
			}
			return 'admin_email' === $k ? 'admin@example.com' : $d;
		} );
		Functions\stubs( array(
			'get_current_user_id'               => 0,
			'current_time'                      => '2026-11-30 00:00:00',
			'wp_mail'                           => true,
			'wpautop'                           => function ( $s ) {
				return '<p>' . $s . '</p>';
			},
			'add_shortcode'                     => null,
			'add_action'                        => null,
			'apply_filters'                     => function ( $h, $v ) {
				return $v;
			},
			'esc_attr'                          => function ( $s ) {
				return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
			},
			'esc_html__'                        => null,
			'wp_remote_retrieve_response_code'  => 200,
			'wp_remote_retrieve_body'           => function ( $r ) {
				return $r['body'];
			},
		) );
	}

	protected function tearDown(): void {
		unset( $_POST['g-recaptcha-response'] );
		parent::tearDown();
	}

	public function test_valid_token_verified_once_and_passes() {
		$_POST['g-recaptcha-response'] = 'tok';
		$used = 0;
		Functions\when( 'wp_remote_post' )->alias( function () use ( &$used ) {
			$used++;
			// Google answers a reused token with success:false (timeout-or-duplicate).
			return array( 'body' => 1 === $used ? '{"success":true,"action":"formtheory_submit","score":0.9}' : '{"success":false,"error-codes":["timeout-or-duplicate"]}' );
		} );
		$cfg  = \FormTheory_Fields::sanitize_config( array( 'fields' => array( array( 'id' => 'name', 'label' => 'Name', 'type' => 'text' ) ) ) );
		$form = array(
			'id'     => 1,
			'title'  => 'Contact',
			'config' => \FormTheory_Fields::migrate_config( array( 'fields' => $cfg['fields'], 'confirmation' => 'Thanks', 'confirmation_type' => 'message', 'notify_to' => '' ) ),
		);
		$r = ( new \FormTheory_Frontend() )->process(
			$form,
			array( '_ft_nonce' => 'good', 'ft_ts' => \FormTheory_Spam::stamp( time() - 10 ), 'ft' => array( 'name' => 'Ada' ) ),
			array()
		);
		$this->assertSame( 1, $used, 'siteverify called exactly once' );
		$this->assertTrue( $r['ok'], 'submit passes: ' . wp_json_encode( $r['errors'] ) );
	}
}
