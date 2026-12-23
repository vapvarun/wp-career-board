<?php
/**
 * Block render: wp-career-board/job-listings — server-renders job cards and seeds Interactivity API state.
 *
 * WordPress injects:
 *   $attributes  (array)    Block attributes defined in block.json.
 *   $content     (string)   Inner block content (empty for this block).
 *   $block       (WP_Block) Block instance object.
 *
 * @package WP_Career_Board
 * @since   1.0.0
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

$wcb_setting_per_page = \WCB\Admin\Settings::int( 'jobs_per_page', 12 );
$wcb_per_page         = ! empty( $attributes['perPage'] ) ? (int) $attributes['perPage'] : $wcb_setting_per_page;
$wcb_raw_layout       = (string) ( $attributes['layout'] ?? 'grid' );
$wcb_layout           = in_array( $wcb_raw_layout, array( 'grid', 'list' ), true ) ? $wcb_raw_layout : 'grid';
$wcb_raw_columns      = (int) ( $attributes['columns'] ?? 3 );
$wcb_columns          = in_array( $wcb_raw_columns, array( 3, 4 ), true ) ? $wcb_raw_columns : 3;
$wcb_show_filters     = ( $attributes['showFilters'] ?? true ) ? true : false;

$wcb_author_id_attr = (int) ( $attributes['authorId'] ?? 0 );
$wcb_saved_by_attr  = (int) ( $attributes['savedBy'] ?? 0 );
$wcb_board_id_attr  = (int) ( $attributes['boardId'] ?? 0 );

// Parse metaFilter "key:value" attribute. Format kept as a single string so the
// shortcode wrapper can pass it without quoting nightmares; meta_key is
// validated against the allowlist in the REST endpoint at runtime.
$wcb_meta_filter_attr = (string) ( $attributes['metaFilter'] ?? '' );
$wcb_meta_filter_key  = '';
$wcb_meta_filter_val  = '';
if ( '' !== $wcb_meta_filter_attr && false !== strpos( $wcb_meta_filter_attr, ':' ) ) {
	[ $wcb_meta_filter_key, $wcb_meta_filter_val ] = array_map( 'trim', explode( ':', $wcb_meta_filter_attr, 2 ) );
}

// Site-owner filter-sidebar customization (block attributes): order + visibility.
// Keys must match the buffered groups rendered in the filter panel below.
$wcb_default_filter_order = apply_filters( 'wcb_default_filter_order', array( 'type', 'experience', 'category', 'tags', 'location', 'board', 'salary' ) );
$wcb_saved_filter_order   = array_values( array_intersect( (array) ( $attributes['filterOrder'] ?? array() ), $wcb_default_filter_order ) );
// Saved order first, then any default key the saved order is missing, so a new
// filter shipped in a later version always appears even on older saved blocks.
$wcb_filter_order   = array_merge( $wcb_saved_filter_order, array_values( array_diff( $wcb_default_filter_order, $wcb_saved_filter_order ) ) );
$wcb_hidden_filters = array_values( array_intersect( (array) ( $attributes['hiddenFilters'] ?? array() ), $wcb_default_filter_order ) );
$wcb_filter_order   = array_values( array_diff( $wcb_filter_order, $wcb_hidden_filters ) );

$wcb_query_args = array(
	'post_type'   => 'wcb_job',
	'post_status' => 'publish',
	'numberposts' => $wcb_per_page,
	'orderby'     => 'date',
	'order'       => 'DESC',
);
if ( $wcb_author_id_attr > 0 ) {
	$wcb_query_args['author'] = $wcb_author_id_attr;
} elseif ( $wcb_saved_by_attr > 0 ) {
	$wcb_bookmark_ids = array_map( 'intval', (array) get_user_meta( $wcb_saved_by_attr, '_wcb_bookmark', false ) );
	// Cap the bookmark IN-clause + numberposts so a power user with 1k+
	// saved jobs can't blow the request memory budget on first paint. The
	// view.js layer paginates beyond this via the REST endpoint, which
	// streams the rest in pages of `perPage`.
	$wcb_bookmark_ids              = array_slice( $wcb_bookmark_ids, 0, max( $wcb_per_page, 200 ) );
	$wcb_query_args['post__in']    = ! empty( $wcb_bookmark_ids ) ? $wcb_bookmark_ids : array( 0 );
	$wcb_query_args['numberposts'] = $wcb_per_page;
}

// Apply boardId + metaFilter to first-paint server query so the initial
// render is already scoped (avoids a flash of unfiltered jobs before JS
// re-fetches with the same filters).
if ( $wcb_board_id_attr > 0 ) {
	$wcb_query_args['meta_query'][] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		'key'   => '_wcb_board_id',
		'value' => $wcb_board_id_attr,
	);
}
if ( '' !== $wcb_meta_filter_key && '' !== $wcb_meta_filter_val ) {
	/**
	 * Allowlist of meta keys that metaFilter may query.
	 *
	 * Any `_wcb_*` prefixed key is allowed by default — the plugin owns
	 * that namespace, so admins can drop the block in the editor and use
	 * any of our job meta as a filter without writing PHP. Custom or
	 * non-WCB meta still requires opting in via this filter to keep
	 * arbitrary-meta probes blocked. See docs/HOOKS.md.
	 *
	 * @since 1.0.0
	 * @param array<int,string> $keys Allowlisted meta keys.
	 */
	$wcb_meta_filter_allowed = (array) apply_filters( 'wcb_jobs_allowed_meta_filters', array() );
	$wcb_is_wcb_meta_key     = str_starts_with( $wcb_meta_filter_key, '_wcb_' );
	if ( $wcb_is_wcb_meta_key || in_array( $wcb_meta_filter_key, $wcb_meta_filter_allowed, true ) ) {
		$wcb_query_args['meta_query'][] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			'key'   => $wcb_meta_filter_key,
			'value' => $wcb_meta_filter_val,
		);
	} elseif ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
		_doing_it_wrong(
			'wcb_job_listings',
			sprintf(
				/* translators: %s: meta key the integrator tried to filter on. */
				esc_html__( 'metaFilter key "%s" is not in the WCB namespace (_wcb_*) and is not in the allowlist. Register it via add_filter( \'wcb_jobs_allowed_meta_filters\', $callback ) to enable filtering on custom meta keys.', 'wp-career-board' ),
				esc_html( $wcb_meta_filter_key )
			),
			'1.1.0'
		);
	}
}

