<?php
/**
 * Live verification for Career Board's mobile-app authentication surface.
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-app-auth.php
 *
 * Proves on the running site that:
 *
 *   1. `GET /wcb/v1/settings/app-config` publishes the Wbcom App Auth standard
 *      `auth` block the fleet-wide app reader parses, plus `password_login`.
 *   2. The scheme seams work: `careerboardapp` in the site's own allowlist, the
 *      `wcb_app_connect_schemes` sibling seam, and — on a combined site —
 *      BuddyNext's allowlist accepting `careerboardapp` (one door per site).
 *   3. Standalone, `connect_url` is EMPTY by decision: Career Board builds no
 *      bridge; core's repaired authorize screen is its interactive door. The
 *      `wcb_app_connect_bridge` filter can redirect the door.
 *   4. The kses repair is SCOPED: the app scheme is added on the authorize
 *      screen and nowhere else.
 *   5. `POST /auth/app-password` mints a working Basic credential for a good
 *      password, refuses a wrong one with the uniform 401, and still SIGNS IN
 *      a member whose account is paused for deletion: the app is where they
 *      cancel it, and the pause refuses their writes.
 *   6. Reconnect replaces on OUR doors only: a marked mint leaves one row per
 *      app_id, an unmarked (third-party) mint keeps the older row, and a
 *      hand-made row (no app_id) is never touched.
 *
 * Exits non-zero if any case fails, so it is CI-friendly.
 *
 * @package WP_Career_Board
 */

// No declare(strict_types=1) here: this script is executed with `wp eval-file`,
// which eval()s the file contents, and a strict_types declaration is only legal
// as the first statement of a real file. Declaring it here makes the script
// abort with a fatal before a single line runs.

use WCB\Auth\AppAuthorizeAccess;
use WCB\Auth\AppConnect;
use WCB\Auth\AppCredentials;
use WCB\Modules\Account\AccountDeletionService;

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

/**
 * Record and print one check result, and report the running tally.
 *
 * Counters are function-static, NOT globals: `wp eval-file` executes this file
 * inside a function scope, so a top-level `$pass` is a local there and a
 * `global $pass` in here would bind to a different, always-zero variable —
 * making the suite exit 0 no matter what failed.
 *
 * @param string|null $id     Check id, or null to read the tally.
 * @param bool        $ok     Whether it passed.
 * @param string      $detail Optional failure detail.
 * @return array{pass:int,fail:int}
 */
function wcb_auth_check( ?string $id = null, bool $ok = false, string $detail = '' ): array {
	static $pass = 0;
	static $fail = 0;

	if ( null === $id ) {
		return array(
			'pass' => $pass,
			'fail' => $fail,
		);
	}

	if ( $ok ) {
		++$pass;
		echo "  PASS  {$id}\n";
	} else {
		++$fail;
		echo "  FAIL  {$id}" . ( '' !== $detail ? " — {$detail}" : '' ) . "\n";
	}

	return array(
		'pass' => $pass,
		'fail' => $fail,
	);
}

/**
 * Loopback request against the Career Board REST namespace.
 *
 * @param string $method HTTP method.
 * @param string $path   Path under the namespace.
 * @param array  $body   Request body.
 * @param string $basic  Optional "user:pass" for HTTP Basic.
 * @return array{0:int,1:array}
 */
function wcb_auth_request( string $method, string $path, array $body = array(), string $basic = '' ): array {
	$base = untrailingslashit( home_url() ) . '/wp-json/wcb/v1';

	$args = array(
		'method'    => $method,
		'timeout'   => 15,
		'sslverify' => false, // Local dev cert.
		'headers'   => array(),
	);

	if ( $body ) {
		$args['body'] = $body;
	}

	if ( '' !== $basic ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic auth encoding.
		$args['headers']['Authorization'] = 'Basic ' . base64_encode( $basic );
	}

	$response = wp_remote_request( $base . $path, $args );

	if ( is_wp_error( $response ) ) {
		return array( 0, array( 'error' => $response->get_error_message() ) );
	}

	$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );

	return array( (int) wp_remote_retrieve_response_code( $response ), is_array( $decoded ) ? $decoded : array() );
}

echo "Career Board app-auth contract suite\n";

$wcb_bn_active = class_exists( '\BuddyNext\App\AppConnectService' );
echo $wcb_bn_active
	? "  (topology: BuddyNext ACTIVE — combined)\n"
	: "  (topology: standalone — no BuddyNext)\n";

// Password sign-in is ON by default since 1.9.1. Sections 1 and 5 pin it on so
// they do not depend on the site's saved value, and restore it at the end.
// Section 7 owns the default itself.
$wcb_settings_snapshot                       = (array) get_option( 'wcb_settings', array() );
$wcb_settings_on                             = $wcb_settings_snapshot;
$wcb_settings_on['app_password_login']       = true;
update_option( 'wcb_settings', $wcb_settings_on );
wp_cache_flush();

// ── 1. auth block + password_login on the live app-config ────────────────
list( $wcb_status, $wcb_config ) = wcb_auth_request( 'GET', '/settings/app-config' );
$wcb_auth_block                  = $wcb_config['auth'] ?? null;

wcb_auth_check( 'config.200', 200 === $wcb_status, "status {$wcb_status}" );
wcb_auth_check( 'config.auth-present', is_array( $wcb_auth_block ), 'no auth block on app-config' );
wcb_auth_check( 'config.password-login-flag', true === ( $wcb_config['password_login'] ?? null ) );

if ( is_array( $wcb_auth_block ) ) {
	foreach ( array( 'social_providers', 'twofactor', 'register', 'app_passwords_available', 'connect_url', 'connect_schemes' ) as $wcb_key ) {
		wcb_auth_check( "config.auth.{$wcb_key}", array_key_exists( $wcb_key, $wcb_auth_block ) );
	}
	wcb_auth_check( 'config.auth.social-empty', array() === $wcb_auth_block['social_providers'] );
	wcb_auth_check(
		'config.auth.schemes-carry-app',
		in_array( AppAuthorizeAccess::app_scheme(), (array) $wcb_auth_block['connect_schemes'], true ),
		'careerboardapp missing from connect_schemes'
	);
}

