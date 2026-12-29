<?php
/**
 * "Delete my account" end to end (Account Deletion Standard, 1.9.1): request, email confirmation, the paused wait,
 * Cancel, the delete job in small steps over 5,000+ rows, a killed step that resumes, one pending job per member,
 * wp-admin deletes cleared in steps, nothing queued without data, and administrators never.
 *
 * Run: wp eval-file <path>/wp-career-board/tests/test-account-deletion.php
 * Needs Action Scheduler (any plugin that bundles it). Leaves no members behind.
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

use WCB\Modules\Account\AccountDeletionService as Service;

require_once ABSPATH . 'wp-admin/includes/user.php';
if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
	WP_CLI::error( 'Action Scheduler is not loaded on this site.' );
}
global $wpdb;
$pass = 0;
$fail = 0;
$ok   = static function ( bool $c, string $l ) use ( &$pass, &$fail ): void {
	$c ? ++$pass : ++$fail;
	WP_CLI::log( ( $c ? '  PASS: ' : '  FAIL: ' ) . $l );
};
add_filter( 'pre_wp_mail', '__return_true' );
$tag  = 'ad' . strtolower( wp_generate_password( 6, false, false ) );
$made = array();
$user = static function ( string $n, string $role = 'wcb_candidate' ) use ( $tag, &$made ): int {
	$id     = (int) wp_insert_user( array( 'user_login' => "{$tag}{$n}", 'user_email' => "{$tag}{$n}@example.test", 'display_name' => "{$tag} {$n}", 'user_pass' => 'pw-' . $tag, 'role' => $role ) );
	$made[] = $id;
	return $id;
};
$blog    = get_current_blog_id();
$pending = static fn( int $uid ): array => as_get_scheduled_actions(
	array(
		'hook'     => Service::ERASE_HOOK,
		'args'     => array( $uid, $blog ),
		'group'    => 'wp-career-board',
		'status'   => ActionScheduler_Store::STATUS_PENDING,
		'per_page' => 10,
	),
	'ids'
);
$state   = static fn( int $uid ) => get_option( 'wcb_erase_' . $uid );
$wcb_rest = static function ( string $method, string $route, int $as, array $body = array() ): array {
	wp_set_current_user( $as );
	$req = new WP_REST_Request( $method, $route );
	foreach ( $body as $k => $v ) {
		$req->set_param( $k, $v );
	}
	$res = rest_do_request( $req );
	wp_set_current_user( 0 );
	return array( $res->get_status(), (array) json_decode( (string) wp_json_encode( $res->get_data() ), true ) );
};
// The email-link limit is 3 an hour per member; a flow that asks again for the same member starts a fresh hour.
$fresh_hour = static function ( int $uid ): void {
	foreach ( array( 'wcb_rl_delete_', 'wcb_rl_delete_email_' ) as $bucket ) {
		delete_transient( $bucket . md5( wp_salt() . 'user:' . $uid ) );
	}
};
// The emailed link counts only when opened signed in as the member who asked.
$confirm = static function ( int $request_id ): void {
	wp_set_current_user( (int) ( wp_get_user_request( $request_id )->request_data[ Service::REQUEST_USER_KEY ] ?? 0 ) );
	do_action( 'user_request_action_confirmed', $request_id );
	wp_set_current_user( 0 );
};
// Runs the member's job until it ends, the way Action Scheduler would; returns the number of runs.
$drain = static function ( int $uid ) use ( $blog, $pending, $state, $ok ): int {
	$runs = 0;
	$one  = true;
	while ( false !== $state( $uid ) && $runs < 500 ) {
		do_action( Service::ERASE_HOOK, $uid, $blog );
		++$runs;
		$left = count( $pending( $uid ) );
		$one  = $one && ( false === $state( $uid ) ? 0 === $left : 1 === $left );
	}
	$ok( $one, "never more than one pending job while it ran ({$runs} runs)" );
	return $runs;
};
$bulk_applications = static function ( int $candidate, int $job, int $n ) use ( $wpdb, $tag ): void {
	$now = current_time( 'mysql', true );
	for ( $done = 0; $done < $n; $done += 500 ) {
		$rows = array();
		for ( $i = $done; $i < min( $n, $done + 500 ); $i++ ) {
			$rows[] = $wpdb->prepare( '(%d,%s,%s,%s,%s,%s,%s,%s,%s,%s)', $candidate, $now, $now, "{$tag} application {$i}", 'publish', "{$tag}-app-{$i}", 'wcb_application', $now, $now, '' );
		}
		$wpdb->query( "INSERT INTO {$wpdb->posts} (post_author,post_date,post_date_gmt,post_title,post_status,post_name,post_type,post_modified,post_modified_gmt,post_content) VALUES " . implode( ',', $rows ) ); // phpcs:ignore
	}
	$ids  = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'wcb_application' AND post_name LIKE %s", $wpdb->esc_like( "{$tag}-app-" ) . '%' ) );
	$meta = array();
	foreach ( $ids as $id ) {
		if ( ! get_post_meta( (int) $id, '_wcb_job_id', true ) ) {
			$meta[] = $wpdb->prepare( '(%d,%s,%s),(%d,%s,%s)', $id, '_wcb_candidate_id', (string) $candidate, $id, '_wcb_job_id', (string) $job );
		}
	}
	foreach ( array_chunk( $meta, 500 ) as $chunk ) {
		$wpdb->query( "INSERT INTO {$wpdb->postmeta} (post_id,meta_key,meta_value) VALUES " . implode( ',', $chunk ) ); // phpcs:ignore
	}
};
$count_apps = static fn( int $uid ): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_wcb_candidate_id' AND meta_value = %s", (string) $uid ) );

// 1. Nothing queued for a member with nothing here.
WP_CLI::log( '--- no data, nothing queued ---' );
$empty = $user( 'empty' );
wp_delete_user( $empty );
$ok( ! $pending( $empty ) && false === $state( $empty ), 'deleting a member with no Career Board data queues nothing' );

// 2. Administrators never.
WP_CLI::log( '--- administrators ---' );
$admin = $user( 'admin', 'administrator' );
list( $code, $body ) = $wcb_rest( 'POST', '/wcb/v1/account/delete', $admin, array( 'password' => 'pw-' . $tag ) );
$ok( 403 === $code && 'wcb_delete_forbidden' === ( $body['code'] ?? '' ), "an administrator is refused ({$code})" );
$forced = wp_create_user_request( "{$tag}admin@example.test", 'remove_personal_data', array( Service::APP_DELETE_FLAG => true, Service::REQUEST_USER_KEY => $admin ), 'confirmed' );
Service::start_wait( $forced );
$ok( ! Service::is_paused( $admin ) && ! $pending( $admin ), 'a confirmed request naming an administrator pauses nothing' );
wp_delete_post( $forced, true );

// 3. The member asks, confirms, is paused and hidden, cancels, everything is back.
WP_CLI::log( '--- request, pause, cancel ---' );
$cand   = $user( 'cand' );
$boss   = $user( 'boss', 'wcb_employer' );
$job    = (int) wp_insert_post( array( 'post_type' => 'wcb_job', 'post_status' => 'publish', 'post_title' => "{$tag} job", 'post_author' => $boss ) );
$resume = post_type_exists( 'wcb_resume' ) ? (int) wp_insert_post( array( 'post_type' => 'wcb_resume', 'post_status' => 'publish', 'post_title' => "{$tag} resume", 'post_author' => $cand ) ) : 0;
$bulk_applications( $cand, $job, 5200 );
$log = array();
for ( $i = 0; $i < 300; $i++ ) {
	$log[] = $wpdb->prepare( '(%d,%s,%s,%s,%s)', $cand, 'test', 'email', '{}', 'sent' );
}
$wpdb->query( "INSERT INTO {$wpdb->prefix}wcb_notifications_log (user_id,event_type,channel,payload,status) VALUES " . implode( ',', $log ) ); // phpcs:ignore
$ledger = $wpdb->get_var( "SHOW TABLES LIKE '{$wpdb->prefix}wcb_credit_ledger'" ) ? 2 : 0;
for ( $i = 0; $i < $ledger; $i++ ) {
	$wpdb->insert( $wpdb->prefix . 'wcb_credit_ledger', array( 'user_id' => $cand, 'entry_type' => 'purchase', 'amount' => 5, 'note' => $tag, 'created_at' => current_time( 'mysql', true ) ) );
}
$ok( $count_apps( $cand ) >= 5200, 'seeded 5,200 applications and 300 email log rows' );

list( $code ) = $wcb_rest( 'POST', '/wcb/v1/account/delete', $cand, array( 'password' => 'wrong' ) );
$ok( 403 === $code, "a wrong password is refused ({$code})" );
list( $code, $body ) = $wcb_rest( 'POST', '/wcb/v1/account/delete', $cand, array( 'method' => 'email' ) );
$ok( 200 === $code && 'pending' === $body['status'] && $body['can_cancel'], "asking files a pending request ({$code})" );
$rid = (int) $body['request_id'];
$ok( ! Service::is_paused( $cand ) && ! $pending( $cand ), 'nothing is paused or queued before the email is confirmed' );
$confirm( $rid );
list( $code, $body ) = $wcb_rest( 'GET', '/wcb/v1/account/delete', $cand );
$ok( 200 === $code && 'scheduled' === $body['status'] && $body['delete_after'] && '' !== $body['message'], 'confirming pauses the account with a date' );
$ok( 1 === count( $pending( $cand ) ), 'one pending job for the end of the wait' );
$ok( ! $resume || 'draft' === get_post_status( $resume ), 'the resume is off the site while paused' );
list( $code, $body ) = $wcb_rest( 'GET', "/wcb/v1/candidates/{$cand}", $boss );
$ok( 404 === $code, "the profile is hidden from others ({$code})" );
list( $code, $body ) = $wcb_rest( 'POST', '/wcb/v1/jobs', $cand, array( 'title' => 'x' ) );
$ok( 403 === $code && 'wcb_account_paused' === ( $body['code'] ?? '' ), "a write from the paused member is refused ({$code})" );
wp_set_current_user( $cand );
$ok( ! \WCB\Core\Access::can( 'wcb/apply-jobs' ) && \WCB\Core\Access::can( 'wcb/access-candidate-dashboard' ), 'the permission layer allows only the dashboard while paused' );
wp_set_current_user( 0 );
Service::queue_user_erase( $cand );
$ok( 1 === count( $pending( $cand ) ), 'queuing again keeps one pending job' );
// queue_user_erase brought it to now; the job sees the wait and moves itself back.
do_action( Service::ERASE_HOOK, $cand, $blog );
$ok( $count_apps( $cand ) >= 5200 && 1 === count( $pending( $cand ) ), 'a run before the date deletes nothing and waits again' );

list( $code, $body ) = $wcb_rest( 'POST', '/wcb/v1/account/delete/cancel', $cand );
$ok( 200 === $code && 'none' === $body['status'], "Cancel deletion ({$code})" );
$drain( $cand ); // The job puts back what the first page did not.
$ok( ! Service::is_paused( $cand ) && ! $pending( $cand ) && false === $state( $cand ) && ! get_post( $rid ), 'cancel unpauses, drops the job and the request' );
$ok( ! $resume || 'publish' === get_post_status( $resume ), 'cancel puts the resume back' );
list( $code ) = $wcb_rest( 'POST', '/wcb/v1/account/delete/cancel', $cand );
$ok( 409 === $code, "nothing left to cancel ({$code})" );
list( $code ) = $wcb_rest( 'DELETE', '/wcb/v1/me/deletion', $cand );
$ok( 409 === $code, "nor through DELETE /me/deletion ({$code})" );

// 4. Email change drops an unconfirmed request; another member's request is never adopted.
WP_CLI::log( '--- request matching ---' );
$fresh_hour( $cand );
list( , $body ) = $wcb_rest( 'POST', '/wcb/v1/account/delete', $cand, array( 'method' => 'email' ) );
$old = (int) $body['request_id'];
wp_update_user( array( 'ID' => $cand, 'user_email' => "{$tag}cand2@example.test" ) );
$ok( ! get_post( $old ), 'an email change drops the pending request' );
$other   = $user( 'other' );
$foreign = wp_create_user_request( "{$tag}cand2@example.test", 'remove_personal_data', array( Service::REQUEST_USER_KEY => $other ) );
list( $code, $body ) = $wcb_rest( 'POST', '/wcb/v1/account/delete', $cand, array( 'method' => 'email' ) );
$ok( 409 === $code && 'wcb_delete_request_open' === ( $body['code'] ?? '' ) && $other === (int) wp_get_user_request( $foreign )->request_data[ Service::REQUEST_USER_KEY ], "a request naming another member is never taken over ({$code})" );
wp_delete_post( $foreign, true );
$fresh_hour( $cand );
list( , $body ) = $wcb_rest( 'POST', '/wcb/v1/account/delete', $cand, array( 'method' => 'email' ) );
$rid = (int) $body['request_id'];

// The app's old routes still answer, in the new flow.
list( $code ) = $wcb_rest( 'DELETE', '/wcb/v1/me', $other, array( 'password' => 'wrong' ) );
$ok( 403 === $code, "DELETE /me refuses a wrong password ({$code})" );
list( $code, $body ) = $wcb_rest( 'GET', '/wcb/v1/me/deletion', $cand );
$ok( 200 === $code && 'pending' === $body['status'], "GET /me/deletion reports the pending request ({$code})" );

// 5. The wait ends: the job deletes in small steps, a killed step resumes, then the account goes.
WP_CLI::log( '--- the delete job ---' );
$confirm( $rid );
update_user_option( $cand, Service::PAUSE_OPTION, time() - 1 );
$st          = $state( $cand );
$st['tries'] = 2; // Left over from an earlier deletion: a new one starts at 0.
update_option( 'wcb_erase_' . $cand, $st, false );
Service::queue_user_erase( $cand );
$ok( 0 === $state( $cand )['tries'], 'retries reset for a new run' );
$apps   = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wcb_candidate_id' AND meta_value = %s ORDER BY post_id ASC", (string) $cand ) );
$victim = (int) $apps[150];
$killer = static function ( $post_id ) use ( $victim ): void {
	if ( (int) $post_id === $victim ) {
		throw new RuntimeException( 'killed' );
	}
};
add_action( 'before_delete_post', $killer );
do_action( Service::ERASE_HOOK, $cand, $blog );
$ok( $count_apps( $cand ) < 5200, 'the first page deleted at most 100' );
$died = false;
try {
	do_action( Service::ERASE_HOOK, $cand, $blog );
} catch ( RuntimeException $e ) {
	$died = true;
}
remove_action( 'before_delete_post', $killer );
$retry = $pending( $cand );
$when  = $retry ? as_next_scheduled_action( Service::ERASE_HOOK, array( $cand, $blog ), 'wp-career-board' ) : 0;
$ok( $died && 1 === count( $retry ) && $when > time() + 200 && 1 === $state( $cand )['tries'], sprintf( 'a killed page leaves one retry about 5 minutes out (died %d, jobs %d, in %ds, tries %d)', $died, count( $retry ), $when - time(), $state( $cand )['tries'] ?? -1 ) );
$runs = $drain( $cand );
$ok( $runs >= 50, "the rest ran in pages of 100 ({$runs} runs)" );
clean_user_cache( $cand );
$ok( ! get_userdata( $cand ), 'the account is deleted' );
$ok( 0 === $count_apps( $cand ) && ! get_post( $victim ), 'every application is gone' );
$ok( 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wcb_notifications_log WHERE user_id = %d", $cand ) ), 'the email log is gone' );
$ok( ! $resume || ! get_post( $resume ), 'the resume is gone' );
$ok( 'request-completed' === get_post_status( $rid ), 'the request is completed' );
if ( $ledger ) {
	$ok( $ledger === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wcb_credit_ledger WHERE user_id = 0 AND note = %s", $tag ) ), 'credit ledger rows are kept without the member' );
	$wpdb->delete( $wpdb->prefix . 'wcb_credit_ledger', array( 'note' => $tag ) );
}

// 6. Three failed tries, then a log line and no job.
WP_CLI::log( '--- retries ---' );
$stuck = $user( 'stuck' );
update_option( 'wcb_erase_' . $stuck, array( 'request' => 0, 'delete' => false, 'email' => '', 'index' => 0, 'tries' => 3 ), false );
do_action( Service::ERASE_HOOK, $stuck, $blog );
$ok( ! $pending( $stuck ) && 3 === $state( $stuck )['tries'], 'after three tries the job stops' );
delete_option( 'wcb_erase_' . $stuck );

// 7. An employer: jobs without applications go, a job with someone else's application is closed and kept.
WP_CLI::log( '--- employer ---' );
$emp     = $user( 'emp', 'wcb_employer' );
$appl    = $user( 'appl' );
$company = (int) wp_insert_post( array( 'post_type' => 'wcb_company', 'post_status' => 'publish', 'post_title' => "{$tag} co", 'post_author' => $emp ) );
$lone    = (int) wp_insert_post( array( 'post_type' => 'wcb_job', 'post_status' => 'publish', 'post_title' => "{$tag} lone", 'post_author' => $emp ) );
$busy    = (int) wp_insert_post( array( 'post_type' => 'wcb_job', 'post_status' => 'publish', 'post_title' => "{$tag} busy", 'post_author' => $emp ) );
update_post_meta( $busy, '_wcb_company_id', $company );
$theirs = (int) wp_insert_post( array( 'post_type' => 'wcb_application', 'post_status' => 'publish', 'post_title' => "{$tag} theirs", 'post_author' => $appl ) );
update_post_meta( $theirs, '_wcb_job_id', $busy );
update_post_meta( $theirs, '_wcb_candidate_id', $appl );
list( , $body ) = $wcb_rest( 'POST', '/wcb/v1/account/delete', $emp, array( 'method' => 'email' ) );
$erid = (int) $body['request_id'];
$confirm( $erid );
$ok( 'draft' === get_post_status( $busy ) && 'draft' === get_post_status( $company ), 'the paused employer\'s jobs and company are off the site' );
update_user_option( $emp, Service::PAUSE_OPTION, time() - 1 );
$drain( $emp );
clean_user_cache( $emp );
$ok( ! get_userdata( $emp ) && ! get_post( $lone ), 'the account and the job without applications are deleted' );
$ok( 'wcb_closed' === get_post_status( $busy ) && get_post( $theirs ) && $appl === (int) get_post_meta( $theirs, '_wcb_candidate_id', true ), 'the job with another member\'s application is closed and kept, with the application' );
$ok( (bool) get_post( $company ), 'the company a kept job names stays' );
clean_post_cache( $busy );
$ok( (int) get_users( array( 'role' => 'administrator', 'orderby' => 'ID', 'order' => 'ASC', 'number' => 1, 'fields' => 'ID' ) )[0] === (int) get_post( $busy )->post_author, 'the kept job passes to the first administrator' );

// 7b. A company a colleague also runs stays online and passes to them; one shared only with a paused person does not.
WP_CLI::log( '--- shared company ---' );
$founder    = $user( 'creator', 'wcb_employer' );
$partner = $user( 'partner', 'wcb_employer' );
$linked  = $user( 'linked', 'wcb_employer' );
$leaving = $user( 'leaving', 'wcb_employer' );
$co      = static function ( string $n, int $author, array $owners = array() ) use ( $tag ): int {
	$id = (int) wp_insert_post( array( 'post_type' => 'wcb_company', 'post_status' => 'publish', 'post_title' => "{$tag} {$n}", 'post_author' => $author ) );
	foreach ( $owners as $o ) {
		add_post_meta( $id, '_wcb_company_owner', (string) $o );
	}
	return $id;
};
$shared = $co( 'shared', $founder, array( $partner ) );
$halted = $co( 'halted', $founder, array( $leaving ) );
$own    = $co( 'own', $founder );
update_user_meta( $linked, '_wcb_company_id', $shared );
update_user_option( $leaving, Service::PAUSE_OPTION, time() + DAY_IN_SECONDS );
$keep = (int) wp_insert_post( array( 'post_type' => 'wcb_job', 'post_status' => 'publish', 'post_title' => "{$tag} keep", 'post_author' => $partner ) );
update_post_meta( $keep, '_wcb_company_id', $shared );
list( , $body ) = $wcb_rest( 'POST', '/wcb/v1/account/delete', $founder, array( 'method' => 'email' ) );
$confirm( (int) $body['request_id'] );
$ok( 'publish' === get_post_status( $shared ) && 'draft' === get_post_status( $own ) && 'draft' === get_post_status( $halted ), 'while its creator waits, only the company a colleague runs stays online' );
update_user_option( $founder, Service::PAUSE_OPTION, time() - 1 );
$drain( $founder );
clean_user_cache( $founder );
clean_post_cache( $shared );
$ok( ! get_userdata( $founder ) && 'publish' === get_post_status( $shared ) && $partner === (int) get_post( $shared )->post_author, 'after the deletion the company is online and belongs to the co-owner' );
$ok( array( $partner, $linked ) === array_column( \WCB\Modules\Employers\EmployersModule::company_owners( $shared ), 'id' ) && $shared === (int) get_user_meta( $linked, '_wcb_company_id', true ), 'a linked colleague keeps it too' );
$ok( 'publish' === get_post_status( $keep ), 'the co-owner\'s job stays open' );
$ok( ! get_post( $own ), 'the company nobody else runs is deleted' );
wp_delete_user( $partner );
clean_post_cache( $shared );
$ok( 'publish' === get_post_status( $shared ) && $linked === (int) get_post( $shared )->post_author, 'deleted in wp-admin without handing content over: same rule' );
$drain( $partner );
update_user_meta( $linked, '_wcb_employer_banned', '1' );
$ok( 'draft' === get_post_status( $shared ), 'a ban still hides the company' );
$alone = $co( 'alone', $leaving );
wp_delete_user( $leaving );
$ok( 'draft' === get_post_status( $alone ), 'a company nobody else runs goes offline' );
foreach ( array( $shared, $halted, $keep, $alone ) as $id ) {
	wp_delete_post( $id, true );
}

// 8. Deleted in wp-admin: the same job clears the data, in steps (applications anonymised, owner decision D3).
WP_CLI::log( '--- deleted in wp-admin ---' );
$gone = $user( 'gone' );
$bulk_applications( $gone, $job, 300 );
$mjobs_apps = array();
$kept_apps = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wcb_candidate_id' AND meta_value = %s", (string) $gone ) );
$told = array();
add_action( 'wcb_application_anonymised', $hear = static function ( $id ) use ( &$told ): void { $told[] = (int) $id; } );
wp_delete_user( $gone );
$ok( 1 === count( $pending( $gone ) ), 'deleting the user queues one job' );
$runs = $drain( $gone );
remove_action( 'wcb_application_anonymised', $hear );
$ok( $kept_apps && ! array_diff( array_map( 'intval', $kept_apps ), $told ), 'add-ons hear about each anonymised application (' . count( $told ) . ')' );
$ok( $runs >= 3 && 0 === $count_apps( $gone ), "its applications were cleared in {$runs} runs" );

// 8b. An add-on that says it holds rows for a member with nothing else here gets the job queued.
$held = $user( 'held' );
$mine = static fn( $found, $id ) => $found || (int) $id === $held;
add_filter( 'wcb_member_has_data', $mine, 10, 2 );
wp_delete_user( $held );
remove_filter( 'wcb_member_has_data', $mine );
$ok( 1 === count( $pending( $held ) ), 'an add-on\'s data queues the clean-up job' );
$drain( $held );

// 9. A user deleted in wp-admin: what was saved as a guest under their address is matched only after a claim.
WP_CLI::log( '--- data saved as a guest ---' );
$guest = $user( 'guest' );
$gmail = "{$tag}guest@example.test";
$gapp  = (int) wp_insert_post( array( 'post_type' => 'wcb_application', 'post_status' => 'publish', 'post_title' => "{$tag} guest app", 'post_author' => 0 ) );
update_post_meta( $gapp, '_wcb_guest_email', $gmail );
update_post_meta( $gapp, '_wcb_job_id', $job );
$wpdb->insert( $wpdb->prefix . 'wcb_notifications_log', array( 'user_id' => 0, 'event_type' => 'test', 'channel' => 'email', 'payload' => wp_json_encode( array( 'to' => $gmail ) ), 'status' => 'sent' ) );
$alerts = (bool) $wpdb->get_var( "SHOW TABLES LIKE '{$wpdb->prefix}wcb_job_alerts'" );
if ( $alerts ) {
	$wpdb->insert( $wpdb->prefix . 'wcb_job_alerts', array( 'user_id' => 0, 'email' => $gmail, 'search_query' => $tag ) );
}
wp_delete_user( $guest );
$ok( 0 === count( $pending( $guest ) ), 'a member with nothing of their own queues no job' );
$ok( $gmail === (string) get_post_meta( $gapp, '_wcb_guest_email', true ), 'the guest application is unchanged' );
$ok( 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wcb_notifications_log WHERE user_id = 0 AND payload LIKE %s", '%' . $wpdb->esc_like( $gmail ) . '%' ) ), 'and so is its email-log row' );
if ( $alerts ) {
	$ok( 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wcb_job_alerts WHERE email = %s", $gmail ) ), 'and the guest job alert' );
	$wpdb->delete( $wpdb->prefix . 'wcb_job_alerts', array( 'email' => $gmail ) );
}
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}wcb_notifications_log WHERE user_id = 0 AND payload LIKE %s", '%' . $wpdb->esc_like( $gmail ) . '%' ) ); // phpcs:ignore
wp_delete_post( $gapp, true );

// 10. A CV survives no reassignment: deleted with its posts given to someone else, the private file still goes.
WP_CLI::log( '--- private files ---' );
$cv_owner = $user( 'cv' );
$heir     = $user( 'heir', 'administrator' );
$cv       = (int) wp_insert_attachment( array( 'post_title' => "{$tag} cv", 'post_mime_type' => 'application/pdf', 'post_status' => 'private', 'post_author' => $cv_owner ), false );
update_post_meta( $cv, \WCB\Core\PrivateFiles::META, 1 );
wp_delete_user( $cv_owner, $heir );
$ok( $heir === (int) get_post_field( 'post_author', $cv ) && 1 === count( $pending( $cv_owner ) ), 'core gave the file to the new owner, and the job was queued with it noted' );
$drain( $cv_owner );
$ok( ! get_post( $cv ), 'the private file is deleted anyway' );

// 11. The owner completes the request by hand during the wait: the deletion still finishes; nothing is deleted early.
WP_CLI::log( '--- request completed by hand ---' );
$hand = $user( 'hand' );
$happ = (int) wp_insert_post( array( 'post_type' => 'wcb_application', 'post_status' => 'publish', 'post_title' => "{$tag} hand app", 'post_author' => $hand ) );
update_post_meta( $happ, '_wcb_candidate_id', $hand );
update_post_meta( $happ, '_wcb_job_id', $job );
list( , $body ) = $wcb_rest( 'POST', '/wcb/v1/account/delete', $hand, array( 'method' => 'email' ) );
$hrid = (int) $body['request_id'];
$confirm( $hrid );
$ok( ! Service::deletes_content( $hand ), 'during the wait an erase anonymises, never deletes' );
wp_update_post( array( 'ID' => $hrid, 'post_status' => 'request-completed' ) );
update_user_option( $hand, Service::PAUSE_OPTION, time() - 1 );
$ok( Service::deletes_content( $hand ), 'after the wait it deletes' );
$drain( $hand );
clean_user_cache( $hand );
$ok( ! get_userdata( $hand ) && ! get_post( $happ ), 'a request completed by hand still ends in the deletion' );

// 12. Scheduled the old way: the member's open request is reused; a request that cannot be reused keeps the old flags.
WP_CLI::log( '--- 1.9.1 migration ---' );
$old_m = $user( 'oldm' );
$filed = wp_create_user_request( "{$tag}oldm@example.test", 'remove_personal_data' );
update_user_meta( $old_m, Service::META_SCHEDULED, time() + DAY_IN_SECONDS );
$blocked = $user( 'oldb' );
$theirs2 = wp_create_user_request( "{$tag}oldb@example.test", 'remove_personal_data', array( Service::REQUEST_USER_KEY => $other ) );
update_user_meta( $blocked, Service::META_SCHEDULED, time() + DAY_IN_SECONDS );
Service::migrate_legacy();
$req = wp_get_user_request( $filed );
$ok( 'request-confirmed' === $req->status && $old_m === (int) $req->request_data[ Service::REQUEST_USER_KEY ] && Service::is_paused( $old_m ) && 1 === count( $pending( $old_m ) ) && ! get_user_meta( $old_m, Service::META_SCHEDULED, true ), 'the open request is reused, confirmed and paused; the old flag goes' );
$ok( (bool) get_user_meta( $blocked, Service::META_SCHEDULED, true ) && ! Service::is_paused( $blocked ), 'a member whose request cannot be reused keeps the old flag' );
foreach ( array( $filed, $theirs2 ) as $id ) {
	wp_delete_post( $id, true );
}
delete_user_meta( $blocked, Service::META_SCHEDULED );

// 13. A member who also writes for the site: their WordPress post stays, owned by the first administrator.
WP_CLI::log( '--- own posts pass to the first admin ---' );
$heir   = (int) get_users( array( 'role' => 'administrator', 'orderby' => 'ID', 'order' => 'ASC', 'number' => 1, 'fields' => 'ID' ) )[0];
$writer = $user( 'writer', 'author' );
$wpost  = (int) wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => "{$tag} writer post", 'post_author' => $writer ) );
$wapp   = (int) wp_insert_post( array( 'post_type' => 'wcb_application', 'post_status' => 'publish', 'post_title' => "{$tag} writer app", 'post_author' => $writer ) );
update_post_meta( $wapp, '_wcb_candidate_id', $writer );
update_post_meta( $wapp, '_wcb_job_id', $job );
list( , $body ) = $wcb_rest( 'POST', '/wcb/v1/account/delete', $writer, array( 'method' => 'email' ) );
$confirm( (int) $body['request_id'] );
update_user_option( $writer, Service::PAUSE_OPTION, time() - 1 );
$drain( $writer );
clean_user_cache( $writer );
clean_post_cache( $wpost );
$ok( ! get_userdata( $writer ) && ! get_post( $wapp ), 'the writer\'s account and application are deleted' );
$ok( 'publish' === get_post_status( $wpost ) && $heir === (int) get_post( $wpost )->post_author, "their WordPress post stays, now owned by the first administrator (#{$heir})" );
wp_delete_post( $wpost, true );

// 14. A paused applicant's applications leave the employer's lists and screens; Cancel brings them back.
WP_CLI::log( '--- paused applicant hidden from the employer ---' );
$seek  = $user( 'seek' );
$job2  = (int) wp_insert_post( array( 'post_type' => 'wcb_job', 'post_status' => 'publish', 'post_title' => "{$tag} job2", 'post_author' => $boss ) );
$sapp  = (int) wp_insert_post( array( 'post_type' => 'wcb_application', 'post_status' => 'publish', 'post_title' => "{$tag} seek app", 'post_author' => $seek ) );
update_post_meta( $sapp, '_wcb_candidate_id', $seek );
update_post_meta( $sapp, '_wcb_job_id', $job2 );
$employer_sees = static function () use ( $wcb_rest, $job2, $boss, $sapp ): array {
	list( , $list ) = $wcb_rest( 'GET', "/wcb/v1/jobs/{$job2}/applications", $boss );
	list( $one )    = $wcb_rest( 'GET', "/wcb/v1/applications/{$sapp}", $boss );
	return array( in_array( $sapp, array_map( 'intval', wp_list_pluck( (array) ( $list['applications'] ?? array() ), 'id' ) ), true ), $one, (int) ( $list['total'] ?? -1 ) );
};
// The export ends the request, so it runs in its own process.
$csv = static fn(): string => (string) WP_CLI::runcommand( 'eval ' . escapeshellarg( "wp_set_current_user( {$boss} ); rest_do_request( new WP_REST_Request( 'GET', '/wcb/v1/jobs/{$job2}/applications/export' ) );" ), array( 'return' => true ) );
$app_count = static fn(): int => \WCB\Modules\Employers\EmployersModule::application_counts( array( $job2 ) )[ $job2 ] ?? 0;
$with_apps = static fn(): int => array_sum( \WCB\Modules\Employers\EmployersModule::dashboard_counts( $boss )['jobs_with_apps'] );
$seek_name = get_userdata( $seek )->display_name;
$had_apps  = $with_apps();
$scv = (int) wp_insert_attachment( array( 'post_title' => "{$tag} seek cv", 'post_mime_type' => 'application/pdf', 'post_status' => 'private', 'post_author' => $seek ), false );
update_post_meta( $scv, \WCB\Core\PrivateFiles::META, 1 );
update_post_meta( $sapp, '_wcb_resume_attachment_id', $scv );
$boss_gets_cv = static function () use ( $boss, $scv ): bool {
	wp_set_current_user( $boss );
	$can = \WCB\Core\PrivateFiles::can_download( $scv );
	wp_set_current_user( 0 );
	return $can;
};
list( $in_list, $one, $total ) = $employer_sees();
$ok( $in_list && 200 === $one && 1 === $total && $boss_gets_cv(), "before: the employer lists and opens it, and gets the CV ({$one}, total {$total})" );
list( , $body ) = $wcb_rest( 'POST', '/wcb/v1/account/delete', $seek, array( 'method' => 'email' ) );
$confirm( (int) $body['request_id'] );
list( $in_list, $one, $total ) = $employer_sees();
list( $moved ) = $wcb_rest( 'POST', "/wcb/v1/applications/{$sapp}/status", $boss, array( 'status' => 'reviewing' ) );
$ok( ! $in_list && 0 === $total && 200 !== $one && 200 !== $moved, "paused: not listed, not counted, not opened ({$one}), status not changed ({$moved})" );
list( , $mine ) = $wcb_rest( 'GET', "/wcb/v1/applications/{$sapp}", $seek );
$ok( $sapp === (int) ( $mine['id'] ?? 0 ), 'paused: the candidate still reads their own application' );
$ok( ! $boss_gets_cv(), 'paused: the employer no longer gets the CV of the hidden application' );
$ok( ! str_contains( $csv(), $seek_name ), 'paused: the CSV export leaves the applicant out' );
$ok( 0 === $app_count() && $had_apps - 1 === $with_apps(), 'paused: the job counts no applicant' );
$ok( null === \WCB\Modules\Notifications\Emails\EmailAppStatus::recipient( $sapp ), 'paused: a status change has nobody to email' );
$wcb_rest( 'POST', '/wcb/v1/account/delete/cancel', $seek );
list( $in_list, $one, $total ) = $employer_sees();
$ok( $in_list && 200 === $one && 1 === $total && 'publish' === get_post_status( $sapp ), 'after Cancel: listed and opened again' );
$ok( str_contains( $csv(), $seek_name ) && 1 === $app_count() && $had_apps === $with_apps(), 'after Cancel: exported and counted again' );

// 15. An application the member authored without a candidate ID is still theirs: anonymised when deleted in wp-admin.
WP_CLI::log( '--- authored, no candidate ID ---' );
$auth = $user( 'auth' );
$aapp = (int) wp_insert_post( array( 'post_type' => 'wcb_application', 'post_status' => 'publish', 'post_title' => "{$tag} auth app", 'post_author' => $auth ) );
update_post_meta( $aapp, '_wcb_job_id', $job2 );
wp_delete_user( $auth );
$drain( $auth );
clean_post_cache( $aapp );
$ok( get_post( $aapp ) && 0 === (int) get_post_field( 'post_author', $aapp ), 'it is kept for the employer, with no author' );
wp_delete_post( $aapp, true );
wp_delete_post( $sapp, true );
wp_delete_attachment( $scv, true );

// 16. Uploads go before the reassign: logo, resume photo and CV with their files; an ordinary post stays with the first admin.
WP_CLI::log( '--- uploads deleted, own post kept ---' );
$up      = $user( 'uploader', 'author' );
$updir   = wp_upload_dir();
$upload  = static function ( string $name, int $parent, int $author ) use ( $updir, $tag ): array {
	$file = trailingslashit( $updir['path'] ) . "{$tag}-{$name}";
	file_put_contents( $file, 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	$id = (int) wp_insert_attachment( array( 'post_title' => "{$tag} {$name}", 'post_mime_type' => 'image/png', 'post_status' => 'inherit', 'post_author' => $author ), $file, $parent );
	return array( $id, $file );
};
$ucomp = (int) wp_insert_post( array( 'post_type' => 'wcb_company', 'post_status' => 'publish', 'post_title' => "{$tag} up co", 'post_author' => $up ) );
list( $logo, $logo_file ) = $upload( 'logo.png', $ucomp, $up );
set_post_thumbnail( $ucomp, $logo );
// An add-on's own link key: its upload goes the same way.
$banner_key = static fn( array $keys ): array => array_merge( $keys, array( '_wcb_test_banner_id' ) );
add_filter( 'wcb_upload_link_keys', $banner_key );
list( $banner, $banner_file ) = $upload( 'banner.png', 0, $up );
update_post_meta( $ucomp, '_wcb_test_banner_id', $banner );
list( $cvf, $cv_file ) = $upload( 'cv.pdf', 0, $up );
update_post_meta( $cvf, \WCB\Core\PrivateFiles::META, 1 );
$photo = 0;
if ( post_type_exists( 'wcb_resume' ) ) {
	$ures = (int) wp_insert_post( array( 'post_type' => 'wcb_resume', 'post_status' => 'publish', 'post_title' => "{$tag} up resume", 'post_author' => $up ) );
	list( $photo, $photo_file ) = $upload( 'photo.png', 0, $up );
	update_post_meta( $ures, '_wcb_resume_photo_id', $photo );
}
$upost = (int) wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => "{$tag} up post", 'post_author' => $up ) );
list( $pimg, $pimg_file ) = $upload( 'post.png', $upost, $up );
set_post_thumbnail( $upost, $pimg );
list( , $body ) = $wcb_rest( 'POST', '/wcb/v1/account/delete', $up, array( 'method' => 'email' ) );
$confirm( (int) $body['request_id'] );
update_user_option( $up, Service::PAUSE_OPTION, time() - 1 );
$drain( $up );
clean_user_cache( $up );
$first = (int) get_users( array( 'role' => 'administrator', 'orderby' => 'ID', 'order' => 'ASC', 'number' => 1, 'fields' => 'ID' ) )[0];
$ok( ! get_userdata( $up ) && ! get_post( $ucomp ), 'the account and its company are deleted' );
$ok( ! get_post( $logo ) && ! file_exists( $logo_file ), 'the company logo and its file are gone' );
$ok( ! get_post( $banner ) && ! file_exists( $banner_file ), 'an upload linked by an add-on key (wcb_upload_link_keys) is gone' );
remove_filter( 'wcb_upload_link_keys', $banner_key );
$ok( ! get_post( $cvf ) && ! file_exists( $cv_file ), 'the CV and its file are gone' );
$ok( ! $photo || ( ! get_post( $photo ) && ! file_exists( $photo_file ) ), 'the resume photo and its file are gone' );
clean_post_cache( $upost );
clean_post_cache( $pimg );
$ok( $first === (int) get_post_field( 'post_author', $upost ) && $first === (int) get_post_field( 'post_author', $pimg ) && file_exists( $pimg_file ), 'the ordinary post and its image stay, owned by the first administrator' );
wp_delete_attachment( $pimg, true );
wp_delete_post( $upost, true );

// 17. The email log is found by user id: a row written to a member's address carries their id, a guest's row moves on claim.
WP_CLI::log( '--- email log by user id ---' );
$lg = $user( 'lg' );
( new \WCB\Modules\Notifications\Emails\EmailAppConfirmation() )->test_send( "{$tag}lg@example.test", array() );
$ok( (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->prefix}wcb_notifications_log WHERE user_id = %d", $lg ) ), 'a row sent to a member\'s address carries their id' );
$wpdb->delete( $wpdb->prefix . 'wcb_notifications_log', array( 'user_id' => $lg ) );
$lg2 = $user( 'lgb' );
$wpdb->insert( $wpdb->prefix . 'wcb_notifications_log', array( 'user_id' => 0, 'event_type' => 'test', 'channel' => 'email', 'payload' => wp_json_encode( array( 'to' => "{$tag}lgb@example.test" ) ), 'status' => 'sent' ) );
do_action( 'wcb_email_verified', $lg2 );
$ok( (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->prefix}wcb_notifications_log WHERE user_id = %d", $lg2 ) ), 'a guest row moves to the account when it is claimed' );
wp_delete_user( $lg2 );
$ok( 1 === count( $pending( $lg2 ) ), 'and that row alone queues the job' );
$drain( $lg2 );
$ok( ! $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->prefix}wcb_notifications_log WHERE user_id = %d", $lg2 ) ), 'the job clears it' );
wp_delete_post( $job2, true );


// 18. An owner-filed request the owner already confirmed: no link for it (only the password takes it over).
WP_CLI::log( '--- adopted owner-filed confirmed request ---' );
$adopt = $user( 'adopt' );
$ofile = wp_create_user_request( "{$tag}adopt@example.test", 'remove_personal_data', array(), 'confirmed' );
$sent  = 0;
$count = static function ( $r ) use ( &$sent ) {
	++$sent;
	return $r;
};
add_filter( 'pre_wp_mail', $count, 5 );
list( $code, $body ) = $wcb_rest( 'POST', '/wcb/v1/account/delete', $adopt, array( 'method' => 'email' ) );
remove_filter( 'pre_wp_mail', $count, 5 );
$ok( 409 === $code && 'request-confirmed' === get_post_status( $ofile ) && ! Service::is_paused( $adopt ) && 0 === $sent, "the email path refuses it and leaves it confirmed ({$code}, mails {$sent})" );
wp_delete_post( $ofile, true );

// 19. Pausing and Cancel put posts away and back a page at a time; the job does the rest.
WP_CLI::log( '--- paged hide and restore ---' );
$small = static fn(): int => 10;
add_filter( 'wcb_account_delete_batch', $small );
$many  = $user( 'many', 'wcb_employer' );
$mjobs = array();
for ( $i = 0; $i < 25; $i++ ) {
	$mjobs[] = (int) wp_insert_post( array( 'post_type' => 'wcb_job', 'post_status' => 'publish', 'post_title' => "{$tag} many {$i}", 'post_author' => $many ) );
}
$live = static fn(): int => count( array_filter( $mjobs, static fn( $id ) => 'publish' === get_post_status( $id ) ) );
list( , $body ) = $wcb_rest( 'POST', '/wcb/v1/account/delete', $many, array( 'method' => 'email' ) );
$confirm( (int) $body['request_id'] );
array_map( 'clean_post_cache', $mjobs );
$ok( 15 === $live() && 1 === count( $pending( $many ) ), 'confirming hides one page (' . ( 25 - $live() ) . ' of 25) and queues the job for the rest' );
for ( $i = 0; $i < 5; $i++ ) {
	do_action( Service::ERASE_HOOK, $many, $blog );
}
array_map( 'clean_post_cache', $mjobs );
$next = as_next_scheduled_action( Service::ERASE_HOOK, array( $many, $blog ), 'wp-career-board' );
$ok( 0 === $live() && Service::delete_after( $many ) === (int) $next, 'the job hides the rest, then waits for the date' );
$wcb_rest( 'POST', '/wcb/v1/account/delete/cancel', $many );
array_map( 'clean_post_cache', $mjobs );
$ok( 10 === $live() && 1 === count( $pending( $many ) ) && ! Service::is_paused( $many ), 'Cancel puts back one page now (' . $live() . ' of 25) and queues the rest' );
$drain( $many );
array_map( 'clean_post_cache', $mjobs );
$ok( 25 === $live() && ! $pending( $many ), 'the job puts back the rest' );

// 20. The last steps close what stays a page per run, and the pause holds until the account is gone.
WP_CLI::log( '--- paged closing, pause until the end ---' );
foreach ( $mjobs as $id ) {
	$a = (int) wp_insert_post( array( 'post_type' => 'wcb_application', 'post_status' => 'publish', 'post_title' => "{$tag} many app", 'post_author' => $appl ) );
	update_post_meta( $a, '_wcb_job_id', $id );
	update_post_meta( $a, '_wcb_candidate_id', $appl );
	$mjobs_apps[] = $a;
}
list( , $body ) = $wcb_rest( 'POST', '/wcb/v1/account/delete', $many, array( 'method' => 'email' ) );
$confirm( (int) $body['request_id'] );
update_user_option( $many, Service::PAUSE_OPTION, time() - 1 );
// No administrator to receive the member's posts: the account stays paused, with its state, and says so in the log.
$no_admin = static function ( $results, $query ) {
	return in_array( 'administrator', (array) $query->query_vars['role'], true ) ? array() : $results;
};
add_filter( 'users_pre_query', $no_admin, 10, 2 );
for ( $i = 0; $i < 20 && $pending( $many ); $i++ ) {
	do_action( Service::ERASE_HOOK, $many, $blog );
}
remove_filter( 'users_pre_query', $no_admin, 10 );
clean_user_cache( $many );
$ok( (bool) get_userdata( $many ) && Service::is_paused( $many ) && is_array( $state( $many ) ) && ! $pending( $many ), 'a finish that fails keeps the account paused and its state, with no job left' );
$moves = array();
$count_moves = static function ( $new, $old, $post ) use ( &$moves, $mjobs ): void {
	if ( 'wcb_closed' === $new && in_array( (int) $post->ID, $mjobs, true ) ) {
		$moves[ count( $moves ) ] = 1;
	}
};
$per_run = array();
add_action( 'transition_post_status', $count_moves, 10, 3 );
Service::queue_user_erase( $many );
for ( $i = 0; $i < 30 && false !== $state( $many ); $i++ ) {
	$moves = array();
	do_action( Service::ERASE_HOOK, $many, $blog );
	$per_run[] = count( $moves );
}
remove_action( 'transition_post_status', $count_moves, 10 );
clean_user_cache( $many );
array_map( 'clean_post_cache', $mjobs );
$closed = count( array_filter( $mjobs, static fn( $id ) => 'wcb_closed' === get_post_status( $id ) ) );
$ok( ! get_userdata( $many ) && 25 === $closed && max( $per_run ) <= 10 && false === $state( $many ) && ! $pending( $many ), 'the jobs with applications are closed at most 10 a run (' . implode( ',', $per_run ) . "), then the account goes ({$closed} closed)" );
remove_filter( 'wcb_account_delete_batch', $small );

// 21. A picture uploaded through Career Board that nothing links any more (replaced or never saved) goes too.
WP_CLI::log( '--- flagged unlinked upload ---' );
$pic  = $user( 'pic' );
list( $loose, $loose_file ) = $upload( 'loose.png', 0, $pic );
update_post_meta( $loose, \WCB\Core\ImageUpload::META, 1 );
$papp = (int) wp_insert_post( array( 'post_type' => 'wcb_application', 'post_status' => 'publish', 'post_title' => "{$tag} pic app", 'post_author' => $pic ) );
update_post_meta( $papp, '_wcb_candidate_id', $pic );
update_post_meta( $papp, '_wcb_job_id', $job );
list( , $body ) = $wcb_rest( 'POST', '/wcb/v1/account/delete', $pic, array( 'method' => 'email' ) );
$confirm( (int) $body['request_id'] );
update_user_option( $pic, Service::PAUSE_OPTION, time() - 1 );
$drain( $pic );
clean_post_cache( $loose );
$ok( ! get_post( $loose ) && ! file_exists( $loose_file ), 'the flagged upload and its file are gone, not handed to the administrator' );

// 22. The listings step reads the application and job links through the meta index, never a derived table.
WP_CLI::log( '--- listings query plan ---' );
$sql = array();
$grab = static function ( $q ) use ( &$sql ) {
	if ( str_contains( $q, "p.post_type = 'wcb_job' AND p.post_author" ) || str_contains( $q, "p.post_type = 'wcb_company' AND p.post_author" ) ) {
		$sql[] = $q;
	}
	return $q;
};
add_filter( 'query', $grab );
\WCB\Modules\Gdpr\GdprModule::delete_listings( array( 'user_id' => PHP_INT_MAX, 'email' => '', 'delete' => true, 'closing' => true, 'limit' => 10 ) );
remove_filter( 'query', $grab );
$derived = false;
foreach ( $sql as $q ) {
	foreach ( (array) $wpdb->get_results( 'EXPLAIN ' . $q, ARRAY_A ) as $row ) {
		$derived = $derived || 'DERIVED' === strtoupper( (string) $row['select_type'] ) || str_starts_with( (string) $row['table'], '<derived' );
	}
}
$ok( 2 === count( $sql ) && ! $derived, 'no derived table in the plan (' . count( $sql ) . ' queries)' );

// 23. A paused member gets no email and no bell, except the emails about the deletion itself.
WP_CLI::log( '--- paused: no email or bell ---' );
$quiet = $user( 'quiet' );
list( , $body ) = $wcb_rest( 'POST', '/wcb/v1/account/delete', $quiet, array( 'method' => 'email' ) );
$confirm( (int) $body['request_id'] );
$mails = array();
$catch = static function ( $r, $atts ) use ( &$mails ) {
	$mails[] = (string) $atts['subject'];
	return $r;
};
add_filter( 'pre_wp_mail', $catch, 5, 2 );
$bells = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wcb_notifications_log WHERE user_id = %d", $quiet ) );
$status_mail = new \WCB\Modules\Notifications\Emails\EmailAppStatus();
( static function () use ( $status_mail, $tag, $quiet ): void {
	$send = new ReflectionMethod( $status_mail, 'send' );
	$send->setAccessible( true );
	$send->invoke( $status_mail, "{$tag}quiet@example.test", array( 'user_name' => 'x' ), $quiet, array( 'object_type' => 'application', 'object_id' => 1 ) );
	$send->invoke( $status_mail, "{$tag}quiet@example.test", array( 'user_name' => 'x' ) ); // By address only.
} )();
$after_bells = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wcb_notifications_log WHERE user_id = %d", $quiet ) );
$ok( ! $mails && $bells === $after_bells, 'an ordinary email to a paused member is not sent, by id or by address, and no bell row (' . count( $mails ) . ' mails)' );
do_action( 'wcb_account_deletion_requested', $quiet, time() + DAY_IN_SECONDS );
$ok( 1 === count( $mails ), 'the deletion email still goes (' . count( $mails ) . ')' );
remove_filter( 'pre_wp_mail', $catch, 5 );
$wcb_rest( 'POST', '/wcb/v1/account/delete/cancel', $quiet );
$drain( $quiet );

// 24. Deleted in wp-admin with a reassign: the member's own uploads go first, whatever the keep/anonymise setting;
// a file kept content still uses stays, and a picture they picked from someone else's library is not theirs.
WP_CLI::log( '--- wp-admin delete with reassign: own uploads ---' );
$adm      = (int) get_users( array( 'role' => 'administrator', 'orderby' => 'ID', 'order' => 'ASC', 'number' => 1, 'fields' => 'ID' ) )[0];
$wa       = $user( 'wadel', 'wcb_employer' );
$wa_co    = (int) wp_insert_post( array( 'post_type' => 'wcb_company', 'post_status' => 'publish', 'post_title' => "{$tag} wa co", 'post_author' => $wa ) );
list( $wa_logo, $wa_logo_file ) = $upload( 'wa-logo.png', 0, $wa );
update_post_meta( $wa_co, '_thumbnail_id', $wa_logo );
list( $wa_loose, $wa_loose_file ) = $upload( 'wa-loose.png', 0, $wa );
update_post_meta( $wa_loose, \WCB\Core\ImageUpload::META, 1 );
list( $lib, $lib_file ) = $upload( 'library.png', 0, $adm );
$wa_job = (int) wp_insert_post( array( 'post_type' => 'wcb_job', 'post_status' => 'publish', 'post_title' => "{$tag} wa job", 'post_author' => $wa ) );
update_post_meta( $wa_job, '_thumbnail_id', $lib );
wp_delete_user( $wa, $adm );
$drain( $wa );
array_map( 'clean_post_cache', array( $wa_logo, $wa_loose, $lib, $wa_co ) );
$ok( ! get_post( $wa_loose ) && ! file_exists( $wa_loose_file ), 'the flagged upload is deleted, not handed to the administrator' );
$ok( ! get_post( $wa_co ) || ( get_post( $wa_logo ) && file_exists( $wa_logo_file ) ), 'the logo of a company that is kept stays with it' );
$ok( ! get_post( $wa_co ) ? ! get_post( $wa_logo ) : true, 'the logo of a company that is gone is gone too' );
$ok( get_post( $lib ) && file_exists( $lib_file ), 'a library picture someone else uploaded stays' );
foreach ( array( $wa_co, $wa_job ) as $id ) {
	wp_delete_post( $id, true );
}
foreach ( array( $wa_logo, $lib ) as $id ) {
	wp_delete_attachment( $id, true );
}

// 24b. Deleted in wp-admin with a reassign: the candidate's resume (their own profile) goes with its photo, not left
// public under the administrator's name. Pro's eraser deletes resumes; Free notes them before the reassign.
if ( class_exists( '\\WCB\\Pro\\Modules\\Privacy\\PrivacyModule' ) ) {
	WP_CLI::log( '--- wp-admin delete with reassign: resume ---' );
	$rc     = $user( 'rcand' );
	$rc_res = (int) wp_insert_post( array( 'post_type' => 'wcb_resume', 'post_status' => 'publish', 'post_title' => "{$tag} rc resume", 'post_author' => $rc, 'meta_input' => array( '_wcb_resume_public' => '1', '_wcb_resume_summary' => 'call 555-0100' ) ) );
	list( $rc_photo, $rc_photo_file ) = $upload( 'rc-photo.png', 0, $rc );
	update_post_meta( $rc_res, '_wcb_resume_photo_id', $rc_photo );
	wp_delete_user( $rc, $adm );
	$ok( 1 === count( $pending( $rc ) ), 'a resume alone queues the job' );
	$drain( $rc );
	clean_post_cache( $rc_res );
	clean_post_cache( $rc_photo );
	$ok( ! get_post( $rc_res ), 'the resume is deleted, not handed to the administrator (' . get_post_status( $rc_res ) . ')' );
	$ok( ! get_post( $rc_photo ) && ! file_exists( $rc_photo_file ), 'its photo and file are gone' );
}

// 25. The member's request is found by their exact id, however many requests name ids that start the same.
WP_CLI::log( '--- request matched by exact id ---' );
$exact = $user( 'exact' );
list( , $body ) = $wcb_rest( 'POST', '/wcb/v1/account/delete', $exact, array( 'method' => 'email' ) );
// The address changed underneath (no profile_update), so only the user id finds the request.
$wpdb->update( $wpdb->users, array( 'user_email' => "{$tag}exact2@example.test" ), array( 'ID' => $exact ) );
clean_user_cache( $exact );
$others = array();
for ( $i = 0; $i < 12; $i++ ) {
	$others[] = (int) wp_create_user_request( "{$tag}other{$i}@example.test", 'remove_personal_data', array( Service::APP_DELETE_FLAG => true, Service::REQUEST_USER_KEY => (int) ( $exact . $i ) ) );
}
$st = Service::deletion_status( $exact );
$ok( (int) $body['request_id'] > 0 && (int) $body['request_id'] === (int) $st['request_id'], "still found behind 12 newer requests for ids {$exact}0-{$exact}11 ({$st['status']})" );
foreach ( $others as $id ) {
	wp_delete_post( $id, true );
}
$wcb_rest( 'POST', '/wcb/v1/account/delete/cancel', $exact );

// 26. The "will be deleted" email's Cancel link never goes to the home page.
WP_CLI::log( '--- Cancel link ---' );
$saved = get_option( 'wcb_settings' );
$cdash = (int) wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => "{$tag} cand dash" ) );
$cdash_url = (string) get_permalink( $cdash );
update_option( 'wcb_settings', array_merge( (array) $saved, array( 'candidate_dashboard_page' => 0, 'employer_dashboard_page' => 0 ) ) );
\WCB\Admin\Settings::flush_cache();
$none = Service::cancel_url( $exact );
update_option( 'wcb_settings', array_merge( (array) $saved, array( 'candidate_dashboard_page' => $cdash, 'employer_dashboard_page' => 0 ) ) );
\WCB\Admin\Settings::flush_cache();
$emp_url  = Service::cancel_url( $user( 'cemp', 'wcb_employer' ) );
$cand_url = Service::cancel_url( $user( 'ccand', 'wcb_candidate' ) );
update_option( 'wcb_settings', $saved );
\WCB\Admin\Settings::flush_cache();
wp_delete_post( $cdash, true );
$ok( str_starts_with( $none, admin_url( 'profile.php' ) ), "no dashboard page: the member's wp-admin profile ({$none})" );
$ok( str_starts_with( $cand_url, $cdash_url ), "a candidate: the candidate dashboard ({$cand_url})" );
$ok( str_starts_with( $emp_url, admin_url( 'profile.php' ) ), "an employer with no employer page: the profile, never the candidate dashboard, which refuses employers ({$emp_url})" );

// 27. The link must work: each paused member's own dashboard opens, with the notice and Cancel deletion on it.
WP_CLI::log( '--- a paused member reaches Cancel ---' );
foreach ( array( 'employer' => 'wcb_employer', 'candidate' => 'wcb_candidate' ) as $board => $role ) {
	$who = $user( "open{$board}", $role );
	$render = static function () use ( $board, $who ): string {
		wp_set_current_user( $who );
		$html = do_blocks( "<!-- wp:wp-career-board/{$board}-dashboard /-->" );
		wp_set_current_user( 0 );
		return $html;
	};
	$ok( ! str_contains( $render(), 'actions.cancelFromNotice' ), "{$board}: no notice while the account is not leaving" );
	list( $code ) = $wcb_rest( 'POST', '/wcb/v1/account/delete', $who, array( 'password' => 'pw-' . $tag ) );
	$html = $render();
	$ok( 200 === $code && Service::is_paused( $who ) && str_contains( $html, 'actions.cancelFromNotice' ) && str_contains( $html, 'actions.cancelDeletion' ), "{$board}: the dashboard opens while paused, with Cancel deletion ({$code})" );
	wp_set_current_user( $who );
	$ok( ( 'employer' === $board ? __( 'Employer', 'wp-career-board' ) : __( 'Candidate', 'wp-career-board' ) ) === \WCB\Core\Roles::current_member_label(), "{$board}: and still names their role" );
	$ok( ! \WCB\Core\Access::can( 'wcb/manage-company' ) && ! \WCB\Core\Access::can( 'wcb/post-jobs' ), "{$board}: but may change nothing" );
	wp_set_current_user( 0 );
	list( $code ) = $wcb_rest( 'POST', '/wcb/v1/account/delete/cancel', $who );
	$ok( 200 === $code && ! Service::is_paused( $who ), "{$board}: Cancel works ({$code})" );
}

// Clean up.
foreach ( array_merge( $mjobs, $mjobs_apps, array( $papp ) ) as $id ) {
	wp_delete_post( $id, true );
}
foreach ( array( $job, $busy, $company, $theirs ) as $id ) {
	wp_delete_post( $id, true );
}
$left = array_merge( $kept_apps, $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_name LIKE %s", $wpdb->esc_like( "{$tag}-app-" ) . '%' ) ) );
foreach ( $left as $id ) {
	wp_delete_post( (int) $id, true );
}
foreach ( $made as $id ) {
	if ( get_userdata( $id ) ) {
		wp_delete_user( $id );
	}
	as_unschedule_all_actions( Service::ERASE_HOOK, array( $id, $blog ), 'wp-career-board' );
	delete_option( 'wcb_erase_' . $id );
}

WP_CLI::log( "\n{$pass} passed, {$fail} failed" );
if ( $fail ) {
	WP_CLI::halt( 1 );
}
