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
	 * WP_Query args for the given filters.
	 *
	 * @since 1.9.0
	 *
	 * @param array<string, mixed> $filters status, search, job_id, candidate_id, trash, order.
	 * @return array<string, mixed>
	 */
	public static function query_args( array $filters ): array {
		$status = (string) ( $filters['status'] ?? '' );
		$search = trim( (string) ( $filters['search'] ?? '' ) );

		$order      = 'ASC' === ( $filters['order'] ?? '' ) ? 'ASC' : 'DESC';
		$query_args = array(
			'post_type'   => 'wcb_application',
			'post_status' => empty( $filters['trash'] ) ? 'publish' : 'trash',
			// The id too: an import gives many the same date, and pages would then repeat one and miss another.
			'orderby'     => array(
				'date' => $order,
				'ID'   => $order,
			),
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

		if ( '' !== $search ) {
			add_filter( 'posts_where', array( self::class, 'where' ), 10, 2 );
			$query_args['wcb_application_search'] = $search;
			$query_args['suppress_filters']       = false;
			// Core drops a cached result when a post changes; this one depends on names too.
			$query_args['wcb_users_changed'] = wp_cache_get_last_changed( 'users' );
		}

		if ( count( $clauses ) > 1 ) {
			$query_args['meta_query'] = $clauses; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		}

		return $query_args;
	}

	/**
	 * `posts_where`: applications whose job title, candidate or guest matches.
	 *
	 * Asked per application through its own few meta rows, so no list of matching
	 * jobs or people is built, and none can be cut short.
	 *
	 * @since 1.9.0
	 *
	 * @param string    $where SQL.
	 * @param \WP_Query $query Query.
	 * @return string
	 */
	public static function where( string $where, \WP_Query $query ): string {
		$search = (string) $query->get( 'wcb_application_search' );
		if ( '' === $search ) {
			return $where;
		}
		global $wpdb;
		$like = '%' . $wpdb->esc_like( $search ) . '%';

		// A title matches when it holds every word, in any order.
		$title = array();
		foreach ( explode( ' ', $search ) as $word ) {
			$title[] = $wpdb->prepare( 'j.post_title LIKE %s', '%' . $wpdb->esc_like( $word ) . '%' );
		}
		$title = '( ' . implode( ' AND ', $title ) . ' )';

		return $where . $wpdb->prepare(
			" AND EXISTS (
				SELECT 1 FROM {$wpdb->postmeta} m
				LEFT JOIN {$wpdb->posts} j ON m.meta_key = '_wcb_job_id' AND j.ID = CAST( m.meta_value AS UNSIGNED ) AND j.post_type = 'wcb_job'
				LEFT JOIN {$wpdb->users} u ON m.meta_key = '_wcb_candidate_id' AND u.ID = CAST( m.meta_value AS UNSIGNED )
				WHERE m.post_id = {$wpdb->posts}.ID
				AND m.meta_key IN ( '_wcb_job_id', '_wcb_candidate_id', '_wcb_guest_name', '_wcb_guest_email' )
				AND (
					{$title}
					OR u.display_name LIKE %s OR u.user_login LIKE %s OR u.user_email LIKE %s
					OR ( m.meta_key IN ( '_wcb_guest_name', '_wcb_guest_email' ) AND m.meta_value LIKE %s )
				)
			)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names, and a title condition prepared above.
			$like,
			$like,
			$like,
			$like
		);
	}
}
