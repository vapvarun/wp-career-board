<?php
/**
 * The single job says whether its apply form has required questions (1.8.7).
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-apply-questions-required.php
 *
 * Pins: GET /wcb/v1/jobs/{id} carries apply_questions_required and
 * apply_questions from wcb_application_form_fields_groups, the same groups
 * POST /applications checks, so an app knows before it posts an apply that
 * would get 400 wcb_required_fields.
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

$wcb_pass = 0;
$wcb_fail = 0;
$wcb_chk  = static function ( bool $ok, string $label ) use ( &$wcb_pass, &$wcb_fail ): void {
	$ok ? ++$wcb_pass : ++$wcb_fail;
	WP_CLI::log( ( $ok ? '  PASS: ' : '  FAIL: ' ) . $label );
};

$wcb_job = (int) wp_insert_post(
	array(
		'post_type'   => 'wcb_job',
		'post_status' => 'publish',
		'post_title'  => 'Apply questions probe ' . wp_generate_password( 5, false ),
	)
);

$wcb_required = false;
$wcb_groups   = static function ( array $groups, int $job_id ) use ( $wcb_job, &$wcb_required ): array {
	if ( $job_id !== $wcb_job ) {
		return $groups;
	}
	$groups[] = array(
		'label'  => 'Screening',
		'fields' => array(
			array(
				'key'      => 'probe_years',
				'type'     => 'number',
				'label'    => 'Years of experience',
				'required' => $wcb_required,
			),
		),
	);
	return $groups;
};
add_filter( 'wcb_application_form_fields_groups', $wcb_groups, 10, 2 );

$wcb_get = static fn(): array => (array) rest_do_request( new WP_REST_Request( 'GET', '/wcb/v1/jobs/' . $wcb_job ) )->get_data();

$wcb_data = $wcb_get();
$wcb_chk( false === ( $wcb_data['apply_questions_required'] ?? null ), 'an optional question: apply_questions_required is false' );
$wcb_chk( 'probe_years' === ( $wcb_data['apply_questions'][0]['key'] ?? '' ) && false === $wcb_data['apply_questions'][0]['required'], 'the question is listed as the web form shows it' );

$wcb_required = true;
$wcb_data     = $wcb_get();
$wcb_chk( true === ( $wcb_data['apply_questions_required'] ?? null ), 'a required question: apply_questions_required is true' );
$wcb_chk( 'Years of experience' === ( $wcb_data['apply_questions'][0]['label'] ?? '' ) && true === $wcb_data['apply_questions'][0]['required'], 'the required question carries its label and required flag' );
$wcb_chk( null !== \WCB\Core\FormCustomFields::required_error( (array) apply_filters( 'wcb_application_form_fields_groups', array(), $wcb_job ), array() ), 'the apply check refuses the same job without answers' );

remove_filter( 'wcb_application_form_fields_groups', $wcb_groups, 10 );
$wcb_data = $wcb_get();
$wcb_chk( false === ( $wcb_data['apply_questions_required'] ?? null ) && array() === ( $wcb_data['apply_questions'] ?? null ), 'no questions: false and an empty list' );

wp_delete_post( $wcb_job, true );

WP_CLI::log( "  Total: {$wcb_pass}+{$wcb_fail}  Pass: {$wcb_pass}  Fail: {$wcb_fail}" );
$wcb_fail > 0 ? WP_CLI::error( "{$wcb_fail} test(s) failed." ) : WP_CLI::success( 'Apply questions flag holds.' );