// Filters, keyword and sort from the URL (hero search, job-filters block,
// shared links) go through the same search as the REST pages Load More
// fetches, so the first paint already shows the filtered results. Dashboard
// lists (author, saved) are scoped by the block and ignore the URL.
$wcb_url_params = ( 0 === $wcb_author_id_attr && 0 === $wcb_saved_by_attr ) ? \WCB\Modules\Jobs\JobSearch::from_url() : array();
// A block fixed to one board (boardId) keeps that scope; a ?board= link cannot override it.
if ( $wcb_board_id_attr > 0 ) {
	unset( $wcb_url_params['board'] );
}
$wcb_query_args = \WCB\Modules\Jobs\JobSearch::query_args( $wcb_url_params, $wcb_query_args );
unset( $wcb_query_args['numberposts'] );
$wcb_query_args['posts_per_page'] = $wcb_per_page;
$wcb_query_args['no_found_rows']  = false;
// ?paged=N renders that page on the server, so Load More can be a real link
// that works without JavaScript and lets crawlers reach every job.
$wcb_paged               = 0 === $wcb_author_id_attr && 0 === $wcb_saved_by_attr ? max( 1, absint( get_query_var( 'paged' ) ), absint( get_query_var( 'page' ) ) ) : 1;
$wcb_query_args['paged'] = $wcb_paged;
$wcb_query               = \WCB\Modules\Jobs\JobSearch::run( (array) apply_filters( 'wcb_job_listings_query_args', $wcb_query_args ) );
$wcb_jobs_raw            = $wcb_query->posts;

if ( $wcb_jobs_raw ) {
	$wcb_job_ids = wp_list_pluck( $wcb_jobs_raw, 'ID' );
	if ( function_exists( 'update_postmeta_cache' ) ) {
		update_postmeta_cache( $wcb_job_ids );
	}
	if ( function_exists( 'update_object_term_cache' ) ) {
		update_object_term_cache( $wcb_job_ids, 'wcb_job' );
	}
}

$wcb_current_user_id = get_current_user_id();
$wcb_bookmarks       = $wcb_current_user_id
	? array_map( 'intval', (array) get_user_meta( $wcb_current_user_id, '_wcb_bookmark', false ) )
	: array();

/**
 * Format salary as a human-readable label.
 *
 * @param string $wcb_min      Minimum salary.
 * @param string $wcb_max      Maximum salary.
 * @param string $wcb_currency Currency code (default USD).
 * @return string
 */
// Delegates to WCB\Core\SalaryFormat, the single canonical formatter (1.5.1).
// Kept as a closure so the ~6 call sites below need no change. The previous
// inline body duplicated api/endpoints/class-jobs-endpoint.php::format_salary()
// and blocks/job-listings/view.js::wcbFormatSalaryShort(); all three had
// diverged and none ran amounts through number_format_i18n().
$wcb_format_salary = static function ( string $wcb_min, string $wcb_max, string $wcb_currency = 'USD', string $wcb_type = 'yearly' ): string {
	return \WCB\Core\SalaryFormat::format( $wcb_min, $wcb_max, $wcb_currency, $wcb_type );
};

$wcb_trust_badges = array(
	'verified' => array( 'label' => __( 'Verified', 'wp-career-board' ) ),
	'trusted'  => array( 'label' => __( 'Trusted', 'wp-career-board' ) ),
	'premium'  => array( 'label' => __( 'Premium', 'wp-career-board' ) ),
);

$wcb_jobs_state    = array();
$wcb_site_currency = \WCB\Modules\Jobs\JobsMeta::default_currency();

// One query for the page's company logos, not a few per card.
\WCB\Core\CompanyMetaShape::prime_for_jobs( $wcb_jobs_raw );

foreach ( $wcb_jobs_raw as $wcb_job_post ) {
	$wcb_location_terms   = \WCB\Core\Locations::place_names( get_the_terms( $wcb_job_post->ID, 'wcb_location' ) );
	$wcb_type_terms       = \WCB\Core\Taxonomy::names( get_the_terms( $wcb_job_post->ID, 'wcb_job_type' ) );
	$wcb_exp_terms        = \WCB\Core\Taxonomy::names( get_the_terms( $wcb_job_post->ID, 'wcb_experience' ) );
	$wcb_cat_terms        = \WCB\Core\Taxonomy::names( get_the_terms( $wcb_job_post->ID, 'wcb_category' ) );
	$wcb_salary_min       = (string) get_post_meta( $wcb_job_post->ID, '_wcb_salary_min', true );
	$wcb_salary_max       = (string) get_post_meta( $wcb_job_post->ID, '_wcb_salary_max', true );
	$wcb_salary_currency  = (string) get_post_meta( $wcb_job_post->ID, '_wcb_salary_currency', true );
	$wcb_salary_type_raw  = (string) get_post_meta( $wcb_job_post->ID, '_wcb_salary_type', true );
	$wcb_salary_type      = in_array( $wcb_salary_type_raw, array( 'yearly', 'monthly', 'hourly' ), true ) ? $wcb_salary_type_raw : 'yearly';
	$wcb_company_name_val = \WCB\Core\Text::title( \WCB\Core\CompanyMetaShape::name_for_job( $wcb_job_post ) );
	$wcb_author_id        = (int) $wcb_job_post->post_author;
	// Prefer the job's own link — the author's user meta shows the poster's
	// company, which is the wrong badge when an admin posts on an employer's
	// behalf, and is empty for employers whose reciprocal meta was never written.
	// Read-only on purpose: this runs once per card, so no self-healing write here.
	$wcb_company_post_id = \WCB\Core\CompanyMetaShape::for_job( $wcb_job_post );
	$wcb_trust      = $wcb_company_post_id ? sanitize_key( (string) get_post_meta( $wcb_company_post_id, '_wcb_trust_level', true ) ) : '';
	$wcb_trust_info = $wcb_trust_badges[ $wcb_trust ] ?? null;

	$wcb_job_card = array(
		'id'              => $wcb_job_post->ID,
		'title'           => \WCB\Core\Text::title( $wcb_job_post->post_title ),
		'permalink'       => get_permalink( $wcb_job_post->ID ),
		'company'         => $wcb_company_name_val,
		'initials'        => \WCB\Core\CompanyMetaShape::initials( $wcb_company_name_val, $wcb_job_post->post_title ),
		'company_logo'    => \WCB\Core\CompanyMetaShape::logo_url( $wcb_company_post_id ),
		'trust'           => $wcb_trust,
		'trust_label'     => $wcb_trust_info['label'] ?? '',
		'verified'        => null !== $wcb_trust_info,
		'location'        => implode( ', ', $wcb_location_terms ),
		'type'            => implode( ', ', $wcb_type_terms ),
		'experience'      => implode( ', ', $wcb_exp_terms ),
		'category'        => implode( ', ', $wcb_cat_terms ),
		'remote'          => '1' === get_post_meta( $wcb_job_post->ID, '_wcb_remote', true ),
		'featured'        => '1' === get_post_meta( $wcb_job_post->ID, '_wcb_featured', true ),
		'board_id'        => (int) get_post_meta( $wcb_job_post->ID, '_wcb_board_id', true ),
		'board_name'      => '',
		'salary_min'      => $wcb_salary_min,
		'salary_max'      => $wcb_salary_max,
		// Mirrors REST: the job's currency, or the site's when it has none.
		'salary_currency' => $wcb_salary_currency ? strtoupper( $wcb_salary_currency ) : $wcb_site_currency,
		'salary_label'    => $wcb_format_salary( $wcb_salary_min, $wcb_salary_max, $wcb_salary_currency ? $wcb_salary_currency : $wcb_site_currency, $wcb_salary_type ),
		// `deadline` is the UTC instant in the REST form /wcb/v1/jobs sends
		// (fetchJobs() replaces this state with the REST payload); the card binds
		// the localised `deadline_label`. Seeding both keeps the SSR first paint
		// identical to the post-hydration REST payload so the date never flips to
		// a bare ISO string after fetch.
		'deadline'        => \WCB\Core\Time::rest_datetime( \WCB\Core\JobDeadline::get( $wcb_job_post->ID ) ),
		'deadline_label'  => \WCB\Core\JobDeadline::label( $wcb_job_post->ID ),
		// Mirrors the REST field of the same name so the closed badge survives
		// hydration instead of vanishing when fetchJobs() swaps in the payload.
		'deadline_passed' => \WCB\Core\JobDeadline::has_passed( $wcb_job_post->ID ),
		'days_ago'        => sprintf(
			/* translators: %s: human-readable time difference, e.g. "3 days". */
			__( '%s ago', 'wp-career-board' ),
			human_time_diff( (int) get_post_time( 'U', true, $wcb_job_post ), time() )
		),
		'is_bookmarked'   => in_array( $wcb_job_post->ID, $wcb_bookmarks, true ),
		'excerpt'         => \WCB\Core\Text::excerpt( $wcb_job_post->post_content, 25, '…' ),
	);

	/**
	 * Filter job card data before it's passed to the Interactivity API state.
	 *
	 * Pro uses this to inject board_name.
	 *
	 * @since 1.0.0
	 * @param array<string,mixed> $data Job card data array.
	 * @param \WP_Post            $post Job post object.
	 */
	$wcb_jobs_state[] = (array) apply_filters( 'wcb_job_listing_data', $wcb_job_card, $wcb_job_post );
}

