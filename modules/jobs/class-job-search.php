<?php
/**
 * Job search - the one place a job list query is built.
 *
 * @package WP_Career_Board
 * @since   1.8.0
 */

declare( strict_types=1 );

namespace WCB\Modules\Jobs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Filters, keyword matching and sort for published jobs.
 *
 * Used by GET /jobs, the job listings block's first paint, the job archive
 * and job alerts, so a filter means the same thing on every surface.
 * Keyword: every word must appear in the title, the description or the
 * company name (AND); title matches rank first. Filters take one value or a
 * comma-joined list (any of). Pro adds radius through `wcb_job_search_args`.
 *
 * @since 1.8.0
 */
final class JobSearch {

	/**
	 * URL/REST aliases mapped to their canonical parameter.
	 *
	 * @var array<string, string>
	 */
	private const ALIASES = array(
		'wcb_search'     => 'search',
		's'              => 'search',
		'wcb_category'   => 'category',
		'wcb_job_type'   => 'type',
		'wcb_location'   => 'location',
		'wcb_experience' => 'experience',
		'wcb_tag'        => 'tag',
		'wcb_remote'     => 'remote',
		'board_id'       => 'board',
		'wcb_sort'       => 'sort',
	);

	/**
	 * Taxonomy filters.
	 *
	 * @var array<string, string>
	 */
	private const TAXONOMIES = array(
		'category'   => 'wcb_category',
		'type'       => 'wcb_job_type',
		'location'   => 'wcb_location',
		'experience' => 'wcb_experience',
		'tag'        => 'wcb_tag',
	);

	/**
	 * Sort values: relevance (keyword searches), newest (featured first),
	 * oldest, salary (highest first), closing (soonest deadline first).
	 *
	 * @var string[]
	 */
	public const SORTS = array( 'relevance', 'newest', 'oldest', 'salary', 'closing' );

	/**
	 * Most keyword words used; more only slow the query down.
	 *
	 * @var int
	 */
	private const MAX_WORDS = 6;

	/**
	 * Post meta: the job's text as a person reads it (no block markup), which
	 * keyword search matches instead of raw post_content.
	 *
	 * @var string
	 */
	public const TEXT_META = '_wcb_search_text';

	/**
	 * Cron hook: index the text of jobs saved before the index existed.
	 *
	 * @var string
	 */
	public const INDEX_HOOK = 'wcb_index_job_search_text';

	/**
	 * Jobs indexed per background pass.
	 *
	 * @var int
	 */
	private const INDEX_BATCH = 200;

	/**
	 * Register the SQL for keyword, relevance and the meta sorts.
	 *
	 * @return void
	 */
	public static function boot(): void {
		// After JobsMeta::featured_first_clauses() (10): the other-currency split
		// must lead the ORDER BY, above the featured tier (Basecamp 10402937387).
		add_filter( 'posts_clauses', array( self::class, 'clauses' ), 20, 2 );
		add_action( 'save_post_wcb_job', array( self::class, 'index_text' ), 10, 2 );
		add_action( self::INDEX_HOOK, array( self::class, 'index_batch' ) );
	}

	/**
	 * Keep a job's plain text for keyword search. Post content carries block
	 * markup (`<!-- wp:paragraph -->`, class names), so a search for "paragraph"
	 * or "class" matched every job.
	 *
	 * @param int      $post_id Job ID.
	 * @param \WP_Post $post    Job.
	 * @return void
	 */
	public static function index_text( int $post_id, \WP_Post $post ): void {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		update_post_meta( $post_id, self::TEXT_META, wp_slash( self::plain_text( $post->post_content ) ) );
	}

