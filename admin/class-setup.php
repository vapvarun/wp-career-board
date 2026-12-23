<?php
/**
 * Setting the board up: what is done, what is missing, and doing it.
 *
 * @package WP_Career_Board
 * @since   1.8.7
 */

declare( strict_types=1 );

namespace WCB\Admin;

use WCB\Demo\SampleData;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One setup for the wizard and the AI tools.
 *
 * @since 1.8.7
 */
final class Setup {

	/**
	 * Every setup step and whether it is done.
	 *
	 * @since 1.8.7
	 * @return array{complete: bool, steps: array<int, array{id: string, label: string, done: bool, required: bool, missing: string[], where: string}>}
	 */
	public static function state(): array {
		$pages   = Pages::definitions();
		$missing = Pages::missing();
		$roles   = array_filter( array( 'wcb_employer', 'wcb_candidate' ), static fn( string $role ): bool => null === get_role( $role ) );
		$steps   = array(
			array(
				'id'      => 'pages',
				'label'   => __( 'Pages', 'wp-career-board' ),
				'done'    => ! $missing,
				'missing' => array_map( static fn( string $key ): string => $pages[ $key ]['label'], $missing ),
				'where'   => __( 'Career Board > Settings > Pages', 'wp-career-board' ),
			),
			array(
				'id'      => 'roles',
				'label'   => __( 'Employer and Candidate roles', 'wp-career-board' ),
				'done'    => ! $roles,
				'missing' => array_values( $roles ),
				'where'   => __( 'Users', 'wp-career-board' ),
			),
			array(
				'id'    => 'permalinks',
				'label' => __( 'Readable links', 'wp-career-board' ),
				'done'  => '' !== (string) get_option( 'permalink_structure' ),
				'where' => __( 'Settings > Permalinks: choose any structure but Plain', 'wp-career-board' ),
			),
			array(
				'id'       => 'registration',
				'label'    => __( 'Open Sign-Up', 'wp-career-board' ),
				'done'     => (bool) get_option( 'users_can_register' ),
				'required' => false,
				'where'    => __( 'Career Board > Settings > Sign-ups', 'wp-career-board' ),
			),
			array(
				'id'      => 'finished',
				'label'   => __( 'Setup finished', 'wp-career-board' ),
				'done'    => SetupWizard::is_setup_complete(),
				'missing' => array(),
				'where'   => __( 'Career Board > Setup wizard', 'wp-career-board' ),
			),
		);

		/**
		 * Filter the setup steps get-setup-state reports.
		 *
		 * @since 1.8.7
		 *
		 * @param array<int, array<string, mixed>> $steps id, label, done, where, and
		 *                                                optionally missing (string[]) and
		 *                                                required (true unless false).
		 */
		$steps = array_map(
			static fn( array $step ): array => $step + array(
				'required' => true,
				'missing'  => array(),
			),
			array_values( (array) apply_filters( 'wcb_setup_steps', $steps ) )
		);
		return array(
			'complete' => ! array_filter( $steps, static fn( array $step ): bool => $step['required'] && ! $step['done'] ),
			'steps'    => $steps,
		);
	}

	/**
	 * Do what is missing: create pages and roles, and mark setup finished.
	 *
	 * What the owner chose stays: a page they assigned is kept, also while it is a
	 * draft or private, and no setting is changed.
	 *
	 * @since 1.8.7
	 *
	 * @param bool $dry_run Only say what would be done.
	 * @return array{done: string[], pages: array<string, int>, notes: string[], state: array<string, mixed>, dry_run: bool}
	 */
	public static function run( bool $dry_run = false ): array {
		$defs   = Pages::definitions();
		$done   = array();
		$notes  = array();
		$create = array();
		foreach ( Pages::missing() as $key ) {
			$assigned = Settings::int( $key, 0 );
			$status   = $assigned > 0 ? get_post_status( $assigned ) : false;
			if ( $status && 'trash' !== $status ) {
				/* translators: 1: page name, 2: page title. */
				$notes[] = sprintf( __( '%1$s keeps the page you chose, "%2$s". Publish it to finish.', 'wp-career-board' ), $defs[ $key ]['label'], \WCB\Core\Text::title( (string) get_post_field( 'post_title', $assigned ) ) );
				continue;
			}
			$create[] = $key;
			/* translators: %s: page name. */
			$done[] = sprintf( __( 'Page: %s', 'wp-career-board' ), $defs[ $key ]['label'] );
		}
		$roles = null === get_role( 'wcb_employer' ) || null === get_role( 'wcb_candidate' );
		if ( $roles ) {
			$done[] = __( 'Employer and Candidate roles', 'wp-career-board' );
		}
		if ( ! get_option( 'wcb_setup_complete' ) ) {
			$done[] = __( 'Setup marked as finished', 'wp-career-board' );
		}

		$pages = array();
		if ( ! $dry_run ) {
			$pages = $create ? Pages::create_missing( $create ) : array();
			if ( $roles ) {
				( new \WCB\Core\Roles() )->register();
			}
			if ( ! get_option( 'wcb_setup_complete' ) ) {
				self::finish();
			}
		}
		return array(
			'done'    => $done,
			'pages'   => $pages,
			'notes'   => $notes,
			'state'   => self::state(),
			'dry_run' => $dry_run,
		);
	}

	/**
	 * Mark setup finished.
	 *
	 * @since 1.8.7
	 * @return void
	 */
	public static function finish(): void {
		update_option( 'wcb_setup_complete', true );

		/**
		 * Fires after the setup wizard marks itself complete.
		 *
		 * Pro hooks this to set its own wcbp_setup_complete flag.
		 *
		 * @since 1.1.0
		 */
		do_action( 'wcb_wizard_completed' );
	}

	/**
	 * What this product is and does, for a tool that puts a site together.
	 *
	 * @since 1.8.7
	 * @return array<string, mixed>
	 */
	public static function describe(): array {
		$tabs     = AdminSettings::get_tabs();
		$sections = array();
		foreach ( array_unique( array_column( SettingsCatalog::fields(), 'section' ) ) as $id ) {
			$sections[] = array(
				'id'    => $id,
				'label' => (string) ( $tabs[ $id ] ?? $id ),
			);
		}
		$kinds = array();
		foreach ( SampleData::kinds() as $id => $kind ) {
			$kinds[] = array( 'id' => $id ) + $kind;
		}

		/**
		 * Filter the product description returned by the describe ability.
		 *
		 * @since 1.8.7
		 *
		 * @param array<string, mixed> $about name, summary, version, pro (bool),
		 *                                    licence, does, demo_kinds,
		 *                                    settings_sections, needs.
		 */
		return (array) apply_filters(
			'wcb_describe',
			array(
				'name'              => 'WP Career Board',
				'summary'           => __( 'A job board: employers post jobs, candidates search and apply, and both follow it from their own dashboard.', 'wp-career-board' ),
				'version'           => WCB_VERSION,
				'pro'               => false,
				'licence'           => 'none',
				'does'              => array( 'hire' ),
				'demo_kinds'        => $kinds,
				'settings_sections' => $sections,
				'needs'             => array(),
			)
		);
	}
}
