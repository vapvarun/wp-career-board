<?php
/**
 * The closing-date-passed-in-review email and the CV address for the app (1.8.7, cards 10631030657 and 10631037155).
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-closing-date-in-review-and-cv-route.php
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
require_once ABSPATH . 'wp-admin/includes/user.php';

$pass = 0;
$fail = 0;
$ok   = static function ( bool $c, string $l ) use ( &$pass, &$fail ): void {
	$c ? ++$pass : ++$fail;
	WP_CLI::log( ( $c ? '  PASS: ' : '  FAIL: ' ) . $l );
};
$tag   = 'cr' . strtolower( wp_generate_password( 6, false, false ) );
$user  = static fn( string $n, string $role ): int => (int) wp_insert_user( array( 'user_login' => $tag . $n, 'user_email' => "{$tag}{$n}@example.test", 'user_pass' => wp_generate_password(), 'role' => $role ) );
$emp   = $user( 'e', 'wcb_employer' );
$cand  = $user( 'c', 'wcb_candidate' );
$other = $user( 'x', 'wcb_candidate' );
$posts = array();
$files = array();
$ago   = static fn( int $seconds ): string => gmdate( 'Y-m-d H:i:s', time() - $seconds );
$job   = static function ( string $title, string $status, string $date ) use ( &$posts, $emp, $tag ): int {
	$id      = (int) wp_insert_post( array( 'post_type' => 'wcb_job', 'post_status' => $status, 'post_title' => "{$tag} {$title}", 'post_author' => $emp ) );
	$posts[] = $id;
	update_post_meta( $id, '_wcb_deadline', $date );
	return $id;
};

// ── Email: nothing leaves the site; only this test's jobs are counted. ──
$fired = array();
$mails = array();
add_action( 'wcb_job_deadline_passed_in_review', static function ( int $id ) use ( &$fired ): void {
	$fired[ $id ] = ( $fired[ $id ] ?? 0 ) + 1;
}, 1 );
add_filter( 'pre_wp_mail', static function ( $short, array $mail ) use ( &$mails, $tag ) {
	$mails[] = $mail;
	return true;
}, 1, 2 );
$to_emp = static function () use ( &$mails, $tag ): array {
	return array_values( array_filter( $mails, static fn( array $m ): bool => in_array( "{$tag}e@example.test", (array) $m['to'], true ) && str_contains( $m['subject'], 'new closing date' ) ) );
};
$sweep = static function (): void {
	( new \WCB\Modules\Jobs\DeadlineReminders() )->sweep();
};

$late      = $job( 'late', 'pending', $ago( HOUR_IN_SECONDS ) );
$warned    = $job( 'warned while live', 'pending', $ago( 2 * HOUR_IN_SECONDS ) );
$old       = $job( 'old', 'pending', $ago( 8 * DAY_IN_SECONDS ) );
$future    = $job( 'future', 'pending', $ago( -5 * DAY_IN_SECONDS ) );
$live      = $job( 'live', 'publish', $ago( HOUR_IN_SECONDS ) );
$draft     = $job( 'draft', 'draft', $ago( HOUR_IN_SECONDS ) );
$extended  = $job( 'extended by the site', 'pending', $ago( HOUR_IN_SECONDS ) );
update_post_meta( $warned, '_wcb_expiring_warned', \WCB\Core\JobDeadline::get( $warned ) );
$keep_open = static fn( bool $passed, int $id ): bool => $id === $extended ? false : $passed;
add_filter( 'wcb_job_deadline_passed', $keep_open, 10, 2 );

$sweep();
$ok( 1 === ( $fired[ $late ] ?? 0 ), 'a waiting job past its date is announced' );
$ok( 1 === ( $fired[ $warned ] ?? 0 ), 'so is one already warned "ends soon" while it was live' );
$ok( ! isset( $fired[ $old ] ), 'not one that passed more than 7 days ago' );
$ok( ! isset( $fired[ $future ] ) && ! isset( $fired[ $live ] ) && ! isset( $fired[ $draft ] ), 'not a future date, a live job or a draft' );
$ok( ! isset( $fired[ $extended ] ), 'not one the site keeps open with wcb_job_deadline_passed' );
$ok( 2 === count( $to_emp() ), 'the employer got one email for each of the two jobs' );
$ok( str_contains( (string) ( $to_emp()[0]['message'] ?? '' ), "{$tag} late" ), 'the email names the job' );
$sweep();
$ok( 1 === $fired[ $late ] && 1 === $fired[ $warned ] && 2 === count( $to_emp() ), 'a second run sends nothing again' );
update_post_meta( $late, '_wcb_deadline', $ago( 60 ) );
$sweep();
$ok( 2 === $fired[ $late ] && 1 === $fired[ $warned ], 'a new date that also passes is announced again' );
remove_filter( 'wcb_job_deadline_passed', $keep_open, 10 );

$before = count( $to_emp() );
$emails = array_filter( (array) apply_filters( 'wcb_registered_emails', array() ), static fn( $e ): bool => 'job-late-review' === $e->get_id() );
$email  = reset( $emails );
$ok( $email && $email->default_enabled() && $email->is_optional(), 'the owner sees it in the Emails list, on by default, and members may opt out' );
$settings = get_option( 'wcb_email_settings', array() );
$off      = is_array( $settings ) ? $settings : array();
$off['job-late-review']['enabled'] = false;
add_filter( 'pre_option_wcb_email_settings', $use_off = static fn() => $off );
update_post_meta( $late, '_wcb_deadline', $ago( 30 ) );
$sweep();
$ok( 3 === $fired[ $late ] && count( $to_emp() ) === $before, 'switched off by the owner: the action fires, no email goes out' );
remove_filter( 'pre_option_wcb_email_settings', $use_off );

// More waiting jobs than one batch, the first page all announced already.
$many = array();
for ( $i = 0; $i < 205; $i++ ) {
	$many[] = $job( "many {$i}", 'pending', $ago( HOUR_IN_SECONDS + $i ) );
}
foreach ( array_slice( $many, 0, 200 ) as $id ) {
	update_post_meta( $id, '_wcb_expiring_warned', \WCB\Core\JobDeadline::get( $id ) . '|review' );
}
$sweep();
$ok( 5 === count( array_intersect_key( $fired, array_flip( $many ) ) ), 'the jobs after a full page of announced ones are reached' );

// ── CV route ──
$cv = static function ( int $owner, bool $private = true ) use ( &$files, $tag ): int {
	$up      = wp_upload_bits( $tag . count( $files ) . '.pdf', null, '%PDF-1.4 test' );
	$id      = (int) wp_insert_attachment( array( 'post_author' => $owner, 'post_mime_type' => 'application/pdf', 'post_title' => $tag, 'post_status' => 'inherit' ), $up['file'] );
	$files[] = $id;
	if ( $private ) {
		\WCB\Core\PrivateFiles::move_to_private( $id );
	}
	return $id;
};
$mine    = $cv( $cand );
$public  = $cv( $cand, false );
$app     = (int) wp_insert_post( array( 'post_type' => 'wcb_application', 'post_status' => 'publish', 'post_title' => $tag, 'post_author' => $cand ) );
$posts[] = $app;
foreach ( array( '_wcb_job_id' => $live, '_wcb_candidate_id' => $cand, '_wcb_status' => 'submitted', '_wcb_resume_attachment_id' => $mine ) as $k => $v ) {
	update_post_meta( $app, $k, $v );
}
$get     = static function ( int $as, string $route ): WP_REST_Response {
	wp_set_current_user( $as );
	return rest_do_request( new WP_REST_Request( 'GET', $route ) );
};
$refused = $get( $other, "/wcb/v1/files/{$mine}" );
$ok( 403 === $refused->get_status(), 'another member is refused' );
$ok( 401 === $get( 0, "/wcb/v1/files/{$mine}" )->get_status(), 'so does a visitor' );
$ok( 403 === $get( $cand, "/wcb/v1/files/{$public}" )->get_status(), 'an ordinary media file is not served here' );
$ok( $refused->get_data() === $get( $other, '/wcb/v1/files/999999999' )->get_data(), '"not yours" and "not there" answer the same' );
$row = $get( $cand, "/wcb/v1/applications/{$app}" )->get_data();
$ok( str_ends_with( (string) ( $row['resume_file_url'] ?? '' ), "/wcb/v1/files/{$mine}" ), 'the application names the route for its candidate' );
$ok( str_contains( (string) $row['resume_url'], 'wcb_file=' ), 'the website link stays' );
update_post_meta( $app, '_wcb_status', 'withdrawn' );
$gone = $get( $emp, "/wcb/v1/applications/{$app}" )->get_data();
$ok( '' === (string) ( $gone['resume_file_url'] ?? '' ), 'withdrawn: the employer gets no file address' );
$ok( 403 === $get( $emp, "/wcb/v1/files/{$mine}" )->get_status(), 'and no file' );
update_post_meta( $app, '_wcb_status', 'submitted' );
wp_set_current_user( 0 );

add_filter( 'wp_is_application_passwords_available', '__return_true' );
$fetch = static function ( int $as ) use ( $mine ) {
	$key  = WP_Application_Passwords::create_new_application_password( $as, array( 'name' => 'test' ) )[0];
	$name = get_userdata( $as )->user_login;
	return wp_remote_get( rest_url( "wcb/v1/files/{$mine}" ), array( 'headers' => array( 'Authorization' => 'Basic ' . base64_encode( "{$name}:{$key}" ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic.
};
$res = $fetch( $cand );
$ok( 200 === wp_remote_retrieve_response_code( $res ) && '%PDF-1.4 test' === wp_remote_retrieve_body( $res ), 'the candidate downloads the file with the app sign-in' );
$ok( 'application/pdf' === wp_remote_retrieve_header( $res, 'content-type' ) && 'nosniff' === strtolower( (string) ( (array) wp_remote_retrieve_header( $res, 'x-content-type-options' ) )[0] ), 'real type, nosniff' );
$ok( str_contains( (string) wp_remote_retrieve_header( $res, 'content-disposition' ), 'attachment; filename="' ), 'a download name' );
$ok( str_contains( implode( ',', (array) wp_remote_retrieve_header( $res, 'cache-control' ) ), 'no-store' ) && str_contains( implode( ',', (array) wp_remote_retrieve_header( $res, 'cache-control' ) ), 'private' ), 'no shared caching' );
$ok( 200 === wp_remote_retrieve_response_code( $fetch( $emp ) ), 'the employer of that job downloads it too' );

foreach ( $files as $id ) {
	wp_delete_attachment( $id, true );
}
foreach ( $posts as $id ) {
	wp_delete_post( $id, true );
}
foreach ( array( $emp, $cand, $other ) as $id ) {
	wp_delete_user( $id );
}
WP_CLI::log( "{$pass} pass, {$fail} fail" );
exit( $fail ? 1 : 0 );
