<?php
/**
 * Apps read the report reasons and email choices from the site (1.8.7).
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-app-choice-lists.php
 *
 * Runs in a transaction that is rolled back, with email off.
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

add_filter( 'pre_wp_mail', '__return_false' );
$wcb_pass = 0;
$wcb_fail = 0;
$wcb_chk  = static function ( bool $ok, string $label ) use ( &$wcb_pass, &$wcb_fail ): void {
	$ok ? ++$wcb_pass : ++$wcb_fail;
	WP_CLI::log( ( $ok ? '  PASS: ' : '  FAIL: ' ) . $label );
};
$wcb_do   = static function ( string $method, string $route, array $params = array() ): WP_REST_Response {
	$request = new WP_REST_Request( $method, '/wcb/v1' . $route );
	foreach ( $params as $key => $value ) {
		$request->set_param( $key, $value );
	}
	return rest_do_request( $request );
};
$wcb_user = static fn( string $role ): int => (int) wp_insert_user(
	array(
		'user_login' => 'qa_t_' . strtolower( wp_generate_password( 10, false ) ),
		'user_pass'  => wp_generate_password(),
		'role'       => $role,
	)
);
$wcb_post = static fn( string $type, string $status, int $author, array $meta = array() ): int => (int) wp_insert_post(
	array(
		'post_type'   => $type,
		'post_status' => $status,
		'post_title'  => "Probe {$type} {$status}",
		'post_author' => $author,
		'meta_input'  => $meta,
	)
);

global $wpdb;
$wpdb->query( 'START TRANSACTION' );
register_shutdown_function( static fn() => $wpdb->query( 'ROLLBACK' ) );

$wcb_config = (array) $wcb_do( 'GET', '/settings/app-config' )->get_data();
$wcb_sides  = array(
	'job'    => \WCB\Modules\Moderation\ModerationModule::report_reasons(),
	'member' => \WCB\Api\Endpoints\MembersEndpoint::report_reasons(),
);
foreach ( $wcb_sides as $wcb_side => $wcb_reasons ) {
	$wcb_sent = array_column( (array) ( $wcb_config['report_reasons'][ $wcb_side ] ?? array() ), 'label', 'value' );
	$wcb_chk( array() !== $wcb_sent && $wcb_sent === $wcb_reasons, "report reasons for a {$wcb_side}: the ones the route accepts, in order" );
}
$wcb_chk( array_is_list( (array) ( $wcb_config['report_reasons']['job'] ?? array( 'x' => 1 ) ) ), 'sent as a list, so JSON keeps the order' );

wp_set_current_user( $wcb_user( 'wcb_candidate' ) );
$wcb_account = (array) $wcb_do( 'GET', '/account' )->get_data();
foreach ( array( 'candidate', 'employer' ) as $wcb_side ) {
	$wcb_sent = array_column( (array) ( $wcb_account['email_choices'][ $wcb_side ] ?? array() ), 'title', 'id' );
	$wcb_chk( array() !== $wcb_sent && $wcb_sent === \WCB\Modules\Notifications\AbstractEmail::optional_emails( $wcb_side ), "email choices for a {$wcb_side}: the ones the dashboard lists" );
}

$wpdb->query( 'ROLLBACK' );
wp_cache_flush();
WP_CLI::log( "  Pass: {$wcb_pass}  Fail: {$wcb_fail}" );
$wcb_fail > 0 ? WP_CLI::error( "{$wcb_fail} test(s) failed." ) : WP_CLI::success( 'Every reason and email choice the site sends is one it accepts.' );
