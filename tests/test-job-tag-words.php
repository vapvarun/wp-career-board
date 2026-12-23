<?php
/**
 * A job keeps the tags that were typed (1.8.7).
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-job-tag-words.php
 *
 * Tags were matched by slug, so "C++" and "C#" became "C", and a typed number
 * attached the tag with that ID. Creates its own job and tags and deletes them.
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$GLOBALS['wcb_test_pass'] = 0;
$GLOBALS['wcb_test_fail'] = 0;

/**
 * Assert a condition and log the result.
 *
 * @param bool   $condition Test condition.
 * @param string $label     Human-readable test label.
 * @return void
 */
function wcb_assert( bool $condition, string $label ): void {
	if ( $condition ) {
		++$GLOBALS['wcb_test_pass'];
		WP_CLI::log( "  PASS: {$label}" );
	} else {
		++$GLOBALS['wcb_test_fail'];
		WP_CLI::warning( "  FAIL: {$label}" );
	}
}

wp_set_current_user( 1 );
$wcb_s   = 'Qtw' . wp_generate_password( 5, false, false );
$wcb_job = (int) wp_insert_post(
	array(
		'post_type'   => 'wcb_job',
		'post_status' => 'publish',
		'post_title'  => "{$wcb_s} job",
		'post_author' => 1,
	)
);
$wcb_put = static function ( array $tags ) use ( $wcb_job ): array {
	$r = new WP_REST_Request( 'PUT', "/wcb/v1/jobs/{$wcb_job}" );
	$r->set_header( 'content-type', 'application/json' );
	$r->set_body( (string) wp_json_encode( array( 'tags' => $tags ) ) );
	rest_do_request( $r );
	$names = \WCB\Core\Taxonomy::names( get_the_terms( $wcb_job, 'wcb_tag' ) );
	sort( $names );
	return $names;
};

wcb_assert( array( "{$wcb_s} C", "{$wcb_s} C#", "{$wcb_s} C++" ) === $wcb_put( array( "{$wcb_s} C", "{$wcb_s} C++", "{$wcb_s} C#" ) ), 'C, C++ and C# are three tags' );
wcb_assert( array( "{$wcb_s} C#" ) === $wcb_put( array( strtolower( "{$wcb_s} c#" ) ) ), 'letter case does not matter' );
wcb_assert( array( "{$wcb_s} New" ) === $wcb_put( array( "{$wcb_s} New", "{$wcb_s} New", strtolower( "{$wcb_s} New" ) ) ), 'the same new tag typed twice is one tag' );
$wcb_put( array( "{$wcb_s} Node.js" ) );
wcb_assert( array( "{$wcb_s} Node.js" ) === $wcb_put( array( "{$wcb_s} node js" ) ), '"node js" still joins "Node.js"' );
wcb_assert( array( "{$wcb_s} R&D" ) === $wcb_put( array( "{$wcb_s} R&D" ) ) && array( "{$wcb_s} R&D" ) === $wcb_put( array( "{$wcb_s} R&D" ) ), 'a name with & is saved once and found again' );

// The owner's exact tag wins over the one that holds the plain slug.
wp_insert_term( "{$wcb_s} Go", 'wcb_tag' );
$wcb_gopp = wp_insert_term( "{$wcb_s} Go++", 'wcb_tag' );
wcb_assert( array( "{$wcb_s} Go++" ) === $wcb_put( array( "{$wcb_s} Go++" ) ), 'an exact existing tag wins' );
wcb_assert( array( "{$wcb_s} Go++" ) === $wcb_put( array( get_term( $wcb_gopp['term_id'] )->slug ) ), 'a slug read from the API can be sent back' );

// Only the tag with a sign exists, so it holds the plain slug; the plain word is still its own tag.
foreach ( array( 'Zed++', 'F#' ) as $wcb_signed ) {
	$wcb_plain = strtolower( $wcb_s . rtrim( $wcb_signed, '+#' ) );
	wp_insert_term( $wcb_s . $wcb_signed, 'wcb_tag' );
	wcb_assert( array( $wcb_plain ) === $wcb_put( array( $wcb_plain ) ), "a lowercase word does not join {$wcb_signed}, even when it equals its slug" );
}

