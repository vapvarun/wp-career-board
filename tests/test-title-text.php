<?php
/**
 * A title with "<" reads as typed wherever it is data (REST, block state, email
 * subject, notifications), stays escaped in HTML, and survives an unchanged save.
 *
 * Usage: wp eval-file tests/test-title-text.php
 *
 * @package WP_Career_Board
 */

defined( 'ABSPATH' ) || exit;

$pass = 0;
$fail = 0;
$ok   = static function ( bool $cond, string $label ) use ( &$pass, &$fail ): void {
	$cond ? ++$pass : ++$fail;
	WP_CLI::log( ( $cond ? '  PASS: ' : '  FAIL: ' ) . $label );
};
$call = static function ( string $method, string $route, array $params = array() ): array {
	$request = new WP_REST_Request( $method, $route );
	'GET' === $method ? $request->set_query_params( $params ) : $request->set_body_params( $params );
	return (array) rest_do_request( $request )->get_data();
};

$s     = strtolower( wp_generate_password( 8, false, false ) );
$user  = static function ( string $role ) use ( $s ): int {
	$id = wp_insert_user( array( 'user_login' => "tt-{$role}-{$s}", 'user_pass' => wp_generate_password(), 'user_email' => "tt-{$role}-{$s}@example.test", 'role' => $role ) );
	return is_wp_error( $id ) ? WP_CLI::error( $id->get_error_message() ) : $id;
};
$boss  = $user( 'wcb_employer' );
$cand  = $user( 'wcb_candidate' );
$posts = array();
$jobs  = array();
$made  = static function ( array $post ) use ( &$posts ): int {
	$posts[] = $id = (int) wp_insert_post( $post + array( 'post_status' => 'publish', 'post_content' => 'Text' ) );
	return $id;
};

// What WordPress stores for a member, and what the member typed.
$titles = array(
	"QA Tester <3 & more {$s}"                 => "QA Tester &lt;3 & more {$s}",
	"Salary > 50k {$s}"                        => "Salary &gt; 50k {$s}",
	"<b>x</b> {$s}"                            => "&lt;b&gt;x&lt;/b&gt; {$s}",
	"<script>window.qaTitle=1</script> {$s}"   => "&lt;script&gt;window.qaTitle=1&lt;/script&gt; {$s}",
);
wp_set_current_user( $boss );
kses_init_filters();
$firm = $made( array( 'post_type' => 'wcb_company', 'post_title' => "Fish <3 Chips {$s}", 'post_author' => $boss ) );
foreach ( $titles as $typed => $stored ) {
	$jobs[ $typed ] = $made( array( 'post_type' => 'wcb_job', 'post_title' => $stored, 'post_author' => $boss, 'meta_input' => array( '_wcb_company_id' => $firm ) ) );
	$ok( get_post( $jobs[ $typed ] )->post_title === $stored, "stored encoded: {$stored}" );
}

$list = array_column( $call( 'GET', '/wcb/v1/jobs', array( 'search' => $s, 'per_page' => 20 ) )['jobs'] ?? array(), null, 'id' );
foreach ( $jobs as $typed => $id ) {
	$ok( ( $list[ $id ]['title'] ?? '' ) === $typed, "job list answers as typed: {$typed}" );
	$ok( ( $list[ $id ]['company'] ?? '' ) === "Fish <3 Chips {$s}", 'and names the company as typed' );
	// Open the edit form and save it twice without touching the title.
	foreach ( array( 1, 2 ) as $round ) {
		$call( 'PUT', "/wcb/v1/jobs/{$id}", array( 'title' => $call( 'GET', "/wcb/v1/jobs/{$id}" )['title'] ?? '' ) );
	}
	$ok( get_post( $id )->post_title === $titles[ $typed ], 'two unchanged saves keep the stored title' );
}
$first = $jobs[ array_key_first( $jobs ) ];
$call( 'PUT', "/wcb/v1/jobs/{$first}", array( 'title' => "<b>Bold</b> <3 {$s}" ) );
$ok( "&lt;b>Bold&lt;/b> &lt;3 {$s}" === str_replace( '&gt;', '>', get_post( $first )->post_title ), 'a changed title keeps every word, stored without a tag' );

