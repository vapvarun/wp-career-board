<?php
/**
 * One company name per job on every surface; saved jobs carry the logo and the
 * viewer's application like the jobs list; the app is told the resume limit.
 *
 * Usage: wp eval-file tests/test-saved-jobs-and-company-name.php
 *
 * @package WP_Career_Board
 */

defined( 'ABSPATH' ) || exit;

use WCB\Core\CompanyMetaShape;

$pass = 0;
$fail = 0;
$ok   = static function ( bool $cond, string $label ) use ( &$pass, &$fail ): void {
	$cond ? ++$pass : ++$fail;
	WP_CLI::log( ( $cond ? '  PASS: ' : '  FAIL: ' ) . $label );
};
$get  = static function ( string $route, array $query = array() ) {
	$request = new WP_REST_Request( 'GET', $route );
	$request->set_query_params( $query );
	return rest_do_request( $request )->get_data();
};
$make = static fn( string $type, string $title, int $author, array $meta = array(), string $status = 'publish' ): int => (int) wp_insert_post( array( 'post_type' => $type, 'post_status' => $status, 'post_title' => $title, 'post_content' => 'Text', 'post_author' => $author, 'meta_input' => $meta ) );

$s     = strtolower( wp_generate_password( 6, false ) );
$cand  = (int) wp_insert_user( array( 'user_login' => "sj-{$s}", 'user_pass' => wp_generate_password(), 'user_email' => "sj-{$s}@example.com", 'role' => 'wcb_candidate' ) );
$boss  = (int) wp_insert_user( array( 'user_login' => "sb-{$s}", 'user_pass' => wp_generate_password(), 'user_email' => "sb-{$s}@example.com", 'role' => 'wcb_employer' ) );
$firm  = $make( 'wcb_company', 'Harbor & Pine Studio', $boss );
$draft = $make( 'wcb_company', 'Not public yet', $boss, array(), 'draft' );
$logo  = (int) wp_insert_attachment( array( 'post_mime_type' => 'image/png', 'post_title' => 'Logo', 'post_status' => 'inherit' ), "sj-{$s}.png", $firm );
wp_update_attachment_metadata( $logo, array( 'width' => 10, 'height' => 10, 'file' => "sj-{$s}.png" ) );
set_post_thumbnail( $firm, $logo );

$linked  = $make( 'wcb_job', "Linked {$s}", $boss, array( '_wcb_company_id' => $firm ) );
$own     = $make( 'wcb_job', "Own {$s}", $boss, array( '_wcb_company_id' => $firm, '_wcb_company_name' => 'Trading Name' ) );
$hidden  = $make( 'wcb_job', "Hidden {$s}", $boss, array( '_wcb_company_id' => $draft ) );
$nobody  = $make( 'wcb_job', "Alone {$s}", $cand );
$expect  = array( $linked => 'Harbor & Pine Studio', $own => 'Trading Name', $hidden => '', $nobody => '' );
$apps    = array();
foreach ( array_keys( $expect ) as $id ) {
	add_user_meta( $cand, '_wcb_bookmark', $id );
}
$apps[] = $make( 'wcb_application', 'App', $cand, array( '_wcb_job_id' => $linked, '_wcb_candidate_id' => $cand, '_wcb_status' => 'reviewing' ) );
wp_set_current_user( $cand );
$saved = static fn( array $query = array() ): array => array_column( $get( "/wcb/v1/candidates/{$cand}/bookmarks", $query )['bookmarks'], null, 'id' );

$rows = $saved();
foreach ( $expect as $id => $name ) {
	$single = $get( "/wcb/v1/jobs/{$id}" );
	$ok( $name === CompanyMetaShape::name_for_job( get_post( $id ) ) && $name === $single['company'] && $name === $rows[ $id ]['company'], get_the_title( $id ) . ': the job and the saved row both say "' . $name . '"' );
	foreach ( array( 'initials', 'company_logo', 'has_applied', 'application_status', 'application_status_label', 'application_status_tone', 'viewer_can_apply', 'is_bookmarked', 'accepting_applications' ) as $key ) {
		if ( $single[ $key ] !== $rows[ $id ][ $key ] ) {
			$ok( false, "{$key} of " . get_the_title( $id ) . ' differs: ' . wp_json_encode( array( $single[ $key ], $rows[ $id ][ $key ] ) ) );
		}
	}
}
$ok( str_contains( $rows[ $linked ]['company_logo'], "sj-{$s}" ) && '' === $rows[ $nobody ]['company_logo'] && 'HP' === $rows[ $linked ]['initials'], 'a saved job has its company logo and initials' );
$ok( true === $rows[ $linked ]['has_applied'] && 'reviewing' === $rows[ $linked ]['application_status'] && '' !== $rows[ $linked ]['application_status_label'] && ! $rows[ $linked ]['viewer_can_apply'], 'a saved job says you applied, in words' );
$ok( false === $rows[ $own ]['has_applied'] && null === $rows[ $own ]['application_status_label'] && true === $rows[ $own ]['viewer_can_apply'], 'one you did not apply to says you can' );
$mine = $get( "/wcb/v1/candidates/{$cand}/applications" )['applications'][0];
$ok( 'Harbor & Pine Studio' === $mine['company'] && $mine['status_label'] === $rows[ $linked ]['application_status_label'] && $mine['status_tone'] === $rows[ $linked ]['application_status_tone'], 'your application says the same company and status' );
update_post_meta( $apps[0], '_wcb_status', 'withdrawn' );
$ok( false === $saved()[ $linked ]['has_applied'] && true === $saved()[ $linked ]['viewer_can_apply'], 'after withdrawing, the saved job can be applied to again' );
$ok( 'HP' === $get( "/wcb/v1/employers/{$firm}" )['initials'], 'the company page sends its initials' );