// Under a salary filter or the salary sort, jobs paid in other currencies
// follow the site-currency ones (JobSearch::clauses()); a note opens that
// group. view.js marks the same card after every fetch.
$wcb_salary_on      = ! empty( $wcb_url_params['salary_min'] ) || ! empty( $wcb_url_params['salary_max'] );
$wcb_by_pay         = $wcb_salary_on || 'salary' === ( $wcb_url_params['sort'] ?? '' );
$wcb_break_filtered = sprintf(
	/* translators: %s: the site's currency code, e.g. USD. Note above the jobs paid in other currencies when a salary range is set. */
	__( 'Paid in other currencies. Your salary range is in %s, so it does not apply to these jobs.', 'wp-career-board' ),
	$wcb_site_currency
);
$wcb_break_sorted = sprintf(
	/* translators: %s: the site's currency code, e.g. USD. Note above the jobs paid in other currencies under the "Highest salary" sort. */
	__( 'Paid in other currencies. These follow the %s jobs, highest first within each currency.', 'wp-career-board' ),
	$wcb_site_currency
);
$wcb_prev_out = false;
foreach ( $wcb_jobs_state as $wcb_i => $wcb_card ) {
	$wcb_out                                    = $wcb_by_pay && $wcb_site_currency !== ( $wcb_card['salary_currency'] ?? '' );
	$wcb_jobs_state[ $wcb_i ]['currency_break'] = $wcb_out && ! $wcb_prev_out;
	$wcb_prev_out                               = $wcb_out;
}


$wcb_term_opts = static function ( string $taxonomy ): array {
	$options = \WCB\Core\Taxonomy::options( $taxonomy );
	$slug_of = wp_list_pluck( $options, 'slug', 'id' );
	return array_map(
		static fn( object $t ): array => array(
			'slug'        => $t->slug,
			'name'        => $t->name,
			'depth'       => $t->depth,
			'parent_name' => $t->parent_name,
			// Parent slug: ticking a parent category ticks its children (view.js).
			'parent'      => (string) ( $slug_of[ $t->parent ] ?? '' ),
		),
		$options
	);
};
// 'remote' is a work mode, shown by the Remote toggle, not a job type.
$wcb_type_opts = array_values( array_filter( $wcb_term_opts( 'wcb_job_type' ), static fn( array $o ): bool => 'remote' !== $o['slug'] ) );
$wcb_exp_opts  = $wcb_term_opts( 'wcb_experience' );
$wcb_cat_opts  = $wcb_term_opts( 'wcb_category' );
$wcb_tag_opts  = $wcb_term_opts( 'wcb_tag' );
// Location terms are seeded so the removable filter pills can resolve the
// external job-filters block's wcb_location slug to its human name. The
// job-listings sidebar itself only exposes a "Remote only" toggle (no location
// dropdown), but the shared job-filters block forwards a wcb_location slug via
// the wcb:search event, and without this map the pill would show a bare slug.
$wcb_loc_opts = $wcb_term_opts( 'wcb_location' );

$wcb_board_opts = (array) apply_filters( 'wcb_job_listings_board_options', array() );

// Long groups show 5 terms (plus any ticked) and a Show more toggle,
// so the sticky rail stays short; the CSS hides the rest. A group of 6
// stays whole: "Show 1 more" would cost as much space as the term.
$wcb_more_toggle = static function ( int $wcb_count ): string {
	if ( $wcb_count <= 6 ) {
		return '';
	}
	return sprintf(
		'<button type="button" class="wcb-filter-panel__more" aria-expanded="false" data-wp-bind--aria-expanded="context.expanded" data-wp-on--click="actions.toggleFilterGroup"><span data-wp-bind--hidden="context.expanded">%1$s</span><span hidden data-wp-bind--hidden="!context.expanded">%2$s</span></button>',
		/* translators: %d: number of hidden filter options. */
		esc_html( sprintf( _n( 'Show %d more', 'Show %d more', $wcb_count - 5, 'wp-career-board' ), $wcb_count - 5 ) ),
		esc_html__( 'Show less', 'wp-career-board' )
	);
};
$wcb_group_attrs = static function ( int $wcb_count ): string {
	if ( $wcb_count <= 6 ) {
		return ' class="wcb-filter-panel__group"';
	}
	return ' class="wcb-filter-panel__group wcb-filter-panel__group--long" data-wp-context=\'{"expanded":false}\' data-wp-class--is-expanded="context.expanded"';
};

