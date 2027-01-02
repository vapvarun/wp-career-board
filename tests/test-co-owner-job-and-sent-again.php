<?php
/**
 * A co-owner's job belongs to the company they run, and a job sent for review again reaches the site owner (1.9.4).
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-co-owner-job-and-sent-again.php
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) ) {
	exit;
}
require_once ABSPATH . 'wp-admin/includes/user.php';

$fail = 0;
$ok   = static function ( bool $c, string $l ) use ( &$fail ): void {
	$fail += $c ? 0 : 1;
	WP_CLI::log( ( $c ? '  PASS: ' : '  FAIL: ' ) . $l );
};
$rest = static function ( string $method, string $route, array $params, int $user ): WP_REST_Response {
	wp_set_current_user( $user );
	$r = new WP_REST_Request( $method, $route );
	foreach ( $params as $k => $v ) {
		$r->set_param( $k, $v );
	}
	return rest_do_request( $r );
};
$user = static fn( string $name ): int => (int) wp_insert_user(
	array(
		'user_login' => $name . wp_generate_password( 5, false ),
		'user_pass'  => wp_generate_password(),
		'user_email' => $name . wp_generate_password( 5, false ) . '@example.test',
		'role'       => 'wcb_employer',
	)
);

$creator = $user( 'creator' );
$partner = $user( 'partner' );
$admin   = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0]; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
$company = (int) wp_insert_post( array( 'post_type' => 'wcb_company', 'post_status' => 'publish', 'post_title' => 'Alder Lane Bakery', 'post_author' => $creator ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
$main    = static fn( int $id ): int => \WCB\Core\CompanyMetaShape::resolve_company_id( $id );

// Who gets the review mail. The mail itself may wait in a queue, so the trigger is counted.
$mails   = 0;
add_filter( 'wcb_job_default_status', static fn(): string => 'pending', 99 );
add_filter(
	'pre_wp_mail',
	static function ( $sent, array $mail ) use ( &$mails ) {
		$mails += str_contains( (string) $mail['message'], 'awaiting review' ) ? 1 : 0;
		return true;
	},
	10,
	2
);
$sent_again = array();
add_action(
	'wcb_job_sent_for_review',
	static function ( $job_id, $previous ) use ( &$sent_again ) {
		$sent_again[] = array( (int) $job_id, $previous );
	},
	10,
	2
);
$run_queue = static function (): void {
	if ( class_exists( 'ActionScheduler_QueueRunner' ) ) {
		ActionScheduler_QueueRunner::instance()->run( 'WCB test' );
	}
};

$ok( 0 === $main( $partner ), 'someone who runs no company has none' );
\WCB\Modules\Employers\EmployersModule::add_company_owner( $company, $partner );
$ok( $company === $main( $partner ), 'a co-owner without a company of their own has the one they co-own' );

$r   = $rest( 'POST', '/wcb/v1/jobs', array( 'title' => 'Pastry Chef', 'description' => 'Early shifts in a small bakery.' ), $partner ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
$job = (int) ( $r->get_data()['id'] ?? 0 );
$run_queue();
$ok( $job > 0 && (int) get_post_meta( $job, '_wcb_company_id', true ) === $company, 'their job belongs to that company' );
$ok( 'Alder Lane Bakery' === get_post_meta( $job, '_wcb_company_name', true ), 'and carries its name' );
$ok( \WCB\Modules\Employers\EmployersModule::owns_job( $creator, get_post( $job ) ), 'the other owner sees it' );
$ok( 1 === $mails, "a new job mails the site owner once (got {$mails})" );

$rest( 'POST', '/wcb/v1/jobs/' . $job . '/reject', array( 'reason' => 'Add the salary.' ), $admin );
$ok( 'draft' === get_post_status( $job ), 'the site owner rejects it' );
$mails = 0;
$rest( 'PATCH', '/wcb/v1/jobs/' . $job, array( 'title' => 'Pastry Chef, mornings' ), $partner );
$run_queue();
$ok( 0 === $mails, 'editing the rejected job mails nobody' );
$rest( 'PATCH', '/wcb/v1/jobs/' . $job, array( 'status' => 'publish' ), $partner );
$run_queue();
$ok( 'pending' === get_post_status( $job ) && 1 === $mails, "sent again: one mail to the site owner (got {$mails})" );
$rest( 'PATCH', '/wcb/v1/jobs/' . $job, array( 'status' => 'publish', 'title' => 'Pastry Chef' ), $partner ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
$run_queue();
$ok( 1 === $mails, 'a change while it waits sends no second mail' );
$ok( array( array( $job, 'draft' ) ) === $sent_again, 'wcb_job_sent_for_review fires once, with the job and the status it left' );

\WCB\Modules\Employers\EmployersModule::remove_company_owner( $company, $partner );
$ok( 0 === $main( $partner ) && ! \WCB\Modules\Employers\EmployersModule::owned_companies( $partner ), 'taken off the company, they have none again' );

wp_set_current_user( $admin );
wp_delete_post( $job, true );
wp_delete_post( $company, true );
wp_delete_user( $creator );
wp_delete_user( $partner );
WP_CLI::log( $fail ? "FAILED: {$fail}" : 'ALL PASS' );
exit( $fail ? 1 : 0 );
