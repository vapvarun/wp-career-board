<?php
/**
 * Typed text (cover letter, bio, notes, answers, tagline, rejection reason) comes
 * back exactly as typed, after two saves too, and is never stored as a real tag.
 *
 * Usage: wp eval-file tests/test-typed-text.php
 *
 * @package WP_Career_Board
 */

defined( 'ABSPATH' ) || exit;

use WCB\Core\Text;

$pass = 0;
$fail = 0;
$ok   = static function ( bool $cond, string $label ) use ( &$pass, &$fail ): void {
	$cond ? ++$pass : ++$fail;
	WP_CLI::log( ( $cond ? '  PASS: ' : '  FAIL: ' ) . $label );
};
$call = static function ( string $method, string $route, array $params = array() ): array {
	$request = new WP_REST_Request( $method, $route );
	'GET' === $method ? $request->set_query_params( $params ) : $request->set_body_params( $params );
	return (array) rest_do_request( $request )->get_data();
};

$typed = "if a<b & c, 5<6 and 7>6\n<b>x</b> <script>window.qaTyped=1</script>\ntype &lt; or R&D";
$line  = str_replace( "\n", ' ', $typed );

$s     = strtolower( wp_generate_password( 8, false, false ) );
$user  = static function ( string $role ) use ( $s ): int {
	$id = wp_insert_user( array( 'user_login' => "ty-{$role}-{$s}", 'user_pass' => wp_generate_password(), 'user_email' => "ty-{$role}-{$s}@example.test", 'role' => $role ) );
	return is_wp_error( $id ) ? WP_CLI::error( $id->get_error_message() ) : $id;
};
$boss  = $user( 'wcb_employer' );
$cand  = $user( 'wcb_candidate' );
$admin = $user( 'administrator' );
$firm  = (int) wp_insert_post( array( 'post_type' => 'wcb_company', 'post_status' => 'publish', 'post_title' => "Typed {$s}", 'post_author' => $boss ) );
$job   = (int) wp_insert_post( array( 'post_type' => 'wcb_job', 'post_status' => 'publish', 'post_title' => "Typed {$s}", 'post_content' => 'Text', 'post_author' => $boss, 'meta_input' => array( '_wcb_company_id' => $firm ) ) );
// The site may ask for a resume with every application.
$cv    = (int) wp_insert_post( array( 'post_type' => 'wcb_resume', 'post_status' => 'publish', 'post_title' => "Typed {$s}", 'post_author' => $cand ) );

// The helper itself.
foreach ( array( $line, '&amp;lt;', 'Tom & Jerry', '&#39;', 'a < b' ) as $text ) {
	$ok( Text::title( Text::line_to_save( $text ) ) === $text, "one save keeps: {$text}" );
	$ok( Text::title( Text::line_to_save( Text::title( Text::line_to_save( $text ) ) ) ) === $text, 'and so does a second one' );
}
$ok( 'Tom & Jerry' === Text::line_to_save( 'Tom & Jerry' ), 'a plain "&" is stored as before' );
$ok( ! str_contains( Text::lines_to_save( $typed ), '<' ), 'nothing is stored with a real "<"' );
$ok( '<<<' === Text::title( Text::line_to_save( '<<<<<', 3 ) ), 'the limit counts typed characters' );
$ok( "<p>\n- a" === Text::from_request( "<p>\n- a" ), 'a typed "<p>" in plain text is not read as editor HTML' );
$ok( "a<b\n\n- c" === Text::from_request( '<p>a&lt;b</p><ul><li>c</li></ul>' ), 'editor HTML becomes text' );

// Questions: a text answer, a list and a choice with "&" and "<" in it.
$groups = array( array( 'id' => 'g', 'label' => 'G', 'fields' => array(
	array( 'key' => 'ty_text', 'label' => 'Text', 'type' => 'textarea' ),
	array( 'key' => 'ty_list', 'label' => 'List', 'type' => 'repeater' ),
	array( 'key' => 'ty_pick', 'label' => 'Pick', 'type' => 'select', 'options' => array( 'R&D' => 'R&D', 'Sales' => 'Sales' ) ),
) ) );
add_filter( 'wcb_application_form_fields_groups', static fn() => $groups );

// Cover letter and answers: from the app (text) and from the website editor (HTML).
wp_set_current_user( $cand );
$sent = $call( 'POST', "/wcb/v1/jobs/{$job}/apply", array( 'cover_letter' => $typed, 'resume_id' => $cv, 'custom_fields' => array( 'ty_text' => $typed, 'ty_list' => "a<b\n<i>c</i>", 'ty_pick' => 'R&D' ) ) );
$app  = (int) ( $sent['id'] ?? $sent['application_id'] ?? 0 );
$ok( $app > 0, 'the application is accepted' );
$view = $call( 'GET', "/wcb/v1/applications/{$app}" );
$ok( $typed === ( $view['cover_letter'] ?? '' ), 'the candidate reads the letter as typed' );
wp_set_current_user( $boss );
$view    = $call( 'GET', "/wcb/v1/applications/{$app}" );
$answers = array_column( $view['custom_fields'] ?? array(), 'value', 'key' );
$ok( $typed === ( $view['cover_letter'] ?? '' ), 'the employer reads the letter as typed' );
$ok( $typed === ( $answers['ty_text'] ?? '' ), 'and the answer' );
$ok( "a<b\n<i>c</i>" === ( $answers['ty_list'] ?? '' ), 'and each line of a list answer' );
$ok( 'R&D' === ( $answers['ty_pick'] ?? '' ), 'a choice with "&" still matches its option' );
$ok( ! str_contains( (string) get_post_meta( $app, '_wcb_cover_letter', true ), '<' ), 'the stored letter holds no real tag' );

