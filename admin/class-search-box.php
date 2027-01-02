<?php
/**
 * Search box for the Career Board admin list screens.
 *
 * @package WP_Career_Board
 * @since   1.8.1
 */

declare( strict_types=1 );

namespace WCB\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One search box for every list screen, with a placeholder saying what it
 * searches (core's WP_List_Table::search_box() cannot take one).
 *
 * @since 1.8.1
 */
trait SearchBox {

	/**
	 * Print the search box. Call inside the list form, before display().
	 *
	 * @param string $id          Input ID prefix, e.g. "wcb-job".
	 * @param string $button      Button and screen-reader label, e.g. "Search Jobs".
	 * @param string $placeholder What the box searches, e.g. "Job title…".
	 * @return void
	 */
	protected function render_search_box( string $id, string $button, string $placeholder ): void {
		$value = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only search term.
		?>
		<p class="search-box">
			<label class="screen-reader-text" for="<?php echo esc_attr( $id ); ?>-search-input"><?php echo esc_html( $button ); ?></label>
			<input type="search" id="<?php echo esc_attr( $id ); ?>-search-input" name="s" value="<?php echo esc_attr( $value ); ?>" placeholder="<?php echo esc_attr( $placeholder ); ?>">
			<?php submit_button( $button, '', '', false, array( 'id' => 'search-submit' ) ); ?>
		</p>
		<?php
	}

	/**
	 * Say what Trash, Restore or Delete did, with Undo after Trash, as core's
	 * lists do. The row links and process_bulk_action() leave the counts in the address.
	 *
	 * @since 1.9.4
	 *
	 * @param string $page  Screen slug, e.g. "wcb-jobs".
	 * @param string $param The list's checkbox name, e.g. "job".
	 * @param string $nonce Bulk action nonce, e.g. "bulk-jobs".
	 * @return void
	 */
	protected function trash_notice( string $page, string $param, string $nonce ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only counts for a message.
		$trashed  = absint( $_GET['trashed'] ?? 0 );
		$restored = absint( $_GET['untrashed'] ?? 0 );
		$deleted  = absint( $_GET['deleted'] ?? 0 );
		$ids      = wp_parse_id_list( sanitize_text_field( wp_unslash( $_GET['ids'] ?? '' ) ) );
		// phpcs:enable
		if ( $trashed ) {
			/* translators: %s: number of items. */
			$text = _n( '%s item moved to the Trash.', '%s items moved to the Trash.', $trashed, 'wp-career-board' );
		} elseif ( $restored ) {
			/* translators: %s: number of items. */
			$text = _n( '%s item restored from the Trash.', '%s items restored from the Trash.', $restored, 'wp-career-board' );
		} elseif ( $deleted ) {
			/* translators: %s: number of items. */
			$text = _n( '%s item permanently deleted.', '%s items permanently deleted.', $deleted, 'wp-career-board' );
		} else {
			return;
		}
		$undo = $trashed && $ids ? wp_nonce_url(
			add_query_arg(
				array(
					'page'     => $page,
					'action'   => 'untrash',
					'wcb_undo' => 1,
					$param     => $ids,
				),
				admin_url( 'admin.php' )
			),
			$nonce
		) : '';
		?>
		<div class="notice wcb-notice notice-success" role="status">
			<p>
				<?php echo esc_html( sprintf( $text, number_format_i18n( $trashed + $restored + $deleted ) ) ); ?>
				<?php if ( '' !== $undo ) : ?>
					<a href="<?php echo esc_url( $undo ); ?>"><?php esc_html_e( 'Undo', 'wp-career-board' ); ?></a>
				<?php endif; ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Undo puts a record back in the status it had, as core's Undo does; Restore
	 * in the Trash view makes a draft. Call after the nonce check.
	 *
	 * @since 1.9.4
	 *
	 * @return void
	 */
	protected function undo_keeps_status(): void {
		if ( isset( $_GET['wcb_undo'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked by the caller.
			add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 );
		}
	}

	/**
	 * The counts trash_notice() reads, for the redirect after a bulk action.
	 *
	 * @since 1.9.4
	 *
	 * @param string $action trash, untrash or delete; any other action has no message here.
	 * @param int[]  $done   IDs it worked on.
	 * @return array<string, int|string>
	 */
	protected function trash_result( string $action, array $done ): array {
		$key = array(
			'trash'   => 'trashed',
			'untrash' => 'untrashed',
			'delete'  => 'deleted',
		)[ $action ] ?? '';
		if ( '' === $key || ! $done ) {
			return array();
		}
		return array( $key => count( $done ) ) + ( 'trash' === $action ? array( 'ids' => implode( ',', $done ) ) : array() );
	}
}
