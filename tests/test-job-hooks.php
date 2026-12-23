<?php
/**
 * Two 1.8.7 developer hooks: wcb_jobs_viewer_rows answers for the person asking
 * and is never kept for the next one; wcb_job_payment_waived fires only when a
 * site's own rule made a job free.
 *
 * Usage: wp eval-file tests/test-job-hooks.php
 *
 * @package WP_Career_Board
 */

defined( 'ABSPATH' ) || exit;

use WCB\Modules\Jobs\JobPayment;

$pass = 0;
$fail = 0;
$ok   = static function ( bool $cond, string $label ) use ( &$pass, &$fail ): void {
	$cond ? ++$pass : ++$fail;
	WP_CLI::log( ( $cond ? '  PASS: ' : '  FAIL: ' ) . $label );
};

$s    = strtolower( wp_generate_password( 8, false ) );
$boss = wp_insert_user( array( 'user_login' => "jh-{$s}", 'user_pass' => wp_generate_password(), 'user_email' => "jh-{$s}@example.test", 'role' => 'wcb_employer' ) );
if ( is_wp_error( $boss ) ) {
	WP_CLI::error( $boss->get_error_message() );
}
$job = (int) wp_insert_post( array( 'post_type' => 'wcb_job', 'post_status' => 'publish', 'post_title' => "Hooks {$s}", 'post_content' => 'Text', 'post_author' => $boss ) );

// --- wcb_jobs_viewer_rows ---
$mark = static function ( array $rows, int $viewer ): array {
	foreach ( $rows as &$row ) {
		$row['qa_viewer'] = $viewer;
	}
	return $rows;
};
$row  = static function ( int $viewer ) use ( $s, $job ): array {
	wp_set_current_user( $viewer );
	$request = new WP_REST_Request( 'GET', '/wcb/v1/jobs' );
	$request->set_query_params( array( 'search' => "Hooks {$s}" ) );
	$rows = array_column( rest_do_request( $request )->get_data()['jobs'] ?? array(), null, 'id' );
	return $rows[ $job ] ?? array();
};
add_filter( 'wcb_jobs_viewer_rows', $mark, 10, 2 );
$ok( $boss === ( $row( $boss )['qa_viewer'] ?? null ), 'a job list row carries what the filter adds for the member asking' );
$ok( 0 === ( $row( 0 )['qa_viewer'] ?? null ), 'a guest asking next gets their own answer' );
remove_filter( 'wcb_jobs_viewer_rows', $mark, 10 );
$plain = $row( 0 );
$ok( array() !== $plain && ! isset( $plain['qa_viewer'] ), 'nothing the filter added was kept with the shared list' );

// --- wcb_job_payment_waived ---
$fired = array();
$log   = static function ( int $job_id, string $event ) use ( &$fired ): void {
	$fired[] = array( $job_id, $event );
};
add_action( 'wcb_job_payment_waived', $log, 10, 2 );
wp_set_current_user( $boss );
JobPayment::charge( $job, 'create' );
$ok( array() === $fired, 'no waiver is reported for a job no rule made free' );
add_filter( 'wcb_job_payment_exempt', '__return_true', 99 );
$ok( true === JobPayment::charge( $job, 'create' ) && array( array( $job, 'create' ) ) === $fired, "a site's own rule is reported once, with the job and the event" );
wp_set_current_user( 1 );
$fired = array();
JobPayment::charge( $job, 'create' );
$ok( array() === $fired, 'not reported for a site admin, who is free anyway' );
remove_filter( 'wcb_job_payment_exempt', '__return_true', 99 );
remove_action( 'wcb_job_payment_waived', $log, 10 );

wp_delete_post( $job, true );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $boss );

WP_CLI::log( "  Total: {$pass} passed, {$fail} failed" );
if ( $fail ) {
	WP_CLI::error( "{$fail} test(s) failed." );
}
WP_CLI::success( 'Job hook tests passed.' );
