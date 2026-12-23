<?php
/**
 * Switching an email off stops the email, not the member's bell (1.8.7).
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-bell-without-email.php
 *
 * The bell signal is `wcb_notification_created`. Its real listeners (BuddyNext,
 * push) are taken off for this run, mail is caught and settings are never written.
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

use WCB\Admin\Settings;
use WCB\Modules\Jobs\DeadlineReminders;
use WCB\Modules\Notifications\Emails\EmailDeadlineReminder;
use WCB\Modules\Notifications\Emails\EmailJobApproved;
use WCB\Modules\Notifications\Emails\EmailWelcome;

require_once ABSPATH . 'wp-admin/includes/user.php';

$pass = 0;
$fail = 0;
$ok   = static function ( bool $c, string $l ) use ( &$pass, &$fail ): void {
	$c ? ++$pass : ++$fail;
	WP_CLI::log( ( $c ? '  PASS: ' : '  FAIL: ' ) . $l );
};

$off   = array();
$force = static function ( $settings ) use ( &$off ) {
	$settings           = is_array( $settings ) ? $settings : array();
	$settings['emails'] = array();
	foreach ( array( 'deadline-reminder', 'job-approved', 'welcome' ) as $id ) {
		$settings['emails'][ $id ] = array( 'enabled' => ! in_array( $id, $off, true ) );
	}
	return $settings;
};
add_filter( 'option_wcb_settings', $force );
add_filter( 'default_option_wcb_settings', $force );

$mails = 0;
add_filter(
	'pre_wp_mail',
	static function () use ( &$mails ) {
		++$mails;
		return true;
	},
	99
);
remove_all_actions( 'wcb_notification_created' );
$seen = array();
add_action(
	'wcb_notification_created',
	static function ( $legacy, $contract ) use ( &$seen ): void {
		$seen[] = array( $legacy, $contract, determine_locale() );
	},
	10,
	2
);

$s    = strtolower( wp_generate_password( 6, false, false ) );
$user = (int) wp_insert_user(
	array(
		'user_login' => "bell-{$s}",
		'user_pass'  => wp_generate_password(),
		'user_email' => "bell-{$s}@example.test",
		'role'       => 'wcb_candidate',
	)
);
$job  = (int) wp_insert_post(
	array(
		'post_type'   => 'wcb_job',
		'post_status' => 'publish',
		'post_title'  => "Bell job {$s}",
		'post_author' => $user,
	)
);
update_post_meta( $job, '_wcb_deadline', gmdate( 'Y-m-d H:i:s', time() + 3 * DAY_IN_SECONDS ) );

$run  = static function ( callable $do, array $emails_off ) use ( &$off, &$seen, &$mails ): array {
	$off   = $emails_off;
	$seen  = array();
	$mails = 0;
	Settings::flush_cache();
	$do();
	return array( $mails, count( $seen ) );
};
$logs = static function () use ( $user ): int {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wcb_notifications_log WHERE user_id = %d", $user ) ); // phpcs:ignore WordPress.DB
};

$remind = static fn() => ( new EmailDeadlineReminder() )->handle( $user, $job, 3 );
$ok( array( 1, 1 ) === $run( $remind, array() ), 'email on: one email, one bell signal' );
$on_payload = $seen[0] ?? null;
$logged     = $logs();
$ok( 1 === $logged, 'email on: one row in the email log' );

$ok( array( 0, 1 ) === $run( $remind, array( 'deadline-reminder' ) ), 'switched off by the owner: no email, one bell signal' );
$ok( null !== $on_payload && ( $seen[0] ?? null ) === $on_payload, '... with the same text, link and details as with the email on' );
$ok( $logged === $logs(), '... and no row in the email log' );

update_user_meta( $user, '_wcb_email_optout', array( 'deadline-reminder' ) );
$ok( array( 0, 1 ) === $run( $remind, array() ), 'switched off by the member: no email, one bell signal' );

// The member's language must be installed for WordPress to switch to it, so say that it is.
$langs = new ReflectionProperty( $GLOBALS['wp_locale_switcher'], 'available_languages' );
$had   = $langs->getValue( $GLOBALS['wp_locale_switcher'] );
$langs->setValue( $GLOBALS['wp_locale_switcher'], array_merge( (array) $had, array( 'de_DE' ) ) );
update_user_meta( $user, 'locale', 'de_DE' );
$run( $remind, array( 'deadline-reminder' ) );
$ok( 'de_DE' === ( $seen[0][2] ?? '' ) && 'de_DE' !== determine_locale(), 'email off: the bell text is made in the member\'s language, then the language goes back' );
$langs->setValue( $GLOBALS['wp_locale_switcher'], $had );
delete_user_meta( $user, 'locale' );

// The daily run, for this job only: once per event, with no email log to go by.
add_user_meta( $user, '_wcb_bookmark', (string) $job );
$sweep = static fn() => ( new ReflectionMethod( DeadlineReminders::class, 'process_job' ) )->invoke( new DeadlineReminders(), $job, 3 );
$ok( array( 0, 1 ) === $run( $sweep, array( 'deadline-reminder' ) ), 'daily run, email off: one bell signal' );
$ok( array( 0, 0 ) === $run( $sweep, array( 'deadline-reminder' ) ), '... and none on the next run' );

$ok( array( 0, 0 ) === $run( static fn() => ( new EmailWelcome() )->handle( $user ), array( 'welcome' ) ), 'an account email switched off: no email, no signal' );

$bell = static fn( $announce, $id ) => 'job-approved' === $id ? false : $announce;
remove_all_filters( 'wcb_email_announces_notification' );
add_filter( 'wcb_email_announces_notification', $bell, 10, 2 );
$ok( array( 0, 0 ) === $run( static fn() => ( new EmailJobApproved() )->handle( $job ), array( 'job-approved' ) ), 'an event Pro\'s bell announces itself is not announced a second time' );
remove_filter( 'wcb_email_announces_notification', $bell, 10 );
$ok( array( 0, 1 ) === $run( static fn() => ( new EmailJobApproved() )->handle( $job ), array( 'job-approved' ) ), '... and without Pro\'s bell it is announced once, email off' );

wp_delete_post( $job, true );
global $wpdb;
$wpdb->delete( $wpdb->prefix . 'wcb_notifications_log', array( 'user_id' => $user ) ); // phpcs:ignore WordPress.DB
wp_delete_user( $user );
remove_filter( 'option_wcb_settings', $force );
remove_filter( 'default_option_wcb_settings', $force );
Settings::flush_cache();

WP_CLI::log( "Pass: {$pass}  Fail: {$fail}" );
if ( $fail > 0 ) {
	WP_CLI::halt( 1 );
}
