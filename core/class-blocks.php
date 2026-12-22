<?php
/**
 * Member blocking — the read side.
 *
 * MembersEndpoint owns the write side (block/unblock, stored as `_wcb_blocked`
 * user-meta). This is the shared read helper the list endpoints use to hide a
 * blocked member's content from the blocker. Blocking is treated as MUTUAL: if
 * either party blocked the other, neither sees the other's listings/resumes —
 * the safer reading of a block.
 *
 * @package WP_Career_Board
 * @since   1.7.0
 */

declare( strict_types=1 );

namespace WCB\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolves the set of author IDs whose content a given viewer must not see.
 *
 * @since 1.7.0
 */
class Blocks {

	/**
	 * Per-request memo, keyed by viewer ID — the reverse lookup is a user query
	 * and a list endpoint calls this once per request.
	 *
	 * @var array<int, array<int>>
	 */
	private static array $cache = array();

	/**
	 * Author IDs to hide from this viewer: everyone they blocked, plus everyone
	 * who blocked them. Empty for a logged-out viewer or one with no blocks —
	 * the common case, so it costs nothing.
	 *
	 * @since 1.7.0
	 *
	 * @param int $viewer_id Current user ID.
	 * @return array<int>
	 */
	public static function hidden_author_ids( int $viewer_id ): array {
		if ( $viewer_id <= 0 ) {
			return array();
		}

		if ( isset( self::$cache[ $viewer_id ] ) ) {
			return self::$cache[ $viewer_id ];
		}

		// Forward: members this viewer blocked (cheap — own user-meta). `_wcb_blocked`
		// is non-unique meta (one row per blocked member), so pass false for all rows.
		$forward = array_map( 'intval', (array) get_user_meta( $viewer_id, '_wcb_blocked', false ) );

		// Reverse: members who blocked this viewer. One bounded user query on the
		// indexed meta_key; blocks are rare, so this returns few rows.
		$reverse = get_users(
			array(
				'meta_key'   => '_wcb_blocked', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- indexed key, bounded result.
				'meta_value' => (string) $viewer_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- exact match, bounded.
				'fields'     => 'ID',
				'number'     => 500,
			)
		);

		$ids = array_values( array_unique( array_filter( array_merge( $forward, array_map( 'intval', $reverse ) ) ) ) );

		self::$cache[ $viewer_id ] = $ids;
		return $ids;
	}

	/**
	 * Load many viewers' lists in two queries, for a background batch that
	 * checks one job against many members.
	 *
	 * @since 1.8.7
	 *
	 * @param array<int> $viewer_ids Member IDs.
	 * @return void
	 */
	public static function prime( array $viewer_ids ): void {
		$viewer_ids = array_values( array_unique( array_filter( array_map( 'intval', $viewer_ids ) ) ) );
		if ( ! $viewer_ids ) {
			return;
		}

		global $wpdb;
		$ids = implode( ',', $viewer_ids );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers only; a batch must see blocks made since the last one.
		$forward = (array) $wpdb->get_results( "SELECT user_id AS viewer, meta_value AS other FROM {$wpdb->usermeta} WHERE meta_key = '_wcb_blocked' AND user_id IN ( {$ids} )" );
		$reverse = (array) $wpdb->get_results( "SELECT meta_value AS viewer, user_id AS other FROM {$wpdb->usermeta} WHERE meta_key = '_wcb_blocked' AND meta_value IN ( '" . implode( "','", $viewer_ids ) . "' )" );
		// phpcs:enable
		$lists = array_fill_keys( $viewer_ids, array() );
		foreach ( array_merge( $forward, $reverse ) as $row ) {
			$lists[ (int) $row->viewer ][ (int) $row->other ] = (int) $row->other;
		}
		self::$cache = array_map( 'array_values', $lists ) + self::$cache;
	}

	/**
	 * Whether a viewer must not see content authored by a given member.
	 *
	 * @since 1.7.0
	 *
	 * @param int $viewer_id Current user ID.
	 * @param int $author_id Author of the content.
	 * @return bool
	 */
	public static function is_hidden( int $viewer_id, int $author_id ): bool {
		return $author_id > 0 && in_array( $author_id, self::hidden_author_ids( $viewer_id ), true );
	}

	/**
	 * Query arguments that leave out content the viewer must not see. The
	 * condition is in the query, so totals and pages match the rows.
	 *
	 * @since 1.8.7
	 *
	 * @param array<string, mixed> $args      WP_Query or get_posts() arguments.
	 * @param int                  $viewer_id Current user ID.
	 * @return array<string, mixed>
	 */
	public static function exclude( array $args, int $viewer_id ): array {
		$hidden = self::hidden_author_ids( $viewer_id );
		if ( $hidden ) {
			$args['author__not_in'] = array_values( array_unique( array_merge( (array) ( $args['author__not_in'] ?? array() ), $hidden ) ) );
		}
		return $args;
	}

	/**
	 * A member's saved jobs or companies that have a page they may open, in the
	 * order they were saved. Every list and every count of them uses this.
	 *
	 * A save that is left out (an employer blocked, a job back in review) is
	 * kept, so it returns after an unblock or once it is live again.
	 *
	 * @since 1.8.7
	 *
	 * @param int    $user_id   Member who saved them.
	 * @param string $post_type wcb_job or wcb_company.
	 * @return int[]
	 */
	public static function saved_ids( int $user_id, string $post_type ): array {
		$is_job = 'wcb_job' === $post_type;
		$saved  = array_unique( array_map( 'intval', (array) get_user_meta( $user_id, $is_job ? '_wcb_bookmark' : '_wcb_company_bookmark', false ) ) );
		if ( ! $saved ) {
			return array();
		}
		// Ordered here, not in SQL, so 2,000 saves do not become a 2,000-part ORDER BY.
		$shown = get_posts(
			self::exclude(
				array(
					'post_type'   => $post_type,
					'post_status' => $is_job ? \WCB\Modules\Jobs\JobsMeta::VIEWABLE_STATUSES : 'publish',
					'include'     => $saved,
					'fields'      => 'ids',
					'orderby'     => 'none',
				),
				$user_id
			)
		);
		return array_values( array_intersect( $saved, $shown ) );
	}
}
