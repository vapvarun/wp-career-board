<?php
/**
 * Single source of truth for a company's identity: brand-meta serialisation
 * (for REST) and employer→company ownership resolution.
 *
 * Previously the four brand fields (tagline, industry, size + size_label, hq)
 * and the `size_label()` map were duplicated in both the companies and jobs
 * REST endpoints (R2). A new brand field used to mean editing two places. Both
 * endpoints now consume this one shape. `resolve_company_id()` likewise gives
 * every surface one answer to "which company does this employer own?".
 *
 * @package WP_Career_Board
 * @since   1.2.1
 */

declare( strict_types=1 );

namespace WCB\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Company brand-meta serializer.
 *
 * @since 1.2.1
 */
final class CompanyMetaShape {

	/**
	 * Company IDs found missing during this request.
	 *
	 * @var array<int, true>
	 */
	private static array $gone = array();

	/**
	 * The company a job belongs to.
	 *
	 * The job's own `_wcb_company_id` (stored at create time) wins; the
	 * author's user meta is only the fallback for legacy rows. The reverse
	 * order would brand an admin-posted or imported job with the admin's own
	 * company. A plain read: it runs once per row in job lists.
	 *
	 * @since 1.8.0
	 *
	 * @param \WP_Post $job Job post.
	 * @return int Company post ID, or 0 (none, deleted or trashed).
	 */
	public static function for_job( \WP_Post $job ): int {
		$company_id = (int) get_post_meta( $job->ID, '_wcb_company_id', true );
		if ( ! $company_id && ! self::imported_from_wpjm( $job->ID ) ) {
			$company_id = (int) get_user_meta( (int) $job->post_author, '_wcb_company_id', true );
		}
		// A deleted or trashed company brands nothing: its name, logo and
		// schema must not keep showing on the employer's other jobs.
		// WordPress does not cache a post that is not there, so a list of jobs
		// pointing at one deleted company would repeat the lookup per row. A
		// missing ID is never reused, so remembering it for the request is safe.
		$status = $company_id && ! isset( self::$gone[ $company_id ] ) ? get_post_status( $company_id ) : false;
		if ( $company_id && false === $status ) {
			self::$gone[ $company_id ] = true;
		}
		return false === $status || 'trash' === $status ? 0 : $company_id;
	}

	/**
	 * Whether a job came from WP Job Manager. Its author may list for several
	 * shops, so it never borrows the author's company: only its own counts.
	 *
	 * @since 1.9.0
	 *
	 * @param int $job_id Job post ID.
	 * @return bool
	 */
	public static function imported_from_wpjm( int $job_id ): bool {
		return 'wp-job-manager' === get_post_meta( $job_id, '_wcb_migrated_source', true );
	}

	/**
	 * The company name a job shows: its own, else its linked company's.
	 *
	 * A linked company that is not public, or that this visitor must sign in
	 * to see, is not named.
	 *
	 * @since 1.8.7
	 *
	 * @param \WP_Post $job Job post.
	 * @return string Empty when the job names no company.
	 */
	public static function name_for_job( \WP_Post $job ): string {
		$name = (string) get_post_meta( $job->ID, '_wcb_company_name', true );
		if ( '' !== $name || ContentWall::walled() ) {
			return $name;
		}
		$company_id = self::for_job( $job );
		return $company_id && in_array( get_post_status( $company_id ), \WCB\Modules\Employers\EmployersModule::LIVE_COMPANY, true ) ? (string) get_post_field( 'post_title', $company_id, 'raw' ) : '';
	}

	/**
	 * Load the companies of a page of jobs, with their logos, in a few queries
	 * instead of a few per job. Call it before for_job(), name_for_job() or
	 * logo_url() in a loop.
	 *
	 * @since 1.8.7
	 *
	 * @param \WP_Post[] $jobs Job posts.
	 * @return void
	 */
	public static function prime_for_jobs( array $jobs ): void {
		$linked  = array();
		$authors = array();
		update_meta_cache( 'post', wp_list_pluck( $jobs, 'ID' ) );
		foreach ( $jobs as $job ) {
			$company_id = (int) get_post_meta( $job->ID, '_wcb_company_id', true );
			$linked[]   = $company_id;
			if ( ! $company_id ) {
				$authors[] = (int) $job->post_author;
			}
		}
		update_meta_cache( 'user', array_unique( $authors ) );
		foreach ( array_unique( $authors ) as $author ) {
			$linked[] = (int) get_user_meta( $author, '_wcb_company_id', true );
		}
		self::prime_logos( $linked );
	}