	/**
	 * Index the next batch of jobs that have no text yet; re-queue while any remain.
	 * Until a job is indexed, search falls back to its raw content.
	 *
	 * @return void
	 */
	public static function index_batch(): void {
		global $wpdb;
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time bounded backfill.
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON ( m.post_id = p.ID AND m.meta_key = %s ) WHERE p.post_type = 'wcb_job' AND m.meta_id IS NULL ORDER BY p.ID LIMIT %d",
				self::TEXT_META,
				self::INDEX_BATCH
			)
		);
		foreach ( array_map( 'intval', $ids ) as $id ) {
			update_post_meta( $id, self::TEXT_META, wp_slash( self::plain_text( (string) get_post_field( 'post_content', $id ) ) ) );
		}
		if ( count( $ids ) === self::INDEX_BATCH && ! wp_next_scheduled( self::INDEX_HOOK ) ) {
			wp_schedule_single_event( time() + 60, self::INDEX_HOOK );
		}
	}

	/**
	 * Post content as text: no block comments, tags or shortcodes.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public static function plain_text( string $content ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( strip_shortcodes( $content ) ) ) );
	}

	/**
	 * Canonical filter params from any mix of names (REST, URL, block).
	 *
	 * @param array<string, mixed> $raw Raw params.
	 * @return array<string, mixed>
	 */
	public static function normalise( array $raw ): array {
		$params = array();
		foreach ( $raw as $key => $value ) {
			$key = self::ALIASES[ $key ] ?? $key;
			if ( is_array( $value ) ) {
				$value = implode( ',', array_map( 'strval', array_filter( $value, 'is_scalar' ) ) );
			}
			if ( ! is_scalar( $value ) || '' === (string) $value ) {
				continue;
			}
			$value = sanitize_text_field( (string) $value );
			if ( ! isset( $params[ $key ] ) ) {
				$params[ $key ] = $value;
			} elseif ( isset( self::TAXONOMIES[ $key ] ) ) {
				// ?category=a&wcb_category=b (an old link plus a newer control): both count.
				$params[ $key ] = implode( ',', array_unique( array_merge( explode( ',', $params[ $key ] ), explode( ',', $value ) ) ) );
			}
		}
		return $params;
	}

	/**
	 * Filter params from the current URL (listing block, filter controls, archive).
	 *
	 * On a job taxonomy archive (/job-category/design/) the archive's term is
	 * the starting value of its filter, so the listing, its ticked boxes and its
	 * pill all show it. A value in the URL replaces it: picking other categories
	 * there shows those categories, and unticking the term shows every job,
	 * exactly what the controls say. A reload without a value starts from the
	 * archive's term again.
	 *
	 * @return array<string, mixed>
	 */
	public static function from_url(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public, read-only filters.
		$params = self::normalise( wp_unslash( $_GET ) );
		$term   = is_tax( self::TAXONOMIES ) ? get_queried_object() : null;
		$param  = $term instanceof \WP_Term ? array_search( $term->taxonomy, self::TAXONOMIES, true ) : false;
		if ( $param && empty( $params[ $param ] ) ) {
			$params[ $param ] = $term->slug;
		}
		return $params;
	}

	/**
	 * The sort a request gets: the one asked for, else relevance for a
	 * keyword search, else the owner's default (Settings > Jobs).
	 *
	 * @param array<string, mixed> $params Canonical params.
	 * @return string
	 */
	public static function sort( array $params ): string {
		$sort = (string) ( $params['sort'] ?? '' );
		// Clients from before 1.8.0 send orderby=date&order=ASC|DESC.
		// DESC was their default, so only ASC means a choice.
		if ( '' === $sort && 'ASC' === strtoupper( (string) ( $params['order'] ?? '' ) ) ) {
			$sort = 'oldest';
		}
		if ( in_array( $sort, self::SORTS, true ) && ( 'relevance' !== $sort || '' !== self::term( $params ) ) ) {
			return $sort;
		}
		if ( '' !== self::term( $params ) ) {
			return 'relevance';
		}
		$default = \WCB\Admin\Settings::string( 'jobs_default_sort', 'newest' );
		return in_array( $default, self::SORTS, true ) && 'relevance' !== $default ? $default : 'newest';
	}

	/**
	 * WP_Query args for the params, merged over base args.
	 *
	 * @param array<string, mixed> $raw  Params (any names).
	 * @param array<string, mixed> $base Base args (paging, status).
	 * @return array<string, mixed>
	 */
	public static function query_args( array $raw, array $base = array() ): array {
		$params             = self::normalise( $raw );
		$args               = $base + array(
			'post_type'   => 'wcb_job',
			'post_status' => 'publish',
		);
		$args['tax_query']  = (array) ( $args['tax_query'] ?? array() ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
		$args['meta_query'] = (array) ( $args['meta_query'] ?? array() ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query

		foreach ( self::TAXONOMIES as $param => $taxonomy ) {
			if ( ! empty( $params[ $param ] ) ) {
				$args['tax_query'][] = array(
					'taxonomy' => $taxonomy,
					'terms'    => array_values( array_filter( array_map( 'sanitize_title', explode( ',', (string) $params[ $param ] ) ) ) ),
					'field'    => 'slug',
				);
			}
		}
		if ( ! empty( $params['board'] ) ) {
			$args['meta_query'][] = array(
				'key'   => '_wcb_board_id',
				'value' => absint( $params['board'] ),
				'type'  => 'NUMERIC',
			);
		}
		if ( ! empty( $params['remote'] ) && rest_sanitize_boolean( $params['remote'] ) ) {
			$args['meta_query'][] = array(
				'key'   => '_wcb_remote',
				'value' => '1',
			);
		}
		// Salary range: applied in clauses() on yearly amounts (see salary_sql()).
		if ( ! empty( $params['salary_min'] ) ) {
			$args['wcb_salary_min'] = (int) $params['salary_min'];
		}
		if ( ! empty( $params['salary_max'] ) ) {
			$args['wcb_salary_max'] = (int) $params['salary_max'];
		}
		if ( ! empty( $params['company'] ) ) {
			$args['meta_query'][] = array(
				'key'   => '_wcb_company_id',
				'value' => (string) absint( $params['company'] ),
			);
		}
		if ( ! empty( $params['open'] ) && rest_sanitize_boolean( $params['open'] ) ) {
			$args['meta_query'][] = \WCB\Core\JobDeadline::open_jobs_meta_query();
		}

		$term = self::term( $params );
		if ( '' !== $term ) {
			$args['wcb_search_term'] = $term;
		}
		$sort = self::sort( $params );
		unset( $args['orderby'], $args['order'] );
		// Recommended (no sort chosen): jobs past their deadline go last.
		if ( '' === (string) ( $params['sort'] ?? '' ) && 'oldest' !== $sort ) {
			$args['wcb_closed_last'] = true;
		}
		if ( 'newest' === $sort ) {
			$args = JobsMeta::featured_first( $args );
		} elseif ( 'oldest' === $sort ) {
			$args['orderby'] = array(
				'date' => 'ASC',
				'ID'   => 'ASC',
			);
		} else {
			$args['wcb_sort'] = $sort;
			$args['orderby']  = array(
				'date' => 'DESC',
				'ID'   => 'DESC',
			);
		}

		/**
		 * Filter a job search before it runs (Pro adds radius here).
		 *
		 * Everything that changes the result set must go into the args: the
		 * REST cache key is built from them.
		 *
		 * @since 1.8.0
		 *
		 * @param array $args   WP_Query args.
		 * @param array $params Canonical search params.
		 */
		return (array) apply_filters( 'wcb_job_search_args', $args, $params );
	}

	/**
	 * Run a search (WP_Query, so the clauses and found_posts apply).
	 *
	 * @param array<string, mixed> $args Args from query_args().
	 * @return \WP_Query
	 */
	public static function run( array $args ): \WP_Query {
		$args['suppress_filters'] = false;
		return new \WP_Query( $args );
	}

	/**
	 * Whether a job's text matches a keyword the same way the search does.
	 *
	 * For alerts, which check one new job against many saved searches
	 * without a query each.
	 *
	 * @param int    $job_id Job.
	 * @param string $term   Keyword.
	 * @return bool
	 */
	public static function text_matches( int $job_id, string $term ): bool {
		$words = self::words( $term );
		if ( ! $words ) {
			return true;
		}
		$haystack = mb_strtolower(
			get_post_field( 'post_title', $job_id ) . ' ' . self::plain_text( (string) get_post_field( 'post_content', $job_id ) ) . ' ' . get_post_meta( $job_id, '_wcb_company_name', true )
		);
		foreach ( $words as $word ) {
			if ( ! str_contains( $haystack, mb_strtolower( $word ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * `posts_clauses`: keyword AND-match, relevance, salary and closing sorts.
	 *
	 * @param array<string, string> $clauses Clauses.
	 * @param \WP_Query             $query   Query.
	 * @return array<string, string>
	 */
	public static function clauses( array $clauses, \WP_Query $query ): array {
		$term       = (string) $query->get( 'wcb_search_term' );
		$sort       = (string) $query->get( 'wcb_sort' );
		$salary_min = (int) $query->get( 'wcb_salary_min' );
		$salary_max = (int) $query->get( 'wcb_salary_max' );
		$closed     = (bool) $query->get( 'wcb_closed_last' );
		if ( ( '' === $term && '' === $sort && ! $salary_min && ! $salary_max && ! $closed ) || 'wcb_job' !== $query->get( 'post_type' ) ) {
			return $clauses;
		}
		global $wpdb;
		$posts  = $wpdb->posts;
		$by_pay = $salary_min || $salary_max || 'salary' === $sort;
		if ( $by_pay ) {
			$clauses['join'] .= " LEFT JOIN {$wpdb->postmeta} wcb_cur ON ( wcb_cur.post_id = {$posts}.ID AND wcb_cur.meta_key = '_wcb_salary_currency' )";
		}
		if ( $salary_min || $salary_max ) {
			$clauses = self::salary_clauses( $clauses, $salary_min, $salary_max );
		}
		$score = array();
		$words = self::words( $term );
		// A keyword with no word of 2+ characters ("C", "R") is nothing to search
		// for; it must not read as "no keyword" and list every job.
		if ( '' !== $term && ! $words ) {
			$clauses['where'] .= ' AND 1 = 0';
			return $clauses;
		}
		if ( $words ) {
			// The job's plain text; a job not indexed yet falls back to its raw content.
			$clauses['join'] .= " LEFT JOIN {$wpdb->postmeta} wcb_st ON ( wcb_st.post_id = {$posts}.ID AND wcb_st.meta_key = '" . self::TEXT_META . "' )";
		}
		$text = "IF( wcb_st.meta_id IS NULL, {$posts}.post_content, wcb_st.meta_value )";
		foreach ( $words as $word ) {
			$like              = '%' . $wpdb->esc_like( $word ) . '%';
			$clauses['where'] .= $wpdb->prepare(
				" AND ( {$posts}.post_title LIKE %s OR {$text} LIKE %s OR EXISTS ( SELECT 1 FROM {$wpdb->postmeta} wcb_cn WHERE wcb_cn.post_id = {$posts}.ID AND wcb_cn.meta_key = '_wcb_company_name' AND wcb_cn.meta_value LIKE %s ) )",
				$like,
				$like,
				$like
			);
			$score[]           = $wpdb->prepare( "( {$posts}.post_title LIKE %s ) * 3 + ( {$text} LIKE %s )", $like, $like );
		}
		if ( 'relevance' === $sort && $score ) {
			// Featured is what an employer pays for: it leads a keyword search too.
			$clauses['join']   .= " LEFT JOIN {$wpdb->postmeta} wcb_fr ON ( wcb_fr.post_id = {$posts}.ID AND wcb_fr.meta_key = '_wcb_featured' )";
			$clauses['fields'] .= ', ( ' . implode( ' + ', $score ) . ' ) AS wcb_relevance';
			$clauses['orderby'] = "COALESCE( wcb_fr.meta_value = '1', 0 ) DESC, wcb_relevance DESC, {$posts}.post_date DESC, {$posts}.ID DESC";
		} elseif ( 'salary' === $sort ) {
			// Compared per year: $150-200 an hour is more than $50k a year. The top
			// of the range, or the one figure a job has, as the salary filter reads it.
			$clauses['join']   .= " LEFT JOIN {$wpdb->postmeta} wcb_sal ON ( wcb_sal.post_id = {$posts}.ID AND wcb_sal.meta_key = '_wcb_salary_max' )";
			$clauses['join']   .= " LEFT JOIN {$wpdb->postmeta} wcb_smn ON ( wcb_smn.post_id = {$posts}.ID AND wcb_smn.meta_key = '_wcb_salary_min' )";
			$clauses['join']   .= " LEFT JOIN {$wpdb->postmeta} wcb_su ON ( wcb_su.post_id = {$posts}.ID AND wcb_su.meta_key = '_wcb_salary_type' )";
			$pay                = self::yearly_sql( "COALESCE( NULLIF( wcb_sal.meta_value, '' ), NULLIF( wcb_smn.meta_value, '' ) )", 'wcb_su.meta_value' );
			$clauses['orderby'] = "{$pay} DESC, {$posts}.post_date DESC, {$posts}.ID DESC";
		} elseif ( 'closing' === $sort ) {
			// Soonest first among jobs still open; jobs without a deadline next; jobs already past it last.
			$clauses['join']   .= " LEFT JOIN {$wpdb->postmeta} wcb_dl ON ( wcb_dl.post_id = {$posts}.ID AND wcb_dl.meta_key = '_wcb_deadline' AND wcb_dl.meta_value <> '' )";
			$clauses['orderby'] = $wpdb->prepare( "CASE WHEN wcb_dl.meta_value IS NULL THEN 1 WHEN wcb_dl.meta_value < %s THEN 2 ELSE 0 END, wcb_dl.meta_value ASC, {$posts}.post_date DESC, {$posts}.ID DESC", current_time( 'mysql', true ) );
		}
		if ( $closed ) {
			// Same instant compare as the closing sort; no deadline counts as open.
			$clauses['join']   .= " LEFT JOIN {$wpdb->postmeta} wcb_cl ON ( wcb_cl.post_id = {$posts}.ID AND wcb_cl.meta_key = '_wcb_deadline' AND wcb_cl.meta_value <> '' )";
			$clauses['orderby'] = $wpdb->prepare( 'COALESCE( wcb_cl.meta_value < %s, 0 ) ASC, ', current_time( 'mysql', true ) ) . $clauses['orderby'];
		}
		if ( $by_pay ) {
			// No exchange rates: pay in the site currency comes first, and pay in
			// other currencies follows, grouped by currency under the "Highest
			// salary" sort so ₹1.5M never outranks $100k (Basecamp 10402937387).
			// A job with no currency set counts as the site's, and under that sort
			// a job with no pay at all goes last whatever its currency.
			$other              = self::other_currency_sql();
			$clauses['orderby'] = 'salary' === $sort
				? "{$pay} IS NULL, {$other} ASC, CASE WHEN {$other} THEN wcb_cur.meta_value END ASC, {$clauses['orderby']}"
				: "{$other} ASC, {$clauses['orderby']}";
		}
		return $clauses;
	}

	/**
	 * SQL true when a job is paid in a currency other than the site's; needs
	 * the `wcb_cur` join.
	 *
	 * @return string
	 */
	private static function other_currency_sql(): string {
		global $wpdb;
		return $wpdb->prepare( "( wcb_cur.meta_value IS NOT NULL AND wcb_cur.meta_value NOT IN ( '', %s ) )", JobsMeta::default_currency() );
	}

	/**
	 * SQL for a pay figure as a yearly amount, from SalaryFormat::PERIOD_FACTORS.
	 *
	 * @param string $value_col Column holding the figure.
	 * @param string $type_col  Column holding the pay period.
	 * @return string
	 */
	private static function yearly_sql( string $value_col, string $type_col ): string {
		$cases = '';
		foreach ( \WCB\Core\SalaryFormat::PERIOD_FACTORS as $type => $factor ) {
			$cases .= " WHEN '" . esc_sql( $type ) . "' THEN " . (int) $factor;
		}
		return "( CAST( {$value_col} AS DECIMAL(14,2) ) * CASE {$type_col}{$cases} ELSE 1 END )";
	}

	/**
	 * Salary range on yearly amounts: the job's pay overlaps the range (its top
	 * reaches the minimum, its bottom is under the maximum). A job with only
	 * one figure uses it for both ends; a job with no figure is left out.
	 * The range is in the site's currency and there are no exchange rates, so
	 * it applies to jobs paid in that currency; jobs paid in another currency
	 * are kept, unfiltered, and clauses() lists them after the rest.
	 *
	 * @param array<string, string> $clauses Clauses.
	 * @param int                   $min     Yearly minimum, or 0.
	 * @param int                   $max     Yearly maximum, or 0.
	 * @return array<string, string>
	 */
	private static function salary_clauses( array $clauses, int $min, int $max ): array {
		global $wpdb;
		$posts = $wpdb->posts;
		foreach ( array(
			'wcb_fmin' => '_wcb_salary_min',
			'wcb_fmax' => '_wcb_salary_max',
			'wcb_ftyp' => '_wcb_salary_type',
		) as $alias => $key ) {
			$clauses['join'] .= " LEFT JOIN {$wpdb->postmeta} {$alias} ON ( {$alias}.post_id = {$posts}.ID AND {$alias}.meta_key = '{$key}' )";
		}
		$top    = self::yearly_sql( "COALESCE( NULLIF( wcb_fmax.meta_value, '' ), NULLIF( wcb_fmin.meta_value, '' ) )", 'wcb_ftyp.meta_value' );
		$bottom = self::yearly_sql( "COALESCE( NULLIF( wcb_fmin.meta_value, '' ), NULLIF( wcb_fmax.meta_value, '' ) )", 'wcb_ftyp.meta_value' );

		$range = array();
		if ( $min ) {
			$range[] = $wpdb->prepare( "{$top} >= %d", $min ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $top is built from fixed aliases and constants.
		}
		if ( $max ) {
			$range[] = $wpdb->prepare( "{$bottom} <= %d", $max ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $bottom is built from fixed aliases and constants.
		}
		$clauses['where'] .= " AND {$top} > 0";
		if ( $range ) {
			$clauses['where'] .= ' AND ( ' . self::other_currency_sql() . ' OR ( ' . implode( ' AND ', $range ) . ' ) )';
		}
		return $clauses;
	}

	/**
	 * Whether one job passes a salary range, by the same rules as the list
	 * (salary_clauses()). Used where a single job is matched, e.g. job alerts.
	 *
	 * @since 1.8.0
	 * @param int $job_id Job.
	 * @param int $min    Yearly minimum, or 0.
	 * @param int $max    Yearly maximum, or 0.
	 * @return bool
	 */
	public static function salary_matches( int $job_id, int $min, int $max ): bool {
		if ( ! $min && ! $max ) {
			return true;
		}
		$lo       = (string) get_post_meta( $job_id, '_wcb_salary_min', true );
		$hi       = (string) get_post_meta( $job_id, '_wcb_salary_max', true );
		$type     = (string) get_post_meta( $job_id, '_wcb_salary_type', true );
		$currency = strtoupper( (string) get_post_meta( $job_id, '_wcb_salary_currency', true ) );
		if ( '' !== $currency && JobsMeta::default_currency() !== $currency ) {
			return false;
		}
		$top    = \WCB\Core\SalaryFormat::yearly( (float) ( '' !== $hi ? $hi : $lo ), $type );
		$bottom = \WCB\Core\SalaryFormat::yearly( (float) ( '' !== $lo ? $lo : $hi ), $type );

		return $top > 0 && ( ! $min || $top >= $min ) && ( ! $max || $bottom <= $max );
	}

	/**
	 * The keyword of a param set.
	 *
	 * @param array<string, mixed> $params Canonical params.
	 * @return string
	 */
	private static function term( array $params ): string {
		return trim( (string) ( $params['search'] ?? '' ) );
	}

	/**
	 * Keyword words: unique, 2+ characters, at most MAX_WORDS.
	 *
	 * @param string $term Keyword.
	 * @return string[]
	 */
	private static function words( string $term ): array {
		$words = preg_split( '/\s+/u', trim( $term ) );
		$words = array_filter( (array) $words, static fn ( $w ): bool => mb_strlen( (string) $w ) >= 2 );
		return array_slice( array_values( array_unique( array_map( 'strval', $words ) ) ), 0, self::MAX_WORDS );
	}
}
