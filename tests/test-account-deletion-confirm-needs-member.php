<?php
/**
 * Proof of the request (Account Deletion Standard, owner 2026-12-29): the "I don't know my password" email link
 * starts the wait only when opened signed in as that member. Signed out, or signed in as someone else, it stops with
 * "Sign in to confirm" and the request stays pending, so the same link works after sign-in.
 *
 * Run: wp eval-file <path>/wp-career-board/tests/test-account-deletion-confirm-needs-member.php
 * Needs Action Scheduler. Leaves no members behind.
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

use WCB\Modules\Account\AccountDeletionService as Service;

require_once ABSPATH . 'wp-admin/includes/user.php';
$pass = 0;
$fail = 0;
$ok   = static function ( bool $c, string $l ) use ( &$pass, &$fail ): void {
	$c ? ++$pass : ++$fail;
	WP_CLI::log( ( $c ? '  PASS: ' : '  FAIL: ' ) . $l );
};
add_filter( 'pre_wp_mail', '__return_true' );
// wp_die() would end the CLI run; turn it into an exception the test can catch.
add_filter(
	'wp_die_handler',
	static fn() => static function ( $message ) {
		throw new RuntimeException( wp_strip_all_tags( is_string( $message ) ? $message : 'die' ) );
	}
);

$tag  = 'cn' . strtolower( wp_generate_password( 6, false, false ) );
$made = array();
$user = static function ( string $n ) use ( $tag, &$made ): int {
	$id     = (int) wp_insert_user( array( 'user_login' => "{$tag}{$n}", 'user_email' => "{$tag}{$n}@example.test", 'user_pass' => 'pw-' . $tag, 'role' => 'wcb_candidate' ) );
	$made[] = $id;
	return $id;
};
// The link as core opens it: the confirmed action fires as whoever is signed in.
$open = static function ( int $as, int $rid ): string {
	wp_set_current_user( $as );
	$died = '';
	try {
		do_action( 'user_request_action_confirmed', $rid );
	} catch ( RuntimeException $e ) {
		$died = $e->getMessage();
	}
	wp_set_current_user( 0 );
	return $died;
};
$file = static function ( int $uid ): int {
	wp_set_current_user( $uid );
	$req = new WP_REST_Request( 'POST', '/wcb/v1/account/delete' );
	$req->set_param( 'method', 'email' );
	$res = rest_do_request( $req );
	wp_set_current_user( 0 );
	return (int) ( $res->get_data()['request_id'] ?? 0 );
};

$member = $user( 'm' );
$other  = $user( 'o' );
$rid    = $file( $member );
$ok( $rid > 0 && 'request-pending' === get_post_status( $rid ), 'the email path files a pending request' );

$died = $open( 0, $rid );
$ok( false !== strpos( $died, 'Sign in' ), 'signed out: the link stops with a sign-in message' );
$ok( 'request-pending' === get_post_status( $rid ) && ! Service::is_paused( $member ), 'signed out: still pending, member not paused' );

$died = $open( $other, $rid );
$ok( false !== strpos( $died, 'Sign in' ), 'signed in as someone else: the link stops with a sign-in message' );
$ok( 'request-pending' === get_post_status( $rid ) && ! Service::is_paused( $member ) && ! Service::is_paused( $other ), 'someone else: still pending, nobody paused' );

$died = $open( $member, $rid );
$ok( '' === $died && Service::is_paused( $member ), 'signed in as the member: the wait starts' );

foreach ( $made as $id ) {
	wp_delete_user( $id );
}
WP_CLI::log( "Passed: {$pass}  Failed: {$fail}" );
exit( $fail ? 1 : 0 );
