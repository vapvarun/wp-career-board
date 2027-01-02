<?php
/**
 * BuddyX Pro theme integration for WP Career Board.
 *
 * Activated automatically when the active theme is BuddyX or BuddyX Pro.
 * Provides:
 *  - Template overrides for single and archive wcb_job pages
 *  - A lightweight compatibility stylesheet for WCB blocks inside BuddyX Pro
 *
 * @package WP_Career_Board
 * @since   1.0.0
 */

declare( strict_types=1 );

namespace WCB\Integrations\BuddyxPro;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * BuddyX Pro theme integration.
 *
 * @since 1.0.0
 */
class BuddyxProIntegration {

	/**
	 * Register hooks.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function boot(): void {
		add_filter( 'single_template', array( $this, 'single_template' ) );
		add_filter( 'archive_template', array( $this, 'archive_template' ) );
		// Depend on the WCB token stylesheet so the compat token bridge loads
		// AFTER the plugin defaults; equal-specificity :root rules then resolve
		// in the bridge's favor (BuddyX palette wins over the WCB fallbacks).
		\WCB\Core\ThemeCompat::register(
			'wcb-buddyx-compat',
			WCB_URL . 'integrations/buddyxpro/assets/buddyx-compat.css',
			array( 'wcb-frontend-tokens' )
		);
		add_action( 'wp_enqueue_scripts', array( $this, 'follow_theme_width' ) );
	}

	/**
	 * Hand BuddyX Pro's Max Content Layout Width to the stylesheet, so Career
	 * Board pages are as wide as the theme's own.
	 *
	 * @since 1.9.5
	 * @return void
	 */
	public function follow_theme_width(): void {
		$width = (string) get_theme_mod( 'site_container_width', '' );
		if ( 'buddyx-pro' === get_template() && preg_match( '/^\d+(\.\d+)?(px|em|rem|%|vw)$/D', $width ) ) {
			wp_add_inline_style( 'wcb-buddyx-compat', ":root{--wcb-theme-container:{$width};}" );
		}
	}

	/**
	 * Return BuddyX Pro-compatible single job template when viewing a wcb_job post.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed  $template Default template path.
	 * @return mixed
	 */
	public function single_template( $template ) {
		if ( ! is_string( $template ) ) {
			return $template; // Another filter handed back a non-string: pass it on untouched.
		}
		if ( ! is_singular( 'wcb_job' ) ) {
			return $template;
		}

		// A theme shipping its OWN single-wcb_job.php outranks the bundled
		// integration; its generic single.php does not count, only a file
		// matching this exact slot. See TemplateOverride::is_theme_template().
		if ( \WCB\Core\TemplateOverride::is_theme_template( $template, 'single-wcb_job.php' ) ) {
			return $template;
		}

		$tpl = WCB_DIR . 'integrations/buddyxpro/templates/single-wcb_job.php';
		return file_exists( $tpl ) ? $tpl : $template;
	}

	/**
	 * Return BuddyX Pro-compatible archive template for wcb_job post-type archives.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed  $template Default template path.
	 * @return mixed
	 */
	public function archive_template( $template ) {
		if ( ! is_string( $template ) ) {
			return $template; // Another filter handed back a non-string: pass it on untouched.
		}
		if ( ! is_post_type_archive( 'wcb_job' ) ) {
			return $template;
		}

		// A theme shipping its OWN archive-wcb_job.php outranks the bundled
		// integration; its generic archive.php does not count. See single_template().
		if ( \WCB\Core\TemplateOverride::is_theme_template( $template, 'archive-wcb_job.php' ) ) {
			return $template;
		}

		$tpl = WCB_DIR . 'integrations/buddyxpro/templates/archive-wcb_job.php';
		return file_exists( $tpl ) ? $tpl : $template;
	}
}
