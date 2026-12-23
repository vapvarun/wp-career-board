<?php
/**
 * The REST lists of the job taxonomies come in the website's order (1.8.7).
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-rest-term-order.php
 *
 * Runs in a transaction that is rolled back.
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

use WCB\Core\Taxonomy;

$wcb_pass = 0;
$wcb_fail = 0;
$wcb_chk  = static function ( bool $ok, string $label ) use ( &$wcb_pass, &$wcb_fail ): void {
	$ok ? ++$wcb_pass : ++$wcb_fail;
	WP_CLI::log( ( $ok ? '  PASS: ' : '  FAIL: ' ) . $label );
};

global $wpdb;
$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
wp_set_current_user( 0 );

$wcb_s = strtolower( wp_generate_password( 6, false, false ) );

// Our own terms only: the site's own ones may be in any order.
$wcb_get  = static function ( string $taxonomy, array $params = array() ) use ( $wcb_s ): array {
	$request = new WP_REST_Request( 'GET', "/wp/v2/{$taxonomy}" );
	$request->set_query_params( $params + array( 'search' => $wcb_s, 'per_page' => 100 ) );
	$response = rest_do_request( $request );
	return array( wp_list_pluck( (array) $response->get_data(), 'slug' ), (int) ( $response->get_headers()['X-WP-Total'] ?? -1 ) );
};
$wcb_site = static fn( string $taxonomy ): array => array_values(
	array_filter( wp_list_pluck( Taxonomy::options( $taxonomy ), 'slug' ), static fn( string $slug ): bool => str_contains( $slug, $wcb_s ) )
);
$wcb_add  = static fn( string $taxonomy, string $slug ): int => (int) wp_insert_term( ucfirst( $slug ) . " {$wcb_s}", $taxonomy, array( 'slug' => "{$slug}-{$wcb_s}" ) )['term_id'];
$wcb_want = static fn( string ...$slugs ): array => array_map( static fn( string $slug ): string => "{$slug}-{$wcb_s}", $slugs );

$wcb_ids = array();
foreach ( array( 'executive', 'entry-level', 'international-programs', 'senior', 'mid-level', 'lead' ) as $wcb_slug ) {
	$wcb_ids[ $wcb_slug ] = $wcb_add( 'wcb_experience', $wcb_slug );
}

WP_CLI::log( 'Experience, no order set' );
$wcb_seniority = $wcb_want( 'entry-level', 'mid-level', 'senior', 'lead', 'executive', 'international-programs' );
$wcb_chk( $wcb_site( 'wcb_experience' ) === $wcb_seniority, 'the website sorts by seniority; "international" is no intern' );
$wcb_chk( $wcb_get( 'wcb_experience' )[0] === $wcb_seniority, 'the API gives the same order' );
$wcb_by_name = $wcb_want( 'entry-level', 'executive', 'international-programs', 'lead', 'mid-level', 'senior' );
$wcb_chk( $wcb_get( 'wcb_experience', array( 'orderby' => 'name' ) )[0] === $wcb_by_name, 'a request that names orderby=name gets names, right after one that did not' );
$wcb_chk( $wcb_get( 'wcb_experience' )[0] === $wcb_seniority, 'and the other way round: no shared cached answer' );

WP_CLI::log( 'Pages' );
$wcb_paged = array();
foreach ( array( 1, 2, 3 ) as $wcb_page ) {
	list( $wcb_rows, $wcb_total ) = $wcb_get( 'wcb_experience', array( 'per_page' => 2, 'page' => $wcb_page ) );
	$wcb_paged                    = array_merge( $wcb_paged, $wcb_rows );
	$wcb_chk( 6 === $wcb_total, "page {$wcb_page}: total is 6 (got {$wcb_total})" );
}
$wcb_chk( $wcb_paged === $wcb_seniority, 'pages of 2 give the whole list once, in order' );

WP_CLI::log( 'An order the owner set' );
update_term_meta( $wcb_ids['senior'], Taxonomy::ORDER_META, 0 );
update_term_meta( $wcb_ids['lead'], Taxonomy::ORDER_META, 45 );
$wcb_owner = $wcb_want( 'senior', 'entry-level', 'mid-level', 'lead', 'executive', 'international-programs' );
$wcb_chk( $wcb_site( 'wcb_experience' ) === $wcb_owner, 'the website puts 0 first and 45 after Mid (40)' );
$wcb_chk( $wcb_get( 'wcb_experience' )[0] === $wcb_owner, 'the API gives the same order' );
add_term_meta( $wcb_ids['lead'], Taxonomy::ORDER_META, 45 );
list( $wcb_rows, $wcb_total ) = $wcb_get( 'wcb_experience' );
$wcb_chk( $wcb_rows === $wcb_owner && 6 === $wcb_total, 'a term with two order rows is listed and counted once' );

WP_CLI::log( 'The other taxonomies' );
foreach ( array_diff( Taxonomy::TAXONOMIES, array( 'wcb_experience' ) ) as $wcb_tax ) {
	foreach ( array( 'alpha' => null, 'beta' => 5, 'senior' => null, 'gamma' => 0 ) as $wcb_slug => $wcb_order ) {
		$wcb_id = $wcb_add( $wcb_tax, $wcb_slug );
		if ( null !== $wcb_order ) {
			update_term_meta( $wcb_id, Taxonomy::ORDER_META, $wcb_order );
		}
	}
	$wcb_expect = $wcb_want( 'gamma', 'beta', 'alpha', 'senior' );
	$wcb_chk( $wcb_site( $wcb_tax ) === $wcb_expect && $wcb_get( $wcb_tax )[0] === $wcb_expect, "{$wcb_tax}: website and API agree" );
}

WP_CLI::log( 'hide_empty' );
$wcb_job = wp_insert_post( array( 'post_type' => 'wcb_job', 'post_status' => 'publish', 'post_title' => "Order {$wcb_s}" ) );
wp_set_object_terms( $wcb_job, array( $wcb_ids['executive'], $wcb_ids['entry-level'], $wcb_ids['senior'] ), 'wcb_experience' );
list( $wcb_rows, $wcb_total ) = $wcb_get( 'wcb_experience', array( 'hide_empty' => true ) );
$wcb_chk( $wcb_want( 'senior', 'entry-level', 'executive' ) === $wcb_rows && 3 === $wcb_total, 'only levels with jobs, in order, total 3' );

$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
WP_CLI::log( "{$wcb_pass} passed, {$wcb_fail} failed" );
if ( $wcb_fail ) {
	WP_CLI::halt( 1 );
}
