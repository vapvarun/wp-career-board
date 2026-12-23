<?php
/**
 * Finding applications across jobs: the admin list, its CSV export and
 * GET /applications all select rows with this.
 *
 * @package WP_Career_Board
 * @since   1.9.0
 */

declare( strict_types=1 );

namespace WCB\Modules\Applications;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The query behind every list of applications that is not one job's or one
 * person's own.
 *
 * @since 1.9.0
 */
final class ApplicationSearch {

	/**
	 * Most job / candidate IDs a search feeds into the meta_query below.
	 *
	 * The list is 20 rows a page, so a term matching more than this is already
	 * unusable as a list; capping keeps an unbounded `IN (...)` off the query
	 * on a site with 20k users.
	 *
	 * @since 1.7.1
	 * @var int
	 */
	private const SEARCH_ID_CAP = 500;

	/**
	 * Shortest term that triggers the wp_users scan.
	 *
	 * SEARCH_ID_CAP is what actually bounds the cost - with a LIMIT the scan
	 * stops as soon as it has enough rows, so a short term is cheap, not
	 * expensive. This gate exists for the result, not the query: one character
	 * returns an arbitrary 500-of-20000 slice, which is worse than no match at
	 * all. Two characters is a plausible search ("Li", "Wu"), so the floor sits
	 * just above the useless case rather than at ft_min_word_len.
	 *
	 * @since 1.7.1
	 * @var int
	 */
	private const MIN_USER_SEARCH_LEN = 2;

	/**
	 * WP_Query args for the given filters.
	 *
	 * @since 1.9.0
	 *
	 * @param array<string, mixed> $filters status, search, job_id, candidate_id, trash, order.
	 * @return array<string, mixed>
	 */
	public static function query_args( array $filters ): array {
		$status = (string) ( $filters['status'] ?? '' );
		$search = (string) ( $filters['search'] ?? '' );

		$query_args = array(
			'post_type'   => 'wcb_application',
			'post_status' => empty( $filters['trash'] ) ? 'publish' : 'trash',
			'orderby'     => 'date',
			'order'       => 'ASC' === ( $filters['order'] ?? '' ) ? 'ASC' : 'DESC',
		);

		$clauses = array( 'relation' => 'AND' );
		if ( ApplicationStatus::is_valid( $status ) || ApplicationStatus::FILTER_CLOSED === $status ) {
			$clauses[] = array(
				'key'     => '_wcb_status',
				'value'   => ApplicationStatus::filter_statuses( $status ),
				'compare' => 'IN',
			);
		}
		foreach ( array( 'job_id', 'candidate_id' ) as $key ) {
			if ( ! empty( $filters[ $key ] ) ) {
				$clauses[] = array(
					'key'   => '_wcb_' . $key,
					'value' => (string) (int) $filters[ $key ],
				);
			}
		}

		// Custom search: match by job title or candidate name/email (not post title).
		if ( '' !== $search ) {
			global $wpdb;
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$job_ids  = array();
			$user_ids = array();

			// Job half - core title search, capped (this screen finds one application).
			$job_ids = get_posts(
				array(
					'post_type'        => 'wcb_job',
					// 'any' would skip the expired and closed statuses (they are excluded from search).
					'post_status'      => array_values( get_post_stati() ),
					's'                => $search,
					'search_columns'   => array( 'post_title' ),
					'fields'           => 'ids',
					'posts_per_page'   => self::SEARCH_ID_CAP,
					'orderby'          => 'none',
					'no_found_rows'    => true,
					'suppress_filters' => false,
				)
			);

			// Candidate half - wp_users has no FULLTEXT index, so the cap is what
			// bounds both the scan and the IN (...) the meta_query builds. This
			// screen is for finding one application, not listing thousands.
			if ( strlen( $search ) >= self::MIN_USER_SEARCH_LEN ) {
				$user_ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->prepare(
						"SELECT ID FROM {$wpdb->users}
						 WHERE display_name LIKE %s OR user_login LIKE %s OR user_email LIKE %s
						 LIMIT %d",
						$like,
						$like,
						$like,
						self::SEARCH_ID_CAP
					)
				);
			}

			$search_clauses = array( 'relation' => 'OR' );
			if ( ! empty( $job_ids ) ) {
				$search_clauses[] = array(
					'key'     => '_wcb_job_id',
					'value'   => array_map( 'intval', $job_ids ),
					'compare' => 'IN',
				);
			}
			if ( ! empty( $user_ids ) ) {
				$search_clauses[] = array(
					'key'     => '_wcb_candidate_id',
					'value'   => array_map( 'intval', $user_ids ),
					'compare' => 'IN',
				);
			}

			// Guest half - guests have no user row; their name and email live on
			// the application. Sibling OR clauses share one postmeta join.
			if ( strlen( $search ) >= self::MIN_USER_SEARCH_LEN ) {
				foreach ( array( '_wcb_guest_name', '_wcb_guest_email' ) as $guest_key ) {
					$search_clauses[] = array(
						'key'     => $guest_key,
						'value'   => $search,
						'compare' => 'LIKE',
					);
				}
			}

			if ( count( $search_clauses ) > 1 ) {
				$clauses[] = $search_clauses;
			} else {
				// No jobs or candidates matched - force zero results.
				$query_args['post__in'] = array( 0 );
			}
		}

		if ( count( $clauses ) > 1 ) {
			$query_args['meta_query'] = $clauses; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		}

		return $query_args;
	}
}
