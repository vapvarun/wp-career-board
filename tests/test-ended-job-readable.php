<?php
/**
 * A closed or expired job can still be read by the app, and the saved list says it ended (1.8.7).
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-ended-job-readable.php
 *
 * Runs in a transaction that is rolled back, with email off.
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

add_filter( 'pre_wp_mail', '__return_false' );
$wcb_pass = 0;
$wcb_fail = 0;
$wcb_chk  = static function ( bool $ok, string $label ) use ( &$wcb_pass, &$wcb_fail ): void {
	$ok ? ++$wcb_pass : ++$wcb_fail;
	WP_CLI::log( ( $ok ? '  PASS: ' : '  FAIL: ' ) . $label );
};
$wcb_do   = static function ( string $method, string $route, array $params = array() ): WP_REST_Response {
	$request = new WP_REST_Request( $method, '/wcb/v1' . $route );
	foreach ( $params as $key => $value ) {
		$request->set_param( $key, $value );
	}
	return rest_do_request( $request );
};
$wcb_user = static fn( string $role ): int => (int) wp_insert_user(
	array(
		'user_login' => 'qa_t_' . strtolower( wp_generate_password( 10, false ) ),
		'user_pass'  => wp_generate_password(),
		'role'       => $role,
	)
);
$wcb_post = static fn( string $type, string $status, int $author, array $meta = array() ): int => (int) wp_insert_post(
	array(
		'post_type'   => $type,
		'post_status' => $status,
		'post_title'  => "Probe {$type} {$status}",
		'post_author' => $author,
		'meta_input'  => $meta,
	)
);

global $wpdb;
$wpdb->query( 'START TRANSACTION' );
register_shutdown_function( static fn() => $wpdb->query( 'ROLLBACK' ) );

$wcb_emp  = $wcb_user( 'wcb_employer' );
$wcb_cand = $wcb_user( 'wcb_candidate' );
$wcb_jobs = array();
foreach ( array( 'publish', 'wcb_closed', 'wcb_expired', 'pending', 'draft' ) as $wcb_status ) {
	$wcb_jobs[ $wcb_status ] = $wcb_post( 'wcb_job', $wcb_status, $wcb_emp );
	add_user_meta( $wcb_cand, '_wcb_bookmark', $wcb_jobs[ $wcb_status ] );
}

foreach ( array( 'candidate' => $wcb_cand, 'guest' => 0 ) as $wcb_who => $wcb_id ) {
	wp_set_current_user( $wcb_id );
	foreach ( \WCB\Modules\Jobs\JobsMeta::VIEWABLE_STATUSES as $wcb_status ) {
		if ( ! isset( $wcb_jobs[ $wcb_status ] ) ) {
			continue;
		}
		$wcb_res  = $wcb_do( 'GET', '/jobs/' . $wcb_jobs[ $wcb_status ] );
		$wcb_data = (array) $wcb_res->get_data();
		$wcb_chk( 200 === $wcb_res->get_status(), "{$wcb_who}: a {$wcb_status} job answers 200" );
		if ( 'publish' !== $wcb_status ) {
			$wcb_chk( false === ( $wcb_data['accepting_applications'] ?? null ) && false === ( $wcb_data['viewer_can_apply'] ?? null ), "{$wcb_who}: a {$wcb_status} job cannot be applied to" );
		}
	}
	foreach ( array( 'pending', 'draft' ) as $wcb_status ) {
		$wcb_chk( 200 !== $wcb_do( 'GET', '/jobs/' . $wcb_jobs[ $wcb_status ] )->get_status(), "{$wcb_who}: a {$wcb_status} job stays private" );
	}
}

wp_set_current_user( $wcb_cand );
$wcb_saved = array_column( (array) $wcb_do( 'GET', "/candidates/{$wcb_cand}/bookmarks" )->get_data()['bookmarks'], null, 'id' );
$wcb_open  = $wcb_saved[ $wcb_jobs['publish'] ] ?? array();
$wcb_ended = $wcb_saved[ $wcb_jobs['wcb_closed'] ] ?? array();
$wcb_chk( 'publish' === ( $wcb_open['status'] ?? '' ) && true === ( $wcb_open['accepting_applications'] ?? null ), 'saved list: an open job says it takes applications' );
$wcb_chk( 'closed' === ( $wcb_ended['status'] ?? '' ) && false === ( $wcb_ended['accepting_applications'] ?? null ), 'saved list: a closed job says so' );

$wpdb->query( 'ROLLBACK' );
wp_cache_flush();
WP_CLI::log( "  Pass: {$wcb_pass}  Fail: {$wcb_fail}" );
$wcb_fail > 0 ? WP_CLI::error( "{$wcb_fail} test(s) failed." ) : WP_CLI::success( 'Ended jobs stay readable and take no applications.' );
