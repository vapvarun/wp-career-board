<?php
/**
 * Applications can be filtered by status and saved jobs can be paged, at 2,000 rows (1.8.7).
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-candidate-list-filters.php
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

use WCB\Modules\Applications\ApplicationStatus;

$wcb_emp  = $wcb_user( 'wcb_employer' );
$wcb_cand = $wcb_user( 'wcb_candidate' );
$wcb_n    = 2000;

// Direct inserts: 4,000 wp_insert_post() calls would test WordPress, not this.
$wcb_bulk = static function ( string $type, int $author ) use ( $wpdb, $wcb_n ): array {
	$now  = current_time( 'mysql', true );
	$rows = array();
	for ( $i = 0; $i < $wcb_n; $i++ ) {
		$rows[] = $wpdb->prepare( "(%d,%s,%s,'publish',%s,%s,%s,%s,'','','','','')", $author, $type, "Bulk {$i}", $now, $now, $now, $now );
	}
	$wpdb->query( "INSERT INTO {$wpdb->posts} (post_author,post_type,post_title,post_status,post_date,post_date_gmt,post_modified,post_modified_gmt,post_content,post_excerpt,to_ping,pinged,post_content_filtered) VALUES " . implode( ',', $rows ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_author = %d AND post_type = %s ORDER BY ID", $author, $type ) ) );
};
$wcb_meta = static function ( string $table, string $column, array $rows ) use ( $wpdb ): void {
	$sql = array();
	foreach ( $rows as $row ) {
		$sql[] = $wpdb->prepare( '(%d,%s,%s)', ...$row );
	}
	$wpdb->query( "INSERT INTO {$table} ({$column},meta_key,meta_value) VALUES " . implode( ',', $sql ) ); // phpcs:ignore WordPress.DB.PreparedSQL
};

$wcb_jobs   = $wcb_bulk( 'wcb_job', $wcb_emp );
$wcb_apps   = $wcb_bulk( 'wcb_application', $wcb_cand );
$wcb_all    = ApplicationStatus::all();
$wcb_expect = array_fill_keys( $wcb_all, 0 );
$wcb_rows   = array();
foreach ( $wcb_apps as $wcb_i => $wcb_app ) {
	$wcb_rows[] = array( $wcb_app, '_wcb_candidate_id', $wcb_cand );
	$wcb_rows[] = array( $wcb_app, '_wcb_job_id', $wcb_jobs[ $wcb_i ] );
	// Two old rows: one with no stored status, one with an empty one.
	$wcb_status = $wcb_all[ $wcb_i % count( $wcb_all ) ];
	if ( 0 === $wcb_i || 1 === $wcb_i ) {
		$wcb_status = ApplicationStatus::SUBMITTED;
		if ( 1 === $wcb_i ) {
			$wcb_rows[] = array( $wcb_app, '_wcb_status', '' );
		}
	} else {
		$wcb_rows[] = array( $wcb_app, '_wcb_status', $wcb_status );
	}
	++$wcb_expect[ $wcb_status ];
}
$wcb_meta( $wpdb->postmeta, 'post_id', $wcb_rows );
$wcb_meta( $wpdb->usermeta, 'user_id', array_map( static fn( int $job ): array => array( $wcb_cand, '_wcb_bookmark', $job ), $wcb_jobs ) );
// Fresh bulk rows leave MySQL guessing, and the timings below would measure the guess.
$wpdb->query( "ANALYZE TABLE {$wpdb->posts}, {$wpdb->postmeta}" ); // phpcs:ignore WordPress.DB.PreparedSQL
wp_cache_flush();
wp_set_current_user( $wcb_cand );

$wcb_list = static function ( array $params ) use ( $wcb_do, $wcb_cand ): array {
	$start = microtime( true );
	$data  = (array) $wcb_do( 'GET', "/candidates/{$wcb_cand}/applications", $params )->get_data();
	return array( (int) ( $data['total'] ?? -1 ), (array) ( $data['applications'] ?? array() ), microtime( true ) - $start );
};
$wcb_done = ApplicationStatus::terminal();
$wcb_sum  = static fn( array $statuses ): int => array_sum( array_intersect_key( $wcb_expect, array_flip( $statuses ) ) );
$wcb_want = array(
	'submitted' => $wcb_expect['submitted'],
	'hired'     => $wcb_expect['hired'],
	'active'    => $wcb_sum( array_diff( $wcb_all, $wcb_done ) ),
	'finished'  => $wcb_sum( $wcb_done ),
);
foreach ( $wcb_want as $wcb_filter => $wcb_count ) {
	list( $wcb_total, $wcb_items, $wcb_time ) = $wcb_list( array( 'status' => $wcb_filter, 'per_page' => 20 ) );
	$wcb_chk( $wcb_count === $wcb_total && 20 === count( $wcb_items ), "status={$wcb_filter}: {$wcb_count} of {$wcb_n}, 20 a page (got {$wcb_total})" );
	$wcb_chk( $wcb_time < 2, sprintf( 'status=%s: under 2 s (%.2f)', $wcb_filter, $wcb_time ) );
}
$wcb_chk( $wcb_n === $wcb_list( array() )[0], 'no filter: all of them, as before' );
$wcb_chk( 400 === $wcb_do( 'GET', "/candidates/{$wcb_cand}/applications", array( 'status' => 'nonsense' ) )->get_status(), 'an unknown status is refused, not ignored' );

$wcb_saved = static fn( array $params ): array => (array) $wcb_do( 'GET', "/candidates/{$wcb_cand}/bookmarks", $params )->get_data();
$wcb_one   = $wcb_saved( array( 'per_page' => 50, 'page' => 1 ) );
$wcb_two   = $wcb_saved( array( 'per_page' => 50, 'page' => 2 ) );
$wcb_end   = $wcb_saved( array( 'per_page' => 50, 'page' => 40 ) );
$wcb_chk( 50 === count( $wcb_one['bookmarks'] ) && $wcb_n === $wcb_one['total'] && 40 === $wcb_one['pages'] && true === $wcb_one['has_more'], 'saved: page 1 of 40' );
$wcb_chk( ! array_intersect( array_column( $wcb_one['bookmarks'], 'id' ), array_column( $wcb_two['bookmarks'], 'id' ) ), 'saved: page 2 repeats nothing' );
$wcb_chk( 50 === count( $wcb_end['bookmarks'] ) && false === $wcb_end['has_more'], 'saved: the last page ends the list' );
$wcb_chk( $wcb_n === count( $wcb_saved( array() )['bookmarks'] ), 'saved: without per_page every job is sent, as before' );
$wcb_chk( 400 === $wcb_do( 'GET', "/candidates/{$wcb_cand}/bookmarks", array( 'per_page' => 101 ) )->get_status(), 'saved: more than 100 a page is refused' );

$wpdb->query( 'ROLLBACK' );
wp_cache_flush();
WP_CLI::log( "  Pass: {$wcb_pass}  Fail: {$wcb_fail}" );
$wcb_fail > 0 ? WP_CLI::error( "{$wcb_fail} test(s) failed." ) : WP_CLI::success( 'Filters and paging are right at 2,000 rows.' );
