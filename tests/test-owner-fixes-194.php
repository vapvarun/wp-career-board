<?php
/**
 * Small owner-facing fixes of 1.9.4: login from the home page, Remote and Other, real
 * applications on sample jobs, the candidate count, the trash message, the two picker blocks.
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-owner-fixes-194.php
 *
 * @package WP_Career_Board
 */

// phpcs:disable
$fail  = 0;
$check = function ( $ok, $what ) use ( &$fail ) { $fail += $ok ? 0 : 1; echo $ok ? "PASS  {$what}\n" : "FAIL  {$what}\n"; };
$admin = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
wp_set_current_user( $admin );
$made = array();
$post = function ( $type, $args = array() ) use ( &$made ) { $id = wp_insert_post( $args + array( 'post_type' => $type, 'post_status' => 'publish', 'post_title' => 'QA194 ' . $type ) ); $made[] = $id; return $id; };

// Login.
$uid  = wp_insert_user( array( 'user_login' => 'qa194emp', 'user_pass' => wp_generate_password(), 'role' => 'wcb_employer' ) );
$user = get_userdata( $uid );
$dash = get_permalink( \WCB\Admin\Pages::get_id( 'employer_dashboard_page' ) );
$to   = fn( $asked, $now = null ) => apply_filters( 'login_redirect', $now ?? $asked, $asked, $user );
$check( $dash && $dash === $to( home_url( '/' ) ), 'home page Login link leads to the dashboard' );
$check( home_url( '/jobs/' ) === $to( home_url( '/jobs/' ) ), 'another page asked for is kept' );
$check( home_url( '/?p=5' ) === $to( home_url( '/?p=5' ) ), 'a plain-permalink page asked for is kept' );
$check( 'https://example.org/x' === $to( home_url( '/' ), 'https://example.org/x' ), 'a destination another plugin chose is kept' );

// Remote and Other.
foreach ( array( 'remote', 'other' ) as $slug ) {
	$id  = (int) get_term_by( 'slug', $slug, 'wcb_location' )->term_id;
	$res = \WCB\Core\Terms::delete( array( 'kind' => 'location', 'id' => $id ) );
	$check( is_wp_error( $res ) && 409 === $res->get_error_data()['status'] && get_term( $id ) instanceof WP_Term, "{$slug} is not deleted" );
	wp_update_term( $id, 'wcb_location', array( 'slug' => 'changed' ) );
	$check( $slug === get_term( $id )->slug, "{$slug} keeps its slug" );
}
$town = wp_insert_term( 'QA194 Town', 'wcb_location' )['term_id'];
$res  = \WCB\Core\Terms::delete( array( 'kind' => 'location', 'id' => $town ) );
$check( ! is_wp_error( $res ) && $res['deleted'], 'an ordinary location is deleted' );

// Real applications on sample jobs.
$before = \WCB\Demo\SampleData::count_real_applications();
$job    = $post( 'wcb_job' );
update_post_meta( $job, '_wcb_sample', '1' );
$own = $post( 'wcb_job' );
foreach ( array( array( $job, '' ), array( $job, '1' ), array( $own, '' ) ) as $c ) {
	$app = $post( 'wcb_application' );
	update_post_meta( $app, '_wcb_job_id', $c[0] );
	$c[1] && update_post_meta( $app, '_wcb_sample', '1' );
}
$check( $before + 1 === \WCB\Demo\SampleData::count_real_applications(), 'only the real application on the sample job counts' );

// Candidates.
$before = \WCB\Modules\Candidates\CandidatesModule::count_public_candidates();
$types  = post_type_exists( 'wcb_resume' );
$types || register_post_type( 'wcb_resume' );
foreach ( array( '1', '1', '' ) as $public ) {
	update_post_meta( $post( 'wcb_resume', array( 'post_author' => $uid ) ), '_wcb_resume_public', $public );
}
$check( $before + 1 === \WCB\Modules\Candidates\CandidatesModule::count_public_candidates(), 'two public resumes and a private one of one person count once' );

// Applications are not made by hand.
$check( ! current_user_can( get_post_type_object( 'wcb_application' )->cap->create_posts ) && current_user_can( 'edit_post', $app ), 'no Add New Application; editing stays' );

// Picker blocks.
foreach ( array( 'job-single' => array( 'jobId', $own ), 'company-profile' => array( 'companyId', $post( 'wcb_company' ) ) ) as $block => $c ) {
	$r = new WP_REST_Request( 'GET', "/wp/v2/block-renderer/wp-career-board/{$block}" );
	$r->set_query_params( array( 'context' => 'edit', 'attributes' => array( $c[0] => $c[1] ) ) );
	$asset = require WCB_DIR . "blocks/{$block}/index.asset.php";
	$check( wp_script_is( 'wcb-record-block', 'registered' ) && in_array( 'wcb-record-block', $asset['dependencies'], true ) && str_contains( (string) ( rest_do_request( $r )->get_data()['rendered'] ?? '' ), 'QA194' ), "{$block} shows the chosen record in the editor" );
}

foreach ( $made as $id ) {
	wp_delete_post( $id, true );
}
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $uid );
if ( $fail ) {
	exit( 1 );
}
