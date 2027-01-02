<?php
/**
 * The Company Profile block on an ordinary page never lists its own company as similar.
 *
 * Run: wp eval-file tests/test-company-profile-similar.php
 *
 * @package WP_Career_Board
 */

$wcb_ids = array();
foreach ( array( 'Own', 'Same industry', 'Other industry' ) as $wcb_i => $wcb_title ) {
	$wcb_ids[] = wp_insert_post(
		array(
			'post_type'   => 'wcb_company',
			'post_status' => 'publish',
			'post_title'  => 'Similar test ' . $wcb_title,
			'meta_input'  => array( '_wcb_industry' => $wcb_i < 2 ? 'retail' : 'design' ),
		)
	);
}

$wcb_html = do_blocks( '<!-- wp:wp-career-board/company-profile {"companyId":' . $wcb_ids[0] . '} /-->' );
preg_match_all( '/similar-companies-card__name">([^<]*)</', $wcb_html, $wcb_names );

foreach ( $wcb_ids as $wcb_id ) {
	wp_delete_post( $wcb_id, true );
}

$wcb_mine = array_values( preg_grep( '/^Similar test/', $wcb_names[1] ) ); // The site may have companies of its own.
if ( array( 'Similar test Same industry' ) !== $wcb_mine ) {
	WP_CLI::error( 'Similar companies: ' . wp_json_encode( $wcb_names[1] ) );
}
WP_CLI::success( 'Only the other company of the same industry is listed.' );
