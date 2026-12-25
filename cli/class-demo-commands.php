<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- filename follows autoloader convention (DemoCommands → class-demo-commands.php).
/**
 * WP-CLI commands for the demo content.
 *
 * @package WP_Career_Board
 * @since   1.8.7
 */

declare( strict_types=1 );

namespace WCB\Cli;

use WCB\Demo\SampleData;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `wp wcb demo` commands.
 *
 * @since 1.8.7
 */
final class DemoCommands extends AbstractCliCommand {

	/**
	 * Add demo companies, jobs and applications.
	 *
	 * ## OPTIONS
	 *
	 * [--companies=<count>]
	 * : How many companies.
	 *
	 * [--jobs=<count>]
	 * : How many jobs.
	 *
	 * [--applications=<count>]
	 * : How many applications.
	 *
	 * [--people=<ids>]
	 * : Comma-separated user IDs of sample members. Leave out for members the demo makes itself.
	 *
	 * [--dry-run]
	 * : Count only.
	 *
	 * ## EXAMPLES
	 *
	 *   wp wcb demo seed
	 *   wp wcb demo seed --companies=10 --jobs=30 --user=1
	 *
	 * @since 1.8.7
	 *
	 * @param array<int, string>    $args       Positional arguments (unused).
	 * @param array<string, string> $assoc_args Named arguments.
	 * @return void
	 */
	public function seed( array $args, array $assoc_args ): void {
		$options = array(
			'kinds'   => array_map( 'intval', array_intersect_key( $assoc_args, SampleData::kinds() ) ),
			'people'  => wp_parse_id_list( $assoc_args['people'] ?? '' ),
			'dry_run' => isset( $assoc_args['dry-run'] ),
			'step'    => '',
		);
		do {
			$result = SampleData::seed( $options );
			if ( is_wp_error( $result ) ) {
				\WP_CLI::error( $result->get_error_message() );
			}
			foreach ( $result['counts'] as $kind => $count ) {
				\WP_CLI::log( "{$kind}: {$count}" );
			}
			$options['step'] = (string) $result['next_step'];
		} while ( null !== $result['next_step'] );
		array_map( array( '\WP_CLI', 'log' ), $result['notes'] );
		\WP_CLI::success( $options['dry_run'] ? 'Nothing was made (dry run).' : 'Done.' );
	}

	/**
	 * Remove the demo content. The site's own content stays.
	 *
	 * ## EXAMPLES
	 *
	 *   wp wcb demo remove
	 *
	 * @since 1.8.7
	 * @return void
	 */
	public function remove(): void {
		foreach ( SampleData::remove() as $what => $count ) {
			\WP_CLI::log( "{$what}: {$count}" );
		}
		\WP_CLI::success( 'Demo content removed.' );
	}

	/**
	 * Show whether demo content is on the site.
	 *
	 * ## EXAMPLES
	 *
	 *   wp wcb demo status
	 *
	 * @since 1.8.7
	 * @return void
	 */
	public function status(): void {
		\WP_CLI::log( (string) wp_json_encode( SampleData::state(), JSON_PRETTY_PRINT ) );
	}
}
