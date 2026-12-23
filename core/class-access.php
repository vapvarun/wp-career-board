<?php
/**
 * Who may do what on the job board.
 *
 * @package WP_Career_Board
 * @since   1.8.7
 */

declare( strict_types=1 );

namespace WCB\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one permission check every screen, block and REST route asks.
 *
 * These are permissions, not actions. The actions an administrator's AI tool
 * can run are in WCB\Core\Abilities.
 *
 * @since 1.8.7
 */
final class Access {

	/**
	 * Permission name => the capability behind it and, for candidate actions,
	 * whether any signed-in member qualifies (see candidate_gate()).
	 */
	private const RULES = array(
		'wcb/post-jobs'                  => array( 'wcb_post_jobs', false ),
		'wcb/manage-company'             => array( 'wcb_manage_company', false ),
		'wcb/view-applications'          => array( 'wcb_view_applications', false ),
		'wcb/access-employer-dashboard'  => array( 'wcb_access_employer_dashboard', false ),
		'wcb/moderate-jobs'              => array( 'wcb_moderate_jobs', false ),
		'wcb/manage-settings'            => array( 'manage_options', false ),
		'wcb/view-analytics'             => array( 'manage_options', false ),
		'wcb/apply-jobs'                 => array( 'wcb_apply_jobs', true ),
		'wcb/manage-resume'              => array( 'wcb_manage_resume', true ),
		'wcb/bookmark-jobs'              => array( 'wcb_bookmark_jobs', true ),
		'wcb/access-candidate-dashboard' => array( 'wcb_access_candidate_dashboard', true ),
		'wcb/withdraw-application'       => array( 'wcb_withdraw_application', true ),
	);

	/**
	 * Whether the current user has a job board permission.
	 *
	 * @since 1.8.7
	 *
	 * @param string $name Permission name, e.g. `wcb/post-jobs`.
	 * @return bool
	 */
	public static function can( string $name ): bool {
		/**
		 * Filter the job board permissions.
		 *
		 * Add one: `$rules['my/permission'] = array( 'my_capability', false );`
		 * The second value is true for something any signed-in member may do
		 * as a candidate.
		 *
		 * @since 1.8.7
		 *
		 * @param array<string, array{0: string, 1: bool}> $rules Name => capability, candidate action.
		 */
		$rule = ( (array) apply_filters( 'wcb_access_rules', self::RULES ) )[ $name ] ?? null;
		if ( is_array( $rule ) ) {
			return empty( $rule[1] ) ? self::gate( (string) $rule[0] ) : self::candidate_gate( (string) $rule[0] );
		}

		// A name from outside: a Pro older than 1.8.7 still registers its permissions as abilities.
		$ability = function_exists( 'wp_has_ability' ) && wp_has_ability( $name ) ? wp_get_ability( $name ) : null;
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- a capability name passed by the caller.
		return $ability ? true === $ability->check_permissions() : current_user_can( $name );
	}

	/**
	 * Whether an administrator has banned (suspended) this member.
	 *
	 * Pre-1.8.0 deletion requests locked through the same flag; they carry a
	 * schedule but no lock key and are not a ban.
	 *
	 * @since 1.8.2
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function is_banned( int $user_id ): bool {
		if ( '1' !== (string) get_user_meta( $user_id, '_wcb_employer_banned', true ) ) {
			return false;
		}
		$scheduled = '' !== (string) get_user_meta( $user_id, \WCB\Modules\Account\AccountDeletionService::META_SCHEDULED, true );
		return ! ( $scheduled && ! metadata_exists( 'user', $user_id, \WCB\Modules\Account\AccountDeletionService::META_LOCKED ) );
	}

	/**
	 * Whether a suspension leaves this capability available.
	 *
	 * An administrator's ban (`_wcb_employer_banned`) removes everything. A
	 * member who scheduled their own deletion is locked too, but keeps
	 * dashboard access so they can reach the screen that cancels it. The two
	 * are separate flags since 1.8.0: sharing one meant cancelling a deletion
	 * lifted an administrator's ban.
	 *
	 * @since 1.8.0
	 *
	 * @param \WP_User $user Current user.
	 * @param string   $cap  Capability being checked.
	 * @return bool
	 */
	private static function member_may( \WP_User $user, string $cap ): bool {
		if ( self::is_banned( $user->ID ) ) {
			return false;
		}
		$scheduled = '' !== (string) get_user_meta( $user->ID, \WCB\Modules\Account\AccountDeletionService::META_SCHEDULED, true );
		if ( $scheduled || '1' === (string) get_user_meta( $user->ID, \WCB\Modules\Account\AccountDeletionService::META_LOCKED, true ) ) {
			return 'wcb_access_candidate_dashboard' === $cap;
		}
		return true;
	}

