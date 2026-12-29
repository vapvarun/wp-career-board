<?php
/**
 * Dashboard panel: "Privacy & My Data" - data export and account deletion.
 *
 * One panel for both dashboards (members have no wp-admin, so an employer
 * needs it as much as a candidate). Deleting follows the Account Deletion
 * Standard (AccountDeletionService). Store: the @wcb/privacy module
 * (namespace wcb-privacy).
 *
 * @package WP_Career_Board
 * @since   1.8.1
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! is_user_logged_in() ) {
	return;
}

$wcb_deletion = \WCB\Modules\Account\AccountDeletionService::status_payload( \WCB\Modules\Account\AccountDeletionService::deletion_status( get_current_user_id() ) );

wp_interactivity_state(
	'wcb-privacy',
	array(
		'apiBase'         => untrailingslashit( rest_url( 'wcb/v1' ) ),
		'nonce'           => wp_create_nonce( 'wp_rest' ),
		'busy'            => false,
		'exportRequested' => false,
		'error'           => '',
		'deletionStatus'  => $wcb_deletion['status'],
		'deletionMessage' => $wcb_deletion['message'],
		'canCancel'       => $wcb_deletion['can_cancel'],
		'deleteFormOpen'  => false,
		'deleteError'     => '',
		'cancelError'     => '',
		'deletePassword'  => '',
		'msgPrivacy'      => __( 'Could not submit your privacy request. Please try again or contact support.', 'wp-career-board' ),
		'msgDelete'       => __( 'Could not ask to delete your account. Please try again.', 'wp-career-board' ),
		'msgDeleteCancel' => __( 'Could not cancel the deletion. Please try again.', 'wp-career-board' ),
		'msgConnection'   => __( 'Connection error. Please check your network and try again.', 'wp-career-board' ),
	)
);
wp_enqueue_script_module( '@wcb/privacy' );
?>
<div class="wcb-page-header wcb-page-header--section">
	<h2 class="wcb-page-subtitle"><?php esc_html_e( 'Privacy & My Data', 'wp-career-board' ); ?></h2>
</div>
<div class="wcb-privacy-settings" data-wp-interactive="wcb-privacy">
<div class="wcb-panel wcb-panel--form wcb-shown wcb-privacy-panel">
	<div class="wcb-form-field">
		<h3 class="wcb-form-label"><?php esc_html_e( 'Export my data', 'wp-career-board' ); ?></h3>
		<p class="wcb-field-hint"><?php esc_html_e( 'We email you to confirm the request, then send the file once the site has prepared it.', 'wp-career-board' ); ?></p>
		<div class="wcb-form-actions">
			<button type="button" class="wcb-btn wcb-btn--secondary" data-wp-on--click="actions.requestExport" data-wp-bind--disabled="state.busy">
				<span data-wp-class--wcb-hidden="state.exportRequested"><?php esc_html_e( 'Request data export', 'wp-career-board' ); ?></span>
				<span class="wcb-hidden wcb-icon-label" data-wp-class--wcb-hidden="!state.exportRequested"><?php echo \WCB\Core\Icon::svg( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped inside helper. ?><?php esc_html_e( 'Requested - check your email', 'wp-career-board' ); ?></span>
			</button>
		</div>
	</div>

</div>

<?php // Deleting is set apart from everyday settings, in its own danger card. ?>
<div class="wcb-panel wcb-panel--form wcb-shown wcb-danger-zone">
	<div class="wcb-form-field">
		<h3 class="wcb-form-label"><?php esc_html_e( 'Delete my account', 'wp-career-board' ); ?></h3>

		<?php // Asked, paused or being deleted: the site's words for where it stands, and Cancel while it still can. ?>
		<div class="wcb-hidden" data-wp-class--wcb-hidden="!state.deletionRequested">
			<p class="wcb-settings-note" data-wp-text="state.deletionMessage"></p>
			<p class="wcb-privacy-note" role="alert" data-wp-class--wcb-shown="state.cancelError" data-wp-text="state.cancelError"></p>
			<div class="wcb-form-actions" data-wp-class--wcb-hidden="!state.canCancel">
				<button type="button" class="wcb-btn wcb-btn--secondary" data-wp-on--click="actions.cancelDeletion" data-wp-bind--disabled="state.busy"><?php esc_html_e( 'Cancel deletion', 'wp-career-board' ); ?></button>
			</div>
		</div>

		<p class="wcb-field-hint" data-wp-class--wcb-hidden="state.deletionRequested"><?php echo esc_html( \WCB\Modules\Account\AccountDeletionService::wait_notice( 0 ) ); ?></p>
		<div class="wcb-form-actions" data-wp-class--wcb-hidden="state.deleteButtonHidden">
			<button type="button" class="wcb-btn wcb-btn--danger" data-wp-on--click="actions.openDeleteForm" data-wp-bind--disabled="state.busy"><?php esc_html_e( 'Delete my account', 'wp-career-board' ); ?></button>
		</div>

		<?php // Inline, not the shared confirm dialog: the second step asks for the password the REST route checks. ?>
		<?php $wcb_form_hidden = 'pending' === $wcb_deletion['status'] ? '' : ' wcb-hidden'; ?>
		<form class="wcb-delete-account-form<?php echo esc_attr( $wcb_form_hidden ); ?>" data-wp-class--wcb-hidden="state.deleteFormHidden" data-wp-on--submit="actions.confirmDeletion">
			<?php // The account's sign-in name, hidden: password managers pair it with the fields below. ?>
			<input type="text" autocomplete="username" value="<?php echo esc_attr( wp_get_current_user()->user_login ); ?>" hidden>
			<label class="wcb-form-label" for="wcb-delete-password"><?php esc_html_e( 'Enter your password to confirm', 'wp-career-board' ); ?></label>
			<input type="password" id="wcb-delete-password" class="wcb-input" aria-describedby="wcb-delete-error" autocomplete="current-password" data-wp-bind--value="state.deletePassword" data-wp-on--input="actions.setPassword">
			<p class="wcb-privacy-note" id="wcb-delete-error" role="alert" data-wp-class--wcb-shown="state.deleteError" data-wp-text="state.deleteError"></p>
			<div class="wcb-form-actions">
				<button type="submit" class="wcb-btn wcb-btn--danger" data-wp-bind--disabled="state.busy"><?php esc_html_e( 'Delete my account', 'wp-career-board' ); ?></button>
				<button type="button" class="wcb-btn wcb-btn--secondary" data-wp-on--click="actions.closeDeleteForm" data-wp-bind--disabled="state.busy" data-wp-class--wcb-hidden="state.deletionPending"><?php esc_html_e( 'Keep my account', 'wp-career-board' ); ?></button>
			</div>
			<div class="wcb-form-actions">
				<button type="button" class="wcb-btn wcb-btn--ghost" data-wp-on--click="actions.emailDeletionLink" data-wp-bind--disabled="state.busy"><?php esc_html_e( "I don't know my password", 'wp-career-board' ); ?></button>
			</div>
		</form>
	</div>
</div>
<p class="wcb-privacy-note" role="alert" data-wp-class--wcb-shown="state.error" data-wp-text="state.error"></p>
</div>
