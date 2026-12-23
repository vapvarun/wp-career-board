<?php
/**
 * The old permission helper, kept for code written before 1.8.7.
 *
 * @package WP_Career_Board
 * @since   1.2.0
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'wp_is_ability_granted' ) ) {
	/**
	 * Whether the current user has a job board permission.
	 *
	 * @since 1.2.0
	 * @deprecated 1.8.7 Use \WCB\Core\Access::can().
	 *
	 * @param string $name  Permission name, e.g. `wcb/post-jobs`.
	 * @param mixed  $input Not used.
	 * @return bool
	 */
	function wp_is_ability_granted( string $name, mixed $input = null ): bool { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound,Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- kept for older code.
		_deprecated_function( __FUNCTION__, '1.8.7', '\\WCB\\Core\\Access::can()' );
		return \WCB\Core\Access::can( $name );
	}
}
