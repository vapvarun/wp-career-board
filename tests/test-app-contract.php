<?php
/**
 * What the mobile app reads: config keys, job id on application rows, 304 (1.8.7).
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-app-contract.php
 *
 * Creates its own users, job and application and deletes them.
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

require_once ABSPATH . 'wp-admin/includes/user.php';

$wcb_pass = 0;
$wcb_fail = 0;
$wcb_chk  = static function ( bool $ok, string $label ) use ( &$wcb_pass, &$wcb_fail ): void {
	$ok ? ++$wcb_pass : ++$wcb_fail;
	WP_CLI::log( ( $ok ? '  PASS: ' : '  FAIL: ' ) . $label );
};
$wcb_get  = static function ( string $route, string $etag = '' ): WP_REST_Response {
	$request = new WP_REST_Request( 'GET', $route );
	if ( '' !== $etag ) {
		$request->set_header( 'If-None-Match', $etag );
	}
	return rest_do_request( $request );
};
$wcb_tag  = static fn( WP_REST_Response $response ): string => (string) ( $response->get_headers()['ETag'] ?? '' );

// Config: three licence states, forced after Pro's own answers.
$wcb_state = array( true, true );
$wcb_force = array(
	'wcb_pro_active'   => static function () use ( &$wcb_state ): bool {
		return $wcb_state[0];
	},
	'wcb_pro_licensed' => static function () use ( &$wcb_state ): bool {
		return $wcb_state[1];
	},
	'wcb_app_enabled'  => static function () use ( &$wcb_state ): bool {
		return $wcb_state[0] && $wcb_state[1];
	},
);
foreach ( $wcb_force as $wcb_hook => $wcb_cb ) {
	add_filter( $wcb_hook, $wcb_cb, 999 );
}
$wcb_config = '/wcb/v1/settings/app-config';

$wcb_data = (array) $wcb_get( $wcb_config )->get_data();
$wcb_chk( ! empty( $wcb_data['features'] ) && $wcb_data['features'] === $wcb_data['feature_toggles'], 'features equals feature_toggles' );
$wcb_chk( isset( $wcb_data['time']['site_timezone'], $wcb_data['time']['gmt_offset'], $wcb_data['time']['server_utc'] ), 'time carries the site timezone, offset and server time' );
$wcb_chk( ! array_key_exists( 'disabled', $wcb_data ), 'app on: no disabled reason' );

$wcb_state = array( true, false );
$wcb_data  = (array) $wcb_get( $wcb_config )->get_data();
$wcb_chk( 'licence_inactive' === ( $wcb_data['disabled']['code'] ?? '' ) && '' !== $wcb_data['disabled']['message'], 'Pro without a licence: licence_inactive with a message' );

$wcb_state = array( false, false );
$wcb_data  = (array) $wcb_get( $wcb_config )->get_data();
$wcb_chk( 'pro_inactive' === ( $wcb_data['disabled']['code'] ?? '' ), 'Free only: pro_inactive' );
foreach ( $wcb_force as $wcb_hook => $wcb_cb ) {
	remove_filter( $wcb_hook, $wcb_cb, 999 );
}

// 304 on the config: server_utc must not change the tag.
$wcb_first = $wcb_get( $wcb_config );
sleep( 1 );
$wcb_again = $wcb_get( $wcb_config, $wcb_tag( $wcb_first ) );
$wcb_chk( '' !== $wcb_tag( $wcb_first ) && 304 === $wcb_again->get_status() && null === $wcb_again->get_data(), 'config: unchanged a second later answers 304 with no body' );
$wcb_chk( 304 === $wcb_get( $wcb_config, 'W/' . $wcb_tag( $wcb_first ) )->get_status(), 'config: a tag weakened by a proxy still matches' );

// Fixtures.
$wcb_s     = strtolower( wp_generate_password( 6, false ) );
$wcb_user  = static fn( string $name ): int => (int) wp_insert_user(
	array(
		'user_login' => $name . $wcb_s,
		'user_pass'  => wp_generate_password(),
		'user_email' => $name . $wcb_s . '@example.test',
		'role'       => 'wcb_candidate',
	)
);
$wcb_a     = $wcb_user( 'ac-a-' );
$wcb_b     = $wcb_user( 'ac-b-' );
$wcb_job   = (int) wp_insert_post(
	array(
		'post_type'   => 'wcb_job',
		'post_status' => 'publish',
		'post_title'  => 'App contract probe ' . $wcb_s,
	)
);
$wcb_app   = (int) wp_insert_post(
	array(
		'post_type'   => 'wcb_application',
		'post_status' => 'publish',
		'post_title'  => 'App contract application',
	)
);
update_post_meta( $wcb_app, '_wcb_job_id', $wcb_job );
update_post_meta( $wcb_app, '_wcb_candidate_id', $wcb_a );
update_post_meta( $wcb_app, '_wcb_status', 'submitted' );

// Application rows.
$wcb_apps = '/wcb/v1/candidates/' . $wcb_a . '/applications';
$wcb_row  = static function () use ( $wcb_get, $wcb_apps, $wcb_app ): array {
	$data = (array) $wcb_get( $wcb_apps )->get_data();
	foreach ( $data['applications'] ?? $data['items'] ?? $data as $row ) {
		if ( is_array( $row ) && (int) ( $row['id'] ?? 0 ) === $wcb_app ) {
			return $row;
		}
	}
	return array();
};
wp_set_current_user( $wcb_a );
$wcb_chk( ( $wcb_row()['jobId'] ?? null ) === $wcb_job, 'the application row carries its job id' );
$wcb_chk( 304 === $wcb_get( $wcb_apps, $wcb_tag( $wcb_get( $wcb_apps ) ) )->get_status(), 'my applications: unchanged answers 304' );

// The viewer's own state is part of the tag.
$wcb_single = '/wcb/v1/jobs/' . $wcb_job;
$wcb_tag_a  = $wcb_tag( $wcb_get( $wcb_single ) );
$wcb_chk( 304 === $wcb_get( $wcb_single, $wcb_tag_a )->get_status(), 'job: same member, nothing changed, 304' );
wp_set_current_user( $wcb_b );
$wcb_tag_b = $wcb_tag( $wcb_get( $wcb_single ) );
wp_set_current_user( $wcb_a );
$wcb_save = new WP_REST_Request( 'POST', $wcb_single . '/bookmark' );
$wcb_save->set_param( 'bookmarked', true );
rest_do_request( $wcb_save );
$wcb_new = $wcb_get( $wcb_single, $wcb_tag_a );
$wcb_chk( '' !== $wcb_tag_a && 200 === $wcb_new->get_status() && is_array( $wcb_new->get_data() ), 'job: after saving it, the old tag gets the full body' );
wp_set_current_user( $wcb_b );
$wcb_chk( '' !== $wcb_tag_b && 200 === $wcb_get( $wcb_single, $wcb_tag( $wcb_new ) )->get_status(), 'job: another member never gets a 304 from a saved view' );

// Headers the jobs list already set stay; a refused read gets no tag.
$wcb_list = $wcb_get( '/wcb/v1/jobs' );
$wcb_chk( '' !== $wcb_tag( $wcb_list ) && str_contains( (string) ( $wcb_list->get_headers()['Cache-Control'] ?? '' ), 'max-age=300' ), 'jobs list: has a tag and keeps its own cache rule' );
$wcb_denied = $wcb_get( $wcb_apps );
$wcb_chk( 403 === $wcb_denied->get_status() && '' === $wcb_tag( $wcb_denied ), "another member's applications stay refused, without a tag" );

// A deleted job.
wp_set_current_user( $wcb_a );
wp_delete_post( $wcb_job, true );
$wcb_chk( 0 === ( $wcb_row()['jobId'] ?? null ), 'deleted job: jobId is 0, no error' );

wp_set_current_user( 0 );
wp_delete_post( $wcb_app, true );
// Report a member (Apple 1.2): the flag, the reasons, and the route.
$wcb_chk( true === ( ( (array) $wcb_get( $wcb_config )->get_data() )['features']['report_members'] ?? null ), 'config: features.report_members is true' );
$wcb_chk( ! empty( ( (array) $wcb_get( $wcb_config )->get_data() )['report_reasons']['member'] ), 'config: member report reasons are sent' );
wp_set_current_user( $wcb_a );
$wcb_rep = new WP_REST_Request( 'POST', '/wcb/v1/users/' . $wcb_b . '/report' );
$wcb_rep->set_param( 'reason', 'spam' );
$wcb_chk( 200 === rest_do_request( $wcb_rep )->get_status() && 1 === (int) get_user_meta( $wcb_b, '_wcb_member_flag_count', true ), 'reporting another member stores the report' );
$wcb_own = new WP_REST_Request( 'POST', '/wcb/v1/users/' . $wcb_a . '/report' );
$wcb_own->set_param( 'reason', 'spam' );
$wcb_chk( rest_do_request( $wcb_own )->get_status() >= 400 && '' === (string) get_user_meta( $wcb_a, '_wcb_member_flag_count', true ), 'reporting yourself is refused and stores nothing' );
wp_set_current_user( 0 );

wp_delete_user( $wcb_a );
wp_delete_user( $wcb_b );

WP_CLI::log( "  Pass: {$wcb_pass}  Fail: {$wcb_fail}" );
$wcb_fail > 0 ? WP_CLI::error( "{$wcb_fail} test(s) failed." ) : WP_CLI::success( 'App contract holds.' );
