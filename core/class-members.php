<?php
/**
 * Employers and candidates as an administrator manages them: the admin lists
 * and the abilities both use it.
 *
 * @package WP_Career_Board
 * @since   1.9.0
 */

declare( strict_types=1 );

namespace WCB\Core;

use WCB\Modules\Moderation\ModerationModule;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Find members, suspend and restore them, and dismiss the reports about them.
 * Who may do it is the caller's check.
 *
 * @since 1.9.0
 */
final class Members {

	/**
	 * Kind of member and its role.
	 */
	public const ROLES = array(
		'employer'  => 'wcb_employer',
		'candidate' => 'wcb_candidate',
	);

	/**
	 * Narrower lists, by the user meta that marks them.
	 */
	public const VIEWS = array(
		'reported'  => array(
			'key'   => '_wcb_member_flag_status',
			'value' => 'open',
		),
		'suspended' => array(
			'key'   => '_wcb_employer_banned',
			'value' => '1',
		),
	);

	/**
	 * WP_User_Query args for one kind of member.
	 *
	 * @since 1.9.0
	 *
	 * @param string $kind   Key of ROLES.
	 * @param string $search Part of a name, login or email; for employers the company name too.
	 * @param string $view   'reported', 'suspended', or '' for everyone.
	 * @return array<string, mixed>
	 */
	public static function query_args( string $kind, string $search = '', string $view = '' ): array {
		$args = array( 'role__in' => array( self::ROLES[ $kind ] ) );
		if ( '' !== $search ) {
			$by_name = array(
				'search'         => '*' . $search . '*',
				'search_columns' => array( 'user_login', 'user_email', 'display_name' ),
			);
			if ( 'employer' === $kind ) {
				$found           = get_users( $args + $by_name + array( 'fields' => 'ID' ) );
				$found           = array_unique( array_merge( array_map( 'intval', $found ), self::by_company_name( $search ) ) );
				$args['include'] = $found ? array_values( $found ) : array( 0 ); // An empty include lists everyone.
			} else {
				$args += $by_name;
			}
		}
		if ( isset( self::VIEWS[ $view ] ) ) {
			$args['meta_query'] = array( self::VIEWS[ $view ] ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- paged, one indexed key.
		}
		return $args;
	}

	/**
	 * Users linked to a company whose name holds the words.
	 *
	 * @param string $search Part of the company name.
	 * @return int[]
	 */
	private static function by_company_name( string $search ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT m.user_id FROM {$wpdb->usermeta} m JOIN {$wpdb->posts} p ON p.ID = m.meta_value
				 WHERE m.meta_key = '_wcb_company_id' AND p.post_type = 'wcb_company' AND p.post_status != 'trash' AND p.post_title LIKE %s",
				'%' . $wpdb->esc_like( $search ) . '%'
			)
		);
		return array_map( 'intval', $ids );
	}

	/**
	 * One page of members with what the admin lists show about each.
	 *
	 * @since 1.9.0
	 *
	 * @param array<string, mixed> $input kind, search, view, page, per_page.
	 * @return array<string, mixed>
	 */
	public static function find( array $input ): array {
		$per_page = (int) ( $input['per_page'] ?? 20 );
		$page     = (int) ( $input['page'] ?? 1 );
		$query    = new \WP_User_Query(
			self::query_args( (string) $input['kind'], (string) ( $input['search'] ?? '' ), (string) ( $input['view'] ?? '' ) ) + array(
				'orderby' => 'registered',
				'order'   => 'DESC',
				'number'  => $per_page,
				'offset'  => ( $page - 1 ) * $per_page,
			)
		);
		$total    = (int) $query->get_total();
		return array(
			'members'  => array_map( array( self::class, 'row' ), $query->get_results() ),
			'total'    => $total,
			'pages'    => (int) ceil( $total / $per_page ),
			'has_more' => $page * $per_page < $total,
		);
	}

	/**
	 * A member in results.
	 *
	 * @param \WP_User $user User.
	 * @return array<string, mixed>
	 */
	private static function row( \WP_User $user ): array {
		$row = array(
			'id'           => $user->ID,
			'name'         => \WCB\Core\Text::title( $user->display_name ),
			'email'        => $user->user_email,
			'registered'   => $user->user_registered,
			'company_id'   => (int) get_user_meta( $user->ID, '_wcb_company_id', true ),
			'suspended'    => Access::is_banned( $user->ID ),
			'open_reports' => ModerationModule::open_member_reports( $user->ID ),
		);

		/**
		 * Filter a member in the administrator's member list.
		 *
		 * @since 1.9.0
		 *
		 * @param array<string, mixed> $row  Member.
		 * @param \WP_User             $user User.
		 */
		return (array) apply_filters( 'wcb_member_row', $row, $user );
	}

	/**
	 * Suspend, restore, or dismiss the open reports about one member.
	 *
	 * Suspending hides an employer's jobs and company page (HiddenContent, on
	 * the flag) and stops everything the member can do on the board.
	 *
	 * @since 1.9.0
	 *
	 * @param string $action  suspend, restore or dismiss_reports.
	 * @param int    $user_id Member.
	 * @param string $kind    Key of ROLES when the caller knows it; '' reads it from the roles.
	 * @return true|\WP_Error
	 */
	public static function run( string $action, int $user_id, string $kind = '' ): bool|\WP_Error {
		$user = get_userdata( $user_id );
		if ( '' === $kind && $user ) {
			$kind = (string) key( array_intersect( self::ROLES, (array) $user->roles ) );
		}
		if ( ! $user || ! isset( self::ROLES[ $kind ] ) ) {
			return new \WP_Error( 'wcb_not_found', __( 'No employer or candidate found with that ID.', 'wp-career-board' ), array( 'status' => 404 ) );
		}
		if ( get_current_user_id() === $user_id ) {
			return new \WP_Error( 'wcb_member_is_you', __( 'You cannot do this to your own account.', 'wp-career-board' ), array( 'status' => 409 ) );
		}
		if ( 'dismiss_reports' === $action ) {
			ModerationModule::resolve_member_flags( $user_id );
			return true;
		}
		$employer = 'employer' === $kind;
		if ( 'suspend' === $action ) {
			update_user_meta( $user_id, '_wcb_employer_banned', '1' );
			$employer ? do_action( 'wcb_employer_banned', $user_id ) : do_action( 'wcb_member_suspended', $user_id );
		} else {
			delete_user_meta( $user_id, '_wcb_employer_banned' );
			$employer ? do_action( 'wcb_employer_unbanned', $user_id ) : do_action( 'wcb_member_unsuspended', $user_id );
		}
		return true;
	}
}
