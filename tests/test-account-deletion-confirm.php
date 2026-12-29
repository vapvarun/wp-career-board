<?php
/**
 * "Delete my account" confirm step (Account Deletion Standard, owner 2026-12-29): the password starts the wait at
 * once with one email holding the Cancel link; a wrong password changes nothing; "I don't know my password" emails
 * the confirmation link, and opening it starts the wait; per-member limits, the password one counted before the check.
 *
 * Run: wp eval-file <path>/wp-career-board/tests/test-account-deletion-confirm.php
 * Needs Action Scheduler (any plugin that bundles it). Leaves no members behind.
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

use WCB\Modules\Account\AccountDeletionService as Service;

require_once ABSPATH . 'wp-admin/includes/user.php';
if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
	WP_CLI::error( 'Action Scheduler is not loaded on this site.' );
}
global $wpdb;
$pass = 0;
$fail = 0;
$ok   = static function ( bool $c, string $l ) use ( &$pass, &$fail ): void {
	$c ? ++$pass : ++$fail;
	WP_CLI::log( ( $c ? '  PASS: ' : '  FAIL: ' ) . $l );
};
$mails = array();
add_filter(
	'pre_wp_mail',
	static function ( $short, $atts ) use ( &$mails ) {
		$mails[] = array(
			'to'      => is_array( $atts['to'] ) ? implode( ',', $atts['to'] ) : (string) $atts['to'],
			'message' => (string) $atts['message'],
		);
		return true;
	},
	10,
	2
);
$tag  = 'dc' . strtolower( wp_generate_password( 6, false, false ) );
$made = array();
$user = static function ( string $n, string $role = 'wcb_candidate' ) use ( $tag, &$made ): int {
	$id     = (int) wp_insert_user( array( 'user_login' => "{$tag}{$n}", 'user_email' => "{$tag}{$n}@example.test", 'display_name' => "{$tag} {$n}", 'user_pass' => 'pw-' . $tag, 'role' => $role ) );
	$made[] = $id;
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
	return array( $res->get_status(), (array) json_decode( (string) wp_json_encode( $res->get_data() ), true ) );
};
$to = static function ( int $uid ) use ( &$mails ): array {
	return array_values( array_filter( $mails, static fn( $m ) => get_userdata( $uid )->user_email === $m['to'] ) );
};

WP_CLI::log( '--- the password starts the wait, one email with Cancel ---' );
$a = $user( 'a' );
list( $code, $body ) = $post( $a, array( 'password' => 'pw-' . $tag ) );
$ok( 200 === $code && 'scheduled' === ( $body['status'] ?? '' ), "the right password answers scheduled ({$code})" );
$ok( Service::is_paused( $a ), 'the account is paused' );
$ok( 'request-confirmed' === get_post_status( (int) ( $body['request_id'] ?? 0 ) ), 'the core request is confirmed (Tools > Erase Personal Data)' );
$got = $to( $a );
$ok( 1 === count( $got ), 'exactly one email to the member (' . count( $got ) . ')' );
$ok( isset( $got[0] ) && false !== strpos( $got[0]['message'], '#settings' ), 'the email holds the Cancel link to the account settings' );

WP_CLI::log( '--- old apps ---' );
$old = $user( 'old' );
list( $code, $body ) = $post( $old, array( 'password' => 'pw-' . $tag, 'confirm' => 'nope' ) );
$ok( 200 === $code && 'scheduled' === ( $body['status'] ?? '' ), "a confirm param from older apps is ignored ({$code})" );

WP_CLI::log( '--- a wrong password changes nothing ---' );
$b = $user( 'b' );
list( $code, $body ) = $post( $b, array( 'password' => 'wrong' ) );
$ok( 403 === $code && 'wcb_delete_bad_password' === ( $body['code'] ?? '' ), "a wrong password is refused ({$code})" );
$ok( ! Service::is_paused( $b ) && 'none' === Service::deletion_status( $b )['status'] && ! $to( $b ), 'nothing filed, paused or emailed' );

WP_CLI::log( '--- I do not know my password ---' );
$c = $user( 'c' );
list( $code, $body ) = $post( $c, array( 'method' => 'email' ) );
$ok( 200 === $code && 'pending' === ( $body['status'] ?? '' ), "the email link files a pending request ({$code})" );
$ok( ! Service::is_paused( $c ) && 1 === count( $to( $c ) ), 'not paused; the link is emailed' );
wp_set_current_user( $c ); // The link counts only when opened signed in as the member.
do_action( 'user_request_action_confirmed', (int) $body['request_id'] );
wp_set_current_user( 0 );
$ok( Service::is_paused( $c ) && 2 === count( $to( $c ) ), 'opening the link starts the wait, with the one wait email' );

WP_CLI::log( '--- no password on the account ---' );
$d = $user( 'd' );
$wpdb->update( $wpdb->users, array( 'user_pass' => '' ), array( 'ID' => $d ) );
clean_user_cache( $d );
list( $code, $body ) = $post( $d, array( 'password' => '' ) );
$ok( 403 === $code && 'wcb_delete_no_password' === ( $body['code'] ?? '' ) && false !== strpos( (string) ( $body['message'] ?? '' ), "I don't know my password" ), "an account without a password is pointed to the email link ({$code})" );
list( $code, $body ) = $post( $d, array( 'method' => 'email' ) );
$ok( 200 === $code && 'pending' === ( $body['status'] ?? '' ), "and the email link works for it ({$code})" );

WP_CLI::log( '--- a request confirmed for another purpose ---' );
$e     = $user( 'e' );
$owner = wp_create_user_request( "{$tag}e@example.test", 'remove_personal_data' );
do_action( 'user_request_action_confirmed', $owner );
$owner_data = (array) wp_get_user_request( $owner )->request_data;
list( $code, $body ) = $post( $e, array( 'method' => 'email' ) );
$ok( 409 === $code && ! Service::is_paused( $e ), "the email path refuses it and never starts the wait ({$code})" );
$ok( false !== strpos( (string) ( $body['message'] ?? '' ), 'Use your password, or ask the site admin' ), 'and says to use the password or ask the site admin' );
$ok( 'request-confirmed' === get_post_status( $owner ) && $owner_data === (array) wp_get_user_request( $owner )->request_data, 'the request is left as the owner filed it' );
list( $code, $body ) = $post( $e, array( 'password' => 'pw-' . $tag ) );
$ok( 200 === $code && 'scheduled' === ( $body['status'] ?? '' ) && $owner === (int) ( $body['request_id'] ?? 0 ), "the password takes it over ({$code})" );
$mails = array();
$ok( true === Service::cancel_account_deletion( $e ), 'Cancel works' );
$back = wp_get_user_request( $owner );
$ok( $back && 'request-confirmed' === $back->status && $owner_data === (array) $back->request_data, 'Cancel gives the owner\'s request back as it was, not deleted' );
$sent = $to( $e );
$ok( 1 === count( $sent ) && false !== strpos( html_entity_decode( $sent[0]['message'], ENT_QUOTES ), "If this wasn't you, <a href=\"" . wp_lostpassword_url() . "\">change your password</a>." ), 'cancelling sends one email saying so (' . count( $sent ) . ')' );

WP_CLI::log( '--- a paused member can still sign out ---' );
$p = $user( 'p' );
$post( $p, array( 'password' => 'pw-' . $tag ) );
wp_set_current_user( $p );
$out   = rest_do_request( new WP_REST_Request( 'DELETE', '/wcb/v1/auth/app-password' ) );
$write = rest_do_request( new WP_REST_Request( 'POST', '/wcb/v1/candidates/me/privacy/export' ) );
$read  = rest_do_request( new WP_REST_Request( 'GET', '/wcb/v1/account/delete' ) );
wp_set_current_user( 0 );
$ok( Service::is_paused( $p ) && 200 === $out->get_status(), 'sign-out answers while paused (' . $out->get_status() . ')' );
$ok( 'wcb_account_paused' === ( $write->as_error() ? $write->as_error()->get_error_code() : '' ), 'any other write is refused' );
$ok( 200 === $read->get_status(), 'and reads still work' );

WP_CLI::log( '--- Tools > Erase Personal Data during the wait ---' );
$erasers = apply_filters( 'wp_privacy_personal_data_erasers', array() );
$erase   = call_user_func( $erasers['wp-career-board']['callback'], "{$tag}p@example.test", 1 );
$ok( false === $erase['items_removed'] && true === $erase['done'] && false !== strpos( (string) ( $erase['messages'][0] ?? '' ), \WCB\Core\Time::date_label( Service::delete_after( $p ), '' ) ), 'the eraser erases nothing early and names the date' );
$ok( Service::is_paused( $p ) && 'scheduled' === Service::deletion_status( $p )['status'], 'and the member is still paused, waiting' );

WP_CLI::log( '--- core app-password revoke while paused ---' );
add_filter( 'wp_is_application_passwords_available', '__return_true' );
list( , $item ) = WP_Application_Passwords::create_new_application_password( $p, array( 'name' => 'Phone' ) );
wp_set_current_user( $p );
$rv = rest_do_request( new WP_REST_Request( 'DELETE', '/wp/v2/users/me/application-passwords/' . $item['uuid'] ) );
wp_set_current_user( 0 );
$ok( 200 === $rv->get_status() && null === WP_Application_Passwords::get_user_application_password( $p, $item['uuid'] ), 'the app can revoke its own credential (' . $rv->get_status() . ')' );

WP_CLI::log( '--- the address changed while the link was out ---' );
$m   = $user( 'm' );
$rid = (int) $post( $m, array( 'method' => 'email' ) )[1]['request_id'];
$wpdb->update( $wpdb->users, array( 'user_email' => "{$tag}m-new@example.test" ), array( 'ID' => $m ) );
clean_user_cache( $m );
wp_set_current_user( $m );
do_action( 'user_request_action_confirmed', $rid );
wp_set_current_user( 0 );
$ok( ! Service::is_paused( $m ), 'a link for an address the account no longer has never starts the wait' );
$n   = $user( 'n' );
$rid = (int) $post( $n, array( 'method' => 'email' ) )[1]['request_id'];
wp_update_user( array( 'ID' => $n, 'user_email' => "{$tag}n-new@example.test" ) );
$ok( null === get_post( $rid ), 'changing the email deletes the pending request' );

WP_CLI::log( '--- cancelling a pending link ---' );
$h = $user( 'h' );
$post( $h, array( 'method' => 'email' ) );
$mails = array();
wp_set_current_user( $h );
$res = rest_do_request( new WP_REST_Request( 'POST', '/wcb/v1/account/delete/cancel' ) );
wp_set_current_user( 0 );
$ok( 200 === $res->get_status() && 1 === count( $to( $h ) ), 'the member gets one email for a cancelled link too (' . count( $to( $h ) ) . ')' );

WP_CLI::log( '--- limits ---' );
$f     = $user( 'f' );
$codes = array();
for ( $i = 0; $i < 5; $i++ ) {
	$codes[] = $post( $f, array( 'password' => 'guess' . $i ) )[0];
}
$ok( array( 403, 403, 403, 403, 403 ) === $codes, 'five wrong passwords are refused' );
list( $code ) = $post( $f, array( 'password' => 'pw-' . $tag ) );
$ok( 429 === $code && ! Service::is_paused( $f ), "the sixth try is refused before the password is checked ({$code})" );
list( $code ) = $post( $f, array( 'method' => 'email' ) );
$ok( 200 === $code, "the email link has its own count ({$code})" );
$g     = $user( 'g' );
$codes = array();
for ( $i = 0; $i < 4; $i++ ) {
	$codes[] = $post( $g, array( 'method' => 'email' ) )[0];
}
$ok( array( 200, 200, 200, 429 ) === $codes, 'the fourth email link in an hour is refused (' . implode( ',', $codes ) . ')' );
list( $code, $body ) = $post( $g, array( 'password' => 'pw-' . $tag ) );
$ok( 200 === $code && 'scheduled' === ( $body['status'] ?? '' ), "and the password still works ({$code})" );

// Clean up.
foreach ( $made as $uid ) {
	Service::cancel_account_deletion( $uid );
	foreach ( array( 'wcb_rl_delete_', 'wcb_rl_delete_email_' ) as $bucket ) {
		delete_transient( $bucket . md5( wp_salt() . 'user:' . $uid ) );
	}
	wp_delete_user( $uid );
}
wp_delete_post( $owner, true );

WP_CLI::log( "{$pass} passed, {$fail} failed" );
if ( $fail ) {
	WP_CLI::halt( 1 );
}