// The shared sign-in screen reads these two objects; installed apps read the older keys. One answer carries both.
wcb_auth_check( 'config.auth.password-on', true === ( $wcb_auth_block['password'] ?? null ) );
wcb_auth_check(
	'config.branding-same-values',
	array(
		'logo_url'     => $wcb_config['logo_url'] ?? null,
		'accent_color' => $wcb_config['accent_color'] ?? null,
	) === array_intersect_key( (array) ( $wcb_config['branding'] ?? array() ), array_flip( array( 'logo_url', 'accent_color' ) ) )
);
$wcb_white_label = static function ( $data ) {
	$data['accent_color'] = '#123456';
	return $data;
};
add_filter( 'wcb_rest_app_config', $wcb_white_label );
$wcb_filtered = rest_do_request( new WP_REST_Request( 'GET', '/wcb/v1/settings/app-config' ) )->get_data();
remove_filter( 'wcb_rest_app_config', $wcb_white_label );
wcb_auth_check( 'config.branding-follows-filter', '#123456' === ( $wcb_filtered['branding']['accent_color'] ?? '' ) );

// ── 2. Scheme seams ──────────────────────────────────────────────────────
wcb_auth_check( 'schemes.own', in_array( 'careerboardapp', AppConnect::schemes(), true ) );

$wcb_sibling = static function ( $schemes ) {
	$schemes[] = 'siblingapp';
	return $schemes;
};
add_filter( 'wcb_app_connect_schemes', $wcb_sibling );
wcb_auth_check( 'schemes.sibling-seam', in_array( 'siblingapp', AppConnect::schemes(), true ) );
remove_filter( 'wcb_app_connect_schemes', $wcb_sibling );

// ── 3. One-door deference + override ─────────────────────────────────────
$wcb_bridge = AppConnect::bridge_info();

if ( $wcb_bn_active ) {
	wcb_auth_check( 'bridge.owner-bn', 'buddynext' === $wcb_bridge['owner'] );
	wcb_auth_check( 'bridge.bn-url', '' !== (string) $wcb_bridge['connect_url'] );
	wcb_auth_check(
		'bridge.bn-allowlist-accepts-us',
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Reading BuddyNext's OWN allowlist is the point; production code only add_filter()s it.
		in_array( 'careerboardapp', (array) apply_filters( 'buddynext_app_connect_schemes', array() ), true ),
		'BN allowlist does not carry careerboardapp — join filter not registered?'
	);
} else {
	wcb_auth_check( 'bridge.owner-self', 'wp-career-board' === $wcb_bridge['owner'] );
	wcb_auth_check( 'bridge.no-own-bridge', '' === (string) $wcb_bridge['connect_url'], 'standalone Career Board must NOT advertise a bridge' );
}

$wcb_override = static function () {
	return array(
		'owner'           => 'test',
		'connect_url'     => 'https://example.test/connect-app/',
		'connect_schemes' => array( 'careerboardapp' ),
	);
};
add_filter( 'wcb_app_connect_bridge', $wcb_override );
$wcb_forced = AppConnect::bridge_info();
remove_filter( 'wcb_app_connect_bridge', $wcb_override );
wcb_auth_check( 'bridge.filter-override', 'https://example.test/connect-app/' === $wcb_forced['connect_url'] );

// ── 4. kses repair is SCOPED to the authorize screen ─────────────────────
// esc_url() cannot be exercised both ways in-process: wp_allowed_protocols()
// freezes its static list long before this runs. On a REAL authorize request
// SCRIPT_FILENAME is that screen from the first line, so the filter fires
// during boot — the browser walk proves that end-to-end. Here we prove the
// filter's own scoping decision.
wcb_auth_check( 'kses.stripped-in-content', '' === esc_url( 'careerboardapp://auth?x=1' ), 'app scheme must NOT be linkable in ordinary content' );

