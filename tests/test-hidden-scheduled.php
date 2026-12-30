<?php
/**
 * A scheduled listing stays off the site while its owner is banned or waits to be deleted, and is scheduled again
 * when they return: on its date, or at once when the date passed meanwhile.
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-hidden-scheduled.php
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

use WCB\Modules\Moderation\HiddenContent;

add_filter( 'pre_wp_mail', '__return_true' );
$fail = 0;
$ok   = static function ( bool $c, string $l ) use ( &$fail ): void {
	$fail += $c ? 0 : 1;
	WP_CLI::log( ( $c ? '  PASS: ' : '  FAIL: ' ) . $l );
};
$tag  = 'hs' . strtolower( wp_generate_password( 6, false, false ) );
$uid  = (int) wp_insert_user( array( 'user_login' => $tag, 'user_email' => "{$tag}@example.test", 'user_pass' => $tag, 'role' => 'wcb_employer' ) );
$job  = static fn( string $n ): int => (int) wp_insert_post( array( 'post_type' => 'wcb_job', 'post_status' => 'future', 'post_title' => "{$tag} {$n}", 'post_author' => $uid, 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ), 'post_date' => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ) ) );
$past = static function ( int $id ): void {
	global $wpdb;
	$gmt = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
	$wpdb->update( $wpdb->posts, array( 'post_date_gmt' => $gmt, 'post_date' => get_date_from_gmt( $gmt ) ), array( 'ID' => $id ) );
	clean_post_cache( $id );
	wp_clear_scheduled_hook( 'publish_future_post', array( $id ) ); // Cron ran the event.
	check_and_publish_future_post( $id );
};
$ways = array(
	'ban'      => array( static fn() => update_user_meta( $uid, '_wcb_employer_banned', '1' ), static fn() => delete_user_meta( $uid, '_wcb_employer_banned' ) ),
	'deletion' => array( static fn() => HiddenContent::hide_member( $uid, 'deletion' ), static fn() => HiddenContent::restore_member( $uid, 'deletion' ) ),
);
$ids  = array();
foreach ( $ways as $by => list( $hide, $back ) ) {
	$early = $job( "{$by} early" );
	$late  = $job( "{$by} late" );
	array_push( $ids, $early, $late );
	$hide();
	$past( $late );
	$ok( 'draft' === get_post_status( $late ) && $by === HiddenContent::reason( $late ), "{$by}: the job does not go live on its date" );
	$back();
	$ok( 'future' === get_post_status( $early ) && (bool) wp_next_scheduled( 'publish_future_post', array( $early ) ), "{$by}: back before its date, it is scheduled" );
	$ok( (bool) wp_next_scheduled( 'publish_future_post', array( $late ) ), "{$by}: back after its date, it is due" );
	check_and_publish_future_post( $late );
	$ok( 'publish' === get_post_status( $late ), "{$by}: and goes live" );
}

// Paused, but the page of the pause that hides this post has not run: its date passes and it still stays off the site.
$pause = \WCB\Modules\Account\AccountDeletionService::PAUSE_OPTION;
$due   = static function ( int $id ): void {
	global $wpdb;
	$gmt = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
	$wpdb->update( $wpdb->posts, array( 'post_date_gmt' => $gmt, 'post_date' => get_date_from_gmt( $gmt ) ), array( 'ID' => $id ) );
	clean_post_cache( $id );
	do_action( 'publish_future_post', $id );
};
$ids[] = $wait = $job( 'waits' );
update_user_option( $uid, $pause, time() + WEEK_IN_SECONDS );
$due( $wait );
$ok( 'draft' === get_post_status( $wait ) && 'deletion' === HiddenContent::reason( $wait ), 'paused: a job not hidden yet does not go live on its date' );
delete_user_option( $uid, $pause );
HiddenContent::restore_member( $uid, 'deletion' );
$ok( 'future' === get_post_status( $wait ) && (bool) wp_next_scheduled( 'publish_future_post', array( $wait ) ), 'paused, then cancelled: it is scheduled again' );
$due( $wait );
$ok( 'publish' === get_post_status( $wait ), 'and goes live' );

// Hidden by reports, then the account is paused: dismissing the reports, or lifting a ban, leaves it to the pause.
foreach ( array( 'reports', 'ban' ) as $why ) {
	HiddenContent::hide( array( $wait ), $why, 'pending' );
	update_user_option( $uid, $pause, time() + WEEK_IN_SECONDS );
	HiddenContent::restore( array( $wait ), $why );
	clean_post_cache( $wait );
	$ok( 'draft' === get_post_status( $wait ) && 'deletion' === HiddenContent::reason( $wait ), "{$why} ended during the pause: the job stays off the site" );
	delete_user_option( $uid, $pause );
	HiddenContent::restore_member( $uid, 'deletion' );
	clean_post_cache( $wait );
	$ok( 'publish' === get_post_status( $wait ) && '' === HiddenContent::reason( $wait ), "{$why}: cancelling the deletion puts it back" );
}

// 201 companies: a colleague's on the oldest one is found, so that page stays online.
$pal   = (int) wp_insert_user( array( 'user_login' => "{$tag}pal", 'user_email' => "{$tag}pal@example.test", 'user_pass' => $tag, 'role' => 'wcb_employer' ) );
$firms = array();
for ( $i = 0; $i < 201; $i++ ) {
	$firms[] = (int) wp_insert_post( array( 'post_type' => 'wcb_company', 'post_status' => 'publish', 'post_title' => "{$tag} firm {$i}", 'post_author' => $uid, 'post_date' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS + $i ) ) );
}
add_post_meta( $firms[0], '_wcb_company_owner', (string) $pal );
$ok( array( $firms[0] => array( $pal ) ) === \WCB\Modules\Employers\EmployersModule::shared_companies( $uid ), 'the shared company is found among 201' );
$ids = array_merge( $ids, $firms );

foreach ( $ids as $id ) {
	wp_delete_post( $id, true );
}
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $pal );
wp_delete_user( $uid );
as_unschedule_all_actions( \WCB\Modules\Account\AccountDeletionService::ERASE_HOOK, array( $uid, get_current_blog_id() ) );
delete_option( 'wcb_erase_' . $uid );
$fail ? WP_CLI::error( "{$fail} check(s) failed." ) : WP_CLI::success( 'Scheduled listings follow their owner.' );