// Hiring note and status note.
$notes = $call( 'POST', "/wcb/v1/applications/{$app}/notes", array( 'text' => $typed ) );
$ok( $typed === ( $notes[0]['text'] ?? '' ), 'a hiring note answers as typed' );
$call( 'DELETE', "/wcb/v1/applications/{$app}/notes/" . ( $notes[0]['id'] ?? 'x' ) );
$ok( array() === $call( 'GET', "/wcb/v1/applications/{$app}/notes" ), 'and can still be deleted' );
\WCB\Modules\Applications\ApplicationLifecycle::transition( $app, 'reviewing', 'employer_update', $boss, Text::lines_to_save( $typed ), false );
$log = \WCB\Modules\Applications\ApplicationLifecycle::log( $app );
$ok( $typed === ( end( $log )['note'] ?? '' ), 'a status note answers as typed' );

// Company tagline, saved twice.
foreach ( array( 1, 2 ) as $round ) {
	$call( 'PUT', "/wcb/v1/employers/{$firm}", array( 'tagline' => 1 === $round ? $line : ( $call( 'GET', "/wcb/v1/employers/{$firm}" )['tagline'] ?? '' ) ) );
}
$ok( $line === ( $call( 'GET', "/wcb/v1/employers/{$firm}" )['tagline'] ?? '' ), 'the tagline is the same after two saves' );

// Bio and profile location, saved twice.
wp_set_current_user( $cand );
kses_init_filters();
foreach ( array( 1, 2 ) as $round ) {
	$me = $call( 'GET', "/wcb/v1/candidates/{$cand}" );
	$call( 'PUT', "/wcb/v1/candidates/{$cand}", 1 === $round ? array( 'bio' => $typed, 'resume_data' => array( 'location' => $line ) ) : array( 'bio' => $me['bio'], 'resume_data' => $me['resume_data'] ) );
	clean_user_cache( $cand );
}
$me = $call( 'GET', "/wcb/v1/candidates/{$cand}" );
$ok( $typed === ( $me['bio'] ?? '' ), 'the bio is the same after two saves' );
$ok( $line === ( $me['resume_data']['location'] ?? '' ), 'and the profile location' );
$ok( ! str_contains( (string) get_user_meta( $cand, 'description', true ), '<' ), 'the stored bio holds no real tag' );

// Rejection reason.
wp_set_current_user( $admin );
$ok( $typed === ( $call( 'POST', "/wcb/v1/jobs/{$job}/reject", array( 'reason' => $typed ) )['reason'] ?? '' ), 'the rejection reason answers as typed' );
wp_set_current_user( $boss );
$ok( $typed === ( $call( 'GET', "/wcb/v1/jobs/{$job}" )['rejection_reason'] ?? '' ), 'and the employer reads it as typed' );

// Printed as HTML: the wp-admin letter and the privacy export carry no real tag.
wp_set_current_user( $admin );
$html = ( new \WCB\Modules\Applications\Widgets\CoverLetter() )->render( array( 'application_id' => $app ) );
$ok( ! str_contains( $html, '<script' ) && ! str_contains( $html, '<b>' ) && str_contains( $html, '&lt;script' ), 'the wp-admin letter is escaped' );
update_post_meta( $app, '_wcb_cover_letter', Text::lines_to_save( "One a<b\nTwo\n\nThree" ) );
$html = ( new \WCB\Modules\Applications\Widgets\CoverLetter() )->render( array( 'application_id' => $app ) );
$ok( (bool) preg_match( '#<p>One a&lt;b<br ?/?>\s*Two</p>\s*<p>Three</p>#', $html ), 'and keeps its paragraphs and line breaks' );
$export = wp_json_encode( \WCB\Modules\Gdpr\GdprModule::export_applications( array( 'user_id' => $cand, 'email' => "ty-wcb_candidate-{$s}@example.test" ) ), JSON_UNESCAPED_SLASHES );
$ok( str_contains( $export, 'qaTyped' ) && ! str_contains( $export, '<script' ), 'the privacy export is escaped' );

// Spreadsheet: decoded text goes through the formula guard.
$ok( "'=1<2" === \WCB\Core\ApplicationsCsv::cell( Text::title( Text::lines_to_save( '=1<2' ) ) ), 'a letter that starts with "=" stays text in the CSV' );

foreach ( array( $app, $cv, $job, $firm ) as $id ) {
	wp_delete_post( $id, true );
}
require_once ABSPATH . 'wp-admin/includes/user.php';
foreach ( array( $boss, $cand, $admin ) as $id ) {
	wp_delete_user( $id );
}
WP_CLI::log( "  Total: {$pass} passed, {$fail} failed" );
if ( $fail ) {
	WP_CLI::error( "{$fail} test(s) failed." );
}
WP_CLI::success( 'Typed text tests passed.' );