// Created as typed: no word in < > is lost, and wp-admin cannot turn it into a tag.
$typed = "C++ <dev> & 5 < 9 > 3 <b>bold</b> <script>alert(1)</script> {$s}";
wp_set_current_user( 1 );
kses_remove_filters();
$new = $call( 'POST', '/wcb/v1/jobs', array( 'title' => $typed, 'description' => 'Text', 'status' => 'draft' ) );
$ok( ( $new['title'] ?? '' ) === $typed, 'a new job answers its title as typed' );
$posts[] = $nid = (int) ( $new['id'] ?? 0 );
$ok( $nid && ! str_contains( get_post( $nid )->post_title, '<' ), 'and stores no tag' );
wp_update_post( wp_slash( array( 'ID' => $nid, 'post_title' => $typed ) ) );
$ok( ! str_contains( get_post( $nid )->post_title, '<' ) && \WCB\Core\Text::title( get_post( $nid )->post_title ) === $typed, 'a save in wp-admin by an administrator keeps it as text' );
$ok( html_entity_decode( esc_attr( get_post( $nid, OBJECT, 'edit' )->post_title ), ENT_QUOTES ) === $typed, 'the wp-admin title box shows it as typed' );
$posts[] = $cid = (int) ( $call( 'POST', '/wcb/v1/employers', array( 'name' => "Acme <labs> {$s}", 'make_main' => false ) )['id'] ?? 0 );
$ok( $cid && \WCB\Core\Text::title( get_post( $cid )->post_title ) === "Acme <labs> {$s}", 'a new company keeps its name as typed' );
$ok( 400 === rest_do_request( ( static function () use ( $nid ) { $r = new WP_REST_Request( 'PUT', "/wcb/v1/jobs/{$nid}" ); $r->set_body_params( array( 'title' => '  ' ) ); return $r; } )() )->get_status(), 'an empty title is still refused' );
wp_set_current_user( $boss );
kses_init_filters();
wp_update_post( array( 'ID' => $first, 'post_title' => $titles[ array_key_first( $titles ) ] ) );

$company = $call( 'GET', "/wcb/v1/employers/{$firm}" );
$ok( ( $company['name'] ?? '' ) === "Fish <3 Chips {$s}", 'the company answers its name as typed' );
$call( 'PUT', "/wcb/v1/employers/{$firm}", array( 'name' => $company['name'] ?? '' ) );
$ok( "Fish &lt;3 Chips {$s}" === get_post( $firm )->post_title, 'an unchanged company save keeps the stored name' );

// My Applications.
foreach ( $jobs as $typed => $id ) {
	$made( array( 'post_type' => 'wcb_application', 'post_title' => 'App', 'post_author' => $cand, 'meta_input' => array( '_wcb_job_id' => $id, '_wcb_candidate_id' => $cand, '_wcb_status' => 'submitted' ) ) );
}
wp_set_current_user( $cand );
$mine  = $call( 'GET', "/wcb/v1/candidates/{$cand}/applications", array( 'per_page' => 20 ) );
$names = array_column( $mine['applications'] ?? $mine, 'jobTitle' );
$ok( array() === array_diff( array_keys( $titles ), $names ), 'My Applications shows every title as typed' );

// The pages: text in the state, never a tag in the markup.
$page = '';
foreach ( $jobs as $id ) {
	$page .= do_blocks( '<!-- wp:wp-career-board/job-single {"jobId":' . $id . '} /-->' );
}
$ok( str_contains( $page, 'QA Tester &lt;3' ), 'the job page escapes the title' );
$page .= do_blocks( '<!-- wp:wp-career-board/job-listings /-->' );
$ok( ! str_contains( $page, '&amp;lt;' ), 'pages do not encode it twice' );
$ok( ! str_contains( $page, '<script>window.qaTitle' ) && ! str_contains( $page, '<b>x</b>' ), 'no title becomes a tag' );

// Email: the subject is text, the body is HTML.
$mail = ( new \WCB\Modules\Notifications\Emails\EmailJobApproved() )->preview( array( 'job_title' => $titles[ "<b>x</b> {$s}" ] ), 'About {job_title}', '<p>{job_title}</p>' );
$ok( "About <b>x</b> {$s}" === $mail['subject'], 'an email subject reads as typed' );
$ok( str_contains( $mail['html'], '&lt;b&gt;x&lt;/b&gt;' ) && ! str_contains( $mail['html'], '<b>x</b>' ), 'the email body keeps it escaped' );

// BuddyNext strips tags from the message it gets, so nothing may be lost there.
$sent = \WCB\Modules\Notifications\CommunityNotificationContract::build( $boss, 'job_approved', "Your job \"QA Tester <3 & more\" was approved", home_url( '/' ), array( 'object_type' => 'job', 'object_id' => $first ) );
$ok( str_ends_with( wp_strip_all_tags( $sent['message'] ), 'more" was approved' ), 'the community message is not cut at "<"' );

require_once ABSPATH . 'wp-admin/includes/user.php';
foreach ( $posts as $id ) {
	wp_delete_post( $id, true );
}
wp_delete_user( $boss );
wp_delete_user( $cand );

WP_CLI::log( "  Total: {$pass} passed, {$fail} failed" );
if ( $fail ) {
	WP_CLI::error( "{$fail} test(s) failed." );
}
WP_CLI::success( 'Title tests passed.' );
