<?php
/**
 * A reconnect replaces only OUR apps' older credentials (wp-app-auth standard, Jetonomy PL-03).
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-app-connect-prune.php
 *
 * Core treats app_id as the application's id, so a third-party app may send
 * one fixed app_id from every device. Pins: a third-party mint with a repeated
 * app_id keeps the older row; a mint our door marked (the credentials exchange,
 * or core's authorize screen opened for one of our schemes) replaces the
 * install's older rows and consumes the mark.
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

use WCB\Auth\AppConnect;

$GLOBALS['wcb_test_pass'] = 0;
$GLOBALS['wcb_test_fail'] = 0;

/**
 * Assert a condition and log the result.
 *
 * @param bool   $condition Test condition.
 * @param string $label     Human-readable test label.
 * @return void
 */
function wcb_prune_assert( bool $condition, string $label ): void {
	if ( $condition ) {
		++$GLOBALS['wcb_test_pass'];
		WP_CLI::log( "  PASS: {$label}" );
	} else {
		++$GLOBALS['wcb_test_fail'];
		WP_CLI::log( "  FAIL: {$label}" );
	}
}

/**
 * Mint an app password and return its uuid.
 *
 * @param int    $user_id Member.
 * @param string $app_id  App id.
 * @param string $name    Label.
 * @return string
 */
function wcb_prune_mint( int $user_id, string $app_id, string $name ): string {
	$created = WP_Application_Passwords::create_new_application_password(
		$user_id,
		array(
			'name'   => $name,
			'app_id' => $app_id,
		)
	);
	return is_wp_error( $created ) ? '' : (string) $created[1]['uuid'];
}

/**
 * Rows a member holds for one app_id.
 *
 * @param int    $user_id Member.
 * @param string $app_id  App id.
 * @return int
 */
function wcb_prune_rows( int $user_id, string $app_id ): int {
	return count( wp_list_filter( WP_Application_Passwords::get_user_application_passwords( $user_id ), array( 'app_id' => $app_id ) ) );
}

$wcb_member = wp_insert_user(
	array(
		'user_login' => 'wcb_prune_' . wp_generate_password( 6, false ),
		'user_pass'  => wp_generate_password( 24 ),
		'user_email' => 'wcb-prune-' . wp_generate_password( 6, false ) . '@example.test',
		'role'       => 'subscriber',
	)
);

WP_CLI::log( '--- third-party app ---' );
$wcb_theirs = wp_generate_uuid4();
wcb_prune_mint( $wcb_member, $wcb_theirs, 'Other app (phone)' );
wcb_prune_mint( $wcb_member, $wcb_theirs, 'Other app (tablet)' );
wcb_prune_assert( 2 === wcb_prune_rows( $wcb_member, $wcb_theirs ), 'a third-party mint with a repeated app_id keeps the older row' );

WP_CLI::log( '--- our door ---' );
$wcb_ours = wp_generate_uuid4();
$wcb_old  = wcb_prune_mint( $wcb_member, $wcb_ours, 'Career Board' );
WP_Application_Passwords::create_new_application_password( $wcb_member, array( 'name' => 'Hand-made' ) );
AppConnect::note_own_connect( $wcb_member, $wcb_ours );
$wcb_new = wcb_prune_mint( $wcb_member, $wcb_ours, 'Career Board' );
$wcb_all = array_column( WP_Application_Passwords::get_user_application_passwords( $wcb_member ), 'uuid' );
wcb_prune_assert( in_array( $wcb_new, $wcb_all, true ) && ! in_array( $wcb_old, $wcb_all, true ) && 1 === wcb_prune_rows( $wcb_member, $wcb_ours ), 'a marked mint replaces the install' );
wcb_prune_assert( 4 === count( $wcb_all ), 'the hand-made row and the other app are untouched' );
wcb_prune_mint( $wcb_member, $wcb_ours, 'Career Board' );
wcb_prune_assert( 2 === wcb_prune_rows( $wcb_member, $wcb_ours ), 'the mark is single-use' );

WP_CLI::log( '--- core authorize screen ---' );
$wcb_user = get_userdata( $wcb_member );
( new AppConnect() )->note_core_connect( new WP_Error(), array( 'app_id' => $wcb_ours, 'success_url' => AppConnect::schemes()[0] . '://auth' ), $wcb_user );
( new AppConnect() )->note_core_connect( new WP_Error(), array( 'app_id' => $wcb_theirs, 'success_url' => 'https://other.example/cb' ), $wcb_user );
wcb_prune_mint( $wcb_member, $wcb_ours, 'Career Board' );
wcb_prune_mint( $wcb_member, $wcb_theirs, 'Other app (laptop)' );
wcb_prune_assert( 1 === wcb_prune_rows( $wcb_member, $wcb_ours ), 'the screen opened for our scheme replaces the install' );
wcb_prune_assert( 3 === wcb_prune_rows( $wcb_member, $wcb_theirs ), 'the screen opened for another app prunes nothing' );

WP_CLI::log( '--- credentials exchange ---' );
$wcb_pass = wp_generate_password( 24 );
wp_set_password( $wcb_pass, $wcb_member );
$wcb_x = \WCB\Auth\AppCredentials::exchange( $wcb_user->user_login, $wcb_pass, 'Career Board', $wcb_ours );
if ( is_wp_error( $wcb_x ) ) {
	WP_CLI::log( '  SKIP: exchange unavailable here (' . $wcb_x->get_error_code() . ')' );
} else {
	wcb_prune_assert( 1 === wcb_prune_rows( $wcb_member, $wcb_ours ), 'the exchange marks its own mint' );
}

require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( (int) $wcb_member );

WP_CLI::log( '' );
WP_CLI::log( '  Total: ' . ( $GLOBALS['wcb_test_pass'] + $GLOBALS['wcb_test_fail'] ) . '  Pass: ' . $GLOBALS['wcb_test_pass'] . '  Fail: ' . $GLOBALS['wcb_test_fail'] );
if ( $GLOBALS['wcb_test_fail'] > 0 ) {
	WP_CLI::error( $GLOBALS['wcb_test_fail'] . ' test(s) failed.' );
} else {
	WP_CLI::success( 'All app-connect prune tests passed.' );
}
