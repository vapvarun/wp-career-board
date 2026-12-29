<?php
/**
 * A guest's application: email as typed, emails they can use, a readable title (1.9.0).
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-guest-application.php
 *
 * Pins: an email that changes when cleaned is refused, for guests and sign-ups;
 * the status email's button opens a page a guest can use; new applications are
 * titled with names, not numbers.
 *
 * @package WP_Career_Board
 */

// phpcs:disable
if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

$undo = require __DIR__ . '/rollback.php';
$pass = 0;
$fail = 0;
$ok   = static function ( bool $c, string $l ) use ( &$pass, &$fail ): void {
	$c ? ++$pass : ++$fail;
	WP_CLI::log( ( $c ? '  PASS: ' : '  FAIL: ' ) . $l );
};
$mail = array();
add_filter( 'pre_wp_mail', static function ( $short, array $atts ) use ( &$mail ) {
	$mail[] = $atts;
	return true;
}, PHP_INT_MAX, 2 );
add_filter( 'wcb_application_form_fields_groups', '__return_empty_array', 99 );
add_filter( 'wcb_registration_rate_limit', '__return_zero' );
add_filter( 'option_wcb_settings', static fn( $s ) => array( 'apply_resume_required' => false, 'apply_require_login' => false ) + (array) $s );
\WCB\Admin\Settings::flush_cache();
add_filter( 'option_wcb_email_settings', '__return_empty_array' );

$call = static function ( string $route, array $params ): array {
	$r = new WP_REST_Request( 'POST', '/wcb/v1' . $route );
	foreach ( $params as $k => $v ) {
		$r->set_param( $k, $v );
	}
	$res = rest_do_request( $r );
	return array( $res->get_status(), (array) $res->get_data() );
};

wp_set_current_user( 0 );
$job = (int) wp_insert_post( array( 'post_type' => 'wcb_job', 'post_status' => 'publish', 'post_title' => 'Gallery & Shop Lead', 'post_author' => 1 ) );

foreach ( array( 'typo@example.com I have three years', 'ty po@example.com', '"typo"@example.com', array( 'a@example.com' ) ) as $typed ) {
	list( $st, $d ) = $call( "/jobs/{$job}/apply", array( 'guest_name' => 'Tariq Haddad', 'guest_email' => $typed ) );
	$ok( 400 === $st && 'A valid email address is required.' === ( $d['message'] ?? '' ), 'refused: ' . wp_json_encode( $typed ) );
}
list( $st, $d ) = $call( "/jobs/{$job}/apply", array( 'guest_name' => 'Tariq Haddad', 'guest_email' => ' Tariq.Haddad+jobs@example.test ' ) );
$app = (int) ( $d['id'] ?? 0 );
$ok( in_array( $st, array( 200, 201 ), true ) && 'Tariq.Haddad+jobs@example.test' === get_post_meta( $app, '_wcb_guest_email', true ), "a good address is saved as typed ({$st} " . ( $d['message'] ?? '' ) . ')' );
$ok( 'Application: Tariq Haddad for Gallery & Shop Lead' === \WCB\Core\Text::title( (string) get_post_field( 'post_title', $app ) ), 'a guest application is titled with names' );

$last = static function ( int $app, string $new = 'reviewing' ) use ( &$mail ): string {
	$mail = array();
	do_action( 'wcb_application_status_changed', $app, 'submitted', $new, '', 0 );
	return implode( '', array_column( array_filter( $mail, static fn( $m ) => 'Tariq.Haddad+jobs@example.test' === $m['to'] ), 'message' ) );
};
$links = static function ( string $html ): array {
	preg_match_all( '/<a href="([^"]+)"[^>]*>([^<]+)</', $html, $m );
	return array_combine( $m[2], array_map( 'html_entity_decode', $m[1] ) );
};
$board    = (int) \WCB\Admin\Pages::get_id( 'jobs_archive_page' );
$board    = $board ? get_permalink( $board ) : home_url( '/' );
$got      = $links( $last( $app ) );
$ok( get_permalink( $job ) === ( $got['View job'] ?? '' ) && ! isset( $got['View My Applications'] ), 'the status email sends a guest to the job page' );
$ok( $board === ( $links( $last( $app, 'rejected' ) )['Browse open jobs'] ?? '' ), 'the not-selected email sends a guest to the jobs page' );
wp_update_post( array( 'ID' => $job, 'post_status' => 'draft' ) );
$ok( $board === ( $links( $last( $app ) )['Browse open jobs'] ?? '' ), 'with the job page gone, to the jobs page' );
wp_update_post( array( 'ID' => $job, 'post_status' => 'publish' ) );

foreach ( array( 'candidates', 'employers' ) as $who ) {
	list( $st ) = $call( "/{$who}/register", array( 'first_name' => 'Ty', 'last_name' => 'Po', 'email' => 'typo@example.com I have', 'password' => wp_generate_password(), 'company_name' => 'Ty Po' ) );
	$ok( 400 === $st && ! email_exists( 'typo@example.comIhave' ), "a mistyped email makes no {$who} account ({$st})" );
}

$member = (int) wp_insert_user( array( 'user_login' => 'wcb-ga-member', 'user_pass' => wp_generate_password(), 'user_email' => 'wcb-ga-member@example.test', 'display_name' => 'Amara Okafor', 'role' => 'wcb_candidate' ) );
wp_set_current_user( $member );
list( , $d ) = $call( "/jobs/{$job}/apply", array( 'cover_letter' => 'Hello' ) );
$mine = (int) ( $d['id'] ?? 0 );
$ok( 'Application: Amara Okafor for Gallery & Shop Lead' === \WCB\Core\Text::title( (string) get_post_field( 'post_title', $mine ) ), 'a member application is titled with names ' . ( $d['message'] ?? '' ) );
$mail = array();
do_action( 'wcb_application_status_changed', $mine, 'submitted', 'reviewing', '', 0 );
$ok( isset( $links( implode( '', array_column( $mail, 'message' ) ) )['View My Applications'] ), 'a member still gets the dashboard button' );
( new \WCB\Modules\Gdpr\GdprModule() )->erase_user_data( 'wcb-ga-member@example.test' );
clean_post_cache( $mine );
$ok( ! str_contains( strtolower( wp_json_encode( get_post( $mine ) ) ), 'okafor' ), 'erasing the member takes the name out of the title and address' );

$undo();
WP_CLI::log( "  Pass: {$pass}  Fail: {$fail}" );
$fail ? WP_CLI::error( "{$fail} test(s) failed." ) : WP_CLI::success( 'Guest application tests passed.' );
