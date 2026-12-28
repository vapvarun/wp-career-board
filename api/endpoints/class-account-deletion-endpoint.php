<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- hyphenated endpoint name is intentional.
/**
 * REST endpoint for "Delete my account".
 *
 * Routes:
 *   GET  /wcb/v1/account/delete         where the member's own deletion stands
 *   POST /wcb/v1/account/delete         ask to delete (password + confirm "DELETE"); emails the confirmation link
 *   POST /wcb/v1/account/delete/cancel  Cancel deletion, during the wait
 *
 * Kept for app builds before 1.9.1: DELETE /me (ask), GET /me/deletion, DELETE /me/deletion (cancel).
 *
 * @package WP_Career_Board
 * @since   1.7.0
 */

declare( strict_types=1 );

namespace WCB\Api\Endpoints;

use WCB\Api\RestController;
use WCB\Modules\Account\AccountDeletionService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lets a member ask to delete their own account, check it, and cancel it. A paused member reaches these routes
 * (`allow_paused`); every other Career Board write refuses them.
 *
 * @since 1.7.0
 * @since 1.9.1 /account/delete routes, the paused wait of the Account Deletion Standard.
 */
class AccountDeletionEndpoint extends RestController {

	/**
	 * Register the account-deletion routes.
	 *
	 * @since 1.7.0
	 * @return void
	 */
	public function register_routes(): void {
		$ask    = array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'request_deletion' ),
			'permission_callback' => array( $this, 'is_logged_in' ),
			'allow_paused'        => true,
			'args'                => array(
				'password' => array(
					'type'    => 'string',
					'default' => '',
				),
				'confirm'  => array(
					'type'     => 'string',
					'required' => true,
				),
			),
		);
		$status = array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'get_status' ),
			'permission_callback' => array( $this, 'is_logged_in' ),
			'allow_paused'        => true,
		);
		$cancel = array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'cancel_deletion' ),
			'permission_callback' => array( $this, 'is_logged_in' ),
			'allow_paused'        => true,
		);

		register_rest_route( $this->namespace, '/account/delete', array( $status, $ask ) );
		register_rest_route( $this->namespace, '/account/delete/cancel', array( $cancel ) );

		// Before 1.9.1.
		register_rest_route( $this->namespace, '/me', array( array( 'methods' => \WP_REST_Server::DELETABLE ) + $ask ) );
		register_rest_route(
			$this->namespace,
			'/me/deletion',
			array(
				$status,
				array( 'methods' => \WP_REST_Server::DELETABLE ) + $cancel,
			)
		);
	}

	/**
	 * POST /account/delete - file (or reuse) WordPress's erasure request and email the link. Nothing is deleted by
	 * this call: the member confirms from the email, the account is paused for the wait, then deleted.
	 *
	 * @since 1.7.0
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function request_deletion( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$user = wp_get_current_user();
		if ( $this->rate_limit_reached( 'wcb_rl_delete_', 'user:' . $user->ID, 5 ) ) {
			return new \WP_Error( 'wcb_rate_limited', __( 'Too many attempts. Please wait a while and try again.', 'wp-career-board' ), array( 'status' => 429 ) );
		}
		// "Type DELETE" is the only guard for an account with no usable password (SSO), so it is always required.
		if ( 'DELETE' !== strtoupper( trim( (string) $request->get_param( 'confirm' ) ) ) ) {
			return new \WP_Error( 'wcb_delete_confirm_required', __( 'Type DELETE to confirm.', 'wp-career-board' ), array( 'status' => 400 ) );
		}
		if ( ! $this->password_ok( $user, (string) $request->get_param( 'password' ) ) ) {
			return new \WP_Error( 'wcb_delete_bad_password', __( 'That password is incorrect.', 'wp-career-board' ), array( 'status' => 403 ) );
		}

		$state = AccountDeletionService::request_account_deletion( $user );
		if ( is_wp_error( $state ) ) {
			if ( 'wcb_delete_forbidden' === $state->get_error_code() ) {
				return $state;
			}
			// Core allows one open erasure request per email, and the open one names another member (an old address).
			if ( 'duplicate_request' === $state->get_error_code() ) {
				return new \WP_Error( 'wcb_delete_request_open', __( 'Another deletion request is already open for this email address. Please contact the site team.', 'wp-career-board' ), array( 'status' => 409 ) );
			}
			$mail = 'privacy_email_error' === $state->get_error_code();
			return new \WP_Error(
				$mail ? 'wcb_delete_email_failed' : 'wcb_delete_failed',
				$mail
					? __( 'We couldn\'t send the confirmation email. Please try again in a moment, or contact the site team.', 'wp-career-board' )
					: __( 'We couldn\'t start deleting your account. Please try again or contact the site team.', 'wp-career-board' ),
				array( 'status' => 500 )
			);
		}
		return new \WP_REST_Response( AccountDeletionService::status_payload( $state ), 200 );
	}

	/**
	 * GET /account/delete - where the member's own deletion stands.
	 *
	 * @since 1.7.0
	 * @return \WP_REST_Response
	 */
	public function get_status(): \WP_REST_Response {
		$response = new \WP_REST_Response( AccountDeletionService::status_payload( AccountDeletionService::deletion_status( get_current_user_id() ) ), 200 );
		$response->header( 'Cache-Control', 'private, no-cache' );
		return $response;
	}

	/**
	 * POST /account/delete/cancel - unpause the account and withdraw the request, before the deleting starts.
	 *
	 * @since 1.7.0
	 * @return \WP_REST_Response|\WP_Error 409 once deleting has started.
	 */
	public function cancel_deletion(): \WP_REST_Response|\WP_Error {
		$done = AccountDeletionService::cancel_account_deletion( get_current_user_id() );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		$data            = AccountDeletionService::status_payload( AccountDeletionService::deletion_status( get_current_user_id() ) );
		$data['message'] = __( 'Deletion cancelled. Your account is back to normal.', 'wp-career-board' );
		return new \WP_REST_Response( $data, 200 );
	}

	/**
	 * The member's current password, unless they have none (SSO) or a site turns the check off.
	 *
	 * @param \WP_User $user     Member.
	 * @param string   $password What they typed.
	 * @return bool
	 */
	private function password_ok( \WP_User $user, string $password ): bool {
		/**
		 * Whether "Delete my account" asks for the password. Return false for SSO accounts.
		 *
		 * @since 1.7.0
		 *
		 * @param bool $required Default true.
		 * @param int  $user_id  Member.
		 */
		if ( ! apply_filters( 'wcb_account_deletion_password_required', true, $user->ID ) || '' === (string) $user->user_pass ) {
			return true;
		}
		return '' !== $password && wp_check_password( $password, $user->user_pass, $user->ID );
	}

	/**
	 * Require a signed-in member.
	 *
	 * @since 1.7.0
	 * @return bool|\WP_Error
	 */
	public function is_logged_in(): bool|\WP_Error {
		return is_user_logged_in() ? true : $this->permission_error();
	}
}
