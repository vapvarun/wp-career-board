<?php
/**
 * One half of a range never erases the other, and a founding year is a real year
 * (1.8.7, cards 10598126361 and 10598071306).
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-half-ranges-and-founded.php
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

use WCB\Core\FormCustomFields;

$pass = 0;
$fail = 0;
$ok   = static function ( bool $c, string $l ) use ( &$pass, &$fail ): void {
	$c ? ++$pass : ++$fail;
	WP_CLI::log( ( $c ? '  PASS: ' : '  FAIL: ' ) . $l );
};
require_once ABSPATH . 'wp-admin/includes/user.php';
$tag = 'hr' . strtolower( wp_generate_password( 6, false, false ) );
$emp = (int) wp_insert_user(
	array(
		'user_login' => $tag,
		'user_email' => "{$tag}@example.test",
		'user_pass'  => wp_generate_password(),
		'role'       => 'wcb_employer',
	)
);
$co  = (int) wp_insert_post(
	array(
		'post_type'   => 'wcb_company',
		'post_status' => 'publish',
		'post_title'  => $tag,
		'post_author' => $emp,
	)
);
update_user_meta( $emp, '_wcb_company_id', $co );

$groups = array(
	array(
		'fields' => array(
			array(
				'key'   => 'hrpay',
				'type'  => 'salary_range',
				'label' => 'Pay',
			),
			array(
				'key'   => 'hrwhen',
				'type'  => 'date_range',
				'label' => 'When',
			),
			array(
				'key'   => 'hrnote',
				'type'  => 'text',
				'label' => 'Note',
			),
		),
	),
);
$full   = array(
	'hrpay__min'   => '100',
	'hrpay__max'   => '200',
	'hrwhen__from' => '2027-01-01',
	'hrwhen__to'   => '2027-02-01',
	'hrnote'       => 'Kept',
);
foreach ( array( 'post_meta' => $co, 'user_meta' => $emp ) as $store => $id ) {
	$now  = static fn(): array => FormCustomFields::load_values( $groups, $id, $store, 'x_' );
	$save = static function ( array $values ) use ( $groups, $id, $store ): void {
		FormCustomFields::save_values( $groups, $id, $values, $store, 'x_' );
	};
	$save( $full );
	$ok( $full === $now(), "{$store}: a full answer is stored" );
	$save( array( 'hrpay__min' => '150' ) );
	$ok( array_merge( $full, array( 'hrpay__min' => '150' ) ) === $now(), "{$store}: sending the lowest pay keeps the highest, the dates and the text" );
	$save( array( 'hrwhen__to' => '2027-03-01' ) );
	$ok( '2027-01-01' === $now()['hrwhen__from'] && '2027-03-01' === $now()['hrwhen__to'], "{$store}: sending the end date keeps the start date" );
	$save( array( 'hrpay__max' => '' ) );
	$ok( '150' === $now()['hrpay__min'] && '' === $now()['hrpay__max'], "{$store}: a half sent empty is cleared" );
	$save( array( 'hrwhen__from' => null ) );
	$ok( '' === $now()['hrwhen__from'] && '2027-03-01' === $now()['hrwhen__to'], "{$store}: a half sent as null is cleared, the other stays" );
}

FormCustomFields::save_values( $groups, $co, $full );
$why = static function ( array $values, int $owner ) use ( $groups ): string {
	$e = FormCustomFields::required_error( $groups, $values, $owner );
	return $e ? $e->get_error_message() : '';
};
$ok( str_starts_with( $why( array( 'hrpay__min' => '900', 'hrpay__max' => '100' ), 0 ), 'Pay:' ), 'a pay range the wrong way round is refused by name' );
$ok( str_starts_with( $why( array( 'hrwhen__from' => '2027-05-01', 'hrwhen__to' => '2027-01-01' ), 0 ), 'When:' ), 'a date range the wrong way round is refused by name' );
$ok( '' !== $why( array( 'hrpay__min' => '900' ), $co ), 'one half is compared with the stored other half' );
$ok( '' === $why( array( 'hrpay__min' => '200', 'hrpay__max' => '200', 'hrwhen__from' => '2027-01-01', 'hrwhen__to' => '2027-01-01' ), $co ), 'equal ends are fine' );
$ok( '' === $why( array( 'hrpay__min' => '9', 'hrpay__max' => '10' ), 0 ), 'pay is compared as numbers, not as text' );
$ok( '' === $why( array( 'hrpay__min' => '900', 'hrpay__max' => '' ), $co ), 'an open range is fine' );
update_post_meta( $co, 'hrpay', '{"min":"900","max":"100"}' );
$ok( '' === $why( array( 'hrpay__min' => '900', 'hrpay__max' => '100', 'hrnote' => 'New' ), $co ), 'an old reversed range sent back unchanged does not block the form' );

$call = static function ( string $method, string $route, array $body ) use ( $emp ): WP_REST_Response {
	wp_set_current_user( $emp );
	$r = new WP_REST_Request( $method, $route );
	$r->set_header( 'content-type', 'application/json' );
	$r->set_body( (string) wp_json_encode( $body ) );
	return rest_do_request( $r );
};
$year = (int) current_time( 'Y' );
$set  = static function ( $value ) use ( $call, $co ): array {
	$r = $call( 'PATCH', "/wcb/v1/employers/{$co}", array( 'founded' => $value, 'tagline' => 'T' . wp_json_encode( $value ) ) );
	return array( $r->get_status(), get_post_meta( $co, '_wcb_founded', true ), $r->get_data()['message'] ?? '' );
};
$ok( array( 200, '1800', '' ) === $set( '1800' ), '1800 is accepted' );
$ok( array( 200, (string) $year, '' ) === $set( $year ), 'this year is accepted, as a number too' );
foreach ( array( '1799', (string) ( $year + 1 ), '-1', 'not-a-year', '98', '2012.5', array( 2012 ) ) as $bad ) {
	$tagline = get_post_meta( $co, '_wcb_tagline', true );
	list( $status, $stored, $message ) = $set( $bad );
	$ok( 400 === $status && (string) $year === $stored && str_contains( $message, "from 1800 to {$year}." ) && get_post_meta( $co, '_wcb_tagline', true ) === $tagline, wp_json_encode( $bad ) . ' is refused and nothing is saved' );
}
$ok( array( 200, '', '' ) === $set( '' ), 'empty clears it' );
update_post_meta( $co, '_wcb_founded', '2102' );
$ok( array( 200, '2102', '' ) === $set( '2102' ), 'an old wrong year sent back unchanged does not block the form' );
$before = (int) wp_count_posts( 'wcb_company' )->publish;
$ok( 400 === $call( 'POST', '/wcb/v1/employers', array( 'name' => $tag . ' two', 'founded' => '2102' ) )->get_status() && (int) wp_count_posts( 'wcb_company' )->publish === $before, 'a new company with a wrong year is not made' );

$ok( 409 === $call( 'POST', '/wcb/v1/employers/register', array( 'company_name' => $tag ) )->get_status(), 'sign-up reaches its own answer: this account is already an employer' );
$ok( 400 === $call( 'POST', '/wcb/v1/employers/register', array( 'company_name' => $tag, 'website' => 'javascript:alert(1)' ) )->get_status(), 'sign-up refuses a wrong link' );

wp_set_current_user( 0 );
wp_delete_post( $co, true );
wp_delete_user( $emp );
WP_CLI::log( "  Pass: {$pass}  Fail: {$fail}" );
$fail > 0 ? WP_CLI::error( "{$fail} test(s) failed." ) : WP_CLI::success( 'Half an answer changes half, and a year is a year.' );