foreach ( array( 'job-listings', 'recent-jobs' ) as $block ) {
	$html = render_block( array( 'blockName' => "wp-career-board/{$block}", 'attrs' => array(), 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() ) );
	$ok( str_contains( $html, 'Harbor &amp; Pine Studio' ) && ! str_contains( $html, 'Not public yet' ), "the {$block} block names the linked company, not the hidden one" );
}

$memo = new ReflectionProperty( \WCB\Core\ContentWall::class, 'walled' );
$wall = static fn(): bool => true;
$none = static fn(): bool => false;
add_filter( 'wcb_require_login_for_content', $wall, 99 );
add_filter( 'wcb_content_can_access', $none, 99 );
$memo->setValue( null, array() );
$ok( '' === CompanyMetaShape::name_for_job( get_post( $linked ) ), 'someone behind the wall does not get a linked name' );
remove_filter( 'wcb_require_login_for_content', $wall, 99 );
remove_filter( 'wcb_content_can_access', $none, 99 );
$memo->setValue( null, array() );

WP_CLI::log( '=== No query per row ===' );
$many = array();
for ( $i = 0; $i < 60; $i++ ) {
	$c      = $make( 'wcb_company', "Firm {$i}", $boss );
	$many[] = $c;
	$many[] = $make( 'wcb_job', "Bulk {$i} {$s}", $boss, array( '_wcb_company_id' => $c ) );
	add_user_meta( $cand, '_wcb_bookmark', end( $many ) );
	$many[] = $make( 'wcb_application', 'App', $cand, array( '_wcb_job_id' => $many[ count( $many ) - 1 ], '_wcb_candidate_id' => $cand, '_wcb_status' => 'submitted' ) );
}
$count = static function ( callable $run ): int {
	global $wpdb;
	wp_cache_flush();
	wp_set_current_user( get_current_user_id() );
	$before = $wpdb->num_queries;
	$run();
	return $wpdb->num_queries - $before;
};
foreach ( array( 'bookmarks', 'applications' ) as $list ) {
	$run   = static fn( int $n ) => static fn() => $get( "/wcb/v1/candidates/{$cand}/{$list}", array( 'per_page' => $n ) );
	$few   = $count( $run( 10 ) );
	$lots  = $count( $run( 60 ) );
	$ok( $lots <= $few + 5, "{$list}: 10 rows take {$few} queries, 60 rows take {$lots}" );
}
$bulk = array_values( array_filter( $many, static fn( int $id ): bool => 'wcb_job' === get_post_type( $id ) ) );
$run  = static fn( int $n ) => static function () use ( $n, $bulk ) {
	$jobs = get_posts( array( 'post_type' => 'wcb_job', 'include' => array_slice( $bulk, 0, $n ), 'numberposts' => $n ) );
	CompanyMetaShape::prime_for_jobs( $jobs );
	foreach ( $jobs as $job ) {
		CompanyMetaShape::name_for_job( $job );
		CompanyMetaShape::logo_url( CompanyMetaShape::for_job( $job ) );
	}
};
$few  = $count( $run( 10 ) );
$lots = $count( $run( 60 ) );
$ok( $lots === $few, "names and logos of a list of jobs: 10 jobs take {$few} queries, 60 take {$lots}" );

WP_CLI::log( '=== Resume size ===' );
$stored = get_option( 'wcb_settings' );
foreach ( array( array( null, 5 ), array( 3, 3 ), array( 0, 1 ), array( 99, 20 ) ) as list( $set, $want ) ) {
	$settings = (array) $stored;
	unset( $settings['apply_resume_max_mb'] );
	update_option( 'wcb_settings', null === $set ? $settings : array( 'apply_resume_max_mb' => $set ) + $settings );
	$ok( $want === $get( '/wcb/v1/settings/app-config' )['apply_resume_max_mb'] && $want === \WCB\Api\Endpoints\ApplicationsEndpoint::resume_max_mb(), 'set to ' . wp_json_encode( $set ) . ", the app is told {$want}" );
}
false === $stored ? delete_option( 'wcb_settings' ) : update_option( 'wcb_settings', $stored );

require_once ABSPATH . 'wp-admin/includes/user.php';
foreach ( array_merge( $many, $apps, array_keys( $expect ), array( $logo, $firm, $draft ) ) as $id ) {
	wp_delete_post( $id, true );
}
wp_delete_user( $cand );
wp_delete_user( $boss );

WP_CLI::log( "{$pass} passed, {$fail} failed" );
if ( $fail ) {
	WP_CLI::halt( 1 );
}
