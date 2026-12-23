<?php
/**
 * Member blocking — the read side.
 *
 * Blocks are `_wcb_blocked` user-meta, written by MembersEndpoint and undone
 * by Blocks::unblock(). This is the shared read helper the list endpoints use to
 * hide a blocked member's content from the blocker. A community plugin adds its
 * own blocks through two filters (see prime() and blocked_by()). Blocking is treated as MUTUAL: if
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

		if ( ! isset( self::$cache[ $viewer_id ] ) ) {
			self::prime( array( $viewer_id ) );
		}
		return self::$cache[ $viewer_id ];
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
			$lists[ (int) $row->viewer ][] = (int) $row->other;
		}

		/**
		 * Filter who each viewer must not see, and who must not see them.
		 *
		 * For a community plugin with its own block list (BuddyNext): add the
		 * members blocked there, in both directions, so one block hides jobs,
		 * companies and resumes here too. Called once for all viewers of a batch,
		 * so answer with one query. Keep the keys.
		 *
		 * @since 1.8.7
		 *
		 * @param array<int, int[]> $lists Hidden member IDs, keyed by viewer ID.
		 */
		$answer = (array) apply_filters( 'wcb_hidden_author_ids', $lists );
		foreach ( $lists as $viewer => $own ) {
			$hidden                 = array_map( 'intval', array_filter( (array) ( $answer[ $viewer ] ?? $own ), 'is_numeric' ) );
			self::$cache[ $viewer ] = array_values( array_diff( array_unique( $hidden ), array( 0, $viewer ) ) );
		}
	}

	/**
	 * The members this member blocked, one way: their own Blocked list. Who
	 * blocked them is never part of it.
	 *
	 * @since 1.8.7
	 *
	 * @param int $user_id Member.
	 * @return int[]
	 */
	public static function blocked_by( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		$ids = array_map( 'intval', (array) get_user_meta( $user_id, '_wcb_blocked', false ) );

		/**
		 * Filter the members a member blocked, as their Blocked list shows them.
		 *
		 * For a community plugin with its own block list: add the members they
		 * blocked there, never the ones who blocked them. Deleted accounts are
		 * left out afterwards.
		 *
		 * @since 1.8.7
		 *
		 * @param int[] $ids     Members blocked in Career Board.
		 * @param int   $user_id The member who blocked them.
		 */
		$ids = array_map( 'intval', array_filter( (array) apply_filters( 'wcb_blocked_member_ids', $ids, $user_id ), 'is_numeric' ) );
		$ids = array_diff( array_unique( $ids ), array( 0, $user_id ) );
		if ( ! $ids ) {
			return array();
		}
		$there = array_map(
			'intval',
			get_users(
				array(
					'include' => $ids,
					'fields'  => 'ID',
				)
			)
		);
		return array_values( array_intersect( $ids, $there ) );
	}

	/**
	 * Undo a block. Safe when there is none here: the community plugin may
	 * hold it, and hears about the unblock through the action.
	 *
	 * @since 1.8.7
	 *
	 * @param int $blocker_id Member unblocking.
	 * @param int $blocked_id Member being unblocked.
	 * @return void
	 */
	public static function unblock( int $blocker_id, int $blocked_id ): void {
		delete_user_meta( $blocker_id, '_wcb_blocked', $blocked_id );
		unset( self::$cache[ $blocker_id ], self::$cache[ $blocked_id ] );
		do_action( 'wcb_member_unblocked', $blocker_id, $blocked_id );
	}

	/**
	 * What a member reads before they block someone. Plain text.
	 *
	 * @since 1.8.7
	 *
	 * @return string
	 */
	public static function question(): string {
		/**
		 * Filter what a member reads before they block someone. Plain text.
		 *
		 * For a plugin that makes a block reach further than Career Board.
		 *
		 * @since 1.8.7
		 *
		 * @param string $message The text.
		 */
		return (string) apply_filters( 'wcb_block_member_message', __( "You will not see each other's jobs, companies or resumes. You can unblock them in Settings.", 'wp-career-board' ) );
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
	 * A member's saved jobs, companies or resumes that have a page they may open, in the
	 * order they were saved. Every list and every count of them uses this.
	 *
	 * A save that is left out (an employer blocked, a job back in review) is
	 * kept, so it returns after an unblock or once it is live again.
	 *
	 * @since 1.8.7
	 *
	 * @param int    $user_id   Member who saved them.
	 * @param string $post_type wcb_job, wcb_company or wcb_resume (what the current user may read).
	 * @return int[]
	 */
	public static function saved_ids( int $user_id, string $post_type ): array {
		$is_job = 'wcb_job' === $post_type;
		$keys   = array(
			'wcb_job'    => '_wcb_bookmark',
			'wcb_resume' => '_wcb_resume_bookmark',
		);
		$saved  = array_unique( array_map( 'intval', (array) get_user_meta( $user_id, $keys[ $post_type ] ?? '_wcb_company_bookmark', false ) ) );
		if ( ! $saved ) {
			return array();
		}
		if ( 'wcb_resume' === $post_type ) {
			return \WCB\Modules\Candidates\CandidatesModule::readable_resumes( $saved );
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