$wcb_access                 = new AppAuthorizeAccess();
$wcb_prev_script            = isset( $_SERVER['SCRIPT_FILENAME'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SCRIPT_FILENAME'] ) ) : '';
$_SERVER['SCRIPT_FILENAME'] = '/wp-admin/authorize-application.php';
$wcb_on_authorize           = $wcb_access->allow_app_scheme( array( 'http', 'https' ) );
$_SERVER['SCRIPT_FILENAME'] = '/index.php';
$wcb_off_authorize          = $wcb_access->allow_app_scheme( array( 'http', 'https' ) );
$_SERVER['SCRIPT_FILENAME'] = $wcb_prev_script;

wcb_auth_check( 'kses.filter-adds-on-authorize', in_array( 'careerboardapp', (array) $wcb_on_authorize, true ) );
wcb_auth_check( 'kses.filter-inert-elsewhere', ! in_array( 'careerboardapp', (array) $wcb_off_authorize, true ) );

// ── 5. The credentials exchange, live over loopback ──────────────────────
$wcb_login    = 'wcb_appauth_contract_user';
$wcb_password = wp_generate_password( 24 );
$wcb_existing = get_user_by( 'login', $wcb_login );

if ( $wcb_existing ) {
	wp_delete_user( $wcb_existing->ID );
}

$wcb_user_id = wp_insert_user(
	array(
		'user_login' => $wcb_login,
		'user_pass'  => $wcb_password,
		'user_email' => $wcb_login . '@example.test',
		'role'       => 'subscriber',
	)
);

if ( is_wp_error( $wcb_user_id ) ) {
	wcb_auth_check( 'exchange.fixture', false, $wcb_user_id->get_error_message() );
} else {
	$wcb_app_id = wp_generate_uuid4();

	list( $wcb_status, $wcb_body ) = wcb_auth_request(
		'POST',
		'/auth/app-password',
		array(
			'username' => $wcb_login,
			'password' => $wcb_password,
			'app_name' => 'Career Board contract',
			'app_id'   => $wcb_app_id,
		)
	);
	$wcb_minted                    = (string) ( $wcb_body['password'] ?? '' );

	wcb_auth_check( 'exchange.mints', 200 === $wcb_status && '' !== $wcb_minted, "status {$wcb_status}" );
	wcb_auth_check(
		'exchange.both-shapes',
		$wcb_login === ( $wcb_body['user_login'] ?? '' ) && $wcb_app_id === ( $wcb_body['app_id'] ?? '' )
			&& array(
				'username' => $wcb_login,
				'password' => $wcb_minted,
			) === ( $wcb_body['app_password'] ?? null )
	);

	foreach (
		array(
			'Maya Phone'  => array( 'device_name' => 'Maya Phone' ),
			'Named first' => array(
				'app_name'    => 'Named first',
				'device_name' => 'Maya Phone',
			),
		) as $wcb_label => $wcb_sent
	) {
		wcb_auth_request(
			'POST',
			'/auth/app-password',
			$wcb_sent + array(
				'username' => $wcb_login,
				'password' => $wcb_password,
			)
		);
		// The other request wrote the row, so read past this process's cache.
		wp_cache_delete( $wcb_user_id, 'user_meta' );
		$wcb_names = wp_list_pluck( \WP_Application_Passwords::get_user_application_passwords( $wcb_user_id ), 'name' );
		wcb_auth_check( "exchange.label.{$wcb_label}", end( $wcb_names ) === $wcb_label, implode( ', ', $wcb_names ) );
	}
	foreach ( \WP_Application_Passwords::get_user_application_passwords( $wcb_user_id ) as $wcb_row ) {
		if ( $wcb_app_id !== ( $wcb_row['app_id'] ?? '' ) ) {
			\WP_Application_Passwords::delete_application_password( $wcb_user_id, $wcb_row['uuid'] );
		}
	}

	if ( '' !== $wcb_minted ) {
		list( $wcb_status ) = wcb_auth_request( 'GET', '/settings/app-config', array(), $wcb_login . ':' . $wcb_minted );
		wcb_auth_check( 'exchange.credential-authenticates', 200 === $wcb_status, "status {$wcb_status}" );
	}

	list( $wcb_status, $wcb_body ) = wcb_auth_request(
		'POST',
		'/auth/app-password',
		array(
			'username' => $wcb_login,
			'password' => 'definitely-wrong-password',
		)
	);
	wcb_auth_check(
		'exchange.wrong-password-401',
		401 === $wcb_status && 'wcb_login_failed' === ( $wcb_body['code'] ?? '' ),
		"status {$wcb_status} code " . ( $wcb_body['code'] ?? '-' )
	);

	// The password field takes the account password only: an app password typed
	// there (a real REST request, where core would accept it) mints nothing.
	$wcb_rows_before               = count( \WP_Application_Passwords::get_user_application_passwords( $wcb_user_id ) );
	list( $wcb_status, $wcb_body ) = wcb_auth_request(
		'POST',
		'/auth/app-password',
		array(
			'username' => $wcb_login,
			'password' => $wcb_minted,
		)
	);
	wcb_auth_check(
		'exchange.app-password-in-password-field-401',
		'' !== $wcb_minted && 401 === $wcb_status && 'wcb_login_failed' === ( $wcb_body['code'] ?? '' )
			&& count( \WP_Application_Passwords::get_user_application_passwords( $wcb_user_id ) ) === $wcb_rows_before,
		"status {$wcb_status} code " . ( $wcb_body['code'] ?? '-' )
	);

	// A member whose account is paused for deletion signs in to cancel it.
	$wcb_before = wp_list_pluck( \WP_Application_Passwords::get_user_application_passwords( $wcb_user_id ), 'uuid' );
	update_user_option( $wcb_user_id, AccountDeletionService::PAUSE_OPTION, time() + DAY_IN_SECONDS );
	list( $wcb_status, $wcb_body ) = wcb_auth_request(
		'POST',
		'/auth/app-password',
		array(
			'username' => $wcb_login,
			'password' => $wcb_password,
		)
	);
	wcb_auth_check(
		'exchange.paused-member-signs-in',
		in_array( $wcb_status, array( 200, 201 ), true ) && ! empty( $wcb_body['password'] ),
		"status {$wcb_status} code " . ( $wcb_body['code'] ?? '-' )
	);
	delete_user_option( $wcb_user_id, AccountDeletionService::PAUSE_OPTION );
	foreach ( \WP_Application_Passwords::get_user_application_passwords( $wcb_user_id ) as $wcb_row ) {
		if ( ! in_array( $wcb_row['uuid'], $wcb_before, true ) ) {
			\WP_Application_Passwords::delete_application_password( $wcb_user_id, $wcb_row['uuid'] ); // The sign-in above; section 6 counts rows.
		}
	}

	// ── 6. Reconnect replaces, on OUR doors only ─────────────────────────
	AppConnect::note_own_connect( $wcb_user_id, $wcb_app_id );
	\WP_Application_Passwords::create_new_application_password(
		$wcb_user_id,
		array(
			'name'   => 'Career Board',
			'app_id' => $wcb_app_id,
		)
	);

	$wcb_rows = array();
	foreach ( \WP_Application_Passwords::get_user_application_passwords( $wcb_user_id ) as $wcb_row ) {
		if ( $wcb_app_id === ( $wcb_row['app_id'] ?? '' ) ) {
			$wcb_rows[] = $wcb_row;
		}
	}
	wcb_auth_check( 'replace.one-row-per-install', 1 === count( $wcb_rows ), count( $wcb_rows ) . ' rows for one app_id' );

	\WP_Application_Passwords::create_new_application_password( $wcb_user_id, array( 'name' => 'Hand-made' ) );
	AppConnect::note_own_connect( $wcb_user_id, $wcb_app_id );
	\WP_Application_Passwords::create_new_application_password(
		$wcb_user_id,
		array(
			'name'   => 'Career Board',
			'app_id' => $wcb_app_id,
		)
	);
	$wcb_all = \WP_Application_Passwords::get_user_application_passwords( $wcb_user_id );
	wcb_auth_check( 'replace.handmade-untouched', 2 === count( $wcb_all ), count( $wcb_all ) . ' rows total (want hand-made + one app row)' );

	// A third-party app sending the same app_id from another device is not ours: both rows stay.
	\WP_Application_Passwords::create_new_application_password(
		$wcb_user_id,
		array(
			'name'   => 'Other app',
			'app_id' => $wcb_app_id,
		)
	);
	$wcb_all = \WP_Application_Passwords::get_user_application_passwords( $wcb_user_id );
	wcb_auth_check( 'replace.third-party-kept', 3 === count( $wcb_all ), count( $wcb_all ) . ' rows total (want the unmarked mint added, nothing pruned)' );

	// Core's authorize screen opened for OUR scheme marks the mint: it replaces every older row of the install.
	( new AppConnect() )->note_core_connect(
		new \WP_Error(),
		array(
			'app_id'      => $wcb_app_id,
			'success_url' => AppConnect::schemes()[0] . '://auth',
		),
		get_userdata( $wcb_user_id )
	);
	\WP_Application_Passwords::create_new_application_password(
		$wcb_user_id,
		array(
			'name'   => 'Career Board',
			'app_id' => $wcb_app_id,
		)
	);
	$wcb_all = \WP_Application_Passwords::get_user_application_passwords( $wcb_user_id );
	wcb_auth_check( 'replace.core-screen-our-scheme', 2 === count( $wcb_all ), count( $wcb_all ) . ' rows total (want hand-made + one app row)' );

	wp_delete_user( $wcb_user_id );
}

// Sections 1-6 are done with the opt-in; hand the site back before section 7,
// which asserts the DEFAULT and must not see a value we set.
update_option( 'wcb_settings', $wcb_settings_snapshot );
wp_cache_flush();

// ─────────────────────────────────────────────────────────
// 7. The owner switch, the revoke route, and the IP bucket.
//
// Added with the 1.7.1 hardening. Each case guards a thing that was wrong:
// the exchange shipped ON with no settings field to turn it off, the app could
// mint a credential but never destroy one, and the per-IP throttle keyed on
// REMOTE_ADDR, which behind a proxy is one bucket for the whole membership.
// ─────────────────────────────────────────────────────────
{
	$wcb_settings_before = get_option( 'wcb_settings', array() );

	// --- 7a. Default ON (1.9.1), explicit off stays off, closed when the app is off. ---
	// In-process (rest_do_request) so the app and TLS state are the test's own, not the site's.
	add_filter( 'wp_is_application_passwords_available', '__return_true' );
	add_filter( 'wcb_app_enabled', '__return_true', 99 );

	$wcb_user_id = wp_insert_user(
		array(
			'user_login' => 'wcbqamember' . wp_generate_password( 4, false, false ),
			'user_pass'  => 'QaPass!Known123',
			'user_email' => 'unused@example.test',
			'role'       => 'wcb_candidate',
		)
	);
	$wcb_user = get_user_by( 'ID', $wcb_user_id );
	wp_update_user( array( 'ID' => $wcb_user_id, 'user_email' => $wcb_user->user_login . '@example.org' ) );
	$wcb_user = get_user_by( 'ID', $wcb_user_id );
	$wcb_pw   = 'QaPass!Known123';

	$wcb_call = static function ( string $login, string $pw, string $ip ) {
		$_SERVER['REMOTE_ADDR'] = $ip;
		$req                    = new WP_REST_Request( 'POST', '/wcb/v1/auth/app-password' );
		$req->set_body_params( array( 'username' => $login, 'password' => $pw, 'app_id' => wp_generate_uuid4() ) );
		$res = rest_do_request( $req );
		return array( $res->get_status(), (array) $res->get_data() );
	};
	$wcb_rows = static fn() => count( \WP_Application_Passwords::get_user_application_passwords( $wcb_user_id ) );

	$wcb_s = (array) $wcb_settings_before;
	unset( $wcb_s['app_password_login'] );
	update_option( 'wcb_settings', $wcb_s );
	wp_cache_flush();

	wcb_auth_check( 'switch.default-on', true === AppCredentials::is_enabled(), 'a site that never saved the setting gets the owner default: on' );
	$wcb_cfg = ( rest_do_request( new WP_REST_Request( 'GET', '/wcb/v1/settings/app-config' ) ) )->get_data();
	wcb_auth_check( 'switch.config-says-on', true === ( $wcb_cfg['auth']['password'] ?? null ) && true === ( $wcb_cfg['password_login'] ?? null ) );
	list( $wcb_status, $wcb_body ) = $wcb_call( $wcb_user->user_login, $wcb_pw, '198.51.100.1' );
	wcb_auth_check( 'switch.route-mints-when-unset', 200 === $wcb_status && 1 === $wcb_rows(), "status {$wcb_status}" );

	$wcb_s['app_password_login'] = false;
	update_option( 'wcb_settings', $wcb_s );
	wp_cache_flush();
	list( $wcb_status, $wcb_body ) = $wcb_call( $wcb_user->user_login, $wcb_pw, '198.51.100.2' );
	wcb_auth_check( 'switch.explicit-off-stays-off', false === AppCredentials::is_enabled() && 403 === $wcb_status && 'wcb_app_passwords_off' === ( $wcb_body['code'] ?? '' ) && 1 === $wcb_rows(), "status {$wcb_status}" );

	unset( $wcb_s['app_password_login'] );
	update_option( 'wcb_settings', $wcb_s );
	wp_cache_flush();
	remove_filter( 'wcb_app_enabled', '__return_true', 99 );
	add_filter( 'wcb_app_enabled', '__return_false', 99 );
	$wcb_cfg = ( rest_do_request( new WP_REST_Request( 'GET', '/wcb/v1/settings/app-config' ) ) )->get_data();
	list( $wcb_status, $wcb_body ) = $wcb_call( $wcb_user->user_login, $wcb_pw, '198.51.100.3' );
	wcb_auth_check(
		'switch.closed-when-app-off',
		false === ( $wcb_cfg['app_enabled'] ?? null ) && false === ( $wcb_cfg['password_login'] ?? null ) && 403 === $wcb_status && 1 === $wcb_rows(),
		"status {$wcb_status}: advertised and enforced state must agree"
	);
	remove_filter( 'wcb_app_enabled', '__return_false', 99 );
	add_filter( 'wcb_app_enabled', '__return_true', 99 );

	// A second factor: the password is right, so no failure is counted and no credential is minted.
	add_filter( 'wcb_app_password_requires_interactive', '__return_true' );
	list( $wcb_status, $wcb_body ) = $wcb_call( $wcb_user->user_login, $wcb_pw, '198.51.100.4' );
	remove_filter( 'wcb_app_password_requires_interactive', '__return_true' );
	wcb_auth_check( 'second-factor.refuses-mint', 409 === $wcb_status && 'wcb_second_factor' === ( $wcb_body['code'] ?? '' ) && 1 === $wcb_rows(), "status {$wcb_status}" );
	wcb_auth_check( 'second-factor.not-a-failed-attempt', ! AppCredentials::is_locked_out( 'typed:' . strtolower( $wcb_user->user_login ) ) );

	// Staff always sign in on the website; so does every member where another plugin owns sign-in.
	$wcb_ed = wp_insert_user( array( 'user_login' => 'wcbqaed' . wp_generate_password( 4, false, false ), 'user_pass' => $wcb_pw, 'user_email' => 'wcbqaed' . wp_generate_password( 4, false, false ) . '@example.test', 'role' => 'editor' ) );
	list( $wcb_status, $wcb_body ) = $wcb_call( get_user_by( 'ID', $wcb_ed )->user_login, $wcb_pw, '198.51.100.5' );
	wcb_auth_check( 'second-factor.editor-sent-to-website', 409 === $wcb_status && 'wcb_second_factor' === ( $wcb_body['code'] ?? '' ) && 0 === count( \WP_Application_Passwords::get_user_application_passwords( $wcb_ed ) ), "status {$wcb_status}" );
	wp_delete_user( $wcb_ed );
	$wcb_owner = static fn( $info ) => array_merge( (array) $info, array( 'owner' => 'other-plugin' ) );
	add_filter( 'wcb_app_connect_bridge', $wcb_owner );
	list( $wcb_status, $wcb_body ) = $wcb_call( $wcb_user->user_login, $wcb_pw, '198.51.100.6' );
	remove_filter( 'wcb_app_connect_bridge', $wcb_owner );
	wcb_auth_check( 'second-factor.other-plugin-owns-sign-in', 409 === $wcb_status && 1 === $wcb_rows(), "status {$wcb_status}" );

	// Owner rule: our own bridge mints; BuddyNext without its 2FA service and any other owner go to the website.
	// (BuddyNext confirming "no second factor" needs its class; not stubbed here.)
	foreach ( array( 'buddynext' => '198.51.100.7', 'some-other-plugin' => '198.51.100.8' ) as $wcb_o => $wcb_oip ) {
		$wcb_owner = static fn( $info ) => array_merge( (array) $info, array( 'owner' => $wcb_o ) );
		add_filter( 'wcb_app_connect_bridge', $wcb_owner );
		list( $wcb_status, ) = $wcb_call( $wcb_user->user_login, $wcb_pw, $wcb_oip );
		remove_filter( 'wcb_app_connect_bridge', $wcb_owner );
		wcb_auth_check( "second-factor.owner-{$wcb_o}-fails-closed", ( class_exists( '\\BuddyNext\\Auth\\TwoFactorService' ) && 'buddynext' === $wcb_o ) || 409 === $wcb_status, "status {$wcb_status}" );
	}

	// Lockout is per IP and per typed login, like wp-login.php: five wrong tries lock that exact login (429) and no
	// other spelling of the account; success clears the typed bucket.
	foreach ( range( 0, 4 ) as $wcb_i ) {
		$wcb_call( $wcb_user->user_login, 'wrong-' . $wcb_i, '203.0.113.' . ( 70 + $wcb_i ) );
	}
	list( $wcb_s1, ) = $wcb_call( $wcb_user->user_login, $wcb_pw, '203.0.113.90' );
	list( $wcb_s2, ) = $wcb_call( $wcb_user->user_email, $wcb_pw, '203.0.113.91' );
	wcb_auth_check( 'ratelimit.typed-login-locks-429', 429 === $wcb_s1 && 200 === $wcb_s2, "typed {$wcb_s1}, other spelling {$wcb_s2}" );
	AppCredentials::clear_failures( 'typed:' . strtolower( $wcb_user->user_login ) );
	AppCredentials::clear_failures( 'typed:' . strtolower( $wcb_user->user_email ) );
	$wcb_rows_now = $wcb_rows();

	// BuddyNext's second factor is asked even when Career Board owns the bridge.
	if ( ! class_exists( '\\BuddyNext\\Auth\\TwoFactorService', false ) ) {
		eval( 'namespace BuddyNext\\Auth; final class TwoFactorService { public static array $enabled = array(); public static function is_enabled( int $id ): bool { return in_array( $id, self::$enabled, true ); } public static function is_required_for( $user ): bool { return false; } }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test stub of an optional plugin.
		$wcb_bn_stub = true;
	}
	\BuddyNext\Auth\TwoFactorService::$enabled = array( $wcb_user_id );
	list( $wcb_status, ) = $wcb_call( $wcb_user->user_login, $wcb_pw, '198.51.100.9' );
	\BuddyNext\Auth\TwoFactorService::$enabled = array();
	wcb_auth_check( 'second-factor.buddynext-asked-when-we-own-the-bridge', 409 === $wcb_status && $wcb_rows_now === $wcb_rows(), "status {$wcb_status}" );

	// Second factors: each plugin is asked of every member; one that throws counts as yes. Stubs carry a switch each.
	// phpcs:disable Squiz.PHP.Eval.Discouraged -- stubs of optional third-party plugins.
	if ( ! class_exists( '\\WordfenceLS\\Controller_Users', false ) ) {
		eval( 'namespace WordfenceLS; final class Controller_Users { public static bool $requires = false; public static function shared(): self { return new self(); } public function has_2fa_active( $u ): bool { return false; } public function requires_2fa( $u ): bool { return self::$requires; } }' );
	}
	if ( ! class_exists( '\\WP2FA\\Admin\\Helpers\\User_Helper', false ) ) {
		eval( 'namespace WP2FA\\Admin\\Helpers; final class User_Helper { public static bool $enforced = false; public static function is_user_using_two_factor( $id ): bool { return false; } public static function is_enforced( $id, $x = false ): bool { return self::$enforced; } }' );
	}
	if ( ! class_exists( 'ITSEC_Two_Factor', false ) ) {
		eval( 'final class ITSEC_Two_Factor { public static bool $requires = false; public static function get_instance(): self { return new self(); } public function is_user_using_two_factor( $id ): bool { return false; } public function user_requires_two_factor( $id ): bool { return self::$requires; } }' );
	}
	if ( ! class_exists( 'Two_Factor_Core', false ) ) {
		eval( 'final class Two_Factor_Core { public static bool $throw = false; public static function is_user_using_two_factor( $id ): bool { if ( self::$throw ) { throw new \\RuntimeException( "boom" ); } return false; } }' );
	}
	// phpcs:enable Squiz.PHP.Eval.Discouraged
	$wcb_factors = array(
		'wordfence-role'    => static function ( bool $on ): void {
			\WordfenceLS\Controller_Users::$requires = $on;
		},
		'wp2fa-enforced'    => static function ( bool $on ): void {
			\WP2FA\Admin\Helpers\User_Helper::$enforced = $on;
		},
		'solid-required'    => static function ( bool $on ): void {
			\ITSEC_Two_Factor::$requires = $on;
		},
		'plugin-that-throws' => static function ( bool $on ): void {
			\Two_Factor_Core::$throw = $on;
		},
		'aios'              => static function ( bool $on ): void {
			if ( $on ) {
				$GLOBALS['simba_two_factor_authentication'] = new class() {
					public function is_activated_for_user( $id ): bool {
						return true;
					}
					public function is_activated_by_user( $id ): bool {
						return true;
					}
				};
			} else {
				unset( $GLOBALS['simba_two_factor_authentication'] );
			}
		},
	);
	foreach ( $wcb_factors as $wcb_name => $wcb_set ) {
		$wcb_set( true );
		list( $wcb_status, ) = $wcb_call( $wcb_user->user_login, $wcb_pw, '198.51.100.' . ( 100 + array_search( $wcb_name, array_keys( $wcb_factors ), true ) ) );
		$wcb_set( false );
		wcb_auth_check( "second-factor.{$wcb_name}", 409 === $wcb_status && $wcb_rows_now === $wcb_rows(), "status {$wcb_status}" );
	}

	// A valid auth cookie on the request never stands in for the typed login ("0" counts as blank).
	$wcb_cookie_user = get_user_by( 'ID', $wcb_user_id );
	$_COOKIE[ AUTH_COOKIE ] = wp_generate_auth_cookie( $wcb_cookie_user->ID, time() + HOUR_IN_SECONDS, 'auth' );
	$wcb_cookie_ok = true;
	foreach ( array( array( '0', '0' ), array( $wcb_user->user_login, '0' ) ) as $wcb_i => $wcb_pair ) {
		list( $wcb_status, ) = $wcb_call( $wcb_pair[0], $wcb_pair[1], '198.51.101.' . $wcb_i );
		$wcb_cookie_ok       = $wcb_cookie_ok && 401 === $wcb_status;
	}
	unset( $_COOKIE[ AUTH_COOKIE ] );
	wcb_auth_check( 'cookie.never-stands-in', $wcb_cookie_ok && $wcb_rows_now === $wcb_rows() );

	// A response that carries the credential is never cacheable.
	$wcb_req = new WP_REST_Request( 'POST', '/wcb/v1/auth/app-password' );
	$_SERVER['REMOTE_ADDR'] = '198.51.101.50';
	$wcb_req->set_body_params( array( 'username' => $wcb_user->user_login, 'password' => $wcb_pw, 'app_id' => wp_generate_uuid4() ) );
	$wcb_ok_res = rest_do_request( $wcb_req );
	wcb_auth_check( 'mint.no-store', 200 === $wcb_ok_res->get_status() && 'no-store' === ( $wcb_ok_res->get_headers()['Cache-Control'] ?? '' ), 'status ' . $wcb_ok_res->get_status() );
	$wcb_rows_now = $wcb_rows();

	// A blank login or password never reaches wp_authenticate() (core falls through to cookie auth for it).
	$wcb_reached = 0;
	$wcb_spy     = static function ( $user ) use ( &$wcb_reached ) {
		++$wcb_reached;
		return $user;
	};
	add_filter( 'authenticate', $wcb_spy, 1 );
	$wcb_blank = array();
	foreach ( array( array( '', $wcb_pw ), array( $wcb_user->user_login, '' ), array( $wcb_user->user_login, '   ' ), array( $wcb_user->user_login, '0' ) ) as $wcb_i => $wcb_pair ) {
		$wcb_blank[] = $wcb_call( $wcb_pair[0], $wcb_pair[1], '198.51.100.' . ( 30 + $wcb_i ) );
	}
	remove_filter( 'authenticate', $wcb_spy, 1 );
	$wcb_blank_ok = 0 === $wcb_reached;
	foreach ( $wcb_blank as $wcb_r ) {
		$wcb_blank_ok = $wcb_blank_ok && 401 === $wcb_r[0] && 'wcb_login_failed' === ( $wcb_r[1]['code'] ?? '' );
	}
	wcb_auth_check( 'blank.uniform-401-before-authenticate', $wcb_blank_ok && $wcb_rows() === $wcb_rows(), "authenticate ran {$wcb_reached} times" );
	AppCredentials::clear_failures( 'typed:' . strtolower( $wcb_user->user_login ) );
	AppCredentials::clear_failures( 'typed:' );

	// Counters of an earlier run within 15 minutes would lock these names out.
	foreach ( array_merge( array( '0' ), array_map( static fn( $n ) => 'ghost' . $n, range( 1, 31 ) ) ) as $wcb_name ) {
		AppCredentials::clear_failures( 'typed:' . $wcb_name );
	}

	// Successes never count: 25 correct sign-ins from one address all succeed (the old 20-an-hour ceiling stops at 21).
	$wcb_all_ok = true;
	foreach ( range( 1, 25 ) as $wcb_n ) {
		list( $wcb_status, ) = $wcb_call( $wcb_user->user_login, $wcb_pw, '198.51.100.200' );
		$wcb_all_ok          = $wcb_all_ok && 200 === $wcb_status;
	}
	wcb_auth_check( 'ip.25-correct-sign-ins-all-succeed', $wcb_all_ok );
	foreach ( \WP_Application_Passwords::get_user_application_passwords( $wcb_user_id ) as $wcb_row ) {
		\WP_Application_Passwords::delete_application_password( $wcb_user_id, $wcb_row['uuid'] );
	}
	AppCredentials::clear_failures( 'ip:198.51.100.200' );

	// The IP counts failures only: 30 failures (different logins, so no per-login lock) lock the 31st.
	$wcb_ip_seq = array();
	foreach ( range( 1, 31 ) as $wcb_n ) {
		// Another plugin's own sign-in limiter on a dev site can answer first; keep it out of this count.
		$GLOBALS['wpdb']->query( "DELETE FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE '%wbcom_ee_login_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wcb_ip_seq[] = $wcb_call( 'ghost' . $wcb_n, 'wrong', '198.51.100.201' )[0];
	}
	wcb_auth_check( 'ip.31st-failure-is-429', 429 === $wcb_ip_seq[30] && 401 === $wcb_ip_seq[29], wp_json_encode( array_slice( $wcb_ip_seq, 28 ) ) );
	AppCredentials::clear_failures( 'ip:198.51.100.201' );
	$wcb_rows_now = $wcb_rows();

	// app-config advertises password sign-in only while the route would accept it.
	$wcb_cfg_set = static function ( bool $on ) {
		$s                         = (array) get_option( 'wcb_settings', array() );
		$s['app_password_login']   = $on;
		update_option( 'wcb_settings', $s );
		wp_cache_flush();
		$cfg = ( rest_do_request( new WP_REST_Request( 'GET', '/wcb/v1/settings/app-config' ) ) )->get_data();
		return array( $cfg['auth']['password'] ?? null, $cfg['password_login'] ?? null );
	};
	wcb_auth_check( 'config.password-on-when-switch-on', array( true, true ) === $wcb_cfg_set( true ) );
	wcb_auth_check( 'config.password-off-when-switch-off', array( false, false ) === $wcb_cfg_set( false ) );
	add_filter( 'wp_is_application_passwords_available', '__return_false', 99 );
	$wcb_https_off = $wcb_cfg_set( true );
	remove_filter( 'wp_is_application_passwords_available', '__return_false', 99 );
	wcb_auth_check( 'config.password-off-without-https', array( false, false ) === $wcb_https_off );
	$wcb_cfg_set( true );

	// A success mid-run never resets the IP: 29 wrong, 1 right, 1 wrong gives a 429 on the next try; and it clears typed.
	$wcb_ip_mid = array();
	foreach ( range( 1, 29 ) as $wcb_n ) {
		$GLOBALS['wpdb']->query( "DELETE FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE '%wbcom_ee_login_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wcb_call( 'ghost' . $wcb_n, 'wrong', '198.51.100.210' );
	}
	$wcb_mid_ok = $wcb_call( $wcb_user->user_login, $wcb_pw, '198.51.100.210' )[0];
	$GLOBALS['wpdb']->query( "DELETE FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE '%wbcom_ee_login_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wcb_mid_bad  = $wcb_call( 'ghost30', 'wrong', '198.51.100.210' )[0];
	$wcb_mid_next = $wcb_call( 'ghost31', 'wrong', '198.51.100.210' )[0];
	wcb_auth_check( 'ip.success-mid-run-does-not-reset-it', 200 === $wcb_mid_ok && 401 === $wcb_mid_bad && 429 === $wcb_mid_next, "{$wcb_mid_ok}/{$wcb_mid_bad}/{$wcb_mid_next}" );
	AppCredentials::clear_failures( 'ip:198.51.100.210' );
	foreach ( \WP_Application_Passwords::get_user_application_passwords( $wcb_user_id ) as $wcb_row ) {
		\WP_Application_Passwords::delete_application_password( $wcb_user_id, $wcb_row['uuid'] );
	}
	$wcb_rows_now = $wcb_rows();
	foreach ( range( 1, 4 ) as $wcb_n ) {
		$wcb_call( $wcb_user->user_login, 'wrong' . $wcb_n, '198.51.100.211' );
	}
	$wcb_call( $wcb_user->user_login, $wcb_pw, '198.51.100.212' );
	wcb_auth_check( 'typed.success-clears-it', false === get_transient( 'wcb_apw_fail_' . md5( wp_salt() . 'typed:' . strtolower( $wcb_user->user_login ) ) ) );
	foreach ( \WP_Application_Passwords::get_user_application_passwords( $wcb_user_id ) as $wcb_row ) {
		\WP_Application_Passwords::delete_application_password( $wcb_user_id, $wcb_row['uuid'] );
	}
	$wcb_rows_now = $wcb_rows();

	// A login core would rewrite never reaches the account, even with the right password.
	$wcb_login = $wcb_user->user_login;
	$wcb_bad   = array( $wcb_user->user_email . '&amp;', $wcb_user->user_email . '&nbsp;', ' ' . $wcb_login . ' ', $wcb_login . '%4&a;1@example.org', $wcb_login . '%4%4&a;11' );
	$wcb_ok    = true;
	foreach ( $wcb_bad as $wcb_i => $wcb_spelling ) {
		list( $wcb_status, $wcb_body ) = $wcb_call( $wcb_spelling, $wcb_pw, '203.0.113.' . ( 10 + $wcb_i ) );
		$wcb_ok = $wcb_ok && 401 === $wcb_status && 'wcb_login_failed' === ( $wcb_body['code'] ?? '' );
	}
	wcb_auth_check( 'ratelimit.rewritten-spellings-refused', $wcb_ok && $wcb_rows_now === $wcb_rows(), 'right password, rewritten login: uniform 401, nothing minted' );
	wcb_auth_check( 'ratelimit.refusal-not-a-failure', ! AppCredentials::is_locked_out( 'typed:' . strtolower( $wcb_login ) ) );
	list( $wcb_status, ) = $wcb_call( str_repeat( 'a', 101 ), $wcb_pw, '203.0.113.50' );
	wcb_auth_check( 'ratelimit.overlong-login-refused', 401 === $wcb_status && $wcb_rows_now === $wcb_rows(), "status {$wcb_status}" );

	remove_filter( 'wcb_app_enabled', '__return_true', 99 );
	remove_filter( 'wp_is_application_passwords_available', '__return_true' );
	foreach ( \WP_Application_Passwords::get_user_application_passwords( $wcb_user_id ) as $wcb_row ) {
		\WP_Application_Passwords::delete_application_password( $wcb_user_id, $wcb_row['uuid'] );
	}

	// --- 7b. The setting is what flips it. --------------------------------
	$wcb_s['app_password_login'] = true;
	update_option( 'wcb_settings', $wcb_s );
	wp_cache_flush();
	add_filter( 'wcb_app_enabled', '__return_true', 99 );
	wcb_auth_check( 'switch.setting-enables', true === AppCredentials::is_enabled() );

	add_filter( 'wcb_app_password_login_enabled', '__return_false', 99 );
	wcb_auth_check( 'switch.filter-overrides', false === AppCredentials::is_enabled() );
	remove_filter( 'wcb_app_password_login_enabled', '__return_false', 99 );
	remove_filter( 'wcb_app_enabled', '__return_true', 99 );

	// --- 7c. Revocation. --------------------------------------------------
	// wp_authenticate_application_password() early-returns outside a REST
	// context, so without this filter the before and after read the same and
	// the case proves nothing.
	add_filter( 'application_password_is_api_request', '__return_true' );
	add_filter( 'wp_is_application_passwords_available', '__return_true' );

	$wcb_a = \WP_Application_Passwords::create_new_application_password( $wcb_user_id, array( 'name' => 'QA A', 'app_id' => 'qa-a' ) );
	$wcb_b = \WP_Application_Passwords::create_new_application_password( $wcb_user_id, array( 'name' => 'QA B', 'app_id' => 'qa-b' ) );

	wp_set_current_user( 0 );
	$wcb_authed = wp_authenticate_application_password( null, $wcb_user->user_login, $wcb_a[0] );
	wcb_auth_check( 'revoke.can-authenticate-first', $wcb_authed instanceof WP_User );

	if ( $wcb_authed instanceof WP_User ) {
		wp_set_current_user( $wcb_authed->ID );

		$wcb_res  = rest_do_request( new WP_REST_Request( 'DELETE', '/wcb/v1/auth/app-password' ) );
		$wcb_data = (array) $wcb_res->get_data();
		wcb_auth_check(
			'revoke.reports-success',
			200 === $wcb_res->get_status() && true === ( $wcb_data['revoked'] ?? false ),
			'status ' . $wcb_res->get_status() . ' ' . wp_json_encode( $wcb_data )
		);

		$wcb_left = wp_list_pluck( \WP_Application_Passwords::get_user_application_passwords( $wcb_user_id ), 'uuid' );
		wcb_auth_check( 'revoke.kills-the-authenticating-row', ! in_array( $wcb_a[1]['uuid'], $wcb_left, true ) );
		wcb_auth_check( 'revoke.spares-the-other-row', in_array( $wcb_b[1]['uuid'], $wcb_left, true ) );

		wp_set_current_user( 0 );
		wcb_auth_check(
			'revoke.dead-credential-cannot-authenticate',
			is_wp_error( wp_authenticate_application_password( null, $wcb_user->user_login, $wcb_a[0] ) )
		);
	}

	// A cookie-authenticated caller has no app password; that is not a failure.
	// Sign-out must never error, or the app is stuck signed in.
	wp_set_current_user( $wcb_user_id );
	$wcb_noop = rest_do_request( new WP_REST_Request( 'DELETE', '/wcb/v1/auth/app-password' ) );
	wcb_auth_check(
		'revoke.safe-noop-under-cookie-auth',
		200 === $wcb_noop->get_status() && false === ( (array) $wcb_noop->get_data() )['revoked'],
		'status ' . $wcb_noop->get_status()
	);

	remove_filter( 'application_password_is_api_request', '__return_true' );
	remove_filter( 'wp_is_application_passwords_available', '__return_true' );

	// --- 7d. The IP bucket is the client, not the proxy. ------------------
	$wcb_remote_before = $_SERVER['REMOTE_ADDR'] ?? null;
	$_SERVER['REMOTE_ADDR']            = '203.0.113.9';
	$_SERVER['HTTP_CF_CONNECTING_IP']  = '198.51.100.7';

	wcb_auth_check(
		'ip.forwarded-header-ignored-by-default',
		'203.0.113.9' === AppCredentials::client_ip(),
		'an unvalidated forwarded header is attacker-controlled'
	);

	add_filter( 'wcb_app_password_client_ip_header', static fn() => 'HTTP_CF_CONNECTING_IP' );
	wcb_auth_check( 'ip.opted-in-header-used', '198.51.100.7' === AppCredentials::client_ip() );

	// The client writes the left end of a chain, so only the hop the site's
	// own proxy appended (the right end) can be trusted.
	$_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.7, 203.0.113.1';
	wcb_auth_check( 'ip.rightmost-of-chain', '203.0.113.1' === AppCredentials::client_ip(), 'a spoofed left hop is not the client IP' );

	// Two proxies (CDN, then load balancer): the client is one hop further in.
	$_SERVER['HTTP_CF_CONNECTING_IP'] = '192.0.2.50, 198.51.100.7, 203.0.113.1';
	add_filter( 'wcb_client_ip_trusted_hops', static fn() => 2 );
	wcb_auth_check( 'ip.trusted-hops-two', '198.51.100.7' === AppCredentials::client_ip(), 'behind two proxies the CDN edge is not the client IP' );
	add_filter( 'wcb_client_ip_trusted_hops', static fn() => 9 );
	wcb_auth_check( 'ip.trusted-hops-short-chain', '192.0.2.50' === AppCredentials::client_ip(), 'a chain shorter than the hop count reads its left end' );
	remove_all_filters( 'wcb_client_ip_trusted_hops' );

	$_SERVER['HTTP_CF_CONNECTING_IP'] = 'not-an-ip; DROP TABLE';
	wcb_auth_check(
		'ip.malformed-falls-back',
		'203.0.113.9' === AppCredentials::client_ip(),
		'a bad header must never become a rate-limit bucket key'
	);
	remove_all_filters( 'wcb_app_password_client_ip_header' );

	unset( $_SERVER['HTTP_CF_CONNECTING_IP'] );
	if ( null !== $wcb_remote_before ) {
		$_SERVER['REMOTE_ADDR'] = $wcb_remote_before;
	}

	// --- 7e. Both throttle ceilings are tunable. --------------------------

	add_filter( 'wcb_app_password_max_failures', static fn() => 2 );
	$wcb_bucket = 'user:qa-' . wp_generate_password( 6, false );
	AppCredentials::record_failure( $wcb_bucket );
	$wcb_after_one = AppCredentials::is_locked_out( $wcb_bucket );
	AppCredentials::record_failure( $wcb_bucket );
	$wcb_after_two = AppCredentials::is_locked_out( $wcb_bucket );
	wcb_auth_check( 'throttle.failure-ceiling-filterable', ! $wcb_after_one && $wcb_after_two );
	AppCredentials::clear_failures( $wcb_bucket );
	wcb_auth_check( 'throttle.clear-releases-lock', ! AppCredentials::is_locked_out( $wcb_bucket ) );
	remove_all_filters( 'wcb_app_password_max_failures' );

	wp_delete_user( $wcb_user_id );
	update_option( 'wcb_settings', $wcb_settings_before );
	wp_cache_flush();
}

$wcb_tally = wcb_auth_check();

echo "\n{$wcb_tally['pass']} passed, {$wcb_tally['fail']} failed\n";

exit( $wcb_tally['fail'] > 0 ? 1 : 0 );
