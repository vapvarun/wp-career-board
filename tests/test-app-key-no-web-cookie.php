<?php
/**
 * A request signed in with an application password never gets website login cookies.
 *
 * Changing the password through PUT /wcb/v1/account re-issued a login cookie (Career Board's own call and core's
 * wp_update_user()), so an app key plus the current password became a browser session that skips the website's
 * second step. Real HTTP (loopback), because Basic auth only exists over a real request.
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-app-key-no-web-cookie.php
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

$wcb_login  = 'wcb_ak_' . wp_generate_password( 6, false, false );
$wcb_old_pw = 'Ak!' . wp_generate_password( 16, false, false );
$wcb_id     = wp_insert_user(
	array(
		'user_login' => $wcb_login,
		'user_pass'  => $wcb_old_pw,
		'user_email' => $wcb_login . '@example.test',
		'role'       => 'wcb_candidate',
	)
);
$wcb_key    = WP_Application_Passwords::create_new_application_password( $wcb_id, array( 'name' => 'test device' ) );
$wcb_fail   = 0;

$wcb_r     = wp_remote_request(
	rest_url( 'wcb/v1/account' ),
	array(
		'method'    => 'POST',
		'timeout'   => 30,
		'sslverify' => false,
		'headers'   => array( 'Authorization' => 'Basic ' . base64_encode( $wcb_login . ':' . $wcb_key[0] ) ),
		'body'      => array(
			'current_password' => $wcb_old_pw,
			'new_password'     => 'Ak!' . wp_generate_password( 16, false, false ),
		),
	)
);
$wcb_code  = (int) wp_remote_retrieve_response_code( $wcb_r );
$wcb_names = array_map( static fn( $c ) => $c->name, (array) wp_remote_retrieve_cookies( $wcb_r ) );
$wcb_auth  = array_filter( $wcb_names, static fn( $n ) => str_starts_with( $n, 'wordpress_' ) && ! str_starts_with( $n, 'wordpress_test_cookie' ) );

$wcb_ok = 200 === $wcb_code;
echo ( $wcb_ok ? '  PASS' : '  FAIL' ) . "  app-key request changed the password ({$wcb_code})\n";
$wcb_fail += $wcb_ok ? 0 : 1;
$wcb_ok    = array() === $wcb_auth;
echo ( $wcb_ok ? '  PASS' : '  FAIL' ) . '  no website login cookie came back' . ( $wcb_ok ? '' : ': ' . implode( ', ', $wcb_auth ) ) . "\n";
$wcb_fail += $wcb_ok ? 0 : 1;

wp_delete_user( $wcb_id );
exit( $wcb_fail > 0 ? 1 : 0 );
