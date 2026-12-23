<?php
/**
 * An app sign-in with an unconfirmed email says so instead of asking for a second step (1.8.7).
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-app-login-unverified-email.php
 *
 * Runs in a transaction that is rolled back, with email off.
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

add_filter( 'pre_wp_mail', '__return_false' );
$wcb_pass = 0;
$wcb_fail = 0;
$wcb_chk  = static function ( bool $ok, string $label ) use ( &$wcb_pass, &$wcb_fail ): void {
	$ok ? ++$wcb_pass : ++$wcb_fail;
	WP_CLI::log( ( $ok ? '  PASS: ' : '  FAIL: ' ) . $label );
};
$wcb_do   = static function ( string $method, string $route, array $params = array() ): WP_REST_Response {
	$request = new WP_REST_Request( $method, '/wcb/v1' . $route );
	foreach ( $params as $key => $value ) {
		$request->set_param( $key, $value );
	}
	return rest_do_request( $request );
};
$wcb_user = static fn( string $role ): int => (int) wp_insert_user(
	array(
		'user_login' => 'qa_t_' . strtolower( wp_generate_password( 10, false ) ),
		'user_pass'  => wp_generate_password(),
		'role'       => $role,
	)
);
$wcb_post = static fn( string $type, string $status, int $author, array $meta = array() ): int => (int) wp_insert_post(
	array(
		'post_type'   => $type,
		'post_status' => $status,
		'post_title'  => "Probe {$type} {$status}",
		'post_author' => $author,
		'meta_input'  => $meta,
	)
);

global $wpdb;
$wpdb->query( 'START TRANSACTION' );
register_shutdown_function( static fn() => $wpdb->query( 'ROLLBACK' ) );

$wcb_translate = new ReflectionMethod( \WCB\Auth\AppCredentials::class, 'translate_auth_error' );
$wcb_answer    = static fn( string $code, string $message ): WP_Error => $wcb_translate->invoke( null, new WP_Error( $code, $message ) );

$wcb_error = $wcb_answer( 'wcb_email_unverified', 'Confirm. <a href="https://example.test/?wcb_resend=1.token">Resend</a>' );
$wcb_chk( 'wcb_email_unverified' === $wcb_error->get_error_code() && 403 === ( $wcb_error->get_error_data()['status'] ?? 0 ), 'unconfirmed email: its own code, 403' );
$wcb_chk( ! str_contains( $wcb_error->get_error_message(), '<' ) && ! str_contains( $wcb_error->get_error_message(), 'token' ), 'the message is plain text and carries no resend link' );
$wcb_chk( 'wcb_login_failed' === $wcb_answer( 'incorrect_password', 'x' )->get_error_code(), 'a wrong password keeps the uniform answer' );
$wcb_chk( 'wcb_second_factor' === $wcb_answer( 'other_plugin_2fa', 'x' )->get_error_code(), 'anything else still asks for the second step' );

// The real check only speaks after the right password.
update_option( 'wcb_settings', array_merge( (array) get_option( 'wcb_settings', array() ), array( 'require_email_verification' => true ) ) );
$wcb_id = $wcb_user( 'wcb_candidate' );
wp_set_password( 'right-pass', $wcb_id );
update_user_meta( $wcb_id, \WCB\Modules\Account\EmailVerification::META, array( 'token' => 'x' ) );
$wcb_block = static fn( string $password ) => ( new \WCB\Modules\Account\EmailVerification() )->block_unverified( get_userdata( $wcb_id ), $password );
$wcb_chk( \WCB\Modules\Account\EmailVerification::is_required(), 'verification is on for this test' );
$wcb_chk( is_wp_error( $wcb_block( 'right-pass' ) ), 'right password, unconfirmed: blocked' );
$wcb_chk( ! is_wp_error( $wcb_block( 'wrong-pass' ) ), 'wrong password: WordPress answers, not this check' );

// The whole sign-in route, as the app calls it.
$_SERVER['HTTPS'] = 'on';
add_filter( 'wcb_app_password_login_enabled', '__return_true', PHP_INT_MAX );
$wcb_login = static fn( string $password ): WP_REST_Response => $wcb_do( 'POST', '/auth/app-password', array( 'username' => get_userdata( $wcb_id )->user_login, 'password' => $password ) );
$wcb_res   = $wcb_login( 'right-pass' );
$wcb_chk( 403 === $wcb_res->get_status() && 'wcb_email_unverified' === ( $wcb_res->get_data()['code'] ?? '' ), 'POST /auth/app-password, right password: confirm your email (' . $wcb_res->get_status() . ' ' . ( $wcb_res->get_data()['code'] ?? '' ) . ')' );
$wcb_res = $wcb_login( 'wrong-pass' );
$wcb_chk( 401 === $wcb_res->get_status() && 'wcb_login_failed' === ( $wcb_res->get_data()['code'] ?? '' ), 'POST /auth/app-password, wrong password: nothing about the email (' . $wcb_res->get_status() . ')' );
delete_user_meta( $wcb_id, \WCB\Modules\Account\EmailVerification::META );
$wcb_chk( ! empty( $wcb_login( 'right-pass' )->get_data()['password'] ), 'once confirmed, the same sign-in works' );

$wpdb->query( 'ROLLBACK' );
wp_cache_flush();
WP_CLI::log( "  Pass: {$wcb_pass}  Fail: {$wcb_fail}" );
$wcb_fail > 0 ? WP_CLI::error( "{$wcb_fail} test(s) failed." ) : WP_CLI::success( 'The unconfirmed email answer is clear and gives nothing away.' );