	/**
	 * Serialize a company's brand meta for a REST response.
	 *
	 * @since 1.2.1
	 *
	 * @param int $company_id Company (wcb_company) post ID.
	 * @return array{tagline:string,industry:string,industry_label:string,size:string,size_label:string,hq:string}
	 */
	public static function serialize( int $company_id ): array {
		$size     = (string) get_post_meta( $company_id, '_wcb_company_size', true );
		$industry = (string) get_post_meta( $company_id, '_wcb_industry', true );

		return array(
			'tagline'        => Text::title( (string) get_post_meta( $company_id, '_wcb_tagline', true ) ),
			// Ship BOTH the raw slug (for enum/filtering) and the localised label.
			// Before 1.5.1 only the slug was returned, so every REST consumer that
			// displayed it (the company-archive chip, employer cards) showed the
			// bare slug 'technology' after any client-side re-fetch, in every
			// locale. Mirrors the size / size_label pair directly below.
			'industry'       => $industry,
			'industry_label' => \WCB\Core\Industries::label( $industry ),
			'size'           => $size,
			'size_label'     => self::size_label( $size ),
			'hq'             => (string) get_post_meta( $company_id, '_wcb_hq_location', true ),
		);
	}

	/**
	 * Badge label + icon for a company trust level.
	 *
	 * Lifted here from CompaniesEndpoint so the single-company route can show
	 * the same badge as the directory card. Returns null for an unrecognised or
	 * empty level, which callers read as "not verified" — `new` is a real stored
	 * value meaning exactly that, not a missing one.
	 *
	 * @since 1.7.2
	 *
	 * @param string $trust_level Raw trust level slug.
	 * @return array{label:string,icon:string}|null
	 */
	public static function trust_badge_info( string $trust_level ): ?array {
		$trust_level = sanitize_key( $trust_level );

		$map = array(
			'verified' => array(
				'label' => __( 'Verified', 'wp-career-board' ),
				'icon'  => '✓',
			),
			'trusted'  => array(
				'label' => __( 'Trusted', 'wp-career-board' ),
				'icon'  => '✓',
			),
			'premium'  => array(
				'label' => __( 'Premium', 'wp-career-board' ),
				'icon'  => '★',
			),
		);

		return $map[ $trust_level ] ?? null;
	}

	/**
	 * Human-readable label for a company-size bucket.
	 *
	 * @since 1.2.1
	 *
	 * @param string $size Raw size bucket (e.g. '51-200').
	 * @return string
	 */
	/**
	 * Company types, slug => label: the one list the dashboard form, the
	 * wp-admin meta box and the public profile all read.
	 *
	 * @since 1.8.1
	 * @return array<string,string>
	 */
	public static function types(): array {
		/**
		 * Filter the company types an employer can pick.
		 *
		 * @since 1.8.1
		 *
		 * @param array<string,string> $types Slug => translated label.
		 */
		return (array) apply_filters(
			'wcb_company_types',
			array(
				'public'        => __( 'Public Company', 'wp-career-board' ),
				'private'       => __( 'Privately Held', 'wp-career-board' ),
				'self-employed' => __( 'Self-Employed / Freelance', 'wp-career-board' ),
				'nonprofit'     => __( 'Non-profit', 'wp-career-board' ),
				'government'    => __( 'Government Agency', 'wp-career-board' ),
				'educational'   => __( 'Educational Institution', 'wp-career-board' ),
				'partnership'   => __( 'Partnership', 'wp-career-board' ),
			)
		);
	}

	/**
	 * A stored or submitted company type as its slug, '' when unknown.
	 *
	 * Accepts the slug or a label in any case ("Private", "Privately Held"):
	 * imports and older data stored labels, and the form then showed
	 * "Select type" for a company that has one.
	 *
	 * @since 1.8.1
	 *
	 * @param string $raw Stored or submitted value.
	 * @return string
	 */
	public static function type_slug( string $raw ): string {
		$needle = strtolower( trim( $raw ) );
		if ( '' === $needle ) {
			return '';
		}
		foreach ( self::types() as $slug => $label ) {
			if ( strtolower( $slug ) === $needle || strtolower( $label ) === $needle || strtolower( (string) strtok( $label, ' ' ) ) === $needle ) {
				return (string) $slug;
			}
		}
		return '';
	}

	/**
	 * The earliest and latest year a company can say it was founded in.
	 *
	 * @since 1.8.7
	 * @return array{0: int, 1: int}
	 */
	public static function founded_years(): array {
		return array( 1800, (int) substr( Time::today(), 0, 4 ) );
	}

	/**
	 * Why a founding year is refused, or '' when it can be saved.
	 *
	 * @since 1.8.7
	 *
	 * @param string $year       Year as sent. Empty clears it.
	 * @param int    $company_id Company being edited. The year it already has is left alone, so an old wrong one never blocks the form.
	 * @return string
	 */
	public static function founded_error( string $year, int $company_id = 0 ): string {
		list( $first, $last ) = self::founded_years();
		if ( '' === $year || ( $company_id > 0 && get_post_meta( $company_id, '_wcb_founded', true ) === $year ) || ( preg_match( '/^\d{4}$/D', $year ) && (int) $year >= $first && (int) $year <= $last ) ) {
			return '';
		}
		/* translators: 1: earliest year, 2: this year. */
		return sprintf( __( 'Founded year: enter a year from %1$s to %2$s.', 'wp-career-board' ), (string) $first, (string) $last );
	}

