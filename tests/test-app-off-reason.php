<?php
/**
 * When the app is off because Pro or its licence is missing, every surface names that
 * reason: the sign-in route's 403, the app-config `disabled` block and the Settings >
 * Mobile App notice. The owner's own switch keeps its own message (1.9.3).
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-app-off-reason.php
 *
 * Changes nothing on the site: the states are forced with filters and removed after.
 *
 * @package WP_Career_Board
 */

// phpcs:disable
if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

$pass = 0;
$fail = 0;
$ok   = static function ( bool $good, string $what ) use ( &$pass, &$fail ): void {
	$good ? ++$pass : ++$fail;
	WP_CLI::log( ( $good ? '  PASS: ' : '  FAIL: ' ) . $what );
};

// [ Pro active, licensed, owner's switch ] => expected reason.
$state = array( true, true, true );
// Closures by reference: an arrow function would copy $state once and never see a change.
$force = array(
	'wcb_pro_active'                        => static function () use ( &$state ) {
		return $state[0];
	},
	'wcb_pro_licensed'                      => static function () use ( &$state ) {
		return $state[1];
	},
	'wcb_app_enabled'                       => static function () use ( &$state ) {
		return $state[0] && $state[1];
	},
	'wcb_app_password_login_enabled'        => static function ( $on ) use ( &$state ) {
		return $on && $state[2];
	},
	'wp_is_application_passwords_available' => '__return_true',
);
foreach ( $force as $hook => $cb ) {
	add_filter( $hook, $cb, 999 );
}

$sign_in = static function (): array {
	$_SERVER['REMOTE_ADDR'] = '198.51.100.' . wp_rand( 10, 250 );
	$req                    = new WP_REST_Request( 'POST', '/wcb/v1/auth/app-password' );
	$req->set_body_params( array( 'username' => 'nobody' . wp_rand(), 'password' => 'x', 'app_id' => wp_generate_uuid4() ) );
	$res = rest_do_request( $req );
	return array( $res->get_status(), (array) $res->get_data() );
};
$tab = static function (): string {
	ob_start();
	( new \WCB\Admin\AdminSettings() )->render_mobile_app_tab();
	return (string) ob_get_clean();
};
$config = static fn(): array => (array) rest_do_request( new WP_REST_Request( 'GET', '/wcb/v1/settings/app-config' ) )->get_data();

wp_set_current_user( (int) ( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] ?? 0 ) );

// 1. Free only: Pro named everywhere.
$state            = array( false, false, true );
list( $st, $body ) = $sign_in();
$ok( 403 === $st && 'pro_inactive' === ( $body['data']['reason'] ?? '' ) && str_contains( (string) ( $body['message'] ?? '' ), 'Pro' ), "Free only: 403 names Pro ({$st}: " . ( $body['message'] ?? '' ) . ')' );
$ok( ! str_contains( (string) ( $body['message'] ?? '' ), 'turned off' ), 'Free only: 403 does not blame the owner\'s switch' );
$ok( 'pro_inactive' === ( $config()['disabled']['code'] ?? '' ), 'Free only: app-config disabled code pro_inactive' );
$html = $tab();
$ok( str_contains( $html, 'notice-warning' ) && str_contains( $html, 'needs WP Career Board Pro with a valid licence' ), 'Free only: Mobile App tab says the app needs Pro and a licence' );

// 2. Pro without a valid licence: the licence named, with a link to the License tab.
$state            = array( true, false, true );
list( $st, $body ) = $sign_in();
$ok( 403 === $st && 'licence_inactive' === ( $body['data']['reason'] ?? '' ) && str_contains( (string) ( $body['message'] ?? '' ), 'licence' ), "No licence: 403 names the licence ({$st}: " . ( $body['message'] ?? '' ) . ')' );
$ok( 'licence_inactive' === ( $config()['disabled']['code'] ?? '' ), 'No licence: app-config disabled code licence_inactive' );
$html = $tab();
$ok( str_contains( $html, 'needs a valid WP Career Board Pro licence' ) && str_contains( $html, 'data-wcb-goto-section="license"' ), 'No licence: Mobile App tab names the licence and links License' );

// 3. Negative: Pro and licence fine, owner's switch off - the switch is named, no Pro notice.
$state            = array( true, true, false );
list( $st, $body ) = $sign_in();
$ok( 403 === $st && 'switched_off' === ( $body['data']['reason'] ?? '' ) && str_contains( (string) ( $body['message'] ?? '' ), 'turned off app sign-in' ), "Switch off: 403 names the switch ({$st})" );
$ok( ! array_key_exists( 'disabled', $config() ), 'Switch off: app-config has no disabled block (the app itself is on)' );
$ok( ! str_contains( $tab(), 'notice-warning' ), 'Switch off: no Pro notice on the Mobile App tab' );

// 4. Negative: everything on - no notice, no reason.
$state = array( true, true, true );
$ok( '' === \WCB\Auth\AppConnect::off_reason() && ! str_contains( $tab(), 'notice-warning' ), 'All on: no reason, no notice' );

foreach ( $force as $hook => $cb ) {
	remove_filter( $hook, $cb, 999 );
}

WP_CLI::log( "app-off-reason: {$pass} passed, {$fail} failed" );
if ( $fail > 0 ) {
	exit( 1 );
}
