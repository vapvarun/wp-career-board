<?php
/**
 * Account REST endpoint — current-user self-service for display name, email,
 * and password. Shared by the candidate and employer dashboard Account panels.
 *
 * @package WP_Career_Board
 * @since   1.2.0
 */

declare( strict_types=1 );

namespace WCB\Api\Endpoints;

use WCB\Api\RestController;

use WCB\Modules\Notifications\AbstractEmail;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read + update the logged-in user's own account.
 *
 * Always operates on the current user (no id in the route), so a candidate or
 * an employer hits the same endpoint. Writes are cookie-authenticated; core
 * enforces the X-WP-Nonce the dashboards already send.
 */
final class AccountEndpoint extends RestController {

	/**
	 * Register the account routes.
	 *
	 * @since 1.2.0
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/account',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_account' ),
					'permission_callback' => array( $this, 'logged_in_check' ),
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_account' ),
					'permission_callback' => array( $this, 'logged_in_check' ),
					'args'                => array(
						'display_name'     => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'email'            => array(
							'type'              => 'string',
							'sanitize_callback' => array( \WCB\Core\Text::class, 'email' ),
						),
						'current_password' => array(
							'type' => 'string',
						),
						'new_password'     => array(
							'type' => 'string',
						),
						'email_optout'     => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
					),
				),
			)
		);
	}

	/**
	 * Any logged-in user may read/update their own account.
	 *
	 * @since 1.2.0
	 * @return bool|\WP_Error
	 */
	public function logged_in_check(): bool|\WP_Error {
		return is_user_logged_in() ? true : $this->permission_error();
	}

	/**
	 * Return the current user's account fields.
	 *
	 * @since 1.2.0
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function get_account( \WP_REST_Request $request ): \WP_REST_Response {
		$user = wp_get_current_user();

		return rest_ensure_response(
			array(
				'display_name'  => \WCB\Core\Text::title( $user->display_name ),
				'email'         => $user->user_email,
				'email_optout'  => AbstractEmail::opted_out( $user->ID ),
				// What `email_optout` can hold, per side of hiring, as the two
				// dashboards list them (templates/parts/email-preferences.php).
				'email_choices' => array(
					'candidate' => self::email_choices( 'candidate' ),
					'employer'  => self::email_choices( 'employer' ),
				),
			)
		);
	}

	/**
	 * Optional emails for one side of hiring, as id and title.
	 *
	 * @since 1.8.7
	 *
	 * @param string $recipient 'candidate' or 'employer'.
	 * @return array<int, array{id:string,title:string}>
	 */
	private static function email_choices( string $recipient ): array {
		$choices = array();
		foreach ( AbstractEmail::optional_emails( $recipient ) as $id => $title ) {
			$choices[] = array(
				'id'    => (string) $id,
				'title' => $title,
			);
		}
		return $choices;
	}

	/**
	 * Update display name / email / password for the current user.
	 *
	 * Password changes require the current password and re-issue the auth cookie
	 * so the dashboard session survives (wp_update_user() invalidates session
	 * tokens on a password change). A fresh REST nonce is returned for the JS.
	 *
	 * @since 1.2.0
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_account( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$user_id = get_current_user_id();
		$user    = get_userdata( $user_id );
		$update  = array( 'ID' => $user_id );

		$display_name = $request->get_param( 'display_name' );
		if ( null !== $display_name && '' !== trim( (string) $display_name ) ) {
			$update['display_name'] = wp_slash( trim( (string) $display_name ) );
		}

		$email = $request->get_param( 'email' );
		if ( null !== $email && (string) $email !== $user->user_email ) {
			if ( ! is_email( $email ) ) {
				return new \WP_Error(
					'wcb_invalid_email',
					__( 'Please enter a valid email address.', 'wp-career-board' ),
					array( 'status' => 400 )
				);
			}
			// Changing the address the password reset goes to is as sensitive
			// as changing the password: without this, a hijacked session could
			// swap the email and then reset the password to take the account.
			$current = (string) $request->get_param( 'current_password' );
			if ( '' === $current || ! wp_check_password( $current, $user->user_pass, $user_id ) ) {
				return new \WP_Error(
					'wcb_bad_current_password',
					__( 'Enter your current password to change your email.', 'wp-career-board' ),
					array( 'status' => 403 )
				);
			}
			$existing = email_exists( $email );
			if ( $existing && (int) $existing !== $user_id ) {
				return new \WP_Error(
					'wcb_email_taken',
					__( 'That email address is already in use.', 'wp-career-board' ),
					array( 'status' => 409 )
				);
			}
			$update['user_email'] = $email;
		}

		$new_password     = (string) $request->get_param( 'new_password' );
		$password_changed = false;
		if ( '' !== $new_password ) {
			$current = (string) $request->get_param( 'current_password' );
			if ( '' === $current || ! wp_check_password( $current, $user->user_pass, $user_id ) ) {
				return new \WP_Error(
					'wcb_bad_current_password',
					__( 'Your current password is incorrect.', 'wp-career-board' ),
					array( 'status' => 403 )
				);
			}
			if ( strlen( $new_password ) < 8 ) {
				return new \WP_Error(
					'wcb_weak_password',
					__( 'Your new password must be at least 8 characters.', 'wp-career-board' ),
					array( 'status' => 400 )
				);
			}
			$update['user_pass'] = $new_password;
			$password_changed    = true;
		}

		// Only optional emails can be turned off; anything else in the list is dropped.
		// Choices for emails not shown right now (switched off by the owner) are kept.
		$optout = $request->get_param( 'email_optout' );
		if ( null !== $optout ) {
			$shown = array_keys( AbstractEmail::optional_emails() );
			update_user_meta( $user_id, '_wcb_email_optout', array_values( array_unique( array_merge( array_intersect( (array) $optout, $shown ), array_diff( AbstractEmail::opted_out( $user_id ), $shown ) ) ) ) );
			if ( 1 === count( $update ) ) {
				return rest_ensure_response( array( 'email_optout' => AbstractEmail::opted_out( $user_id ) ) );
			}
		}

		if ( 1 === count( $update ) ) {
			return new \WP_Error(
				'wcb_nothing_to_update',
				__( 'There are no changes to save.', 'wp-career-board' ),
				array( 'status' => 400 )
			);
		}

		// Whether this request is the member's own browser session, read before the password change ends it.
		$browser = $password_changed && wp_validate_auth_cookie( '', 'logged_in' ) === $user_id;
		$result  = wp_update_user( $update );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$fresh    = get_userdata( $user_id );
		$response = array(
			'display_name'     => \WCB\Core\Text::title( $fresh->display_name ),
			'email'            => $fresh->user_email,
			'password_changed' => $password_changed,
		);

		// Only for the member's own browser session, never a request signed in with an app key.
		if ( $browser ) {
			wp_set_current_user( $user_id );
			wp_set_auth_cookie( $user_id, true );
			$response['nonce'] = wp_create_nonce( 'wp_rest' );
		}

		return rest_ensure_response( $response );
	}
}
