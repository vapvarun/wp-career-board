<?php
/**
 * An application for a trashed job says so and links nowhere, a company says how
 * many jobs are open, and job archives link only to pages that exist
 * (1.8.7, cards 10551887980, 10630914807 and 10623845127).
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-job-gone-and-archive-pages.php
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
require_once ABSPATH . 'wp-admin/includes/user.php';
add_filter( 'pre_wp_mail', '__return_true' );
$tag  = 'jg' . strtolower( wp_generate_password( 6, false, false ) );
$user = static fn( string $n, string $role ): int => (int) wp_insert_user(
	array(
		'user_login' => $tag . $n,
		'user_email' => "{$tag}{$n}@example.test",
		'user_pass'  => wp_generate_password(),
		'role'       => $role,
	)
);
$emp  = $user( 'e', 'wcb_employer' );
$cand = $user( 'c', 'wcb_candidate' );
$made = array();
$post = static function ( string $type, string $title, int $author, array $meta = array(), string $status = 'publish' ) use ( &$made, $tag ): int {
	$made[] = (int) wp_insert_post(
		array(
			'post_type'   => $type,
			'post_status' => $status,
			'post_title'  => "{$tag} {$title}",
			'post_author' => $author,
			'meta_input'  => $meta,
		)
	);
	return (int) end( $made );
};
$co   = $post( 'wcb_company', 'co', $emp );
$job  = $post( 'wcb_job', 'job', $emp, array( '_wcb_company_id' => $co ) );
$app  = $post(
	'wcb_application',
	'app',
	$cand,
	array(
		'_wcb_job_id'       => $job,
		'_wcb_candidate_id' => $cand,
		'_wcb_status'       => 'reviewing',
	)
);
$call = static function ( int $as, string $route, string $method = 'GET' ): WP_REST_Response {
	wp_set_current_user( $as );
	return rest_do_request( new WP_REST_Request( $method, $route ) );
};
$see  = static function ( string $label, array $want ) use ( $call, $cand, $app, $ok ): void {
	$list = array_column( $call( $cand, "/wcb/v1/candidates/{$cand}/applications" )->get_data()['applications'], null, 'id' )[ $app ] ?? array();
	$one  = $call( $cand, "/wcb/v1/applications/{$app}" )->get_data();
	foreach ( array( 'list' => $list, 'single' => $one ) as $where => $row ) {
		$got = array( $row['status'] ?? null, '' !== ( $row['jobPermalink'] ?? '' ), $row['jobId'] ?? null, $row['jobRemoved'] ?? null, $row['canWithdraw'] ?? null );
		$ok( $got === $want, "{$label}, {$where}: " . wp_json_encode( $got ) . ' ' . ( $row['statusLabel'] ?? '' ) );
	}
};
$see( 'live job', array( 'reviewing', true, $job, false, true ) );
wp_trash_post( $job );
$see( 'trashed job', array( 'job_removed', false, 0, false, true ) );
$ok( 'reviewing' === get_post_meta( $app, '_wcb_status', true ), 'the stored status is not touched' );
wp_untrash_post( $job );
wp_update_post( array( 'ID' => $job, 'post_status' => 'publish' ) );
$see( 'restored job', array( 'reviewing', true, $job, false, true ) );
foreach ( array( 'draft' => false, 'pending' => false, 'wcb_expired' => true, 'wcb_closed' => true ) as $status => $opens ) {
	$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_status' => $status ), array( 'ID' => $job ) );
	clean_post_cache( $job );
	$see( "{$status} job", array( 'reviewing', $opens, $opens ? $job : 0, false, true ) );
}
wp_trash_post( $job );
update_post_meta( $app, '_wcb_status', 'hired' );
$see( 'trashed job, already hired', array( 'hired', false, 0, false, false ) );
update_post_meta( $app, '_wcb_status', 'reviewing' );
$ok( 200 === $call( $cand, "/wcb/v1/applications/{$app}", 'DELETE' )->get_status() && 'withdrawn' === get_post_meta( $app, '_wcb_status', true ), 'Withdraw works for a trashed job and keeps the application' );

// The company says how many jobs are open.
$open = static fn(): array => array_intersect_key( $call( 0, "/wcb/v1/employers/{$co}" )->get_data(), array( 'job_count' => 1, 'jobs_label' => 1 ) );
$ok( array( 'job_count' => 0, 'jobs_label' => '' ) === $open(), 'no open jobs: 0 and no label' );
$post( 'wcb_job', 'open', $emp, array( '_wcb_company_id' => $co ) );
$post( 'wcb_job', 'past', $emp, array( '_wcb_company_id' => $co, '_wcb_deadline' => gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS ) ) );
wp_cache_flush();
$ok( array( 'job_count' => 1, 'jobs_label' => '1 open position' ) === $open(), 'one open, one past its date: 1 open position' );
$req = new WP_REST_Request( 'GET', '/wcb/v1/companies' );
$req->set_param( 'search', $tag );
$dir = array_column( rest_do_request( $req )->get_data()['companies'], 'jobs_label', 'id' );
$ok( array( $co => '1 open position' ) === $dir, 'the directory says the same' );

// Archives: page counts and the Load more link.
$size = \WCB\Admin\Settings::int( 'jobs_per_page', 12 );
$term = (int) wp_insert_term( $tag, 'wcb_category' )['term_id'];
$add  = static function ( int $n ) use ( $post, $emp, $term ): void {
	for ( $i = 0; $i < $n; $i++ ) {
		wp_set_object_terms( $post( 'wcb_job', "cat {$i}", $emp ), array( $term ), 'wcb_category' );
	}
};
wp_set_current_user( 0 );
$visit = static function ( int $page ) use ( $tag ): array {
	$q                       = new WP_Query();
	$GLOBALS['wp_the_query'] = $q;
	$GLOBALS['wp_query']     = $q;
	$q->query( array( 'wcb_category' => $tag, 'paged' => $page ) );
	$html = do_blocks( '<!-- wp:wp-career-board/job-listings /-->' );
	preg_match( '/<(a|button)\b[^>]*wcb-load-more-btn/s', $html, $m );
	return array( $m[1] ?? '', count( $q->posts ), (int) $q->max_num_pages, $q );
};
$add( 2 );
$ok( array( 'button', 2, 1 ) === array_slice( $visit( 1 ), 0, 3 ), '2 jobs: no next-page link' );
$add( $size - 2 );
$ok( array( 'button', $size, 1 ) === array_slice( $visit( 1 ), 0, 3 ), 'exactly one page: no next-page link' );
$add( 1 );
$one = $visit( 1 );
$two = $visit( 2 );
$ok( array( 'a', $size, 2 ) === array_slice( $one, 0, 3 ), 'one more: a link to page 2' );
$ok( array( 'button', 1, 2 ) === array_slice( $two, 0, 3 ), 'page 2 exists, holds the last job and links no further' );
$feed                    = new WP_Query();
$GLOBALS['wp_the_query'] = $feed;
$feed->query( array( 'wcb_category' => $tag, 'feed' => 'rss2' ) );
$ok( (int) get_option( 'posts_per_rss' ) === (int) $feed->get( 'posts_per_page' ), 'a feed keeps the site\'s own size' );
$side = new WP_Query( array( 'wcb_category' => $tag, 'posts_per_page' => 3 ) );
$ok( 3 === count( $side->posts ), 'another query on the page keeps its size' );
$blog                    = new WP_Query();
$GLOBALS['wp_the_query'] = $blog;
$blog->query( array( 'post_type' => 'post' ) );
$ok( (int) get_option( 'posts_per_page' ) === (int) $blog->get( 'posts_per_page' ), 'the blog keeps its size' );

foreach ( $made as $id ) {
	wp_delete_post( $id, true );
}
wp_delete_term( $term, 'wcb_category' );
wp_delete_user( $cand );
wp_delete_user( $emp );
WP_CLI::log( "  Pass: {$pass}  Fail: {$fail}" );
$fail > 0 ? WP_CLI::error( "{$fail} test(s) failed." ) : WP_CLI::success( 'Nothing links to a page that is not there.' );
