<?php
/**
 * The company text the API sends is the text the company page shows (1.8.7,
 * card 10630564683). The app printed the stored HTML, tags and all.
 *
 * Run: wp eval-file wp-content/plugins/wp-career-board/tests/test-company-description.php
 *
 * @package WP_Career_Board
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

$pass = 0;
$fail = 0;
$ok   = static function ( bool $c, string $l ) use ( &$pass, &$fail ): void {
	$c ? ++$pass : ++$fail;
	WP_CLI::log( ( $c ? '  PASS: ' : '  FAIL: ' ) . $l );
};
$tag  = 'cd' . strtolower( wp_generate_password( 6, false, false ) );
$id   = (int) wp_insert_post( array( 'post_type' => 'wcb_company', 'post_status' => 'publish', 'post_title' => $tag, 'post_author' => 1 ) );
$get  = static function ( string $text ) use ( $id ): array {
	global $wpdb;
	// Straight to the table: what an import or an older version may have stored.
	$wpdb->update( $wpdb->posts, array( 'post_content' => $text ), array( 'ID' => $id ) );
	clean_post_cache( $id );
	return (array) rest_do_request( new WP_REST_Request( 'GET', "/wcb/v1/employers/{$id}" ) )->get_data();
};
$page = static function () use ( $id ): string {
	$html = render_block( array( 'blockName' => 'wp-career-board/company-profile', 'attrs' => array( 'companyId' => $id ), 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() ) );
	return preg_match( '#<div class="wcb-cp-desc">(.*?)</div>#s', $html, $m ) ? trim( $m[1] ) : '';
};

$cases = array(
	'plain text'       => array( "First line.\n\nSecond line.", '<p>First line.</p>' ),
	'paragraphs'       => array( '<p>A small product studio.</p><p>In Berlin.</p>', '<p>In Berlin.</p>' ),
	'a typed list'     => array( '<p>- design</p><p>- build</p>', '<ul><li>design</li><li>build</li></ul>' ),
	'a script tag'     => array( '<p>Hi</p><script>alert(1)</script>', '<p>Hi</p>' ),
	'an onclick'       => array( '<p onclick="alert(1)">Hi</p>', '<p>Hi</p>' ),
	'an editor block'  => array( "<!-- wp:paragraph -->\n<p>From the editor.</p>\n<!-- /wp:paragraph -->", '<p>From the editor.</p>' ),
	'only a picture'   => array( '<img src="https://example.test/a.png" alt="Office">', 'src="https://example.test/a.png"' ),
);
foreach ( $cases as $name => list( $text, $want ) ) {
	$got = $get( $text );
	$ok( str_contains( $got['description_html'] ?? '', $want ), "{$name}: the API sends it formatted" );
	$ok( '' !== $page() && $page() === trim( $got['description_html'] ?? '' ), "{$name}: the page shows the same" );
	$ok( ! preg_match( '/script|alert|onclick|wp:paragraph/', $got['description_html'] ?? 'script' ), "{$name}: no code left in the text" );
	if ( 'an editor block' === $name ) {
		$ok( ! preg_match( '/<p>\s*<\/p>/', $got['description_html'] ?? '<p></p>' ), "{$name}: no empty paragraphs" );
	}
	$ok( ( $got['description'] ?? '' ) === $text, "{$name}: the stored text stays as it was for the edit form" );
}
foreach ( array( 'empty' => '', 'an empty paragraph' => '<p></p>' ) as $name => $text ) {
	$ok( '' === ( $get( $text )['description_html'] ?? null ), "{$name}: the API sends an empty text" );
	$ok( '' === $page(), "{$name}: the page shows no About box" );
}
$list = (array) rest_do_request( new WP_REST_Request( 'GET', '/wcb/v1/companies' ) )->get_data()['companies'];
$ok( $list && ! array_key_exists( 'description', $list[0] ) && ! array_key_exists( 'description_html', $list[0] ), 'the company list carries no description' );

wp_delete_post( $id, true );
WP_CLI::log( "{$pass} passed, {$fail} failed" );
if ( $fail ) {
	WP_CLI::halt( 1 );
}