if ( $wcb_saved_by_attr > 0 ) {
	// Count only valid published wcb_job posts the user has bookmarked.
	// Counting raw usermeta rows over-reports because stale bookmark IDs
	// (deleted / unpublished / wrong post type) still live in the table
	// and would falsely keep the Load More button visible after the last
	// real bookmark renders. Mirrors the post__in scope used by the
	// SSR query so totals stay consistent with what gets painted.
	$wcb_all_bookmark_ids = array_map( 'intval', (array) get_user_meta( $wcb_saved_by_attr, '_wcb_bookmark', false ) );
	if ( empty( $wcb_all_bookmark_ids ) ) {
		$wcb_total_count = 0;
	} else {
		$wcb_count_query = new \WP_Query(
			array(
				'post_type'      => 'wcb_job',
				'post_status'    => 'publish',
				'post__in'       => $wcb_all_bookmark_ids,
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => false,
			)
		);
		$wcb_total_count = (int) $wcb_count_query->found_posts;
	}
} else {
	// The listing query's own total, so it always matches what is shown.
	$wcb_total_count = (int) $wcb_query->found_posts;
}

/*
 * Results-count label, fully resolved server-side.
 *
 * _n() picks the correct plural form for ANY locale (Polish needs different
 * forms at 2 / 5 / 22, Russian at 1 / 2 / 5, Arabic has six). An earlier pass
 * seeded two frozen forms — _n( …, 1, … ) and _n( …, 2, … ) — and chose between
 * them in view.js with `count === 1`, which is only correct in two-form
 * languages. It also counted state.jobs.length (the rows painted so far, which
 * grows on Load more) instead of the matches FOUND.
 *
 * The value below is the found total. view.js replaces it with the REST
 * response's additive `results_label` field — likewise _n()-resolved on the
 * server — after every filter / search / sort / load-more round trip. No plural
 * resolution ever happens in JS.
 */
$wcb_results_label = sprintf(
	/* translators: %s: number of jobs found, already localised. */
	_n( '%s job found', '%s jobs found', $wcb_total_count, 'wp-career-board' ),
	number_format_i18n( $wcb_total_count )
);

/*
 * Money-format strings for the salary sliders, whose value changes without a
 * server round trip and therefore MUST be formatted client-side. Everything
 * else (each card's `salary_label`) is pre-formatted by the same PHP helper, so
 * the two surfaces cannot drift.
 */
$wcb_salary_js_strings = \WCB\Core\SalaryFormat::js_strings();

// URL filters seed the same per-slug keys the sidebar checkboxes read, so a
// shared link shows ticked boxes, matching pills and one filter per value.
$wcb_chip_filters = array();
foreach ( array(
	'type'       => 'type_',
	'experience' => 'exp_',
	'category'   => 'cat_',
	'tag'        => 'tag_',
) as $wcb_param => $wcb_prefix ) {
	foreach ( array_filter( explode( ',', (string) ( $wcb_url_params[ $wcb_param ] ?? '' ) ) ) as $wcb_slug ) {
		$wcb_chip_filters[ $wcb_prefix . $wcb_slug ] = $wcb_slug;
	}
}
// ?board= (or ?board_id=) is one board: the same board_<id> key its sidebar checkbox sets.
$wcb_url_board = absint( $wcb_url_params['board'] ?? 0 );
if ( $wcb_url_board > 0 ) {
	$wcb_chip_filters[ 'board_' . $wcb_url_board ] = (string) $wcb_url_board;
}

