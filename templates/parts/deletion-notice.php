<?php
/**
 * Dashboard notice while the member's account waits to be deleted: the date and Cancel deletion, above every view.
 *
 * State and texts of the wcb-privacy store come from privacy-settings.php, which both dashboards include.
 *
 * @package WP_Career_Board
 * @since   1.9.1
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$wcb_leaving = \WCB\Modules\Account\AccountDeletionService::deletion_status( get_current_user_id() );
if ( 'scheduled' !== $wcb_leaving['status'] ) {
	return;
}
?>
<div class="wcb-deletion-notice" role="region" aria-label="<?php esc_attr_e( 'Account deletion', 'wp-career-board' ); ?>" data-wp-interactive="wcb-privacy" data-wp-class--wcb-hidden="!state.canCancel">
	<p class="wcb-deletion-notice__text">
		<?php
		/* translators: %s: date. */
		echo esc_html( sprintf( __( 'Your account is paused and will be deleted on %s, with everything you posted.', 'wp-career-board' ), \WCB\Core\Time::date_label( $wcb_leaving['delete_after'], '', null, 0 ) ) );
		?>
	</p>
	<button type="button" class="wcb-btn wcb-btn--secondary" data-wp-on--click="actions.cancelFromNotice" data-wp-bind--disabled="state.busy"><?php esc_html_e( 'Cancel deletion', 'wp-career-board' ); ?></button>
	<p class="wcb-privacy-note" role="alert" data-wp-class--wcb-shown="state.cancelError" data-wp-text="state.cancelError"></p>
</div>
