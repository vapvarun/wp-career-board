<?php
/**
 * Who hears about a job (1.9.1): the employer who runs its company, not whoever typed it in.
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-job-contact.php
 *
 * An administrator posts jobs for other companies, and creates companies for employers. Every
 * employer email and community notice went to the job's author, so the employer heard nothing.
 * Creates its own users, companies and jobs, and deletes them.
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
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
	$id      = (int) wp_insert_user( array( 'user_login' => $slug, 'user_pass' => wp_generate_password(), 'user_email' => strtolower( $slug ) . '@example.test', 'display_name' => $name, 'role' => $role ) );
	$users[] = $id;
	return $id;
};
$post  = static function ( string $type, string $title, int $author, int $company = 0, string $status = 'publish' ) use ( &$posts ): int {
	$id      = (int) wp_insert_post( array( 'post_type' => $type, 'post_status' => $status, 'post_title' => $title, 'post_author' => $author ) );
	$posts[] = $id;
	if ( $company ) {
		update_post_meta( $id, '_wcb_company_id', $company );
	}
	return $id;
};

$admin     = $user( 'Priya Raman', 'administrator' );
$employer  = $user( 'Oskar Lindqvist', 'wcb_employer' );
$colleague = $user( 'Leila Haddad', 'wcb_employer' );
$linked    = $user( 'Tomas Reyes', 'wcb_employer' );
$candidate = $user( 'Mina Park', 'wcb_candidate' );

$own_co    = $post( 'wcb_company', 'Lindqvist Bakery', $employer );
$admin_co  = $post( 'wcb_company', 'Harbour Joinery', $admin );
$linked_co = $post( 'wcb_company', 'Reyes Boats', $admin );
$staff_co  = $post( 'wcb_company', 'Staff Only', $admin );
add_post_meta( $own_co, '_wcb_company_owner', (string) $colleague );
add_post_meta( $admin_co, '_wcb_company_owner', (string) $colleague );
update_user_meta( $linked, '_wcb_company_id', $linked_co );

// Every email the event sends, and every community notice.
$mail   = array();
$notice = array();
$on_mail = static function ( $r, array $a ) use ( &$mail ) {
	$mail[] = is_array( $a['to'] ) ? implode( ',', $a['to'] ) : $a['to'];
	return true;
};
add_filter( 'pre_wp_mail', $on_mail, 99, 2 );
add_action(
	'wcb_notification_created',
	static function ( array $n, $contract = null ) use ( &$notice ): void {
		$notice[] = array( (int) $n['user_id'], (int) ( $contract['recipient_id'] ?? 0 ) );
	},
	10,
	2
);
$to = static fn( int $id ): string => get_userdata( $id )->user_email;

$events = array(
	'EmailAppReceived'   => static fn( $e, int $job, int $app ) => $e->handle( $app, $job, $candidate ),
	'EmailAppWithdrawn'  => static fn( $e, int $job, int $app ) => $e->handle( $app, $job, $candidate ),
	'EmailJobApproved'   => static fn( $e, int $job ) => $e->handle( $job ),
	'EmailJobRejected'   => static fn( $e, int $job ) => $e->handle( $job, 'Not a job' ),
	'EmailJobExpired'    => static fn( $e, int $job ) => $e->handle( $job ),
	'EmailJobExpiring'   => static fn( $e, int $job ) => $e->handle( $job, 3 ),
	'EmailJobLateReview' => static fn( $e, int $job ) => $e->handle( $job ),
);
add_filter( 'wcb_email_announces_notification', '__return_true', 99 ); // Pro's bell announces some of these itself.
$told = static function ( int $job, int $who, string $what ) use ( $events, &$mail, &$notice, $to, $candidate, $post, $ok ): void {
	$app = $post( 'wcb_application', 'Application', $candidate );
	update_post_meta( $app, '_wcb_job_id', $job );
	update_post_meta( $app, '_wcb_candidate_id', $candidate );
	foreach ( $events as $class => $send ) {
		$mail   = array();
		$notice = array();
		$name   = '\WCB\Modules\Notifications\Emails\\' . $class;
		$send( new $name(), $job, $app );
		$ok( array( $to( $who ) ) === $mail && array( array( $who, $who ) ) === $notice, "{$what}: {$class} (" . implode( ' ', $mail ) . ')' );
	}
};

$told( $post( 'wcb_job', 'Baker', $admin, $own_co ), $employer, 'an administrator posts for an employer\'s company' );
$told( $post( 'wcb_job', 'Joiner', $admin, $admin_co ), $colleague, 'the administrator created the company too, an employer runs it' );
$told( $post( 'wcb_job', 'Boat mender', $admin, $linked_co ), $linked, 'the company is linked on the employer\'s account' );
$told( $post( 'wcb_job', 'Pastry chef', $employer, $own_co ), $employer, 'an employer posts their own job, one email' );

$contact = '\WCB\Modules\Employers\EmployersModule::job_contact';
if ( is_callable( $contact ) ) {
	$who = static fn( int $author, int $company ): int => $contact( get_post( $post( 'wcb_job', 'Any job', $author, $company ) ) );
	$ok( $colleague === $who( $colleague, $own_co ), 'a co-owner who posted the job is told, not the company\'s creator' );
	$ok( $employer === $who( $linked, $own_co ), 'an employer who does not run the company is not the one told' );
	$ok( $admin === $who( $admin, $staff_co ), 'no employer runs the company: the author is told' );
	$ok( $admin === $who( $admin, 0 ) && $employer === $who( $employer, 0 ), 'a job without a company: the author' );
	$ok( $admin === $who( $admin, 999999999 ), 'a deleted company: the author' );
} else {
	$ok( false, 'EmployersModule::job_contact() exists' );
}

// The notice stays visible to the employer it was sent to.
$pending = $post( 'wcb_job', 'Waiting job', $admin, $own_co, 'pending' );
$app     = $post( 'wcb_application', 'Application', $candidate );
update_post_meta( $app, '_wcb_job_id', $pending );
update_post_meta( $app, '_wcb_candidate_id', $candidate );
$sees = static fn( int $viewer ): array => apply_filters(
	'wcb_community_notification_visible',
	array( 'job' => true, 'app' => true ),
	$viewer,
	array(
		'job' => array( 'object_type' => 'job', 'object_id' => $pending ),
		'app' => array( 'object_type' => 'application', 'object_id' => $app, 'type' => 'application_submitted' ),
	)
);
$ok( array( 'job' => true, 'app' => true ) === $sees( $employer ), 'the employer sees the notices about a job an administrator posted for them' );
$ok( array( 'job' => false, 'app' => false ) === $sees( $linked ), 'an employer of another company does not' );

remove_filter( 'pre_wp_mail', $on_mail, 99 );
foreach ( $posts as $p ) {
	wp_delete_post( $p, true );
}
foreach ( $users as $u ) {
	wp_delete_user( $u );
}

WP_CLI::log( "{$pass} passed, {$fail} failed" );
exit( $fail ? 1 : 0 );
