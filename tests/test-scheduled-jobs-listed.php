<?php
/**
 * A scheduled job can be found again: Career Board > Jobs, the employer's My Jobs, and the job list by status.
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-scheduled-jobs-listed.php
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

$pass = 0;
$fail = 0;
$ok   = static function ( bool $good, string $what ) use ( &$pass, &$fail ): void {
	$good ? ++$pass : ++$fail;
	WP_CLI::log( ( $good ? '  PASS: ' : '  FAIL: ' ) . $what );
};
$tag = 'sched' . wp_generate_password( 5, false, false );
$uid = (int) wp_insert_user( array( 'user_login' => $tag, 'user_email' => "{$tag}@example.test", 'user_pass' => wp_generate_password(), 'role' => 'wcb_employer' ) );
$at  = gmdate( 'Y-m-d H:i:s', time() + 10 * DAY_IN_SECONDS );
$job = (int) wp_insert_post( array( 'post_type' => 'wcb_job', 'post_status' => 'future', 'post_title' => "{$tag} job", 'post_author' => $uid, 'post_date_gmt' => $at, 'post_date' => get_date_from_gmt( $at ) ) );

// My Jobs.
wp_set_current_user( $uid );
$get = static function ( string $route, array $args = array() ) {
	$request = new WP_REST_Request( 'GET', $route );
	$request->set_query_params( $args );
	$response = rest_do_request( $request );
	return array( $response->get_status(), $response->get_data() );
};
list( , $mine ) = $get( '/wcb/v1/employers/me/jobs' );
$row            = array_values( array_filter( $mine['jobs'] ?? $mine, static fn( $j ) => $job === (int) ( $j['id'] ?? 0 ) ) )[0] ?? array();
$ok( 'scheduled' === ( $row['status'] ?? '' ) && __( 'Scheduled', 'wp-career-board' ) === ( $row['statusLabel'] ?? '' ), 'My Jobs lists it as Scheduled' );
$ok( str_contains( (string) ( $row['statusNote'] ?? '' ), \WCB\Core\Time::date_label( $at ) ), 'and says when it goes live: ' . ( $row['statusNote'] ?? '' ) );
$ok( '' === ( $row['permalink'] ?? '?' ), 'with no link: the page does not open yet' );

// Editing it changes nothing about when it goes live, and its owner cannot use an edit to publish it now.
foreach ( array( array( 'title' => "{$tag} job edited" ), array( 'status' => 'publish' ) ) as $change ) {
	$request = new WP_REST_Request( 'PUT', "/wcb/v1/jobs/{$job}" );
	$request->set_body_params( $change );
	$code = rest_do_request( $request )->get_status();
	$ok( 'publish' !== get_post_status( $job ) && $at === get_post( $job )->post_date_gmt, 'an edit (' . key( $change ) . ") does not put it online early ({$code}, " . get_post_status( $job ) . ')' );
	wp_update_post( array( 'ID' => $job, 'post_status' => 'future' ) );
}

// The employer may not list others' scheduled jobs; nor may a visitor.
$ok( 200 !== $get( '/wcb/v1/jobs', array( 'status' => 'scheduled' ) )[0], 'an employer cannot list scheduled jobs of the whole board' );
wp_set_current_user( 0 );
$ok( 200 !== $get( '/wcb/v1/jobs', array( 'status' => 'scheduled' ) )[0], 'nor can a visitor' );
$ok( 200 !== $get( "/wcb/v1/jobs/{$job}" )[0], 'a visitor cannot open it' );

// Site owner: by status, in "any", and on the Jobs screen.
wp_set_current_user( (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
foreach ( array( 'scheduled', 'any' ) as $status ) {
	list( $code, $list ) = $get( '/wcb/v1/jobs', array( 'status' => $status, 'author' => $uid ) );
	$ok( 200 === $code && in_array( $job, array_map( 'intval', array_column( $list['jobs'] ?? $list, 'id' ) ), true ), "the job list with status {$status} holds it ({$code})" );
}
require_once ABSPATH . 'wp-admin/includes/admin.php';
$_GET   = array( 'page' => 'wcb-jobs', 'author' => (string) $uid );
$screen = new \WCB\Admin\AdminJobs();
$screen->prepare_items();
$ok( array( $job ) === array_map( 'intval', wp_list_pluck( $screen->items, 'ID' ) ), 'Career Board > Jobs lists it' );
$views = ( new ReflectionMethod( $screen, 'get_views' ) )->invoke( $screen );
$ok( str_contains( $views['all'], '(1)' ) && str_contains( $views['future'] ?? '', '(1)' ), 'and counts it, under All and Scheduled' );
$ok( str_contains( ( new ReflectionMethod( $screen, 'column_status' ) )->invoke( $screen, get_post( $job ) ), __( 'Scheduled', 'wp-career-board' ) ), 'with the word Scheduled' );
$_GET = array();

wp_delete_post( $job, true );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $uid );
as_unschedule_all_actions( \WCB\Modules\Account\AccountDeletionService::ERASE_HOOK, array( $uid, get_current_blog_id() ) );
delete_option( 'wcb_erase_' . $uid );
$fail ? WP_CLI::error( "{$fail} check(s) failed." ) : WP_CLI::success( "{$pass} checks passed." );
