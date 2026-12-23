<?php
/**
 * A number, email or date the field cannot hold is refused, never saved empty
 * or changed without a word.
 *
 * Usage: wp eval-file tests/test-refused-answers.php
 *
 * @package WP_Career_Board
 */

defined( 'ABSPATH' ) || exit;

use WCB\Core\FormCustomFields;

$pass = 0;
$fail = 0;
$ok   = static function ( bool $cond, string $label ) use ( &$pass, &$fail ): void {
	$cond ? ++$pass : ++$fail;
	WP_CLI::log( ( $cond ? '  PASS: ' : '  FAIL: ' ) . $label );
};

$field  = static fn( string $key, string $type, bool $required = false ): array => compact( 'key', 'type', 'required' ) + array( 'label' => "The {$key}" );
$groups = array( array( 'id' => 'g', 'label' => 'G', 'fields' => array( $field( 'years', 'number', true ), $field( 'mail', 'email' ), $field( 'start', 'date' ), $field( 'pay', 'salary_range' ), $field( 'away', 'date_range' ) ) ) );
$post   = (int) wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Refused answers' ) );
$check  = static fn( array $answers ) => FormCustomFields::required_error( $groups, $answers + array( 'years' => '3' ) );

$cases = array(
	'years'       => array( array( '3', '0', '-2', '1.5', '1,5', '1,25', ' 7 ', '1500', 4 ), array( 'many', '1,500', '1,5,0', '1.500,00', '3 years', array( '3' ) ) ),
	'mail'        => array( array( '', 'anna@example.com', ' anna@example.com ' ), array( 'nope', 'anna@example', 'anna @example.com', 'anna@example.com, bob@example.com', true ) ),
	'start'       => array( array( '', '2027-03-31', '2028-02-29' ), array( '2027-02-30', '2027-02-29', '30/02/2027', '2027-3-1', "2027-03-31\nx" ) ),
	'pay__min'    => array( array( '', '40000', '1,5' ), array( 'ask', '40,000' ) ),
	'pay__max'    => array( array( '', '0' ), array( 'ask' ) ),
	'away__from'  => array( array( '', '2027-03-31' ), array( '2027-02-30', 'soon' ) ),
	'away__to'    => array( array( '' ), array( '2027-02-30' ) ),
);
foreach ( $cases as $key => list( $good, $bad ) ) {
	foreach ( $good as $answer ) {
		$ok( null === $check( array( $key => $answer ) ), "{$key} takes " . wp_json_encode( $answer ) );
	}
	$name = explode( '__', $key )[0];
	foreach ( $bad as $answer ) {
		$error = $check( array( $key => $answer ) );
		$ok( $error && 'rest_invalid_param' === $error->get_error_code() && 400 === $error->get_error_data()['status'] && array( $name ) === $error->get_error_data()['fields'] && str_starts_with( $error->get_error_message(), "The {$name}: Enter " ), "{$key} refuses " . wp_json_encode( $answer ) . ' and names the question' );
	}
}
$ok( 'wcb_required_fields' === FormCustomFields::required_error( $groups, array( 'years' => '' ) )->get_error_code(), 'a required answer left empty still says so' );

FormCustomFields::save_values( $groups, $post, array( 'years' => '1,5', 'mail' => ' anna@example.com ', 'start' => '2028-02-29', 'pay__min' => '40000', 'pay__max' => '', 'away__from' => '2027-03-31', 'away__to' => '2027-04-02' ) );
$saved = FormCustomFields::load_values( $groups, $post );
$ok( '1.5' === $saved['years'] && 'anna@example.com' === $saved['mail'] && '2028-02-29' === $saved['start'], 'good answers are stored as meant' );
$ok( '40000' === $saved['pay__min'] && '' === $saved['pay__max'] && '2027-04-02' === $saved['away__to'], 'both halves of a range are stored' );
$ok( null === FormCustomFields::required_error( $groups, $saved, $post ), 'the form saved again with its stored values passes' );
wp_delete_post( $post, true );

WP_CLI::log( "{$pass} passed, {$fail} failed" );
if ( $fail ) {
	WP_CLI::halt( 1 );
}
