<?php
/**
 * Applications postmeta registration.
 *
 * @package WP_Career_Board
 * @since   1.0.0
 */

declare( strict_types=1 );

namespace WCB\Modules\Applications;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers postmeta for the wcb_application CPT so values are exposed in the REST API.
 *
 * @since 1.0.0
 */
final class ApplicationsMeta {

	/**
	 * Boot the meta registration.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function boot(): void {
		add_action( 'init', array( $this, 'register_meta' ) );
		// Early, so WordPress formats and escapes the names like any other title.
		add_filter( 'the_title', array( self::class, 'named_title' ), 5, 2 );
		add_filter( 'edit_post_title', array( self::class, 'named_edit_title' ), 5, 2 );
	}

	/**
	 * Register each application postmeta key for REST API exposure.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function register_meta(): void {
		$meta_fields = array(
			'_wcb_job_id'       => array( 'type' => 'integer' ),
			'_wcb_candidate_id' => array( 'type' => 'integer' ),
			'_wcb_cover_letter' => array( 'type' => 'string' ),
			'_wcb_resume_id'    => array( 'type' => 'integer' ),
			'_wcb_status'       => array( 'type' => 'string' ),
			'_wcb_guest_name'   => array( 'type' => 'string' ),
			'_wcb_guest_email'  => array( 'type' => 'string' ),
		);

		foreach ( $meta_fields as $key => $schema ) {
			register_post_meta(
				'wcb_application',
				$key,
				array(
					'show_in_rest'  => true,
					'single'        => true,
					'type'          => $schema['type'],
					'auth_callback' => static function (): bool {
						return \WCB\Core\Access::can( 'wcb/view-applications' );
					},
				)
			);
		}
	}

	/**
	 * The title a new application is saved with. Erasing a person's data resets it.
	 *
	 * @since 1.9.0
	 *
	 * @param string $applicant Applicant's name.
	 * @param string $job_title Job title, as stored.
	 * @return string
	 */
	public static function post_title( string $applicant, string $job_title ): string {
		/* translators: 1: applicant's name, 2: job title */
		return sprintf( __( 'Application: %1$s for %2$s', 'wp-career-board' ), $applicant, $job_title );
	}

	/**
	 * Show an application saved before 1.9.0, titled with ids ("User 12 → Job 21"), by its names.
	 *
	 * Display only: the stored title stays. A title in any other form, and one whose job is gone
	 * without a trace, reads as stored.
	 *
	 * @since 1.9.1
	 *
	 * @param mixed $title   Title.
	 * @param mixed $post_id Post ID; some callers of the_title pass none.
	 * @return mixed
	 */
	public static function named_title( $title, $post_id = 0 ) {
		if ( ! is_string( $title ) || ! str_contains( $title, '→' ) || 'wcb_application' !== get_post_type( (int) $post_id ) ) {
			return $title;
		}
		$job_id = (int) get_post_meta( (int) $post_id, '_wcb_job_id', true );
		$job    = preg_match( '/→ \S+ ' . $job_id . '$/u', $title ) ? ApplicationLifecycle::job_title( (int) $post_id ) : '';
		return '' !== $job ? self::post_title( esc_html( self::admin_applicant( (int) $post_id )['name'] ), $job ) : $title;
	}

	/**
	 * The same for the wp-admin title box, which takes plain text.
	 *
	 * @since 1.9.1
	 *
	 * @param mixed $title   Stored title.
	 * @param mixed $post_id Post ID.
	 * @return mixed
	 */
	public static function named_edit_title( $title, $post_id = 0 ) {
		$named = self::named_title( $title, $post_id );
		return $named === $title ? $title : \WCB\Core\Text::title( $named );
	}

	/**
	 * Who applied, as the admin screens name them.
	 *
	 * One answer for the Applications list and the dashboard's Recent
	 * Applications: a member by display name, a guest by the name they gave
	 * (flagged so the screen can badge it), "Deleted candidate" for a member
	 * whose account deletion anonymised the application, and "(deleted)" when
	 * an account vanished without that. The dashboard called every guest "(deleted)".
	 *
	 * @since 1.8.3
	 *
	 * @param int $app_id Application ID.
	 * @return array{name:string, guest:bool, email:string, user:?\WP_User}
	 */
	public static function admin_applicant( int $app_id ): array {
		$user_id = (int) get_post_meta( $app_id, '_wcb_candidate_id', true );
		$user    = $user_id ? get_userdata( $user_id ) : false;
		if ( $user instanceof \WP_User ) {
			return array(
				'name'  => $user->display_name,
				'guest' => false,
				'email' => $user->user_email,
				'user'  => $user,
			);
		}
		// A deleted member's application is anonymised to candidate 0 too, but
		// they were a member, not a guest: no Guest badge, no Email Guest.
		if ( get_post_meta( $app_id, '_wcb_anonymised_at', true ) ) {
			return array(
				'name'  => __( 'Deleted candidate', 'wp-career-board' ),
				'guest' => false,
				'email' => '',
				'user'  => null,
			);
		}
		if ( 0 === $user_id ) {
			$name = (string) get_post_meta( $app_id, '_wcb_guest_name', true );
			return array(
				'name'  => '' !== $name ? $name : __( '(unknown)', 'wp-career-board' ),
				'guest' => true,
				'email' => (string) get_post_meta( $app_id, '_wcb_guest_email', true ),
				'user'  => null,
			);
		}
		return array(
			'name'  => __( '(deleted)', 'wp-career-board' ),
			'guest' => false,
			'email' => '',
			'user'  => null,
		);
	}
}
