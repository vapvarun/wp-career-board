<?php
/**
 * Hidden content - take a member's listings off the site and put them back.
 *
 * @package WP_Career_Board
 * @since   1.8.0
 */

declare( strict_types=1 );

namespace WCB\Modules\Moderation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hides jobs, company pages and resumes, remembering what each one was.
 *
 * Three reasons hide content: a ban (every public post the member authored,
 * restored exactly on unban, owner decision D10), a member's account paused
 * for deletion (restored when they cancel) and reports (a job that reached
 * the auto-hide threshold, restored when the flags are dismissed).
 * A hidden post keeps its original status in `_wcb_hidden_status` and the
 * reason in `_wcb_hidden_by`, so a restore only undoes its own hide.
 *
 * @since 1.8.0
 */
final class HiddenContent {

	/**
	 * Post meta: the status the post had before it was hidden.
	 *
	 * @var string
	 */
	public const META_STATUS = '_wcb_hidden_status';

	/**
	 * Post meta: why it was hidden ('ban', 'deletion' or 'reports').
	 *
	 * @var string
	 */
	public const META_BY = '_wcb_hidden_by';

	/**
	 * Public post types a member owns.
	 *
	 * @var string[]
	 */
	private const POST_TYPES = array( 'wcb_job', 'wcb_company', 'wcb_resume' );

	/**
	 * The ban flag every ban writer sets (Employers and Candidates lists).
	 *
	 * @var string
	 */
	private const BAN_META = '_wcb_employer_banned';

	/**
	 * Users WordPress is deleting right now: core deletes every one of their meta
	 * rows, ban flag included, and that is not an unban.
	 * @var array<int, true>
	 */
	private static array $deleting = array();

	/**
	 * Hook the ban flag itself, so every writer hides and restores.
	 *
	 * @return void
	 */
	public static function boot(): void {
		add_action( 'added_user_meta', array( self::class, 'on_ban_set' ), 10, 4 );
		add_action( 'updated_user_meta', array( self::class, 'on_ban_set' ), 10, 4 );
		add_action( 'deleted_user_meta', array( self::class, 'on_ban_lifted' ), 10, 3 );
		add_action(
			'delete_user',
			static function ( int $user_id ): void {
				self::$deleting[ $user_id ] = true;
			},
			1
		);
		// Before core publishes it (priority 10).
		add_action( 'publish_future_post', array( self::class, 'hold_scheduled' ), 1 );
		// Someone changed a hidden post's status by hand (approved, trashed,
		// edited): it is theirs now, never ours to restore.
		add_action(
			'transition_post_status',
			static function ( string $new_status, string $old_status, \WP_Post $post ): void {
				if ( $new_status !== $old_status && in_array( $post->post_type, self::POST_TYPES, true ) ) {
					delete_post_meta( $post->ID, self::META_STATUS );
					delete_post_meta( $post->ID, self::META_BY );
				}
			},
			10,
			3
		);
	}

	/**
	 * A member was banned: hide their live, pending and scheduled posts.
	 *
	 * @param int|array $meta_id Meta ID(s).
	 * @param int       $user_id User.
	 * @param string    $key     Meta key.
	 * @param mixed     $value   Meta value.
	 * @return void
	 */
	public static function on_ban_set( $meta_id, int $user_id, string $key, $value ): void {
		unset( $meta_id );
		if ( self::BAN_META === $key && '1' === (string) $value ) {
			self::hide_member( $user_id, 'ban' );
		}
	}

	/**
	 * A ban was lifted: put back exactly what the ban hid.
	 *
	 * @param array  $meta_ids Meta IDs.
	 * @param int    $user_id  User.
	 * @param string $key      Meta key.
	 * @return void
	 */
	public static function on_ban_lifted( array $meta_ids, int $user_id, string $key ): void {
		unset( $meta_ids );
		if ( self::BAN_META === $key && ! isset( self::$deleting[ $user_id ] ) ) {
			self::restore_member( $user_id, 'ban' );
		}
	}

	/**
	 * A scheduled post whose author's account is paused does not go live, also when its page of the pause has not run yet.
	 *
	 * @since 1.9.3
	 *
	 * @param int $post_id Post about to be published.
	 * @return void
	 */
	public static function hold_scheduled( $post_id ): void {
		$post = get_post( (int) $post_id );
		if ( $post instanceof \WP_Post && in_array( $post->post_type, self::POST_TYPES, true ) && self::paused( $post ) ) {
			self::hide( array( $post->ID ), 'deletion', 'draft' );
		}
	}