	/**
	 * Canonical company-size slugs, in display order.
	 *
	 * The labels already had a single home (size_label below); the SLUGS did not,
	 * and the two copies drifted: the admin meta box wrote `5001+` while the
	 * company-archive filter offered `5000+`, so the largest size filter matched
	 * nothing on any site (Basecamp 10074197007 item 2, resurfacing in the filter
	 * after the display half was fixed). Both consumers now read this list.
	 *
	 * Legacy note: `5000+` is intentionally NOT here. Nothing has written it since
	 * the allowlist settled on `5001+`; rows that still carry it keep rendering
	 * correctly because size_label() retains the key.
	 *
	 * @since 1.7.1
	 * @return array<int,string>
	 */
	public static function size_keys(): array {
		return array( '1-10', '11-50', '51-200', '201-500', '501-1000', '1001-5000', '5001+' );
	}

	public static function size_label( string $size ): string {
		$labels = array(
			'1-10'      => __( '1-10 employees', 'wp-career-board' ),
			'11-50'     => __( '11-50 employees', 'wp-career-board' ),
			'51-200'    => __( '51-200 employees', 'wp-career-board' ),
			'201-500'   => __( '201-500 employees', 'wp-career-board' ),
			'501-1000'  => __( '501-1,000 employees', 'wp-career-board' ),
			'1001-5000' => __( '1,001-5,000 employees', 'wp-career-board' ),
			// `5001+` is the ONLY top bucket the admin meta box writes
			// (admin/class-admin-meta-boxes.php $allowed_sizes). Its absence here
			// meant job-single, the company archive and every REST payload
			// printed the raw slug "5001+" to visitors, while a local copy in
			// blocks/company-profile/render.php had already been patched — the
			// exact hazard of keeping two maps (Basecamp 10074197007, items 2+3).
			// `5000+` stays for rows written by older releases.
			'5000+'     => __( '5,000+ employees', 'wp-career-board' ),
			'5001+'     => __( '5,001+ employees', 'wp-career-board' ),
		);
		return $labels[ $size ] ?? $size;
	}

	/**
	 * Up to two initials for a company badge: "Harbor & Pine Studio" is "HP".
	 * Words without a letter or digit ("&", "-") are skipped.
	 *
	 * @since 1.8.1
	 *
	 * A job with no company passes its title as the fallback, so its tile reads
	 * like every other card (as the job page does) instead of a bare "?".
	 *
	 * @param string $name     Company name.
	 * @param string $fallback Text to use when the name has no initials.
	 * @return string '?' when there is nothing to use.
	 */
	public static function initials( string $name, string $fallback = '' ): string {
		$words = preg_grep( '/^[\p{L}\p{N}]/u', (array) preg_split( '/\s+/u', trim( $name ) ) );
		$init  = '';
		foreach ( array_slice( (array) $words, 0, 2 ) as $word ) {
			$init .= mb_strtoupper( mb_substr( (string) $word, 0, 1 ) );
		}
		if ( '' === $init && '' !== $fallback ) {
			return self::initials( $fallback );
		}
		return '' !== $init ? $init : '?';
	}

