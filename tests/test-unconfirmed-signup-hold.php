<?php
/**
 * An account that has not confirmed its email is not a community member yet (1.8.7).
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-unconfirmed-signup-hold.php
 *
 * Pins: the pending mark is there before `user_register`, BuddyNext is told to hold
 * it, and the link counts only for the address it was sent to. The BuddyNext half
 * runs only where BuddyNext is active. Also pins that a refused account gets no
 * session and no welcome, and that BuddyNext's link is the only one sent while it
 * verifies emails. Mail is caught; settings are never written.
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

use WCB\Admin\Settings;
use WCB\Modules\Account\EmailVerification;

require_once ABSPATH . 'wp-admin/includes/user.php';

$pass = 0;
$fail = 0;
$ok   = static function ( bool $c, string $l ) use ( &$pass, &$fail ): void {
	$c ? ++$pass : ++$fail;
	WP_CLI::log( ( $c ? '  PASS: ' : '  FAIL: ' ) . $l );
};

$require = true;
$force   = static function ( $settings ) use ( &$require ) {
	$settings                               = is_array( $settings ) ? $settings : array();
	$settings['require_email_verification'] = $require;
	$emails                                 = is_array( $settings['emails'] ?? null ) ? $settings['emails'] : array();
	$emails['verify-account']               = array( 'enabled' => true );
	$settings['emails']                     = $emails;
	return $settings;
};
add_filter( 'option_wcb_settings', $force );
add_filter( 'default_option_wcb_settings', $force );
add_filter( 'pre_option_users_can_register', static fn() => '1' );
Settings::flush_cache();

// BuddyNext's own verification, whatever this site has set. On only where a check says so.
$bn_on = '';
add_filter(
	'pre_option_buddynext_email_verify',
	static function () use ( &$bn_on ) {
		return $bn_on;
	}
);

// Career Board's own welcome is hooked at load, by the real setting: it is not what is tested here.
foreach ( array( 'wcb_candidate_registered', 'wcb_employer_registered' ) as $hook ) {
	remove_all_actions( $hook );
}

$mails = array();
add_filter(
	'pre_wp_mail',
	static function ( $sent, $mail ) use ( &$mails ) {
		$mails[] = strtolower( implode( ',', (array) $mail['to'] ) . '|' . $mail['subject'] );
		return true;
	},
	99,
	2
);

$early = array();
add_action(
	'user_register',
	static function ( $id ) use ( &$early ): void {
		$early[ $id ] = metadata_exists( 'user', $id, EmailVerification::META );
	},
	1
);
$token = '';
add_action(
	'wcb_email_verification_requested',
	static function ( $id, $url ) use ( &$token ): void {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
		$token = explode( '.', $q['wcb_verify'], 2 )[1];
	},
	10,
	2
);

$s     = strtolower( wp_generate_password( 6, false, false ) );
$users = array();
$n     = 0;
$last  = array();
$join  = static function ( string $kind ) use ( $s, &$users, &$n, &$last ): int {
	++$n;
	wp_set_current_user( 0 );
	// Each sign-up comes from its own address, so the sign-up limit does not answer.
	$_SERVER['REMOTE_ADDR'] = '203.0.113.' . wp_rand( 1, 250 );
	$r                      = new WP_REST_Request( 'POST', "/wcb/v1/{$kind}/register" );
	$body                   = array(
		'first_name'   => "Hold{$n}",
		'last_name'    => $s,
		'email'        => "hold{$n}-{$s}@example.test",
		'password'     => wp_generate_password( 16, false, false ),
		'company_name' => "Hold {$s}",
	);
	foreach ( $body as $k => $v ) {
		$r->set_param( $k, $v );
	}
	$res = rest_do_request( $r );
	$last = (array) $res->get_data();
	$id   = (int) ( $last['user_id'] ?? 0 );
	if ( $id <= 0 ) {
		WP_CLI::log( '  sign-up answered ' . $res->get_status() . ' ' . wp_json_encode( $res->get_data() ) );
	}
	$users[] = $id;
	return $id;
};

$company = static fn( int $id ): string => (string) get_post_status( (int) get_user_meta( $id, '_wcb_company_id', true ) );

foreach ( array( 'candidates', 'employers' ) as $kind ) {
	$id = $join( $kind );
	$ok( true === ( $early[ $id ] ?? null ), "{$kind}: the pending mark is there when user_register fires" );
	$ok( EmailVerification::is_pending( $id ), "{$kind}: still pending after sign-up" );
}
$keys = (array) apply_filters( 'buddynext_member_hold_meta_keys', array( 'bn_pending_approval' ) );
$ok( in_array( 'bn_pending_approval', $keys, true ) && in_array( EmailVerification::META, $keys, true ), 'BuddyNext is told to hold the account, next to its own hold' );

$fired = 0;
add_action(
	'wcb_email_verified',
	static function () use ( &$fired ): void {
		++$fired;
	}
);

$id = $join( 'candidates' );
wp_update_user(
	array(
		'ID'         => $id,
		'user_email' => "moved-{$s}@example.test",
	)
);
$ok( ! EmailVerification::confirm( $id, $token ) && EmailVerification::is_pending( $id ) && 0 === $fired, 'a link sent to the old address does not confirm the new one' );
EmailVerification::start( $id );
$ok( ! EmailVerification::confirm( $id, 'wrong' ), 'a wrong token does not confirm' );
$ok( EmailVerification::confirm( $id, $token ) && ! EmailVerification::is_pending( $id ) && 1 === $fired, 'a new link to the new address does, once' );
$ok( ! EmailVerification::confirm( $id, $token ) && 1 === $fired, 'the same link does not count twice' );

$id  = $join( 'candidates' );
$old = get_user_meta( $id, EmailVerification::META, true );
unset( $old['email'] );
update_user_meta( $id, EmailVerification::META, $old );
$ok( EmailVerification::confirm( $id, $token ), 'a link sent before the update still works' );

$id = $join( 'employers' );
$ok( 'draft' === $company( $id ), 'the company of an unconfirmed employer is not public' );
EmailVerification::confirm( $id, $token );
$ok( 'publish' === $company( $id ), 'it is public once the email is confirmed' );
wp_update_post(
	array(
		'ID'          => (int) get_user_meta( $id, '_wcb_company_id', true ),
		'post_status' => 'draft',
	)
);
do_action( 'wp_login', get_userdata( $id )->user_login, get_userdata( $id ) );
$ok( 'draft' === $company( $id ), 'a company an administrator hid stays hidden when its owner signs in' );

$id = $join( 'employers' );
$was = $company( $id );
update_user_meta( $id, '_wcb_employer_banned', '1' );
EmailVerification::confirm( $id, $token );
$ok( 'draft' === $was && ! EmailVerification::is_pending( $id ) && 'draft' === $company( $id ), "a banned employer's company stays hidden after confirming" );

// Any plugin that refuses the sign-in: no session, a reason, and no welcome.
$require = false;
Settings::flush_cache();
$cookies = 0;
add_filter( 'send_auth_cookies', '__return_false' );
add_action(
	'set_logged_in_cookie',
	static function () use ( &$cookies ): void {
		++$cookies;
	}
);
$block  = static fn( $user ) => $user instanceof WP_User ? new WP_Error( 'held', 'Held <b>back</b>.' ) : $user;
$welcom = new \WCB\Modules\Notifications\Emails\EmailWelcome();
$greets = static function ( int $id ) use ( $welcom, &$mails ): int {
	$mails = array();
	$welcom->handle( $id );
	return count( $mails );
};
foreach ( array( 'candidates', 'employers' ) as $kind ) {
	add_filter( 'wp_authenticate_user', $block );
	$cookies = 0;
	$id      = $join( $kind );
	$ok( 0 === $cookies && 'Held back.' === $last['sign_in_note'], "{$kind}: a refused account gets no session, and the reason" );
	$ok( 0 === $greets( $id ), "{$kind}: a refused account gets no welcome" );
	$held = 'employers' === $kind ? $company( $id ) : '';
	remove_filter( 'wp_authenticate_user', $block );
	if ( $held ) {
		do_action( 'wp_login', get_userdata( $id )->user_login, get_userdata( $id ) );
		$ok( 'draft' === $held && 'publish' === $company( $id ), 'held by any plugin: the company is public from the first sign-in' );
	}
	$id = $join( $kind );
	$ok( 1 === $cookies && '' === $last['sign_in_note'] && 1 === $greets( $id ), "{$kind}: any other account is signed in and welcomed, as before" );
	$ok( 'candidates' === $kind || 'publish' === $company( $id ), "{$kind}: and the company is public at once" );
}
$require = true;
Settings::flush_cache();

if ( class_exists( '\BuddyNext\Auth\ApprovalGuard' ) ) {
	global $wpdb;
	$mode  = 'open';
	add_filter(
		'pre_option_buddynext_reg_mode',
		static function () use ( &$mode ) {
			return $mode;
		}
	);
	$listed  = static fn( int $id ): bool => (bool) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} u WHERE u.ID = %d AND " . \BuddyNext\Auth\ApprovalGuard::held_where( 'u.ID' ), $id ) ); // phpcs:ignore WordPress.DB
	$welcome = static function ( int $id ) use ( &$mails ): int {
		// BuddyNext can keep a welcome until the end of the request.
		( new \BuddyNext\Auth\RegistrationEmailListener() )->flush_held_welcomes();
		$to = get_userdata( $id )->user_email . '|welcome';
		return count( array_filter( $mails, static fn( $m ) => str_starts_with( $m, $to ) ) );
	};
	$marked  = 0;
	add_action(
		'buddynext_user_verified',
		static function () use ( &$marked ): void {
			++$marked;
		}
	);

	$id = $join( 'candidates' );
	$ok( ! $listed( $id ) && 0 === $welcome( $id ), 'BuddyNext: not listed and not welcomed before confirming' );
	$ok( EmailVerification::confirm( $id, $token ) && $listed( $id ), 'BuddyNext: listed after confirming' );
	$ok( 1 === $marked && 1 === $welcome( $id ), "BuddyNext: told once, welcomed once ({$marked}, {$welcome( $id )})" );
	$ok( (bool) get_user_meta( $id, 'buddynext_email_verified', true ), 'BuddyNext: the address counts as confirmed there too' );

	// Approval mode, through the real routes: BuddyNext sets its own mark.
	$mode = 'approval';
	foreach ( array( 'candidates', 'employers' ) as $kind ) {
		$id = $join( $kind );
		EmailVerification::confirm( $id, $token );
		$ok( ! $listed( $id ) && 0 === $welcome( $id ) && null !== EmailVerification::sign_in_refusal( $id ), "BuddyNext, {$kind}: waiting for approval, still held after confirming, and may not sign in" );
		$held = 'employers' === $kind ? $company( $id ) : '';
		delete_user_meta( $id, 'bn_pending_approval' );
		do_action( 'buddynext_member_approved', $id );
		$ok( '' === $held || ( 'draft' === $held && 'publish' === $company( $id ) ), "BuddyNext, {$kind}: held twice, the company is public after both holds end" );
		$ok( $listed( $id ) && null === EmailVerification::sign_in_refusal( $id ), "BuddyNext, {$kind}: approved, so listed and may sign in" );
	}
	$mode = 'open';

	// BuddyNext verifies emails too: one email, and either link lets the account in.
	$bn_on  = '1';
	$verify = new \BuddyNext\Auth\VerificationService();
	$link   = '';
	add_action(
		'buddynext_send_verification_email',
		static function ( $user_id, $url ) use ( &$link ): void {
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
			$link = $q['bn_verify'];
		},
		1,
		2
	);
	$token = '';
	$id    = $join( 'candidates' );
	$ok( '' === $token && EmailVerification::is_pending( $id ), 'both verify: Career Board sends no link of its own, and the account waits' );
	delete_user_meta( $id, 'buddynext_email_verified' ); // On the command line BuddyNext takes the sign-up for an administrator's.
	$mails = array();
	$fired = 0;
	EmailVerification::resend( get_userdata( $id )->user_email );
	$ok( 1 === count( $mails ) && '' === $token && '' !== $link, 'both verify: a new link is one email, from BuddyNext' );
	$old = $link;
	wp_update_user(
		array(
			'ID'         => $id,
			'user_email' => "again-{$s}@example.test",
		)
	);
	$ok( is_wp_error( $verify->verify( $old ) ) && EmailVerification::is_pending( $id ), 'both verify: a link to the old address lets nobody in' );
	EmailVerification::resend( "again-{$s}@example.test" );
	$verify->verify( $link );
	$ok( ! EmailVerification::is_pending( $id ) && 1 === $fired && 1 === $welcome( $id ), "both verify: BuddyNext's link lets the account in, once, with its welcome" );

	$id = $join( 'candidates' );
	update_user_meta( $id, 'buddynext_email_verified', 1 );
	EmailVerification::resend( get_userdata( $id )->user_email );
	$ok( '' !== $token && EmailVerification::confirm( $id, $token ), 'confirmed in BuddyNext before the update: Career Board sends its own link, and it works' );

	$id    = $join( 'candidates' );
	$bn_on = '';
	$token = '';
	EmailVerification::resend( get_userdata( $id )->user_email );
	$ok( '' !== $token && EmailVerification::confirm( $id, $token ), "BuddyNext's verification switched off: Career Board sends its own link" );

	// Only BuddyNext verifies: there is no Career Board mark, so no wcb_email_verified.
	$require = false;
	Settings::flush_cache();
	$bn_on = '1';
	$fired = 0;
	$id    = $join( 'employers' );
	$ok( ! EmailVerification::is_pending( $id ), 'only BuddyNext verifies: no mark of our own' );
	add_filter( 'wp_authenticate_user', $block );
	$held_id = $join( 'employers' );
	remove_filter( 'wp_authenticate_user', $block );
	do_action( 'buddynext_user_verified', $held_id );
	$ok( 0 === $fired && 'publish' === $company( $held_id ), 'only BuddyNext verifies: a held company is public after its confirmation' );
	$bn_on   = '';
	$require = true;
	Settings::flush_cache();

	$id      = $join( 'candidates' );
	$require = false;
	Settings::flush_cache();
	$ok( $listed( $id ), 'BuddyNext: verification switched off, the waiting account is listed' );
} else {
	WP_CLI::log( '  SKIP: BuddyNext is not active here' );
}

wp_set_current_user( 0 );
foreach ( array_filter( $users ) as $id ) {
	$company = (int) get_user_meta( $id, '_wcb_company_id', true );
	if ( $company > 0 ) {
		wp_delete_post( $company, true );
	}
	wp_delete_user( $id );
}
remove_filter( 'option_wcb_settings', $force );
remove_filter( 'default_option_wcb_settings', $force );
Settings::flush_cache();

WP_CLI::log( "Pass: {$pass}  Fail: {$fail}" );
if ( $fail > 0 ) {
	WP_CLI::halt( 1 );
}
