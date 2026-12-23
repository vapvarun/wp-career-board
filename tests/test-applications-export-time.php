<?php
/**
 * Applications export: times in the display timezone, named in the heading (1.8.7).
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-applications-export-time.php
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

$pass = 0;
$fail = 0;
$ok   = static function ( bool $c, string $l ) use ( &$pass, &$fail ): void {
	$c ? ++$pass : ++$fail;
	WP_CLI::log( ( $c ? '  PASS: ' : '  FAIL: ' ) . $l );
};
$app  = (int) wp_insert_post(
	array(
		'post_type'     => 'wcb_application',
		'post_status'   => 'publish',
		'post_title'    => 'Export time probe',
		'post_date'     => get_date_from_gmt( '2026-06-10 19:30:00' ),
		'post_date_gmt' => '2026-06-10 19:30:00',
	)
);

// The export ends the request, so each one runs in its own process.
$export = static function ( string $setup ) use ( $app ): array {
	$code = $setup . " \\WCB\\Core\\ApplicationsCsv::stream( array( 'post_type' => 'wcb_application', 'post_status' => 'any', 'post__in' => array( {$app} ) ), '__return_true' );";
	$csv  = (string) WP_CLI::runcommand( 'eval ' . escapeshellarg( $code ), array( 'return' => true ) );
	return array_map( static fn( string $line ): array => str_getcsv( $line, ',', '"', '' ), explode( "\n", trim( $csv ) ) );
};

$rows = $export( "add_filter( 'pre_option_timezone_string', fn() => 'Asia/Kolkata' );" );
$ok( 'Submitted (Asia/Kolkata)' === ( $rows[0][6] ?? '' ), 'the heading names the timezone' );
$ok( '2026-06-11 01:00:00' === ( $rows[1][6] ?? '' ), '19:30 UTC is 01:00 the next day in Kolkata' );

$rows = $export( "add_filter( 'pre_option_timezone_string', fn() => 'Asia/Kolkata' ); add_filter( 'wcb_display_timezone', fn() => new DateTimeZone( 'America/New_York' ) );" );
$ok( array( 'Submitted (America/New_York)', '2026-06-10 15:30:00' ) === array( $rows[0][6] ?? '', $rows[1][6] ?? '' ), 'the owner\'s timezone filter applies' );

wp_delete_post( $app, true );
WP_CLI::log( "{$pass} passed, {$fail} failed" );
if ( $fail ) {
	WP_CLI::halt( 1 );
}
