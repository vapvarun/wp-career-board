<?php
/**
 * Free names no Pro-only feature when Pro is off: the signed-out candidate dashboard,
 * the employer dashboard's candidate gate and the sign-up success line mention resumes
 * and job alerts only when the site has them (1.9.3).
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-pro-only-wording.php
 *
 * Changes nothing on the site: Pro's signals are forced with filters and restored after.
 *
 * @package WP_Career_Board
 */

// phpcs:disable
if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

$pass = 0;
$fail = 0;
$ok   = static function ( bool $good, string $what ) use ( &$pass, &$fail ): void {
	$good ? ++$pass : ++$fail;
	WP_CLI::log( ( $good ? '  PASS: ' : '  FAIL: ' ) . $what );
};

// Pro's resume builder block also counts as "resumes on"; take it out while Free is simulated.
$registry = WP_Block_Type_Registry::get_instance();
$builder  = $registry->get_registered( 'wcb/resume-builder' );

$flags = array( 'wcb_pro_resumes_enabled' => false, 'wcb_pro_alerts_enabled' => false );
$set   = static function ( bool $resumes, bool $alerts ) use ( &$flags, $registry, $builder ): void {
	$flags = array( 'wcb_pro_resumes_enabled' => $resumes, 'wcb_pro_alerts_enabled' => $alerts );
	if ( $builder ) {
		$on = $registry->is_registered( 'wcb/resume-builder' );
		if ( $resumes && ! $on ) {
			$registry->register( $builder );
		} elseif ( ! $resumes && $on ) {
			$registry->unregister( 'wcb/resume-builder' );
		}
	}
};
$cbs = array();
foreach ( array_keys( $flags ) as $hook ) {
	$cbs[ $hook ] = static function () use ( &$flags, $hook ) {
		return $flags[ $hook ];
	};
	add_filter( $hook, $cbs[ $hook ], 999 );
}
$render = static fn( string $name ): string => render_block( array( 'blockName' => $name, 'attrs' => array(), 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() ) );

// Candidate dashboard, signed out.
wp_set_current_user( 0 );
$set( false, false );
$html = $render( 'wp-career-board/candidate-dashboard' );
$ok( str_contains( $html, 'Sign in to track your applications and saved jobs.' ), 'Free: signed-out card names applications and saved jobs' );
$ok( ! preg_match( '/resume|job alert/i', wp_strip_all_tags( $html ) ), 'Free: signed-out card names no resumes or job alerts' );
$set( true, false );
$ok( str_contains( $render( 'wp-career-board/candidate-dashboard' ), 'Sign in to track your applications and resumes.' ), 'Resumes only: names resumes' );
$set( false, true );
$ok( str_contains( $render( 'wp-career-board/candidate-dashboard' ), 'Sign in to track your applications and job alerts.' ), 'Alerts only: names job alerts' );
$set( true, true );
$ok( str_contains( $render( 'wp-career-board/candidate-dashboard' ), 'Sign in to track your applications, resumes and job alerts.' ), 'Pro: names resumes and job alerts' );

// Sign-up page success lines (rendered hidden, shown after a candidate signs up). Sign-ups forced open.
add_filter( 'pre_option_users_can_register', '__return_true' );
$set( false, false );
$ok( ! str_contains( $render( 'wp-career-board/employer-registration' ), 'building your resume' ), 'Free: sign-up success does not promise a resume builder' );
$set( true, true );
$ok( str_contains( $render( 'wp-career-board/employer-registration' ), 'building your resume' ), 'Pro: sign-up success mentions the resume builder' );
remove_filter( 'pre_option_users_can_register', '__return_true' );

// Employer dashboard, opened by a candidate.
$cand = wp_insert_user( array( 'user_login' => 'wcbqawording' . wp_generate_password( 4, false, false ), 'user_pass' => wp_generate_password(), 'user_email' => 'wcbqawording' . wp_generate_password( 4, false, false ) . '@example.org', 'role' => 'wcb_candidate' ) );
if ( ! is_wp_error( $cand ) ) {
	wp_set_current_user( $cand );
	$set( false, false );
	$html = $render( 'wp-career-board/employer-dashboard' );
	$ok( str_contains( $html, 'manage your applications from your candidate dashboard' ) && ! str_contains( $html, 'applications and resumes' ), 'Free: employer dashboard gate names no resumes' );
	$set( true, true );
	$ok( str_contains( $render( 'wp-career-board/employer-dashboard' ), 'applications and resumes' ), 'Pro: employer dashboard gate names resumes' );
	wp_set_current_user( 0 );
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( $cand );
} else {
	$ok( false, 'could not create the candidate: ' . $cand->get_error_message() );
}

foreach ( $cbs as $hook => $cb ) {
	remove_filter( $hook, $cb, 999 );
}
if ( $builder && ! $registry->is_registered( 'wcb/resume-builder' ) ) {
	$registry->register( $builder );
}

WP_CLI::log( "pro-only-wording: {$pass} passed, {$fail} failed" );
if ( $fail > 0 ) {
	exit( 1 );
}
