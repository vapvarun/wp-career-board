<?php
/**
 * How a "Delete my account" request was confirmed decides what the erase may match by email, and every eraser reads
 * the same saved answer: a password proves the account, so only what the member owns by ID goes; the emailed link
 * proves the mailbox, so what was saved as a guest under it goes too. The answer is saved on the request, so the
 * Tools > Erase Personal Data eraser that finishes the deletion later reads it, with or without the job's state.
 *
 * Run: wp eval-file <path>/wp-career-board/tests/test-account-deletion-email-proven.php
 * Leaves no members behind.
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

use WCB\Modules\Account\AccountDeletionService as Service;
use WCB\Modules\Gdpr\GdprModule;

require_once ABSPATH . 'wp-admin/includes/user.php';
$pass = 0;
$fail = 0;
$ok   = static function ( bool $c, string $l ) use ( &$pass, &$fail ): void {
	$c ? ++$pass : ++$fail;
	WP_CLI::log( ( $c ? '  PASS: ' : '  FAIL: ' ) . $l );
};
add_filter( 'pre_wp_mail', '__return_true' );
add_filter( 'wcb_account_delete_wait', '__return_zero' ); // The wait is over at once, so the eraser acts.
$tag  = 'ep' . strtolower( wp_generate_password( 6, false, false ) );
$made = array();
$apps = array();
$user = static function ( string $n ) use ( $tag, &$made ): int {
	$id     = (int) wp_insert_user( array( 'user_login' => "{$tag}{$n}", 'user_email' => "{$tag}{$n}@example.test", 'user_pass' => 'pw-' . $tag, 'role' => 'wcb_candidate' ) );
	$made[] = $id;
	return $id;
};
$guest_app = static function ( string $email ) use ( $tag, &$apps ): int {
	$id = (int) wp_insert_post( array( 'post_type' => 'wcb_application', 'post_status' => 'publish', 'post_title' => "{$tag} guest", 'post_author' => 0 ) );
	update_post_meta( $id, '_wcb_guest_email', $email );
	$apps[] = $id;
	return $id;
};
$post = static function ( int $as, array $body ): array {
	wp_set_current_user( $as );
	$req = new WP_REST_Request( 'POST', '/wcb/v1/account/delete' );
	foreach ( $body as $k => $v ) {
		$req->set_param( $k, $v );
	}
	$res = rest_do_request( $req );
	wp_set_current_user( 0 );
	return (array) json_decode( (string) wp_json_encode( $res->get_data() ), true );
};
$erase = static function ( string $email ): void {
	for ( $page = 1; $page < 50; $page++ ) {
		if ( ! empty( ( new GdprModule() )->erase_user_data( $email, $page )['done'] ) ) {
			return;
		}
	}
};
$guest_gone = static fn( int $app ): bool => ! get_post( $app ) || '' === (string) get_post_meta( $app, '_wcb_guest_email', true );

WP_CLI::log( '--- confirmed with the password: only what the account owns ---' );
$a     = $user( 'a' );
$amail = "{$tag}a@example.test";
$aapp  = $guest_app( $amail );
$body  = $post( $a, array( 'password' => 'pw-' . $tag ) );
$rid   = (int) ( $body['request_id'] ?? 0 );
$ok( Service::is_paused( $a ), 'the password starts the wait' );
$data = (array) wp_get_user_request( $rid )->request_data;
$ok( array_key_exists( Service::EMAIL_PROVEN_KEY, $data ) && false === $data[ Service::EMAIL_PROVEN_KEY ], 'the request says the mailbox was not proven' );
$ok( '' === Service::proven_email( $a ), 'no proven address' );
$erase( $amail );
$ok( ! $guest_gone( $aapp ), 'Tools > Erase leaves the guest application under that address' );

WP_CLI::log( '--- confirmed through the emailed link: the guest data under the address too ---' );
$b     = $user( 'b' );
$bmail = "{$tag}b@example.test";
$bapp  = $guest_app( $bmail );
$body  = $post( $b, array( 'method' => 'email' ) );
$rid   = (int) ( $body['request_id'] ?? 0 );
wp_set_current_user( $b ); // The link counts only when opened signed in as the member.
do_action( 'user_request_action_confirmed', $rid ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own confirm hook.
wp_set_current_user( 0 );
$ok( Service::is_paused( $b ), 'the link starts the wait' );
$ok( true === ( wp_get_user_request( $rid )->request_data[ Service::EMAIL_PROVEN_KEY ] ?? null ), 'the request says the mailbox was proven' );
delete_option( 'wcb_erase_' . $b ); // The eraser must not depend on the job's state.
$ok( $bmail === Service::proven_email( $b, $rid ), 'the proven address is the one the link went to' );
$erase( $bmail );
$ok( $guest_gone( $bapp ), 'Tools > Erase takes the guest application under the proven address' );

foreach ( $apps as $id ) {
	wp_delete_post( $id, true );
}
foreach ( $made as $id ) {
	as_unschedule_all_actions( Service::ERASE_HOOK, array( $id, get_current_blog_id() ) );
	delete_option( 'wcb_erase_' . $id );
	if ( get_userdata( $id ) ) {
		wp_delete_user( $id );
	}
	as_unschedule_all_actions( Service::ERASE_HOOK, array( $id, get_current_blog_id() ) );
	delete_option( 'wcb_erase_' . $id );
}
WP_CLI::log( sprintf( '%d passed, %d failed', $pass, $fail ) );
if ( $fail ) {
	WP_CLI::halt( 1 );
}