$wcb_state = array(
	'jobs'              => $wcb_jobs_state,
	'page'              => $wcb_paged,
	'perPage'           => $wcb_per_page,
	'layout'            => $wcb_layout,
	'loading'           => false,
	// Render Load More only when there are actually more rows beyond what we
	// just rendered. The previous heuristic (count >= per_page) showed the
	// button even when the first batch was the only batch (count == total).
	// Saved tab participates in Load More now that it paginates instead
	// of returning every bookmark in one shot.
	'hasMore'           => ( $wcb_paged - 1 ) * $wcb_per_page + count( $wcb_jobs_raw ) < $wcb_total_count,
	'apiBase'           => untrailingslashit( (string) apply_filters( 'wcb_job_listings_api_base', rest_url( 'wcb/v1/jobs' ) ) ),
	'nonce'             => wp_create_nonce( 'wp_rest' ),
	'totalCount'        => $wcb_total_count,
	'resultsLabel'      => $wcb_results_label,
	// Site locale as a BCP-47 tag. Root-level sibling of `i18n` (not inside it):
	// it is not a translatable string, it is the argument view.js hands to
	// Intl.NumberFormat so digit grouping follows the SITE locale rather than
	// whatever locale the visitor's browser happens to run in.
	'locale'            => \WCB\Core\SalaryFormat::locale(),
	'searchQuery'       => (string) ( $wcb_url_params['search'] ?? '' ),
	// User-controlled filters (type chips, exp chips, remote, salary,
	// external filter block keys). Removable pills + "Clear all" only
	// touch this map - never the shortcode-baked scope.
	// Seeded from the URL, under the keys the filter blocks use, so the
	// pills show and every later fetch keeps them.
	'activeFilters'     => (object) array_filter(
		$wcb_chip_filters + array(
			'wcb_location' => (string) ( $wcb_url_params['location'] ?? '' ),
			'remote'       => ! empty( $wcb_url_params['remote'] ) ? '1' : '',
			'salary_min'   => (string) ( $wcb_url_params['salary_min'] ?? '' ),
			'salary_max'   => (string) ( $wcb_url_params['salary_max'] ?? '' ),
		) + array_filter(
			$wcb_url_params,
			static fn ( $value, $key ): bool => str_starts_with( (string) $key, 'meta_' ) && '' !== (string) $value,
			ARRAY_FILTER_USE_BOTH
		)
	),
	// Immutable shortcode/block scope (boardId + metaFilter). Merged into
	// every REST fetch and into "is active" UI signals, but never
	// surfaced as a removable chip and never wiped by "Clear all". Keeps
	// the integrator's baked-in scope (e.g. [wcb_job_listings
	// metaFilter="department:engineering"]) intact across user
	// interactions and Load more.
	'baseFilters'       => (object) array_filter(
		array(
			'board_' . $wcb_board_id_attr  => $wcb_board_id_attr > 0 ? (string) $wcb_board_id_attr : '',
			'meta_' . $wcb_meta_filter_key => ( '' !== $wcb_meta_filter_key && '' !== $wcb_meta_filter_val ) ? $wcb_meta_filter_val : '',
		)
	),
	// '' = the server's default (best match for a keyword, else Settings).
	'sortBy'            => in_array( $wcb_url_params['sort'] ?? '', \WCB\Modules\Jobs\JobSearch::SORTS, true ) ? (string) $wcb_url_params['sort'] : '',
	'alertSaved'        => false,
	'alertEmailOpen'    => false,
	'alertSaving'       => false,
	'alertNeedsConfirm' => false,
	'alertError'        => '',
	'authorId'          => $wcb_author_id_attr,
	'savedBy'           => $wcb_saved_by_attr,
	'boardId'           => $wcb_board_id_attr,
	'metaFilter'        => $wcb_meta_filter_attr,
	'salaryMin'         => 0,
	'salaryMax'         => 0,
	'defaultCurrency'   => $wcb_site_currency,
	// view.js's get currencyBreakNote() takes over on hydration.
	'currencyBreakNote' => $wcb_salary_on ? $wcb_break_filtered : $wcb_break_sorted,
	// Symbol used for the salary-filter chip + slider tooltips. Salary
	// filtering is currency-agnostic (compares raw min/max numbers across
	// jobs of any currency), so we surface the SITE default currency's
	// symbol to label the slider — site owners on INR/EUR sites should
	// see ₹ or € on the filter, not the hardcoded $ the JS used to emit.
	'currencySymbol'    => (string) ( \WCB\Admin\AdminSettings::get_currency_catalog()[ $wcb_site_currency ]['symbol'] ?? '$' ),
	'filterOptions'     => array(
		'types'       => $wcb_type_opts,
		'experiences' => $wcb_exp_opts,
		'categories'  => $wcb_cat_opts,
		'tags'        => $wcb_tag_opts,
		'locations'   => $wcb_loc_opts,
		'boards'      => $wcb_board_opts,
	),
	// Seeded strings for view.js. view.js is registered as a script module and
	// script modules cannot load JED translation files
	// (wp_set_script_module_translations() is WP 7.0+; this plugin's floor is
	// 6.9), so every string the client renders MUST be translated here and
	// handed over as state. Read in view.js exclusively via
	// t( 'key', 'English fallback' ). Keys seeded here and keys read there are
	// a bijection: a key read but not seeded silently renders English forever,
	// a key seeded but not read is dead weight in the POT file.
	'i18n'              => array_merge(
		// Canonical money-format strings, shared verbatim with the PHP
		// formatter so the sliders and each card's `salary_label` cannot
		// drift. Only the keys view.js reads are seeded — the pay-period
		// suffixes (/yr, /mo, /hr) are omitted because the sliders label a
		// currency-agnostic filter range, not one job's pay period.
		array_intersect_key(
			$wcb_salary_js_strings,
			array_flip(
				array( 'moneyFormat', 'salaryThousand', 'salaryMillion', 'salaryOpenMin', 'salaryUpTo' )
			)
		),
		array(
			'bookmarkRemove'        => __( 'Saved', 'wp-career-board' ),
			'bookmarkAdd'           => __( 'Save job', 'wp-career-board' ),
			'currencyBreakFiltered' => $wcb_break_filtered,
			'currencyBreakSorted'   => $wcb_break_sorted,
			'anyLabel'              => __( 'Any', 'wp-career-board' ),
			// Label for the removable "Remote only" pill. The pill used to
			// print the raw filter value, so every locale saw a bare "1".
			'remoteLabel'           => __( 'Remote only', 'wp-career-board' ),
			/* translators: %s: the filter's label, e.g. "Full-time". */
			'removeFilter'          => __( 'Remove filter: %s', 'wp-career-board' ),
			/* translators: %s: the search keyword, shown as a removable pill. */
			'keywordChip'           => __( '"%s"', 'wp-career-board' ),
			'alertNetworkError'     => __( 'Connection error. Please check your network and try again.', 'wp-career-board' ),
		)
	),
);

