<?php
/**
 * Boards module — registers wcb_board CPT and ensures a default board exists.
 *
 * @package WP_Career_Board
 * @since   1.0.0
 */

declare( strict_types=1 );

namespace WCB\Modules\Boards;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Boards module class.
 *
 * @since 1.0.0
 */
final class BoardsModule {

	/**
	 * Boot the module.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function boot(): void {
		add_action( 'init', array( $this, 'register_post_type' ) );
		add_action( 'init', array( self::class, 'ensure_default_board' ), 20 );
		add_action( 'save_post_wcb_job', array( self::class, 'stamp_default_board' ), 99 );
		// Core restores a trashed post as a draft; a draft board leaves the Boards
		// screen and the job forms, so a restored board comes back published.
		add_filter(
			'wp_untrash_post_status',
			static fn( string $status, int $post_id, string $previous ): string => 'wcb_board' === get_post_type( $post_id ) ? $previous : $status,
			10,
			3
		);
	}

	/**
	 * Store the default board on a job saved without one.
	 *
	 * A job with no board belongs to the default board, but the board filter
	 * and the Boards counts read the stored meta, so every save path (wp-admin,
	 * import, wp_insert_post) stores it. Runs late so a board chosen on the
	 * same save wins.
	 *
	 * @since 1.8.2
	 *
	 * @param int $job_id Job post ID.
	 * @return void
	 */
	public static function stamp_default_board( int $job_id ): void {
		$default = self::get_default_board_id();
		if ( $default > 0 && ! (int) get_post_meta( $job_id, '_wcb_board_id', true ) ) {
			update_post_meta( $job_id, '_wcb_board_id', $default );
		}
	}

	/**
	 * Register the wcb_board post type.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function register_post_type(): void {
		register_post_type(
			'wcb_board',
			array(
				'labels'                => array(
					'name'          => __( 'Job Boards', 'wp-career-board' ),
					'singular_name' => __( 'Job board', 'wp-career-board' ),
					'add_new_item'  => __( 'Add New Board', 'wp-career-board' ),
					'edit_item'     => __( 'Edit Board', 'wp-career-board' ),
				),
				'public'                => false,
				'show_ui'               => true,
				// In REST so the block editor's board picker can list boards,
				// but behind a custom controller that gates reads on edit_posts.
				// Core's default controller exposes any published post to
				// anonymous visitors regardless of public=false, which leaked
				// board id/title/slug; boards are admin-only config, not UGC.
				'show_in_rest'          => true,
				'rest_controller_class' => BoardRestController::class,
				'show_in_menu'          => false,
				'supports'              => array( 'title', 'custom-fields' ),
				'capability_type'       => array( 'wcb_board', 'wcb_boards' ),
				'map_meta_cap'          => true,
			)
		);
	}

	/**
	 * Ensures a default board exists on first run.
	 * Free plugin always has exactly one board (multi-board is Pro).
	 *
	 * Runs on every `init` as a self-heal, so it must be race-safe: a naive
	 * get_option-then-insert is a check-then-act race, and two concurrent
	 * post-activation requests both seeing the option empty would each insert
	 * a "Main Board" (the duplicate-board bug). `add_option()` is a single
	 * INSERT guarded by the unique `option_name` key, so exactly one of N
	 * racing requests wins the lock and creates the board.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function ensure_default_board(): void {
		if ( get_option( 'wcb_default_board_id', 0 ) ) {
			return;
		}

		// Atomic create-once lock — only the request that successfully inserts
		// this row proceeds; concurrent losers return immediately. Released
		// below so a failed insert can be retried on a later request.
		if ( ! add_option( 'wcb_default_board_lock', time(), '', false ) ) {
			return;
		}

		// Self-heal: adopt an existing board rather than create a duplicate
		// (covers sites that already have a board but lost the option row).
		$existing = get_posts(
			array(
				'post_type'      => 'wcb_board',
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);

		$board_id = (int) ( $existing[0] ?? 0 );
		if ( ! $board_id ) {
			$inserted = wp_insert_post(
				array(
					'post_type'   => 'wcb_board',
					'post_title'  => __( 'Main Board', 'wp-career-board' ),
					'post_status' => 'publish',
				)
			);
			if ( $inserted && ! is_wp_error( $inserted ) ) {
				$board_id = (int) $inserted;
			}
		}

		if ( $board_id ) {
			update_option( 'wcb_default_board_id', $board_id, false );
		}

		delete_option( 'wcb_default_board_lock' );
	}

	/**
	 * Get the default board ID.
	 *
	 * @since 1.0.0
	 * @return int
	 */
	public static function get_default_board_id(): int {
		$board_id = (int) get_option( 'wcb_default_board_id', 0 );
		// A deleted or trashed default board passes the role on to the oldest
		// live board, or a new Main Board, so new jobs never land on a dead
		// board (Basecamp 10439305049).
		if ( $board_id && ( 'wcb_board' !== get_post_type( $board_id ) || 'trash' === get_post_status( $board_id ) ) ) {
			delete_option( 'wcb_default_board_id' );
			self::ensure_default_board();
			$board_id = (int) get_option( 'wcb_default_board_id', 0 );
		}
		return $board_id;
	}

