<?php
/**
 * Reminder on both job forms for an employer without a company. Posting stays open.
 *
 * @var array $wcb_companies Companies the member runs, set by the form.
 *
 * @package WP_Career_Board
 * @since   1.9.4
 */

defined( 'ABSPATH' ) || exit;

if ( current_user_can( 'manage_options' ) || $wcb_companies ) {
	return;
}
$wcb_reminder_url = \WCB\Admin\Pages::url( 'employer_dashboard_page' );
?>
<div class="wcb-draft-notice" role="note" data-wp-bind--hidden="state.hasCompany">
	<p class="wcb-draft-notice__text"><?php esc_html_e( 'Add your company profile so candidates know who is hiring.', 'wp-career-board' ); ?></p>
	<?php if ( '' !== $wcb_reminder_url ) : ?>
		<a class="wcb-btn wcb-btn--ghost wcb-btn--sm" href="<?php echo esc_url( add_query_arg( 'company', 'new', $wcb_reminder_url ) . '#company' ); ?>"><?php esc_html_e( 'Set Up Company Profile', 'wp-career-board' ); ?></a>
	<?php endif; ?>
</div>