	/**
	 * Resolve the company an employer owns, self-healing the reciprocal link.
	 *
	 * Employers own a `wcb_company` post (its `post_author`) and carry a
	 * reciprocal `_wcb_company_id` user meta written at registration. When only
	 * the post-side link exists — companies created by CSV/WP-CLI import, an
	 * admin, or a migration never wrote the user meta — dashboard surfaces that
	 * gate on the user meta behave as if the employer has no company, while the
	 * author-based Overview still shows their jobs. This resolver is the single
	 * answer used by every surface: read the user meta, else fall back to a
	 * bounded lookup of an owned company post, then of one they co-own, and
	 * backfill the user meta so all surfaces agree from then on.
	 *
	 * @since 1.5.1
	 *
	 * @param int $user_id Employer user ID.
	 * @return int Owned company (wcb_company) post ID, or 0 if none.
	 */
	public static function resolve_company_id( int $user_id ): int {
		if ( $user_id <= 0 ) {
			return 0;
		}

		$company_id = (int) get_user_meta( $user_id, '_wcb_company_id', true );
		// A trashed company is not theirs to post for any more (1.8.1).
		if ( $company_id > 0 && 'wcb_company' === get_post_type( $company_id ) && in_array( get_post_status( $company_id ), \WCB\Modules\Employers\EmployersModule::LIVE_COMPANY, true ) ) {
			return $company_id;
		}

		// Self-heal: find a company this employer owns and restore the link.
		$owned = get_posts(
			array(
				'post_type'      => 'wcb_company',
				'author'         => $user_id,
				'post_status'    => \WCB\Modules\Employers\EmployersModule::LIVE_COMPANY,
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		if ( ! $owned ) {
			// None of their own: the first one they co-own. Taking them off it clears the stored link
			// (EmployersModule::drop_stale_company_links()).
			$owned = get_posts(
				array(
					'post_type'      => 'wcb_company',
					'meta_key'       => '_wcb_company_owner', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one person's few companies; the key and value are indexed.
					'meta_value'     => (string) $user_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- as above.
					'post_status'    => \WCB\Modules\Employers\EmployersModule::LIVE_COMPANY,
					'posts_per_page' => 1,
					'orderby'        => 'title',
					'order'          => 'ASC',
					'fields'         => 'ids',
					'no_found_rows'  => true,
				)
			);
		}

		$found = $owned ? (int) $owned[0] : 0;
		if ( $found > 0 ) {
			update_user_meta( $user_id, '_wcb_company_id', $found );
		}

		return $found;
	}

	/**
	 * Open positions per company: published jobs whose deadline has not
	 * passed (the same rule as JobDeadline::accepts_applications()).
	 *
	 * One grouped query for a page of companies, through the job's
	 * `_wcb_company_id` link (not the company owner's authored jobs: an
	 * admin, a second recruiter or an importer can post for a company).
	 * Used by the company directory block and GET /companies so both count
	 * the same thing.
	 *
	 * @since 1.8.0
	 *
	 * @param array<int> $company_ids Company post IDs.
	 * @return array<int, int> company ID => open job count (absent = 0).
	 */
	public static function open_job_counts( array $company_ids ): array {
		$company_ids = array_values( array_filter( array_map( 'intval', $company_ids ) ) );
		if ( ! $company_ids ) {
			return array();
		}

		// Deadlines end at a local day's last second, so "still open today" is a
		// deadline at or after today's local midnight in UTC.
		$today = (string) \WCB\Core\Time::datetime_input_to_utc( \WCB\Core\Time::today() . ' 00:00:00' );

		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $company_ids ), '%s' ) );

		// Values bound as strings so the (meta_key, meta_value) index stays usable.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.meta_value AS company_id, COUNT(*) AS c
				FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p
				        ON p.ID = pm.post_id AND p.post_type = 'wcb_job' AND p.post_status = 'publish'
				LEFT JOIN {$wpdb->postmeta} dl
				       ON dl.post_id = p.ID AND dl.meta_key = '_wcb_deadline'
				WHERE pm.meta_key = '_wcb_company_id'
				  AND pm.meta_value IN ({$placeholders})
				  AND ( dl.meta_value IS NULL OR dl.meta_value = '' OR dl.meta_value >= %s )
				GROUP BY pm.meta_value",
				...array_merge( array_map( 'strval', $company_ids ), array( $today ) )
			)
		);
		// phpcs:enable

		$counts = array();
		foreach ( (array) $rows as $row ) {
			$counts[ (int) $row->company_id ] = (int) $row->c;
		}
		return $counts;
	}

	/**
	 * "3 open positions", or '' when there are none.
	 *
	 * @since 1.8.7
	 *
	 * @param int $count Number of open positions.
	 * @return string
	 */
	public static function open_jobs_label( int $count ): string {
		if ( 0 === $count ) {
			return '';
		}
		return sprintf(
			/* translators: %s: number of open positions, already localised. */
			_n( '%s open position', '%s open positions', $count, 'wp-career-board' ),
			number_format_i18n( $count )
		);
	}

	/**
	 * A company's logo URL for a card ('' when it has none).
	 *
	 * @since 1.8.0
	 *
	 * @param int $company_id Company post ID (0 for no company).
	 * @return string
	 */
	public static function logo_url( int $company_id ): string {
		return $company_id > 0 ? (string) get_the_post_thumbnail_url( $company_id, 'thumbnail' ) : '';
	}

	/**
	 * Load the logos of a page of companies in a few queries instead of a few
	 * per card: the companies' meta, then their images.
	 *
	 * @since 1.8.0
	 *
	 * @param int[] $company_ids Company post IDs (repeats and zeros are fine).
	 * @return void
	 */
	public static function prime_logos( array $company_ids ): void {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $company_ids ) ) ) );
		if ( ! $ids ) {
			return;
		}
		_prime_post_caches( $ids, false, true ); // The company posts and their meta in two queries, so the thumbnail lookups below read from cache.
		$images = array_values( array_filter( array_map( 'get_post_thumbnail_id', $ids ) ) );
		if ( $images ) {
			_prime_post_caches( $images, false, true );
		}
	}
}