	/**
	 * Whether a paused account keeps this post off the site. A company someone else also runs stays.
	 *
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	private static function paused( \WP_Post $post ): bool {
		$author = (int) $post->post_author;
		return \WCB\Modules\Account\AccountDeletionService::is_paused( $author )
			&& ! ( 'wcb_company' === $post->post_type && isset( \WCB\Modules\Employers\EmployersModule::shared_companies( $author )[ $post->ID ] ) );
	}

	/**
	 * Take a member's live, pending and scheduled jobs, company pages and resumes off the site. A company someone else also runs
	 * stays online while its author waits to be deleted; a ban still hides it.
	 *
	 * @since 1.9.1
	 *
	 * @param int    $user_id Member.
	 * @param string $by      Reason: 'ban' or 'deletion' (a paused account).
	 * @param int    $limit   Posts this call hides; -1 for all. The account-deletion job pages with it.
	 * @return bool Whether a full page was hidden, so more may be left.
	 */
	public static function hide_member( int $user_id, string $by, int $limit = -1 ): bool {
		$ids = get_posts(
			array(
				// A paused account's applications leave employers' lists too (deletion standard); a ban keeps them.
				'post_type'      => 'deletion' === $by ? array_merge( self::POST_TYPES, array( 'wcb_application' ) ) : self::POST_TYPES,
				'post_status'    => array( 'publish', 'pending', 'future' ),
				'author'         => $user_id,
				'post__not_in'   => 'deletion' === $by ? array_keys( \WCB\Modules\Employers\EmployersModule::shared_companies( $user_id ) ) : array(), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- a member's own few companies.
				'fields'         => 'ids',
				'posts_per_page' => $limit, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- one member's posts.
				'no_found_rows'  => true,
				// Resumes, jobs and company pages before applications: what the public sees goes first.
				'orderby'        => array(
					'type' => 'DESC',
					'ID'   => 'ASC',
				),
				// Not hidden already (say by reports): hide() leaves those alone, so a page must not count them.
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => self::META_BY,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);
		self::hide( $ids, $by, 'draft' );
		return $limit > 0 && count( $ids ) === $limit;
	}

	/**
	 * Put back the member's posts hidden for this reason.
	 *
	 * @since 1.9.1
	 *
	 * @param int    $user_id Member.
	 * @param string $by      Reason: 'ban' or 'deletion'.
	 * @param int    $limit   Posts this call restores; -1 for all. The account-deletion job pages with it.
	 * @return bool Whether a full page was restored, so more may be left.
	 */
	public static function restore_member( int $user_id, string $by, int $limit = -1 ): bool {
		$ids = get_posts(
			array(
				'post_type'      => array_merge( self::POST_TYPES, array( 'wcb_application' ) ),
				'post_status'    => 'any',
				'author'         => $user_id,
				'fields'         => 'ids',
				'posts_per_page' => $limit, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- one member's posts.
				'no_found_rows'  => true,
				'meta_key'       => self::META_BY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => $by, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		self::restore( $ids, $by );
		return $limit > 0 && count( $ids ) === $limit;
	}

	/**
	 * Hide live, pending or scheduled posts.
	 *
	 * @param int[]  $ids Post IDs.
	 * @param string $by  Reason: 'ban', 'deletion' or 'reports'.
	 * @param string $to  Status while hidden: 'draft' (ban) or 'pending' (awaiting review).
	 * @return void
	 */
	public static function hide( array $ids, string $by, string $to ): void {
		global $wpdb;
		$changed = array();
		// 500 posts a round, a few queries each: a member with thousands of posts pauses in one request.
		foreach ( array_chunk( array_values( array_unique( array_map( 'intval', $ids ) ) ), 500 ) as $chunk ) {
			$in = implode( ',', $chunk );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers only; see changed().
			// Live, pending or scheduled, and not hidden already (say by reports): that reason stays, so its own restore still works.
			$live = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.ID IN ( {$in} ) AND p.post_status IN ( 'publish', 'pending', 'future' ) AND m.meta_id IS NULL", self::META_BY ) ) );
			if ( ! $live ) {
				continue;
			}
			$in = implode( ',', $live );
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->postmeta} ( post_id, meta_key, meta_value ) SELECT ID, %s, post_status FROM {$wpdb->posts} WHERE ID IN ( {$in} )", self::META_STATUS ) );
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->postmeta} ( post_id, meta_key, meta_value ) SELECT ID, %s, %s FROM {$wpdb->posts} WHERE ID IN ( {$in} )", self::META_BY, $by ) );
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_status = %s WHERE ID IN ( {$in} )", $to ) );
			// phpcs:enable
			$changed = array_merge( $changed, $live );
		}
		self::changed( $changed );
	}

	/**
	 * Restore posts this reason hid, unless someone has changed them since.
	 *
	 * @param int[]  $ids Post IDs.
	 * @param string $by  Reason: 'ban', 'deletion' or 'reports'.
	 * @return void
	 */
	public static function restore( array $ids, string $by ): void {
		global $wpdb;
		$changed = array();
		foreach ( array_chunk( array_values( array_unique( array_map( 'intval', $ids ) ) ), 500 ) as $chunk ) {
			$in = implode( ',', $chunk );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers only; see changed().
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT p.ID, p.post_author, s.meta_value AS was FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} b ON b.post_id = p.ID AND b.meta_key = %s AND b.meta_value = %s LEFT JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = %s WHERE p.ID IN ( {$in} )", self::META_BY, $by, self::META_STATUS ) );
			$to   = array();
			foreach ( $rows as $row ) {
				// This reason ended, but the member is banned or their account is paused: that holds it now.
				$post = get_post( (int) $row->ID );
				if ( 'ban' !== $by && get_user_meta( (int) $row->post_author, self::BAN_META, true ) ) {
					$status = 'ban';
				} elseif ( 'deletion' !== $by && $post instanceof \WP_Post && self::paused( $post ) ) {
					$status = 'deletion';
				} else {
					$status = '' !== (string) $row->was ? (string) $row->was : 'publish';
				}
				$to[ $status ][] = (int) $row->ID;
			}
			foreach ( $to as $status => $group ) {
				$in = implode( ',', $group );
				if ( in_array( $status, array( 'ban', 'deletion' ), true ) ) {
					$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_key = %s AND post_id IN ( {$in} )", $status, self::META_BY ) );
					$wpdb->query( "UPDATE {$wpdb->posts} SET post_status = 'draft' WHERE ID IN ( {$in} )" );
				} else {
					$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ( %s, %s ) AND post_id IN ( {$in} )", self::META_STATUS, self::META_BY ) );
					$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_status = %s WHERE ID IN ( {$in} )", $status ) );
				}
				$changed = array_merge( $changed, $group );
			}
			// phpcs:enable
		}
		self::changed( $changed );
		// WordPress spent the publish event of a post whose date passed while it was hidden: schedule it again, so it
		// goes live the normal way (credits, emails) instead of staying scheduled for good.
		foreach ( $changed as $id ) {
			$post = get_post( $id );
			if ( $post instanceof \WP_Post && 'future' === $post->post_status ) {
				wp_clear_scheduled_hook( 'publish_future_post', array( $post->ID ) );
				wp_schedule_single_event( (int) strtotime( $post->post_date_gmt . ' GMT' ), 'publish_future_post', array( $post->ID ) );
			}
		}
	}

