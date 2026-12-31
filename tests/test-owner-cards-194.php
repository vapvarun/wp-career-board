<?php
/**
 * 1.9.4: employer sign-in at wp-login.php, the application email's link, a mistyped Apply Email,
 * what "Delete my account" lists, and the sample accounts in the removal count.
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-owner-cards-194.php
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) ) {
	return;
}

$wcb_pass = 0;
$wcb_fail = 0;
$wcb_chk  = static function ( bool $ok, string $label ) use ( &$wcb_pass, &$wcb_fail ): void {
	$ok ? ++$wcb_pass : ++$wcb_fail;
	WP_CLI::log( ( $ok ? '  PASS: ' : '  FAIL: ' ) . $label );
};
require_once ABSPATH . 'wp-admin/includes/user.php';

$wcb_dash = (string) get_permalink( \WCB\Admin\Pages::get_id( 'employer_dashboard_page' ) );
$wcb_boss = get_userdata( wp_insert_user( array( 'user_login' => 'qa194_' . wp_rand(), 'user_pass' => wp_generate_password(), 'user_email' => 'qa194' . wp_rand() . '@example.test', 'role' => 'wcb_employer' ) ) );

// Sign-in.
$wcb_go = static fn( string $asked ) => apply_filters( 'login_redirect', '' !== $asked ? $asked : admin_url(), $asked, $wcb_boss );
$wcb_chk( $wcb_dash === $wcb_go( admin_url() ), 'the admin address wp-login.php always posts: the employer lands on the dashboard' );
$wcb_chk( $wcb_dash === $wcb_go( '' ), 'no address: the dashboard' );
$wcb_chk( home_url( '/find-jobs/' ) === $wcb_go( home_url( '/find-jobs/' ) ), 'a real return address still wins' );
$wcb_chk( admin_url( 'profile.php' ) === $wcb_go( admin_url( 'profile.php' ) ), 'a chosen admin page still wins' );

// The email's button.
$wcb_job  = (int) wp_insert_post( array( 'post_type' => 'wcb_job', 'post_status' => 'publish', 'post_author' => $wcb_boss->ID, 'post_title' => 'QA194 job' ) );
$wcb_app  = (int) wp_insert_post( array( 'post_type' => 'wcb_application', 'post_status' => 'publish', 'post_title' => 'QA194 application' ) );
$wcb_mail = '';
$wcb_grab = static function ( $short, $atts ) use ( &$wcb_mail ) {
	$wcb_mail .= $atts['message'];
	return true;
};
add_filter( 'pre_wp_mail', $wcb_grab, 10, 2 );
( new \WCB\Modules\Notifications\Emails\EmailAppReceived() )->handle( $wcb_app, $wcb_job, 0 );
remove_filter( 'pre_wp_mail', $wcb_grab, 10 );
$wcb_chk( str_contains( html_entity_decode( $wcb_mail ), 'job_apps=' . $wcb_job ), 'the new application email links to that job\'s applications' );

// Apply Email in wp-admin.
wp_set_current_user( 1 );
$wcb_box  = new \WCB\Admin\AdminMetaBoxes();
$wcb_save = static function ( string $email ) use ( $wcb_box, $wcb_job ): string {
	$ref                            = new ReflectionClass( $wcb_box );
	$_POST                          = array( 'wcb_apply_email' => $email );
	$_POST[ $ref->getConstant( 'NONCE_NAME' ) ] = wp_create_nonce( $ref->getConstant( 'NONCE_ACTION' ) );
	$wcb_box->save_job_meta( $wcb_job, get_post( $wcb_job ) );
	$_POST = array();
	return (string) get_post_meta( $wcb_job, '_wcb_apply_email', true );
};
$wcb_chk( 'keep@example.com' === $wcb_save( 'keep@example.com' ), 'a valid Apply Email saves' );
$wcb_chk( 'keep@example.com' === $wcb_save( 'jobs@example' ), 'a mistyped one keeps the address the job had' );
$wcb_chk( '' === $wcb_save( '' ), 'clearing it on purpose empties it' );

// What Delete my account lists.
$wcb_text = static function ( bool $pro ): string {
	$switch = static fn() => $pro;
	add_filter( 'wcb_pro_resumes_enabled', $switch, 99 );
	add_filter( 'wcb_pro_alerts_enabled', $switch, 99 );
	$text = \WCB\Modules\Account\AccountDeletionService::wait_notice( 0 );
	remove_filter( 'wcb_pro_resumes_enabled', $switch, 99 );
	remove_filter( 'wcb_pro_alerts_enabled', $switch, 99 );
	return $text;
};
$wcb_chk( ! preg_match( '/resume|alert/i', $wcb_text( false ) ), 'without Pro, no resumes and no job alerts' );
$wcb_chk( str_contains( $wcb_text( true ), 'resumes' ) && str_contains( $wcb_text( true ), 'job alerts' ), 'with Pro, both are named' );
WP_CLI::log( '  ' . $wcb_text( false ) );

wp_delete_post( $wcb_app, true );
wp_delete_post( $wcb_job, true );
wp_delete_user( $wcb_boss->ID );
WP_CLI::log( "Passed: {$wcb_pass}, Failed: {$wcb_fail}" );
if ( $wcb_fail ) {
	WP_CLI::halt( 1 );
}