$wcb_id    = (int) $wcb_gopp['term_id'];
$wcb_had   = get_term_by( 'name', (string) $wcb_id, 'wcb_tag' );
$wcb_named = $wcb_put( array( (string) $wcb_id ) );
wcb_assert( array( (string) $wcb_id ) === $wcb_named, 'a number typed as text is a tag' );
wcb_assert( array( "{$wcb_s} Go++" ) === $wcb_put( array( $wcb_id ) ), 'a number sent as a number is an ID' );

// The edit form: names, and a slug only where a comma would split the name.
$wcb_comma = wp_insert_term( "{$wcb_s} C++, embedded", 'wcb_tag' );
wp_set_object_terms( $wcb_job, array( $wcb_id, (int) $wcb_comma['term_id'] ), 'wcb_tag' );
$_GET['edit'] = (string) $wcb_job;
do_blocks( '<!-- wp:wp-career-board/job-form /-->' );
unset( $_GET['edit'] );
$wcb_box = (string) ( wp_interactivity_state( 'wcb-job-form' )['tags'] ?? '' );
wcb_assert( str_contains( $wcb_box, "{$wcb_s} Go++" ), 'the edit form shows the tag name' );
wcb_assert( array( "{$wcb_s} C++, embedded", "{$wcb_s} Go++" ) === $wcb_put( array_map( 'trim', explode( ',', $wcb_box ) ) ), 'saving the form unchanged keeps the same tags' );

// Suggestions while typing: both forms use the one shared field, and its two rules hold.
foreach ( array( 'job-form', 'job-form-simple' ) as $wcb_form ) {
	wcb_assert( str_contains( (string) file_get_contents( WCB_DIR . "blocks/{$wcb_form}/render.php" ), "'templates/parts/job-tag-field.php'" ), "{$wcb_form}: uses the shared tag field" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local source file.
}
$wcb_tag_js = (string) preg_replace( '/^import .*$/m', '', (string) file_get_contents( WCB_DIR . 'assets/js/modules/wcb-job-tag-field.js' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local source file.
$wcb_tag_js = 'const store=()=>({state:{}});' . $wcb_tag_js . ';console.log(JSON.stringify([splitTags("Go, , re"),splitTags("Go, "),tagsToOffer(["React","GO","Red, blue"],["go"])]));';
$wcb_tag_js = json_decode( (string) shell_exec( 'node --input-type=module -e ' . escapeshellarg( $wcb_tag_js ) . ' 2>/dev/null' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec -- test runner calls node on a repo file.
wcb_assert( array( 'before' => array( 'Go' ), 'word' => 're' ) === ( $wcb_tag_js[0] ?? null ), 'the last word is the one being typed' );
wcb_assert( array( 'before' => array( 'Go' ), 'word' => '' ) === ( $wcb_tag_js[1] ?? null ), 'after a comma nothing is searched' );
wcb_assert( array( 'React' ) === ( $wcb_tag_js[2] ?? null ), 'a typed tag, and a tag with a comma in its name, are not offered' );

wp_delete_post( $wcb_job, true );
foreach ( get_terms( array( 'taxonomy' => 'wcb_tag', 'hide_empty' => false, 'search' => $wcb_s, 'fields' => 'ids' ) ) as $wcb_tid ) {
	wp_delete_term( $wcb_tid, 'wcb_tag' );
}
if ( ! $wcb_had ) {
	$wcb_num = get_term_by( 'name', (string) $wcb_id, 'wcb_tag' );
	if ( $wcb_num ) {
		wp_delete_term( $wcb_num->term_id, 'wcb_tag' );
	}
}

WP_CLI::log( "Pass: {$GLOBALS['wcb_test_pass']}  Fail: {$GLOBALS['wcb_test_fail']}" );
if ( $GLOBALS['wcb_test_fail'] ) {
	WP_CLI::error( 'Job tag tests failed.' );
}
WP_CLI::success( 'Job tag tests passed.' );