	/**
	 * The board a new job opens on: the site default, else the first option.
	 *
	 * @since 1.8.2
	 *
	 * @param array<int, array{id:int}> $board_options Boards the employer may post to.
	 * @return int
	 */
	public static function default_for( array $board_options ): int {
		$default = self::get_default_board_id();
		return $default > 0 ? $default : (int) ( $board_options[0]['id'] ?? 0 );
	}

	/**
	 * The boards an employer may post a job to.
	 *
	 * Multi-board is a Pro feature, so without Pro this is the default board
	 * only and the job forms hide their picker; boards left over from Pro keep
	 * their jobs. With Pro it is every published board, read in batches so no
	 * board falls off the list, narrowed by `wcb_board_options_for_employer`.
	 *
	 * @since 1.8.4
	 *
	 * @param int $user_id Employer user ID (0 if logged out).
	 * @return array<int, array{id:int, title:string}>
	 */
	public static function options_for_employer( int $user_id ): array {
		if ( ! apply_filters( 'wcb_pro_active', false ) ) {
			$default = self::get_default_board_id();
			return $default > 0 ? array(
				array(
					'id'    => $default,
					'title' => \WCB\Core\Text::title( (string) get_post_field( 'post_title', $default ) ),
				),
			) : array();
		}

		$options = array();
		$page    = 1;
		do {
			$boards = get_posts(
				array(
					'post_type'              => 'wcb_board',
					'post_status'            => 'publish',
					'posts_per_page'         => 100,
					'paged'                  => $page++,
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
					'orderby'                => array(
						'date' => 'DESC',
						'ID'   => 'DESC',
					),
				)
			);
			foreach ( $boards as $board ) {
				$options[] = array(
					'id'    => (int) $board->ID,
					'title' => \WCB\Core\Text::title( $board->post_title ),
				);
			}
			$full = 100 === count( $boards );
		} while ( $full );

		/**
		 * Filter the boards offered to an employer in the job forms.
		 *
		 * Pro's BP-group integration drops boards whose linked BuddyPress group
		 * the employer is not a member, mod or admin of.
		 *
		 * @since 1.1.1
		 *
		 * @param array<int,array{id:int,title:string}> $options Every published board.
		 * @param int                                   $user_id Employer user ID (0 if logged out).
		 */
		return (array) apply_filters( 'wcb_board_options_for_employer', $options, $user_id );
	}

	/**
	 * Forget cached meta for jobs whose board was changed with a direct query.
	 *
	 * A bulk UPDATE of _wcb_board_id skips update_post_meta(), so nothing
	 * clears the object cache. wp_cache_flush_group() is a no-op on drop-ins
	 * without group flush (several Redis and Memcached ones), which left moved
	 * jobs on the old board until the cache expired. This drops each job's
	 * meta entry and retires cached post queries, as core's own meta writes do.
	 *
	 * @since 1.8.3
	 *
	 * @param int[] $job_ids Jobs whose board changed.
	 * @return void
	 */
	public static function forget_job_meta( array $job_ids ): void {
		$job_ids = array_values( array_unique( array_map( 'intval', $job_ids ) ) );
		if ( array() === $job_ids ) {
			return;
		}
		wp_cache_delete_multiple( $job_ids, 'post_meta' );
		wp_cache_set_posts_last_changed();
	}
}