	/**
	 * Why a post is hidden: 'ban', 'deletion', 'reports' or '' when it is not.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public static function reason( int $post_id ): string {
		return (string) get_post_meta( $post_id, self::META_BY, true );
	}

	/**
	 * Refresh caches after a status change made without transition hooks.
	 *
	 * The change skips the status-transition hooks on purpose: they charge
	 * job credits, email employers and send job alerts, none of which a hide
	 * or a restore should do. The list caches (REST jobs and companies, the
	 * job feed, resumes) key their versions on save_post_{type}, whose other
	 * listeners are nonce-guarded or idempotent, so fire it once per type.
	 *
	 * @param int[] $ids Changed post IDs.
	 * @return void
	 */
	private static function changed( array $ids ): void {
		$fired = array();
		foreach ( $ids as $id ) {
			clean_post_cache( $id );
		}
		_prime_post_caches( $ids, false, false );
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}

			/**
			 * Fires for EVERY post a moderation hide or restore changed, after its status is written.
			 *
			 * The status is written with a direct query, so transition_post_status never runs, and save_post_{type}
			 * below fires once per post type for the whole batch. A listener that keeps a copy of the post elsewhere (a
			 * community feed card, a search row) needs this one: it can read the post's current status and sync.
			 *
			 * @since 1.8.6
			 *
			 * @param int      $post_id Post ID.
			 * @param \WP_Post $post    Post after the change.
			 */
			do_action( 'wcb_moderation_status_changed', (int) $post->ID, $post );

			if ( isset( $fired[ $post->post_type ] ) ) {
				continue;
			}
			$fired[ $post->post_type ] = true;
			do_action( "save_post_{$post->post_type}", $post->ID, $post, true ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own hook.
		}
	}
}
