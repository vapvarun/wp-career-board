<?php
/**
 * Lists load a page of logos, files and people at once: queries must not grow with the rows.
 *
 * Run: wp eval-file tests/test-list-queries.php
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) ) {
	return;
}

require_once ABSPATH . 'wp-admin/includes/user.php';
global $wpdb;
$wcb_pass = 0;
$wcb_fail = 0;
$wcb_chk  = static function ( bool $ok, string $label ) use ( &$wcb_pass, &$wcb_fail ): void {
	$ok ? ++$wcb_pass : ++$wcb_fail;
	WP_CLI::log( ( $ok ? '  PASS: ' : '  FAIL: ' ) . $label );
};

$wcb_posts = array();
$wcb_users = array();
$wcb_user  = static function ( string $role ) use ( &$wcb_users ): int {
	$id          = (int) wp_insert_user( array( 'user_login' => 'qa_lists_' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => $role ) );
	$wcb_users[] = $id;
	return $id;
};
$wcb_post  = static function ( string $type, int $author, array $meta = array() ) use ( &$wcb_posts ): int {
	$id          = (int) wp_insert_post( array( 'post_type' => $type, 'post_status' => 'publish', 'post_author' => $author, 'post_title' => 'Lists probe ' . wp_rand(), 'meta_input' => $meta ) );
	$wcb_posts[] = $id;
	return $id;
};
$wcb_file  = static function ( int $author ) use ( &$wcb_posts ): int {
	$name        = 'qa-lists-' . wp_rand() . '.png';
	$id          = (int) wp_insert_attachment( array( 'post_title' => $name, 'post_mime_type' => 'image/png', 'post_author' => $author ), $name );
	$wcb_posts[] = $id;
	return $id;
};

$wcb_boss = $wcb_user( 'wcb_employer' );
$wcb_blocker = $wcb_user( 'wcb_candidate' );
$wcb_own  = $wcb_post( 'wcb_company', $wcb_boss );
$wcb_job  = $wcb_post( 'wcb_job', $wcb_boss, array( '_wcb_company_id' => $wcb_own ) );
$wcb_apps = array();
for ( $i = 0; $i < 12; $i++ ) {
	$person  = $wcb_user( 'wcb_candidate' );
	$company = $wcb_post( 'wcb_company', $wcb_boss );
	set_post_thumbnail( $company, $wcb_file( $wcb_boss ) );
	$wcb_post( 'wcb_job', $wcb_boss, array( '_wcb_company_id' => $company ) );
	$wcb_apps[] = $wcb_post(
		'wcb_application',
		$person,
		array(
			'_wcb_job_id'               => $wcb_job,
			'_wcb_candidate_id'         => $person,
			'_wcb_status'               => 11 === $i ? 'withdrawn' : 'submitted',
			'_wcb_resume_attachment_id' => $wcb_file( $person ),
			'_wcb_resume_id'            => post_type_exists( 'wcb_resume' ) ? $wcb_post( 'wcb_resume', $person, array( '_wcb_resume_public' => '1' ) ) : 0,
		)
	);
	add_user_meta( $wcb_blocker, '_wcb_blocked', $person );
}
wp_set_current_user( $wcb_boss );

/* Each run starts with nothing cached, and none of the plugin's saved answers. */
$wcb_count = static function ( callable $run ) use ( $wpdb ): array {
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_wcb\\_companies\\_%'" );
	wp_cache_flush();
	wp_get_current_user()->has_cap( 'read' );
	$before = $wpdb->num_queries;
	$data   = $run();
	return array( $wpdb->num_queries - $before, $data );
};
$wcb_list  = static fn ( string $route, int $rows ) => static function () use ( $route, $rows ) {
	$req = new WP_REST_Request( 'GET', '/wcb/v1' . $route );
	$req->set_param( 'per_page', $rows );
	return rest_do_request( $req )->get_data();
};
$wcb_block = static fn ( string $name, int $rows ) => static fn () => do_blocks( '<!-- wp:' . $name . ' {"count":' . $rows . '} /-->' );
$wcb_flat  = static function ( string $label, callable $make ) use ( $wcb_count, $wcb_chk ) {
	list( $few )         = $wcb_count( $make( 3 ) );
	list( $many, $data ) = $wcb_count( $make( 10 ) );
	$wcb_chk( $many - $few <= 3, "{$label}: queries do not grow per row (3 rows: {$few}, 10 rows: {$many})" );
	return $data;
};

$companies = $wcb_flat( 'companies', static fn ( int $n ) => $wcb_list( '/companies', $n ) );
$wcb_chk( 10 === count( array_filter( array_column( $companies['companies'], 'logo' ) ) ), 'companies still show their logos' );
$wcb_flat( 'applicants of a job', static fn ( int $n ) => $wcb_list( "/jobs/{$wcb_job}/applications", $n ) );
$wcb_flat( 'applicants of a company', static fn ( int $n ) => $wcb_list( "/employers/{$wcb_own}/applications", $n ) );
$wcb_flat( 'Recent Jobs block', static fn ( int $n ) => $wcb_block( 'wp-career-board/recent-jobs', $n ) );
$wcb_flat( 'Similar Companies block', static fn ( int $n ) => $wcb_block( 'wp-career-board/similar-companies-card', $n ) );

/* Loading a file early must not put its address in an answer. */
$rows = array_column( $wcb_list( "/jobs/{$wcb_job}/applications", 20 )()['applications'], null, 'id' );
$wcb_chk( ! empty( $rows[ $wcb_apps[0] ]['resume_url'] ), 'an applicant\'s CV link is there' );
$wcb_chk( isset( $rows[ $wcb_apps[11] ] ) && empty( $rows[ $wcb_apps[11] ]['resume_url'] ) && empty( $rows[ $wcb_apps[11] ]['resume_permalink'] ), 'a withdrawn applicant\'s CV and resume links stay hidden' );

wp_set_current_user( $wcb_blocker );
list( $spent, $blocked ) = $wcb_count( $wcb_list( '/me/blocked', 12 ) );
$wcb_chk( 12 === count( $blocked ) && $spent < 12, "blocked people: fewer queries than rows ({$spent} for 12)" );

wp_set_current_user( 0 );
foreach ( $wcb_posts as $id ) {
	wp_delete_post( $id, true );
}
foreach ( $wcb_users as $id ) {
	wp_delete_user( $id );
}

WP_CLI::log( "  Total: {$wcb_pass}+{$wcb_fail}  Pass: {$wcb_pass}  Fail: {$wcb_fail}" );
$wcb_fail > 0 ? WP_CLI::error( "{$wcb_fail} test(s) failed." ) : WP_CLI::success( 'List queries stay flat.' );
