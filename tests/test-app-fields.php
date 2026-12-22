<?php
/**
 * Tag names on a job, and "saved" on a company (1.8.7, card 10630645387).
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-app-fields.php
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

$pass = 0;
$fail = 0;
$ok   = static function ( bool $c, string $l ) use ( &$pass, &$fail ): void {
	$c ? ++$pass : ++$fail;
	WP_CLI::log( ( $c ? '  PASS: ' : '  FAIL: ' ) . $l );
};
$tag  = 'la' . strtolower( wp_generate_password( 6, false, false ) );
$user = static fn( string $n, string $role ): int => (int) wp_insert_user( array( 'user_login' => $tag . $n, 'user_email' => "{$tag}{$n}@example.test", 'user_pass' => wp_generate_password(), 'role' => $role ) );
$get  = static function ( int $as, string $route, string $method = 'GET' ): WP_REST_Response {
	wp_set_current_user( $as );
	return rest_do_request( new WP_REST_Request( $method, $route ) );
};
require_once ABSPATH . 'wp-admin/includes/user.php';

$emp  = $user( 'e', 'wcb_employer' );
$one  = $user( 'c', 'wcb_candidate' );
$two  = $user( 'd', 'wcb_candidate' );
$co   = (int) wp_insert_post( array( 'post_type' => 'wcb_company', 'post_status' => 'publish', 'post_title' => "{$tag} co", 'post_author' => $emp ) );
$job  = (int) wp_insert_post( array( 'post_type' => 'wcb_job', 'post_status' => 'publish', 'post_title' => "{$tag} job", 'post_author' => $emp ) );
$bare = (int) wp_insert_post( array( 'post_type' => 'wcb_job', 'post_status' => 'publish', 'post_title' => "{$tag} bare", 'post_author' => $emp ) );
$t1   = wp_insert_term( "{$tag} Food & Care", 'wcb_tag' );
$t2   = wp_insert_term( "{$tag} Night", 'wcb_tag' );
wp_set_object_terms( $job, array( $t1['term_id'], $t2['term_id'] ), 'wcb_tag' );

$row  = $get( 0, "/wcb/v1/jobs/{$job}" )->get_data();
$want = array( sanitize_title( "{$tag} Food & Care" ) => "{$tag} Food & Care", sanitize_title( "{$tag} Night" ) => "{$tag} Night" );
$ok( count( $row['tags'] ) === count( $row['tag_names'] ?? array() ) && array_combine( $row['tags'], $row['tag_names'] ) == $want, 'names in the order of the slugs, as plain text' ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- key order may differ.
$ok( array() === ( $get( 0, "/wcb/v1/jobs/{$bare}" )->get_data()['tag_names'] ?? null ), 'a job without tags: an empty list' );
$list = new WP_REST_Request( 'GET', '/wcb/v1/jobs' );
$list->set_param( 'search', "{$tag} job" );
$rows = rest_do_request( $list )->get_data()['jobs'];
$ok( ( $row['tag_names'] ?? 0 ) === ( $rows[0]['tag_names'] ?? 1 ), 'the job list sends them too' );

$saved = static fn( int $as ) => $get( $as, "/wcb/v1/employers/{$co}" )->get_data()['is_bookmarked'] ?? null;
$ok( false === $saved( $one ), 'not saved yet' );
$get( $one, "/wcb/v1/companies/{$co}/bookmark", 'POST' );
$ok( true === $saved( $one ) && false === $saved( $two ) && false === $saved( 0 ) && true === $saved( $one ), 'saved for the one who saved it, never for another member or a guest' );
$get( $one, "/wcb/v1/companies/{$co}/bookmark", 'POST' );
$ok( false === $saved( $one ), 'and gone after an unsave' );

wp_set_current_user( 0 );
wp_delete_term( $t1['term_id'], 'wcb_tag' );
wp_delete_term( $t2['term_id'], 'wcb_tag' );
foreach ( array( $job, $bare, $co ) as $id ) {
	wp_delete_post( $id, true );
}
array_map( 'wp_delete_user', array( $emp, $one, $two ) );
WP_CLI::log( "  Pass: {$pass}  Fail: {$fail}" );
$fail > 0 ? WP_CLI::error( "{$fail} test(s) failed." ) : WP_CLI::success( 'The app shows what the site says.' );
