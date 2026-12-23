<?php
/**
 * A job handed to another employer leaves the old one's reach (1.9.1).
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-job-hand-over.php
 *
 * Until 1.9.1 only the author changed. The job kept the old company, so the old
 * employer still read the applicants' names, emails and letters.
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

$pass = 0;
$fail = 0;
$ok   = static function ( bool $c, string $l ) use ( &$pass, &$fail ): void {
	$c ? ++$pass : ++$fail;
	WP_CLI::log( ( $c ? '  PASS: ' : '  FAIL: ' ) . $l );
};

require_once ABSPATH . 'wp-admin/includes/user.php';
$users = array();
$posts = array();
$user  = static function ( string $name, string $role ) use ( &$users ): int {
	$slug    = strtolower( str_replace( ' ', '.', $name ) ) . wp_generate_password( 6, false, false );
	$id      = (int) wp_insert_user( array( 'user_login' => $slug, 'user_pass' => wp_generate_password(), 'user_email' => $slug . '@example.test', 'display_name' => $name, 'role' => $role ) );
	$users[] = $id;
	return $id;
};
$company = static function ( string $name, int $owner ) use ( &$posts ): int {
	$id      = (int) wp_insert_post( array( 'post_type' => 'wcb_company', 'post_status' => 'publish', 'post_title' => $name, 'post_author' => $owner ) );
	$posts[] = $id;
	return $id;
};
$admin     = $user( 'Hand Admin', 'administrator' );
$old       = $user( 'Old Employer', 'wcb_employer' );
$new       = $user( 'New Employer', 'wcb_employer' );
$none      = $user( 'No Company', 'wcb_employer' );
$colleague = $user( 'Co Owner', 'wcb_employer' );
$old_co    = $company( 'Old Company', $old );
$new_co    = $company( 'Marks & Spencer', $new );
$third_co  = $company( 'Third Company', $new );
add_post_meta( $old_co, '_wcb_company_owner', (string) $colleague );

$job = static function () use ( $old, $old_co, &$posts ): int {
	$id = (int) wp_insert_post( array( 'post_type' => 'wcb_job', 'post_status' => 'publish', 'post_title' => 'Handed over job', 'post_author' => $old ) );
	update_post_meta( $id, '_wcb_company_id', $old_co );
	update_post_meta( $id, '_wcb_company_name', 'Old Company' );
	$posts[] = $id;
	return $id;
};
$call = static function ( int $as, string $method, string $route, array $params = array() ): int {
	wp_set_current_user( $as );
	$r = new WP_REST_Request( $method, $route );
	$r->set_body_params( $params );
	return rest_do_request( $r )->get_status();
};
$co   = static fn( int $id ): int => (int) get_post_meta( $id, '_wcb_company_id', true );

// REST, to an employer with a company.
$id = $job();
$ok( 200 === $call( $old, 'GET', "/wcb/v1/jobs/{$id}/applications" ), 'before: the old employer reads the applicants' );
$ok( 200 === $call( $admin, 'PUT', "/wcb/v1/jobs/{$id}", array( 'employer_id' => $new ) ), 'an administrator hands the job over' );
$ok( $new_co === $co( $id ) && 'Marks & Spencer' === get_post_meta( $id, '_wcb_company_name', true ), 'the job moved to the new company, name as typed' );
$ok( 403 === $call( $old, 'GET', "/wcb/v1/jobs/{$id}/applications" ), 'the old employer no longer reads the applicants' );
$ok( 403 === $call( $old, 'PUT', "/wcb/v1/jobs/{$id}", array( 'title' => 'Changed by the old one' ) ), 'nor edits the job' );
$ok( 200 === $call( $new, 'GET', "/wcb/v1/jobs/{$id}/applications" ), 'the new employer does' );

// A company sent along wins.
$id = $job();
$call( $admin, 'PUT', "/wcb/v1/jobs/{$id}", array( 'employer_id' => $new, 'company_id' => $third_co ) );
$ok( $third_co === $co( $id ), 'a company sent with the hand-over is used' );

// To an employer without a company.
$id = $job();
$call( $admin, 'PUT', "/wcb/v1/jobs/{$id}", array( 'employer_id' => $none ) );
$ok( 0 === $co( $id ) && 403 === $call( $old, 'GET', "/wcb/v1/jobs/{$id}/applications" ), 'no company of their own: the job has none, and the old employer is out' );

// Within the company, and to an administrator: the company stays.
$id = $job();
$call( $admin, 'PUT', "/wcb/v1/jobs/{$id}", array( 'employer_id' => $colleague ) );
$ok( $old_co === $co( $id ), 'handed over within the company, it stays there' );
wp_update_post( array( 'ID' => $id, 'post_author' => $admin ) );
$ok( $old_co === $co( $id ), 'an administrator posts for the company, so it stays' );

// The job screen: the author changes, its company box is sent back unchanged.
wp_set_current_user( $admin );
$save = static function ( int $id, array $post, int $author ): void {
	$_POST = $post + array( \WCB\Admin\AdminMetaBoxes::NONCE_NAME => wp_create_nonce( \WCB\Admin\AdminMetaBoxes::NONCE_ACTION ) );
	wp_update_post( array( 'ID' => $id, 'post_author' => $author ) );
	$_POST = array();
};
$boxes = new \WCB\Admin\AdminMetaBoxes();
add_action( 'save_post_wcb_job', array( $boxes, 'save_job_meta' ), 10, 2 );
$id = $job();
$save( $id, array( 'wcb_company_id' => (string) $old_co ), $new );
$ok( $new_co === $co( $id ), 'job screen: the unchanged company box does not put the old company back' );
$id = $job();
$save( $id, array( 'wcb_company_id' => (string) $third_co ), $new );
$ok( $third_co === $co( $id ), 'job screen: another company picked there is used' );
$id = $job();
$save( $id, array( 'wcb_company_id' => (string) $old_co ), $old );
$ok( $old_co === $co( $id ), 'job screen: saving without a new author changes nothing' );

foreach ( $posts as $p ) {
	wp_delete_post( $p, true );
}
foreach ( $users as $u ) {
	wp_delete_user( $u );
}

WP_CLI::log( "{$pass} passed, {$fail} failed" );
exit( $fail ? 1 : 0 );