wp_interactivity_state( 'wcb-job-listings', $wcb_state );
?>
<div
	<?php echo get_block_wrapper_attributes( array( 'class' => 'wcb-job-listings' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
	data-wp-interactive="wcb-job-listings"
	data-wp-init="callbacks.init"
>
	<?php
	if ( $attributes['showHeading'] ?? false ) {
		echo \WCB\Core\ArchiveHeading::render( 'wcb_job', 'jobs_archive_page' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside the helper.
	}
	?>
	<?php
	// Results toolbar (count, sort, layout) and active-filter pills.
	$wcb_jl_list_ui = ( 0 === $wcb_author_id_attr && 0 === $wcb_saved_by_attr && $wcb_show_filters );
	// One set of filters per page: a job-filters block on the page replaces
	// the listing's own sidebar, as a job-search block replaces its search box.
	$wcb_jl_has_filter_ui = $wcb_jl_list_ui && ! has_block( 'wp-career-board/job-filters' );
	?>
	<?php if ( $wcb_jl_list_ui ) : ?>

		<?php
		$wcb_toolbar = array(
			'show_search'         => ! has_block( 'wp-career-board/job-search' ),
			'search_id'           => 'wcb-job-search',
			'search_sr_label'     => __( 'Search jobs', 'wp-career-board' ),
			'search_placeholder'  => __( 'Search jobs…', 'wp-career-board' ),
			'sort_aria_label'     => __( 'Sort jobs', 'wp-career-board' ),
			'sort_options'        => array(
				// Best match when searching, else the owner's default order.
				''        => __( 'Recommended', 'wp-career-board' ),
				'newest'  => __( 'Newest first', 'wp-career-board' ),
				'closing' => __( 'Closing soonest', 'wp-career-board' ),
				'salary'  => __( 'Highest salary', 'wp-career-board' ),
				'oldest'  => __( 'Oldest first', 'wp-career-board' ),
			),
			// Same _n()-resolved label the Interactivity state carries, so the
			// results line reads correctly before hydration replaces it via
			// data-wp-text="state.resultsLabel".
			'results_ssr_html'    => esc_html( $wcb_results_label ),
			'inject_slot_key'     => 'alerts_subscribe',
			'switcher_aria_label' => __( 'View layout', 'wp-career-board' ),
			'switcher_list_label' => __( 'List view', 'wp-career-board' ),
			'switcher_grid_label' => __( 'Grid view', 'wp-career-board' ),
		);
		require WCB_DIR . 'templates/parts/archive-toolbar.php';
		?>

		<?php
		/*
		── 2-col layout: filter sidebar + result cards. Mirrors
			/companies/ and /find-candidates/ so the three archives share one
			shape. The existing chip actions (toggleTypeChip, toggleExpChip,
			toggleRemote, toggleBoardChip) stay as-is — we just stack the
			chips vertically inside .wcb-filter-panel__group sections. */
		?>
		<?php if ( $wcb_jl_has_filter_ui ) : ?>
	<div class="wcb-archive-layout">

		<aside class="wcb-filter-panel" aria-label="<?php esc_attr_e( 'Filter jobs', 'wp-career-board' ); ?>">
			<input type="checkbox" id="wcb-jobs-filters-toggle" class="wcb-filter-panel__toggle-input" aria-expanded="false" data-wp-context='{"filtersOpen":false}' data-wp-bind--aria-expanded="context.filtersOpen" data-wp-on--change="actions.toggleFilterPanel" />
			<div class="wcb-filter-panel__header">
				<h2 class="wcb-filter-panel__heading">
					<label for="wcb-jobs-filters-toggle" class="wcb-filter-panel__toggle">
						<?php esc_html_e( 'Filters', 'wp-career-board' ); ?>
						<?php echo \WCB\Core\Icon::svg( 'chevron-down' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped inside helper. ?>
					</label>
				</h2>
				<button type="button" class="wcb-filter-panel__clear" data-wp-on--click="actions.clearFilters" data-wp-class--wcb-hidden="state.noActiveFilters"><?php esc_html_e( 'Clear all', 'wp-career-board' ); ?></button>
			</div>

			<?php do_action( 'wcb_job_listings_filters_top' ); ?>
			<?php
			/*
			 * Each filter renders into a keyed buffer so the block can print them in
			 * the site-owner order ($wcb_filter_order) and skip hidden ones. Empty
			 * buffers (a taxonomy with no terms) are skipped. Markup in each buffer
			 * is already escaped where it is built.
			 */
			$wcb_filter_groups = array();
			ob_start();
			?>
			<?php if ( $wcb_type_opts ) : ?>
			<div<?php echo $wcb_group_attrs( count( $wcb_type_opts ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static attribute string. ?>>
				<span class="wcb-filter-panel__group-title"><?php esc_html_e( 'Job type', 'wp-career-board' ); ?></span>
				<ul class="wcb-filter-panel__list">
					<?php foreach ( $wcb_type_opts as $wcb_opt ) : ?>
					<li>
						<label class="wcb-filter-panel__option" data-wp-context="<?php echo esc_attr( wp_json_encode( array( 'typeSlug' => $wcb_opt['slug'] ) ) ); ?>">
							<input type="checkbox" data-wp-on--change="actions.toggleTypeChip" data-wp-bind--checked="state.isTypeActive" />
							<span><?php echo esc_html( $wcb_opt['name'] ); ?></span>
						</label>
					</li>
					<?php endforeach; ?>
				</ul>
				<?php echo $wcb_more_toggle( count( $wcb_type_opts ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the closure. ?>
			</div>
			<?php endif; ?>
			<?php
			$wcb_filter_groups['type'] = ob_get_clean();
			ob_start();
			?>

			<?php if ( $wcb_exp_opts ) : ?>
			<div<?php echo $wcb_group_attrs( count( $wcb_exp_opts ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static attribute string. ?>>
				<span class="wcb-filter-panel__group-title"><?php esc_html_e( 'Experience', 'wp-career-board' ); ?></span>
				<ul class="wcb-filter-panel__list">
					<?php foreach ( $wcb_exp_opts as $wcb_opt ) : ?>
					<li>
						<label class="wcb-filter-panel__option" data-wp-context="<?php echo esc_attr( wp_json_encode( array( 'expSlug' => $wcb_opt['slug'] ) ) ); ?>">
							<input type="checkbox" data-wp-on--change="actions.toggleExpChip" data-wp-bind--checked="state.isExpActive" />
							<span><?php echo esc_html( $wcb_opt['name'] ); ?></span>
						</label>
					</li>
					<?php endforeach; ?>
				</ul>
				<?php echo $wcb_more_toggle( count( $wcb_exp_opts ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the closure. ?>
			</div>
			<?php endif; ?>
			<?php
			$wcb_filter_groups['experience'] = ob_get_clean();
			ob_start();
			?>

			<?php if ( $wcb_cat_opts ) : ?>
			<div<?php echo $wcb_group_attrs( count( $wcb_cat_opts ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static attribute string. ?>>
				<span class="wcb-filter-panel__group-title"><?php esc_html_e( 'Category', 'wp-career-board' ); ?></span>
				<?php if ( count( $wcb_cat_opts ) > 12 ) : ?>
				<input type="search" class="wcb-filter-panel__search" aria-label="<?php esc_attr_e( 'Search categories', 'wp-career-board' ); ?>" placeholder="<?php esc_attr_e( 'Search categories', 'wp-career-board' ); ?>" data-wp-on--input="actions.searchFilterList" />
				<?php endif; ?>
				<ul class="wcb-filter-panel__list">
					<?php foreach ( $wcb_cat_opts as $wcb_opt ) : ?>
					<li data-depth="<?php echo esc_attr( (string) min( 3, $wcb_opt['depth'] ) ); ?>">
						<label class="wcb-filter-panel__option" data-wp-context="<?php echo esc_attr( wp_json_encode( array( 'catSlug' => $wcb_opt['slug'] ) ) ); ?>">
							<input type="checkbox" data-wp-on--change="actions.toggleCatChip" data-wp-bind--checked="state.isCatActive" data-wp-bind--indeterminate="state.isCatMixed" />
							<span><?php echo esc_html( $wcb_opt['name'] ); ?></span>
							<?php echo \WCB\Core\Taxonomy::parent_note( $wcb_opt['parent_name'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the helper. ?>
						</label>
					</li>
					<?php endforeach; ?>
				</ul>
				<?php echo $wcb_more_toggle( count( $wcb_cat_opts ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the closure. ?>
				<?php if ( count( $wcb_cat_opts ) > 12 ) : ?>
					<?php echo \WCB\Core\Taxonomy::no_match_note(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the helper. ?>
				<?php endif; ?>
			</div>
			<?php endif; ?>
			<?php
			$wcb_filter_groups['category'] = ob_get_clean();
			ob_start();
			?>

			<?php if ( $wcb_tag_opts ) : ?>
			<div<?php echo $wcb_group_attrs( count( $wcb_tag_opts ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static attribute string. ?>>
				<span class="wcb-filter-panel__group-title"><?php esc_html_e( 'Tags', 'wp-career-board' ); ?></span>
				<ul class="wcb-filter-panel__list">
					<?php foreach ( $wcb_tag_opts as $wcb_opt ) : ?>
					<li>
						<label class="wcb-filter-panel__option" data-wp-context="<?php echo esc_attr( wp_json_encode( array( 'tagSlug' => $wcb_opt['slug'] ) ) ); ?>">
							<input type="checkbox" data-wp-on--change="actions.toggleTagChip" data-wp-bind--checked="state.isTagActive" />
							<span><?php echo esc_html( $wcb_opt['name'] ); ?></span>
						</label>
					</li>
					<?php endforeach; ?>
				</ul>
				<?php echo $wcb_more_toggle( count( $wcb_tag_opts ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the closure. ?>
			</div>
			<?php endif; ?>
			<?php
			$wcb_filter_groups['tags'] = ob_get_clean();
			ob_start();
			?>

			<div class="wcb-filter-panel__group">
				<span class="wcb-filter-panel__group-title"><?php esc_html_e( 'Location', 'wp-career-board' ); ?></span>
				<ul class="wcb-filter-panel__list">
					<li>
						<label class="wcb-filter-panel__option">
							<input type="checkbox" data-wp-on--change="actions.toggleRemote" data-wp-bind--checked="state.isRemoteActive" />
							<span><?php esc_html_e( 'Remote only', 'wp-career-board' ); ?></span>
						</label>
					</li>
				</ul>
			</div>
			<?php
			$wcb_filter_groups['location'] = ob_get_clean();
			ob_start();
			?>

			<?php if ( $wcb_board_opts ) : ?>
			<div<?php echo $wcb_group_attrs( count( $wcb_board_opts ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static attribute string. ?>>
				<span class="wcb-filter-panel__group-title"><?php esc_html_e( 'Job board', 'wp-career-board' ); ?></span>
				<ul class="wcb-filter-panel__list">
					<?php foreach ( $wcb_board_opts as $wcb_opt ) : ?>
					<li>
						<label class="wcb-filter-panel__option" data-wp-context="
						<?php
						echo esc_attr(
							wp_json_encode(
								array(
									'boardId'   => $wcb_opt['id'],
									'boardName' => $wcb_opt['name'],
								)
							)
						);
						?>
																					">
							<input type="checkbox" data-wp-on--change="actions.toggleBoardChip" data-wp-bind--checked="state.isBoardActive" />
							<span><?php echo esc_html( $wcb_opt['name'] ); ?></span>
						</label>
					</li>
					<?php endforeach; ?>
				</ul>
				<?php echo $wcb_more_toggle( count( $wcb_board_opts ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the closure. ?>
			</div>
			<?php endif; ?>
			<?php
			$wcb_filter_groups['board'] = ob_get_clean();
			ob_start();
			?>

			<div class="wcb-filter-panel__group">
				<span class="wcb-filter-panel__group-title"><?php esc_html_e( 'Salary', 'wp-career-board' ); ?></span>
				<div class="wcb-filter-panel__salary">
					<label class="wcb-salary-popover__label" for="wcb-salary-min-range">
						<?php esc_html_e( 'Minimum', 'wp-career-board' ); ?>
						<span class="wcb-salary-popover__value" data-wp-text="state.salaryMinDisplay"></span>
					</label>
					<input
						id="wcb-salary-min-range"
						type="range"
						class="wcb-salary-popover__slider"
						min="0"
						max="500000"
						step="5000"
						data-wp-bind--value="state.salaryMin"
						data-wp-on--change="actions.updateSalaryMin"
						data-wp-on--input="actions.previewSalaryMin"
					/>
					<label class="wcb-salary-popover__label" for="wcb-salary-max-range">
						<?php esc_html_e( 'Maximum', 'wp-career-board' ); ?>
						<span class="wcb-salary-popover__value" data-wp-text="state.salaryMaxDisplay"></span>
					</label>
					<input
						id="wcb-salary-max-range"
						type="range"
						class="wcb-salary-popover__slider"
						min="0"
						max="500000"
						step="5000"
						value="500000"
						data-wp-bind--value="state.salaryMaxSlider"
						data-wp-on--change="actions.updateSalaryMax"
						data-wp-on--input="actions.previewSalaryMax"
					/>

					<button type="button" class="wcb-salary-popover__reset" data-wp-on--click="actions.resetSalary">
						<?php esc_html_e( 'Reset', 'wp-career-board' ); ?>
					</button>
				</div>
			</div>
			<?php
			$wcb_filter_groups['salary'] = ob_get_clean();

			foreach ( $wcb_filter_order as $wcb_filter_key ) {
				if ( ! empty( $wcb_filter_groups[ $wcb_filter_key ] ) ) {
					echo $wcb_filter_groups[ $wcb_filter_key ]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- buffered filter markup is escaped where each value is built above.
				}
			}

			// Panel-bottom extension point. Moved out of the Salary group so it
			// always fires regardless of filter order/visibility. Passes the
			// block's board scope (0 = every board) so filters can follow it.
			do_action( 'wcb_job_listings_filters_bottom', $wcb_board_id_attr );
			?>
		</aside>

		<div class="wcb-archive-results">
	<?php endif; ?>

			<div class="wcb-active-filters" data-wp-class--wcb-shown="state.hasActiveFilters">
				<template data-wp-each--chip="state.activeFilterChips" data-wp-each-key="context.chip.key">
					<span class="wcb-active-chip">
						<span data-wp-text="context.chip.label"></span>
						<button type="button" class="wcb-active-chip-remove"
							aria-label="<?php esc_attr_e( 'Remove filter', 'wp-career-board' ); ?>"
							data-wp-bind--aria-label="context.chip.removeLabel"
							data-wp-on--click="actions.removeFilter"
						>&times;</button>
					</span>
				</template>
				<button type="button" class="wcb-clear-all" data-wp-on--click="actions.clearFilters"><?php esc_html_e( 'Clear all', 'wp-career-board' ); ?></button>
			</div>
	<?php endif; ?>

	<div
		class="wcb-jobs-container wcb-cols-<?php echo esc_attr( (string) $wcb_columns ); ?>"
		data-wp-class--wcb-grid="state.isGrid"
		data-wp-class--wcb-list="state.isList"
	>
		<?php
		// The card markup below is a client-side Interactivity prototype
		// (data-wp-each clones it per job in the browser), so there is no
		// per-job PHP scope here. The card-footer extension hooks still fire
		// once on the prototype to let add-ons inject static per-card markup;
		// pass null-safe defaults rather than leaking the last $wcb_job_post
		// from the state-building loop above.
		$wcb_job_card = array();
		$wcb_job_post = null;
		?>
		<template data-wp-each--job="state.jobs" data-wp-each-key="context.job.id">
			<p class="wcb-currency-break" role="note" data-wp-bind--hidden="!context.job.currency_break" data-wp-text="state.currencyBreakNote"></p>
			<article class="wcb-job-card" data-wp-class--wcb-featured="context.job.featured">

				<div class="wcb-avatar wcb-card-avatar" aria-hidden="true" data-wp-class--wcb-avatar--logo="context.job.company_logo">
					<img alt="" loading="lazy" decoding="async" data-wp-bind--src="context.job.company_logo" data-wp-bind--hidden="!context.job.company_logo" />
					<span data-wp-text="context.job.initials" data-wp-bind--hidden="context.job.company_logo"></span>
				</div>

				<div class="wcb-card-body">

					<div class="wcb-card-header">
						<div class="wcb-card-title-wrap">
							<h3 class="wcb-card-title">
								<a class="wcb-card-title-link" role="link" tabindex="0" aria-label="<?php esc_attr_e( 'Job listing', 'wp-career-board' ); ?>" data-wp-bind--href="context.job.permalink" data-wp-bind--aria-label="context.job.title" data-wp-text="context.job.title"></a>
							</h3>
							<p class="wcb-card-company">
								<span data-wp-text="context.job.company"></span>
								<?php
								/*
								Inline green tick after the company name. Tooltip
										+ aria-label carry the trust level for assistive
										tech; the word "Verified" was dropped from the UI
										because the icon already communicates it. */
								?>
								<span
									class="wcb-ca-trust-tick"
									role="img"
									aria-label="<?php esc_attr_e( 'Verified', 'wp-career-board' ); ?>"
									data-wp-class--wcb-shown="context.job.verified"
									data-wp-bind--data-trust="context.job.trust"
									data-wp-bind--title="context.job.trust_label"
								></span>
							</p>
						</div>
						<?php
						$wcb_bookmark = array(
							'aria_label'            => __( 'Save job', 'wp-career-board' ),
							'aria_label_bind'       => 'state.bookmarkLabel',
							'bookmarked_class_bind' => 'context.job.is_bookmarked',
						);
						require WCB_DIR . 'templates/parts/archive-card-bookmark.php';
						?>
					</div>

					<div class="wcb-card-badges">
						<span class="wcb-cbadge wcb-cbadge--featured" role="status" data-wp-class--wcb-shown="context.job.featured"><?php esc_html_e( 'Featured', 'wp-career-board' ); ?></span>
					<span class="wcb-cbadge wcb-cbadge--board" role="status" data-wp-class--wcb-shown="context.job.board_name" data-wp-text="context.job.board_name"></span>
						<span class="wcb-cbadge wcb-cbadge--remote" role="status" data-wp-class--wcb-shown="context.job.remote"><?php esc_html_e( 'Remote', 'wp-career-board' ); ?></span>
						<span class="wcb-cbadge wcb-cbadge--type" role="status" data-wp-class--wcb-shown="context.job.type" data-wp-text="context.job.type"></span>
						<span class="wcb-cbadge wcb-cbadge--exp" role="status" data-wp-class--wcb-shown="context.job.experience" data-wp-text="context.job.experience"></span>
						<span class="wcb-cbadge wcb-cbadge--location" role="status" data-wp-class--wcb-shown="context.job.location">
							<?php echo \WCB\Core\Icon::svg( 'map-pin' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped inside helper. ?>
							<span data-wp-text="context.job.location"></span>
						</span>
					</div>

				<p class="wcb-card-excerpt"
					data-wp-class--wcb-shown="context.job.excerpt"
					data-wp-text="context.job.excerpt"
				></p>

				<div class="wcb-card-footer">
					<?php do_action( 'wcb_before_card_footer', $wcb_job_card, $wcb_job_post ); ?>
						<span class="wcb-card-salary" data-wp-class--wcb-shown="context.job.salary_label" data-wp-text="context.job.salary_label"></span>
						<?php // Labelled, or a future date beside "3 weeks ago" reads as a mistake (Basecamp 10431286004). ?>
						<span class="wcb-card-deadline" data-wp-class--wcb-shown="context.job.deadline_label"><?php esc_html_e( 'Apply by', 'wp-career-board' ); ?> <span data-wp-text="context.job.deadline_label"></span></span>
						<?php // Its own line above the salary row (style.css), so closed cards side by side match. ?>
						<span class="wcb-card-closed" data-wp-class--wcb-shown="context.job.deadline_passed"><span class="wcb-card-closed__pill"><?php echo esc_html( \WCB\Core\JobDeadline::closed_label() ); ?></span></span>
						<span class="wcb-card-date" data-wp-text="context.job.days_ago"></span>
						<a class="wcb-btn wcb-btn--outline wcb-btn--sm" data-wp-bind--href="context.job.permalink"><?php esc_html_e( 'View job', 'wp-career-board' ); ?></a>
					<?php do_action( 'wcb_after_card_footer', $wcb_job_card, $wcb_job_post ); ?>
					</div>

				</div>
			</article>
		</template>
		<?php
		/*
		Empty state renders as a self-contained card so it carries
				visible weight inside the wide results column instead of
				floating as a thin icon + line. Title (heading), body (hint),
				and a "Clear filters" CTA that only shows when filters are
				active - clicking it routes to `actions.clearFilters` which
				wipes activeFilters + re-fetches. Mirrors the same card
				chrome used by Companies + Find Candidates empty states. */
		?>
		<?php
		$wcb_empty = array(
			'wp_bind_hidden'    => '!state.hasNoJobs',
			'ssr_hidden'        => ! empty( $wcb_jobs_raw ),
			'title'             => __( 'No jobs match your filters', 'wp-career-board' ),
			'body'              => __( 'Try removing a filter or clearing them all to see more results.', 'wp-career-board' ),
			'clear_action'      => 'actions.clearFilters',
			'clear_hidden_bind' => 'state.noActiveFilters',
			'clear_label'       => __( 'Clear filters', 'wp-career-board' ),
			'empty_title'       => __( 'No jobs posted yet', 'wp-career-board' ),
			'empty_body'        => __( 'New openings appear here as soon as employers post them.', 'wp-career-board' ),
			'filtered_bind'     => 'state.hasActiveFilters',
			'ssr_filtered'      => '' !== (string) ( $wcb_url_params['search'] ?? '' ) || array() !== (array) $wcb_state['activeFilters'],
		);
		require WCB_DIR . 'templates/parts/archive-empty-state.php';
		?>
	</div>

	<?php
	$wcb_load_more = array(
		'label' => __( 'Load more jobs', 'wp-career-board' ),
		// A link only to a page that exists: crawlers follow it even while it is hidden.
		'href'  => $wcb_state['hasMore'] ? get_pagenum_link( $wcb_paged + 1 ) : '',
	);
	require WCB_DIR . 'templates/parts/archive-load-more.php';
	?>

	<?php if ( $wcb_jl_has_filter_ui ) : ?>
		</div>
	</div><!-- /.wcb-archive-layout -->
	<?php endif; ?>
</div>
