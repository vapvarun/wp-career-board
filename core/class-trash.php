<?php
/**
 * The trash of jobs, companies and applications: the admin lists and the
 * abilities both use it.
 *
 * @package WP_Career_Board
 * @since   1.9.0
 */

declare( strict_types=1 );

namespace WCB\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Move to the trash, restore, and delete for good. Who may do it is the
 * caller's check.
 *
 * @since 1.9.0
 */
final class Trash {

	/**
	 * What can be trashed, as named to people, and its post type.
	 */
	public const TYPES = array(
		'job'         => 'wcb_job',
		'company'     => 'wcb_company',
		'application' => 'wcb_application',
	);

	/**
	 * TYPES with what Pro and other plugins add.
	 *
	 * @since 1.9.0
	 * @return array<string, string>
	 */
	public static function types(): array {
		/**
		 * Filter what can be moved to the trash, restored and deleted for good.
		 *
		 * @since 1.9.0
		 *
		 * @param array<string, string> $types Name => post type.
		 */
		return (array) apply_filters( 'wcb_trash_types', self::TYPES );
	}

	/**
	 * Run one of the three actions on one record.
	 *
	 * @since 1.9.0
	 *
	 * @param string $action trash, untrash or delete. Restore and delete take a record that is in the trash.
	 * @param string $type   Key of types().
	 * @param int    $id     Post ID.
	 * @return true|\WP_Error
	 */
	public static function run( string $action, string $type, int $id ): bool|\WP_Error {
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || ( self::types()[ $type ] ?? '' ) !== $post->post_type ) {
			return new \WP_Error( 'wcb_not_found', __( 'Nothing found with that ID.', 'wp-career-board' ), array( 'status' => 404 ) );
		}
		$in_trash = 'trash' === $post->post_status;
		if ( 'trash' !== $action && ! $in_trash ) {
			return new \WP_Error( 'wcb_not_in_trash', __( 'This is not in the trash.', 'wp-career-board' ), array( 'status' => 409 ) );
		}
		$done = match ( $action ) {
			'trash'   => $in_trash || wp_trash_post( $id ),
			'untrash' => wp_untrash_post( $id ),
			'delete'  => wp_delete_post( $id, true ),
			default   => false,
		};
		return $done ? true : new \WP_Error( 'wcb_not_done', __( 'That did not work. Please try again.', 'wp-career-board' ), array( 'status' => 500 ) );
	}
}
