<?php
/**
 * Accounts whose deletion date has passed go first, however many wait for a later one (1.8.7, card 10598099077).
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-account-deletion-due.php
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
$tag  = 'q' . strtolower( wp_generate_password( 6, false, false ) );
$user = static fn( string $n, string $role = 'wcb_candidate' ): int => (int) wp_insert_user( array( 'user_login' => "{$tag}{$n}", 'user_email' => "{$tag}{$n}@example.test", 'display_name' => "{$tag} {$n}", 'user_pass' => wp_generate_password(), 'role' => $role ) );

use WCB\Modules\Account\AccountDeletionService as Service;

// Real accounts on this site that are due would be deleted by the job under test.
if ( get_users( array( 'meta_key' => Service::META_SCHEDULED, 'meta_value' => time() + HOUR_IN_SECONDS, 'meta_compare' => '<', 'meta_type' => 'NUMERIC', 'number' => 1 ) ) ) {
	WP_CLI::error( 'This site has accounts due for deletion. Run this test elsewhere.' );
}
$service = new Service();
$gone    = static function ( int $id ): bool {
	clean_user_cache( $id );
	return ! get_userdata( $id );
};
$plan    = static fn( int $id, $when ) => update_user_meta( $id, Service::META_SCHEDULED, $when );
$later   = array();
for ( $i = 0; $i < 100; $i++ ) {
	$later[] = $user( sprintf( 'a%03d', $i ) );
	$plan( end( $later ), time() + 9 * DAY_IN_SECONDS );
}
$late      = $user( 'zlate' );
$zero      = $user( 'zzero' );
$cancelled = $user( 'zcancel' );
$plan( $late, time() - DAY_IN_SECONDS );
$plan( $zero, 0 );
$plan( $cancelled, time() - DAY_IN_SECONDS );
$service->cancel( get_userdata( $cancelled ) );
wp_clear_scheduled_hook( Service::CRON_HOOK, array( 'next-batch' ) );

$service->process_due();
$ok( $gone( $late ), 'an overdue account is deleted while 100 others wait for a later date' );
$ok( array() === array_filter( $later, $gone ), 'accounts with a later date stay' );
$ok( ! $gone( $zero ) && ! $gone( $cancelled ), 'a zero date and a cancelled request are left alone' );
$ok( false === wp_next_scheduled( Service::CRON_HOOK, array( 'next-batch' ) ), 'a run that was not full plans no other one' );

$first  = $user( 'zfirst' );
$midway = $user( 'zmidway' );
$plan( $first, time() - 2 * DAY_IN_SECONDS );
$plan( $midway, time() - DAY_IN_SECONDS );
$cancel = static function ( int $id ) use ( $first, $midway, $service ): void {
	if ( $id === $first ) {
		$service->cancel( get_userdata( $midway ) );
	}
};
add_action( 'wcb_account_deletion_executing', $cancel );
$service->process_due();
remove_action( 'wcb_account_deletion_executing', $cancel );
$ok( $gone( $first ) && ! $gone( $midway ), 'a request cancelled while the run is going is left alone' );
wp_delete_user( $midway );

foreach ( $later as $n => $id ) {
	$plan( $id, time() - DAY_IN_SECONDS + $n );
}
$oldest = $user( 'zoldest' );
$plan( $oldest, 900000000 ); // Fewer digits than today's dates: a text comparison would sort it last.
$service->process_due();
$ok( $gone( $oldest ) && ! $gone( $later[99] ) && $gone( $later[98] ), 'with 101 overdue the 100 oldest go, compared as numbers' );
$ok( false !== wp_next_scheduled( Service::CRON_HOOK, array( 'next-batch' ) ), 'a full run plans the next one' );

$daily = wp_get_scheduled_event( Service::CRON_HOOK );
wp_clear_scheduled_hook( Service::CRON_HOOK );
$service->boot();
$ok( 'daily' === ( wp_get_scheduled_event( Service::CRON_HOOK )->schedule ?? '' ), 'the daily job is planned even while a follow-up run waits' );
if ( $daily ) {
	wp_clear_scheduled_hook( Service::CRON_HOOK );
	wp_schedule_event( $daily->timestamp, 'daily', Service::CRON_HOOK );
}
do_action( Service::CRON_HOOK, 'next-batch' );
$ok( $gone( $later[99] ), 'the follow-up run removes the rest' );

wp_clear_scheduled_hook( Service::CRON_HOOK, array( 'next-batch' ) );
foreach ( array_merge( $later, array( $late, $zero, $cancelled, $oldest ) ) as $id ) {
	get_userdata( $id ) && wp_delete_user( $id );
}

WP_CLI::log( "  Pass: {$pass}  Fail: {$fail}" );
$fail > 0 ? WP_CLI::error( "{$fail} test(s) failed." ) : WP_CLI::success( 'Overdue accounts are deleted on time.' );
