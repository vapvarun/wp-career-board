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

foreach ( $ids as $id ) {
	wp_delete_post( $id, true );
}
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $uid );
as_unschedule_all_actions( \WCB\Modules\Account\AccountDeletionService::ERASE_HOOK, array( $uid, get_current_blog_id() ) );
delete_option( 'wcb_erase_' . $uid );
$fail ? WP_CLI::error( "{$fail} check(s) failed." ) : WP_CLI::success( 'Scheduled listings follow their owner.' );