	/**
	 * Permission chokepoint for every WCB ability.
	 *
	 * Encapsulates the three checks every ability needs:
	 *   1. A logged-in user exists (anonymous requests fail closed).
	 *   2. The user is not under an active employer ban — the
	 *      `_wcb_employer_banned = '1'` user-meta strips every WCB ability
	 *      regardless of cap. Closes the gap where banning an employer
	 *      via admin persisted the meta but never enforced it (Basecamp
	 *      9874928178).
	 *   3. The user has either the specific cap OR the `manage_options`
	 *      admin fallback.
	 *
	 * Cross-cutting checks (rate-limits, soft-deletes, account holds)
	 * extend this method. Do NOT duplicate the shape across individual
	 * permission_callbacks — every ability routes through here.
	 *
	 * @since 1.1.1
	 *
	 * @param string $cap Plugin-specific capability name (e.g. `wcb_post_jobs`).
	 * @return bool
	 */
	private static function gate( string $cap ): bool {
		$user = wp_get_current_user();
		if ( ! $user || 0 === $user->ID ) {
			return false;
		}

		if ( ! self::member_may( $user, $cap ) ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- $cap is a plugin-registered cap.
		return $user->has_cap( $cap ) || $user->has_cap( 'manage_options' );
	}

	/**
	 * Capability gate for the candidate-side experience (apply, resume, bookmark,
	 * candidate dashboard, withdraw).
	 *
	 * By default ANY logged-in member is treated as a candidate: jobs and resumes
	 * are commonly a side-feature of a community site, so members register as plain
	 * members and never receive an explicit `wcb_candidate` role. Sites that DO want
	 * to reserve the candidate experience for the role can opt in via the
	 * `candidate_requires_role` option or the `wcb_candidate_requires_role` filter,
	 * which restores the strict cap check. Banned employers stay denied either way.
	 *
	 * @since 1.3.1
	 *
	 * @param string $cap Plugin-specific candidate capability (e.g. `wcb_apply_jobs`).
	 * @return bool
	 */
	private static function candidate_gate( string $cap ): bool {
		$user = wp_get_current_user();
		if ( ! $user || 0 === $user->ID ) {
			return false;
		}

		if ( ! self::member_may( $user, $cap ) ) {
			return false;
		}

		/**
		 * Whether the candidate experience requires the explicit `wcb_candidate`
		 * role/cap. Defaults to the `candidate_requires_role` option (off), so any
		 * logged-in member can apply out of the box.
		 *
		 * @since 1.3.1
		 *
		 * @param bool $require_role True to restrict to the candidate cap.
		 */
		$require_role = (bool) apply_filters(
			'wcb_candidate_requires_role',
			\WCB\Admin\Settings::bool( 'candidate_requires_role', false )
		);

		if ( $require_role ) {
			// phpcs:ignore WordPress.WP.Capabilities.Unknown -- $cap is a plugin-registered cap.
			return $user->has_cap( $cap ) || $user->has_cap( 'manage_options' );
		}

		// Employers hire, they don't apply: a member who posts jobs needs the
		// candidate cap too (admins keep it for testing).
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- plugin-registered caps.
		if ( $user->has_cap( 'wcb_post_jobs' ) && ! $user->has_cap( 'wcb_apply_jobs' ) && ! $user->has_cap( 'manage_options' ) ) {
			return false;
		}

		return true;
	}
}
