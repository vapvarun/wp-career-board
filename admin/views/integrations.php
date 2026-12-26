<?php
/**
 * Integrations settings tab - the Wbcom family for WP Career Board.
 *
 * The result of the last install, then the shared Add-ons page.
 *
 * @package WP_Career_Board
 * @since   1.4.6
 */

defined( 'ABSPATH' ) || exit;

use WCB\Integrations\Companions\ProductPages;

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only redirect-back status flags, no state change.
$wcb_install_state = isset( $_GET['wcb_install'] ) ? sanitize_key( wp_unslash( $_GET['wcb_install'] ) ) : '';
$wcb_install_msg   = isset( $_GET['wcb_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['wcb_msg'] ) ) : '';
// phpcs:enable WordPress.Security.NonceVerification.Recommended
?>

<?php if ( 'ok' === $wcb_install_state ) : ?>
	<div class="notice notice-success wcb-notice is-dismissible">
		<p><?php esc_html_e( 'Integration installed and activated.', 'wp-career-board' ); ?></p>
	</div>
<?php elseif ( 'error' === $wcb_install_state && '' !== $wcb_install_msg ) : ?>
	<div class="notice notice-error wcb-notice is-dismissible">
		<p><?php echo esc_html( $wcb_install_msg ); ?></p>
	</div>
<?php endif; ?>

<?php ProductPages::render_addons(); ?>
