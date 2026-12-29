<?php
/**
 * A member who is deleted leaves no report pointing at them, and no logged text holding their name.
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-member-report-erase.php
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

require_once ABSPATH . 'wp-admin/includes/user.php';

use WCB\Modules\Gdpr\GdprModule;

$wcb_pass = 0;
$wcb_fail = 0;
$wcb_chk  = static function ( bool $ok, string $label ) use ( &$wcb_pass, &$wcb_fail ): void {
	$ok ? ++$wcb_pass : ++$wcb_fail;
	WP_CLI::log( ( $ok ? '  PASS: ' : '  FAIL: ' ) . $label );
};
$wcb_s    = strtolower( wp_generate_password( 6, false ) );
$wcb_user = static fn( string $name ): int => (int) wp_insert_user(
	array(
		'user_login'   => $name . $wcb_s,
		'user_pass'    => wp_generate_password(),
		'user_email'   => $name . $wcb_s . '@example.test',
		'display_name' => 'Zed' . ucfirst( $name ) . $wcb_s,
		'role'         => 'wcb_candidate',
	)
);
$wcb_report = static function ( int $by, int $target ): int {
	wp_set_current_user( $by );
	$request = new WP_REST_Request( 'POST', '/wcb/v1/users/' . $target . '/report' );
	$request->set_param( 'reason', 'spam' );
	$status = rest_do_request( $request )->get_status();
	wp_set_current_user( 0 );
	return $status;
};
$wcb_reporters = static fn( int $id ): array => array_map( 'intval', (array) get_user_meta( $id, '_wcb_member_flag_reporters', true ) );

$wcb_x = $wcb_user( 'x' ); // Reported, and also a reporter.
$wcb_r = $wcb_user( 'r' );
$wcb_t = $wcb_user( 'tt' );
$wcb_y = $wcb_user( 'y' ); // Reporter who uses the privacy eraser.
$wcb_xname = (string) get_userdata( $wcb_x )->display_name;

$wcb_chk( 200 === $wcb_report( $wcb_r, $wcb_x ) && 200 === $wcb_report( $wcb_x, $wcb_t ) && 200 === $wcb_report( $wcb_y, $wcb_t ), 'reports filed' );

global $wpdb;
$wcb_logged = static fn( string $needle ): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wcb_notifications_log WHERE payload LIKE %s", '%' . $wpdb->esc_like( $needle ) . '%' ) );
$wcb_chk( 0 === $wcb_logged( $wcb_xname ), 'the email log never holds the reported member\'s name' );
$wcb_chk( GdprModule::has_data( array( 'user_id' => $wcb_x, 'email' => '' ) ), 'the deletion job sees the reports X filed' );

// `i:{id};` also matches array KEYS: reports whose list only has the id as an index must not fill the window and hide a real one.
$wcb_q    = $wcb_user( 'q' );
$wcb_fake = array();
for ( $wcb_k = 0; $wcb_k < 6; $wcb_k++ ) {
	$wcb_fake[] = $wcb_user( 'f' . $wcb_k );
	update_user_meta( end( $wcb_fake ), '_wcb_member_flag_reporters', array( $wcb_q => $wcb_r ) );
}
$wcb_real = $wcb_user( 'real' );
update_user_meta( $wcb_real, '_wcb_member_flag_reporters', array( $wcb_r, $wcb_q ) );
$wcb_chk( array( $wcb_real ) === GdprModule::reported_by( $wcb_q, 1 ), 'reported_by finds the real report behind several look-alikes' );
foreach ( array_merge( $wcb_fake, array( $wcb_real, $wcb_q ) ) as $wcb_m ) {
	wp_delete_user( $wcb_m );
}

// Leaving one site of a network keeps the account, and with it the reports it filed on every other site.
GdprModule::erase_profile( array( 'user_id' => $wcb_x, 'email' => '', 'site_only' => true, 'limit' => 500 ) );
$wcb_chk( in_array( $wcb_x, $wcb_reporters( $wcb_t ), true ), 'site-only erase keeps the reports X filed' );
$wcb_chk( ! GdprModule::has_data( array( 'user_id' => $wcb_x, 'email' => '', 'site_only' => true ) ), 'site-only has_data ignores filed reports' );

// Account deletion path: the closing erase, as the job runs it.
$wcb_i = 0;
do {
	$wcb_step = GdprModule::erase_step( array( 'user_id' => $wcb_x, 'email' => $wcb_xname, 'closing' => true, 'delete' => true, 'limit' => 500 ), $wcb_i );
	$wcb_i    = $wcb_step['index'];
} while ( ! $wcb_step['done'] );
wp_delete_user( $wcb_x );
$wcb_chk( ! in_array( $wcb_x, $wcb_reporters( $wcb_t ), true ) && in_array( $wcb_y, $wcb_reporters( $wcb_t ), true ), 'deleted X is gone from the report on T; Y stays' );
$wcb_chk( 0 === $wcb_logged( $wcb_xname ), 'no logged text holds X\'s name after deletion' );
$wcb_chk( array() === get_user_meta( $wcb_x ), 'nothing of the reports on X is left' );

// Privacy eraser path (account stays open).
$wcb_email = (string) get_userdata( $wcb_y )->user_email;
$wcb_ok    = false;
for ( $wcb_page = 1; $wcb_page < 20; $wcb_page++ ) {
	$wcb_res = ( new GdprModule() )->erase_user_data( $wcb_email, $wcb_page );
	if ( $wcb_res['done'] ) {
		$wcb_ok = true;
		break;
	}
}
$wcb_chk( $wcb_ok && ! in_array( $wcb_y, $wcb_reporters( $wcb_t ), true ), 'privacy eraser takes Y out of the report on T' );

foreach ( array( $wcb_r, $wcb_t, $wcb_y ) as $wcb_id ) {
	wp_delete_user( $wcb_id );
}
WP_CLI::log( "  Pass: {$wcb_pass}  Fail: {$wcb_fail}" );
$wcb_fail > 0 ? WP_CLI::error( "{$wcb_fail} test(s) failed." ) : WP_CLI::success( 'Member reports leave nothing behind.' );
