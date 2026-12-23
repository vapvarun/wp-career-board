<?php
/**
 * Free's abilities, one row each.
 *
 * @package WP_Career_Board
 * @since   1.8.7
 */

declare( strict_types=1 );

namespace WCB\Core;

use WCB\Admin\SettingsCatalog;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The table Abilities registers. Row format: see Abilities::rows().
 *
 * @since 1.8.7
 */
final class AbilityRows {

	/**
	 * Every Free row, keyed by ability name.
	 *
	 * @since 1.8.7
	 * @return array<string, array<string, mixed>>
	 */
	public static function all(): array {
		return self::jobs() + self::companies() + self::applications() + self::settings();
	}

	/**
	 * The four annotations, all stated.
	 *
	 * @since 1.8.7
	 *
	 * @param bool $is_readonly Only reads.
	 * @param bool $destructive Removes, or replaces without an undo.
	 * @param bool $idempotent  Running it again changes nothing more.
	 * @param bool $open_world  Reaches outside the site: an email, a web request, an AI model.
	 * @return array{readonly: bool, destructive: bool, idempotent: bool, open_world: bool}
	 */
	public static function marks( bool $is_readonly, bool $destructive, bool $idempotent, bool $open_world ): array {
		return array(
			'readonly'    => $is_readonly,
			'destructive' => $destructive,
			'idempotent'  => $idempotent,
			'open_world'  => $open_world,
		);
	}

	/**
	 * Schema of a required record id.
	 *
	 * @since 1.8.7
	 *
	 * @param string $description What it identifies.
	 * @return array<string, mixed>
	 */
	public static function id( string $description ): array {
		return array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => $description,
		);
	}

	/**
	 * Input properties every list takes.
	 *
	 * @since 1.8.7
	 * @return array<string, array<string, mixed>>
	 */
	public static function paging(): array {
		return array(
			'page'     => array(
				'type'    => 'integer',
				'minimum' => 1,
				'default' => 1,
			),
			'per_page' => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 100,
				'default' => 20,
			),
		);
	}

	/**
	 * Output schema of a paged list.
	 *
	 * @since 1.8.7
	 *
	 * @param string                              $key  Name of the list in the result.
	 * @param array<string, array<string, mixed>> $item Properties of one entry.
	 * @return array<string, mixed>
	 */
	public static function page_of( string $key, array $item ): array {
		return Abilities::output(
			array(
				$key       => array(
					'type'  => 'array',
					'items' => Abilities::output( $item, array( 'id' ) ),
				),
				'total'    => array( 'type' => 'integer' ),
				'pages'    => array( 'type' => 'integer' ),
				'has_more' => array( 'type' => 'boolean' ),
			),
			array( $key, 'total' )
		);
	}

	/**
	 * Properties of the given types: `array( 'id' => 'integer', ... )`.
	 *
	 * @since 1.8.7
	 *
	 * @param array<string, string|string[]> $types Property => JSON type.
	 * @return array<string, array<string, mixed>>
	 */
	public static function types( array $types ): array {
		return array_map( static fn( $type ): array => array( 'type' => $type ), $types );
	}

	/**
	 * Fields of a job in results.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function job_fields(): array {
		return self::types(
			array(
				'id'              => 'integer',
				'title'           => 'string',
				'status'          => 'string',
				'company_id'      => 'integer',
				'company'         => 'string',
				'permalink'       => 'string',
				'deadline'        => 'string',
				'salary_min'      => 'string',
				'salary_max'      => 'string',
				'salary_currency' => 'string',
				'salary_type'     => 'string',
				'remote'          => 'boolean',
				'featured'        => 'boolean',
			)
		);
	}

	/**
	 * What can be written on a job.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function job_input(): array {
		$terms = static fn( string $text ): array => array(
			'type'        => 'array',
			'items'       => array( 'type' => 'string' ),
			'description' => $text,
		);
		return array(
			'title'           => array(
				'type'      => 'string',
				'minLength' => 1,
			),
			'description'     => array(
				'type'        => 'string',
				'description' => __( 'The job text. Basic HTML is kept.', 'wp-career-board' ),
			),
			'status'          => array(
				'type'        => 'string',
				'enum'        => array( 'publish', 'draft', 'closed' ),
				'description' => __( 'publish makes it live, draft hides it, closed stops applications.', 'wp-career-board' ),
			),
			'company_id'      => self::id( __( 'Company the job belongs to.', 'wp-career-board' ) ),
			'salary_min'      => array(
				'type'    => 'number',
				'minimum' => 0,
			),
			'salary_max'      => array(
				'type'    => 'number',
				'minimum' => 0,
			),
			'salary_currency' => array(
				'type'        => 'string',
				'description' => __( 'Currency code, for example USD.', 'wp-career-board' ),
			),
			'salary_type'     => array(
				'type' => 'string',
				'enum' => array( 'yearly', 'monthly', 'hourly' ),
			),
			'deadline'        => array(
				'type'        => 'string',
				'description' => __( 'Last day to apply, YYYY-MM-DD.', 'wp-career-board' ),
			),
			'remote'          => array( 'type' => 'boolean' ),
			'categories'      => $terms( __( 'Category slugs.', 'wp-career-board' ) ),
			'job_types'       => $terms( __( 'Job type slugs, for example full-time.', 'wp-career-board' ) ),
			'locations'       => $terms( __( 'Location slugs.', 'wp-career-board' ) ),
			'experience'      => $terms( __( 'Experience level slugs.', 'wp-career-board' ) ),
			'apply_url'       => array(
				'type'        => 'string',
				'description' => __( 'Send applicants to this address instead of the form.', 'wp-career-board' ),
			),
			'apply_email'     => array( 'type' => 'string' ),
		);
	}

	/**
	 * Jobs and moderation.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function jobs(): array {
		$job    = __( 'Job id.', 'wp-career-board' );
		$status = Abilities::output(
			self::types(
				array(
					'id'     => 'integer',
					'status' => 'string',
				)
			),
			array( 'id', 'status' )
		);

		return array(
			'career-board/list-jobs'        => array(
				'label'       => __( 'List jobs', 'wp-career-board' ),
				'description' => __( 'Search the published jobs by keyword, category, type, location, company, salary or remote.', 'wp-career-board' ),
				'annotations' => self::marks( true, false, true, false ),
				'input'       => Abilities::input(
					self::types(
						array(
							'search'     => 'string',
							'category'   => 'string',
							'type'       => 'string',
							'location'   => 'string',
							'experience' => 'string',
							'remote'     => 'boolean',
							'company'    => 'integer',
							'salary_min' => 'integer',
							'salary_max' => 'integer',
							'open'       => 'boolean',
						)
					) + array(
						'sort' => array(
							'type' => 'string',
							'enum' => \WCB\Modules\Jobs\JobSearch::SORTS,
						),
					) + self::paging()
				),
				'output'      => self::page_of( 'jobs', self::job_fields() ),
				'rest'        => array( 'GET', '/wcb/v1/jobs' ),
			),
			'career-board/get-job'          => array(
				'label'       => __( 'Get a job', 'wp-career-board' ),
				'description' => __( 'One job with its text, company, salary, deadline and status.', 'wp-career-board' ),
				'annotations' => self::marks( true, false, true, false ),
				'input'       => Abilities::input( array( 'id' => self::id( $job ) ), array( 'id' ) ),
				'output'      => Abilities::output( self::job_fields() + self::types( array( 'description' => 'string' ) ), array( 'id', 'title', 'status' ) ),
				'rest'        => array( 'GET', '/wcb/v1/jobs/{id}' ),
			),
			'career-board/create-job'       => array(
				'label'       => __( 'Create a job', 'wp-career-board' ),
				'description' => __( 'Post a job. Send status draft to prepare it without publishing.', 'wp-career-board' ),
				'annotations' => self::marks( false, false, false, true ),
				'input'       => Abilities::input( self::job_input(), array( 'title', 'description', 'status' ) ),
				'output'      => Abilities::output( self::job_fields(), array( 'id' ) ),
				'rest'        => array( 'POST', '/wcb/v1/jobs' ),
			),
			'career-board/update-job'       => array(
				'label'       => __( 'Update a job', 'wp-career-board' ),
				'description' => __( 'Change the given fields of a job; the others stay. Returns the values it replaced.', 'wp-career-board' ),
				// Not idempotent: publishing a closed job again starts a new period.
				'annotations' => self::marks( false, true, false, true ),
				'confirm'     => true,
				'input'       => Abilities::input( array( 'id' => self::id( $job ) ) + self::job_input(), array( 'id' ) ),
				'output'      => Abilities::output( self::job_fields(), array( 'id' ) ),
				'rest'        => array( 'PUT', '/wcb/v1/jobs/{id}' ),
				'previous'    => '/wcb/v1/jobs/{id}',
			),
			'career-board/delete-job'       => array(
				'label'       => __( 'Delete a job', 'wp-career-board' ),
				'description' => __( 'Move a job to the trash. Its open applications are closed.', 'wp-career-board' ),
				'annotations' => self::marks( false, true, true, true ),
				'confirm'     => true,
				'input'       => Abilities::input( array( 'id' => self::id( $job ) ), array( 'id' ) ),
				'output'      => Abilities::output(
					self::types(
						array(
							'deleted' => 'boolean',
							'id'      => 'integer',
						)
					),
					array( 'deleted', 'id' )
				),
				'rest'        => array( 'DELETE', '/wcb/v1/jobs/{id}' ),
			),
			'career-board/approve-job'      => array(
				'label'       => __( 'Approve a job', 'wp-career-board' ),
				'description' => __( 'Publish a job that waits for review. The employer is emailed.', 'wp-career-board' ),
				'annotations' => self::marks( false, false, true, true ),
				'input'       => Abilities::input( array( 'id' => self::id( $job ) ), array( 'id' ) ),
				'output'      => $status,
				'rest'        => array( 'POST', '/wcb/v1/jobs/{id}/approve' ),
			),
			'career-board/reject-job'       => array(
				'label'       => __( 'Reject a job', 'wp-career-board' ),
				'description' => __( 'Take a job off the site and email the employer the reason.', 'wp-career-board' ),
				'annotations' => self::marks( false, true, false, true ),
				'confirm'     => true,
				'input'       => Abilities::input(
					array(
						'id'     => self::id( $job ),
						'reason' => array(
							'type'        => 'string',
							'description' => __( 'What the employer reads.', 'wp-career-board' ),
						),
					),
					array( 'id' )
				),
				'output'      => $status,
				'rest'        => array( 'POST', '/wcb/v1/jobs/{id}/reject' ),
			),
			'career-board/resolve-job-flag' => array(
				'label'       => __( 'Resolve reports on a job', 'wp-career-board' ),
				'description' => __( 'Dismiss the reports members made about a job, or take the job off the site.', 'wp-career-board' ),
				'annotations' => self::marks( false, true, false, true ),
				'confirm'     => true,
				'input'       => Abilities::input(
					array(
						'id'     => self::id( $job ),
						'action' => array(
							'type' => 'string',
							'enum' => array( 'dismiss', 'unpublish' ),
						),
					),
					array( 'id', 'action' )
				),
				'output'      => $status,
				'rest'        => array( 'POST', '/wcb/v1/jobs/{id}/resolve-flag' ),
			),
		);
	}

	/**
	 * Companies.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function companies(): array {
		$company = __( 'Company id.', 'wp-career-board' );
		$text    = self::types(
			array_fill_keys( array( 'name', 'description', 'tagline', 'website', 'industry', 'size', 'hq', 'company_type', 'founded', 'linkedin', 'twitter' ), 'string' )
		);
		$fields  = self::types(
			array(
				'id'          => 'integer',
				'trust_level' => 'string',
				'verified'    => 'boolean',
				'permalink'   => 'string',
			)
		);

		return array(
			'career-board/list-companies'    => array(
				'label'       => __( 'List companies', 'wp-career-board' ),
				'description' => __( 'The companies on the job board.', 'wp-career-board' ),
				'annotations' => self::marks( true, false, true, false ),
				'input'       => Abilities::input( self::types( array( 'search' => 'string' ) ) + self::paging() ),
				'output'      => self::page_of( 'companies', self::types( array( 'id' => 'integer' ) ) ),
				'rest'        => array( 'GET', '/wcb/v1/companies' ),
			),
			'career-board/get-company'       => array(
				'label'       => __( 'Get a company', 'wp-career-board' ),
				'description' => __( 'One company with its profile, trust level and number of open jobs.', 'wp-career-board' ),
				'annotations' => self::marks( true, false, true, false ),
				'input'       => Abilities::input( array( 'id' => self::id( $company ) ), array( 'id' ) ),
				'output'      => Abilities::output( $fields + $text, array( 'id', 'name' ) ),
				'rest'        => array( 'GET', '/wcb/v1/employers/{id}' ),
			),
			'career-board/update-company'    => array(
				'label'       => __( 'Update a company', 'wp-career-board' ),
				'description' => __( 'Change the given fields of a company; the others stay. Returns the values it replaced.', 'wp-career-board' ),
				'annotations' => self::marks( false, true, true, false ),
				'confirm'     => true,
				'input'       => Abilities::input( array( 'id' => self::id( $company ) ) + $text, array( 'id' ) ),
				'output'      => Abilities::output( $fields, array( 'id' ) ),
				'rest'        => array( 'PUT', '/wcb/v1/employers/{id}' ),
				'previous'    => '/wcb/v1/employers/{id}',
			),
			'career-board/set-company-trust' => array(
				'label'       => __( 'Set the trust level of a company', 'wp-career-board' ),
				'description' => __( 'Give a company the verified, trusted or premium badge, or take it away with an empty value.', 'wp-career-board' ),
				'annotations' => self::marks( false, true, true, false ),
				'confirm'     => true,
				'input'       => Abilities::input(
					array(
						'id'          => self::id( $company ),
						'trust_level' => array(
							'type' => 'string',
							'enum' => array( '', 'verified', 'trusted', 'premium' ),
						),
					),
					array( 'id', 'trust_level' )
				),
				'output'      => Abilities::output(
					self::types(
						array(
							'id'          => 'integer',
							'trust_level' => 'string',
						)
					),
					array( 'id', 'trust_level' )
				),
				'rest'        => array( 'POST', '/wcb/v1/companies/{id}/trust' ),
				'previous'    => '/wcb/v1/employers/{id}',
			),
			'career-board/delete-company'    => array(
				'label'       => __( 'Delete a company', 'wp-career-board' ),
				'description' => __( 'Move a company to the trash. Its jobs are closed.', 'wp-career-board' ),
				'annotations' => self::marks( false, true, true, true ),
				'confirm'     => true,
				'input'       => Abilities::input( array( 'id' => self::id( $company ) ), array( 'id' ) ),
				'output'      => Abilities::output( array( 'companies' => array( 'type' => 'array' ) ) ),
				'rest'        => array( 'DELETE', '/wcb/v1/employers/{id}' ),
			),
		);
	}

	/**
	 * Applications.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function applications(): array {
		$fields = self::types(
			array(
				'id'              => 'integer',
				'status'          => 'string',
				'applicant_name'  => 'string',
				'applicant_email' => 'string',
			)
		);
		// Resume file addresses: an upload from before private files is a plain public link.
		$hide = array( 'resume_url', 'resume_file_url' );

		return array(
			'career-board/list-applications'         => array(
				'label'       => __( 'List applications', 'wp-career-board' ),
				'description' => __( 'The applications a job received, with a count per status.', 'wp-career-board' ),
				'annotations' => self::marks( true, false, true, false ),
				'input'       => Abilities::input(
					array(
						'id'     => self::id( __( 'Job id.', 'wp-career-board' ) ),
						'status' => array( 'type' => 'string' ),
					) + self::paging(),
					array( 'id' )
				),
				'output'      => self::page_of( 'applications', $fields ),
				'rest'        => array( 'GET', '/wcb/v1/jobs/{id}/applications' ),
				'hide'        => $hide,
			),
			'career-board/get-application'           => array(
				'label'       => __( 'Get an application', 'wp-career-board' ),
				'description' => __( 'One application with its cover letter, answers, status and history.', 'wp-career-board' ),
				'annotations' => self::marks( true, false, true, false ),
				'input'       => Abilities::input( array( 'id' => self::id( __( 'Application id.', 'wp-career-board' ) ) ), array( 'id' ) ),
				'output'      => Abilities::output( $fields, array( 'id', 'status' ) ),
				'rest'        => array( 'GET', '/wcb/v1/applications/{id}' ),
				'hide'        => $hide,
			),
			'career-board/update-application-status' => array(
				'label'       => __( 'Change the status of an application', 'wp-career-board' ),
				'description' => __( 'Move an application to another status. The candidate is emailed.', 'wp-career-board' ),
				'annotations' => self::marks( false, true, false, true ),
				'confirm'     => true,
				'input'       => Abilities::input(
					array(
						'id'     => self::id( __( 'Application id.', 'wp-career-board' ) ),
						'status' => array(
							'type' => 'string',
							'enum' => array_values( \WCB\Modules\Applications\ApplicationStatus::employer_actionable() ),
						),
						'note'   => array( 'type' => 'string' ),
					),
					array( 'id', 'status' )
				),
				'output'      => Abilities::output(
					self::types(
						array(
							'id'       => 'integer',
							'changed'  => 'boolean',
							'notified' => 'boolean',
						)
					),
					array( 'id', 'changed' )
				),
				'rest'        => array( 'PUT', '/wcb/v1/applications/{id}/status' ),
				'previous'    => '/wcb/v1/applications/{id}',
			),
		);
	}

	/**
	 * Settings.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function settings(): array {
		$value = array( 'type' => array( 'string', 'integer', 'boolean' ) );
		return array(
			'career-board/get-settings'    => array(
				'label'       => __( 'Get settings', 'wp-career-board' ),
				'description' => __( 'Settings of the job board with what each one does, its value, its default and what it accepts. Search for a word or give a section; without either, all settings are returned. A saved key is shown as ********.', 'wp-career-board' ),
				'annotations' => self::marks( true, false, true, false ),
				'input'       => Abilities::input(
					array(
						'search'  => array(
							'type'        => 'string',
							'description' => __( 'Words to look for in the name and description.', 'wp-career-board' ),
						),
						'section' => array(
							'type'        => 'string',
							'description' => __( 'A settings_sections id from describe, for example listings or emails.', 'wp-career-board' ),
						),
					)
				),
				'output'      => Abilities::output(
					array(
						'settings' => array(
							'type'  => 'array',
							'items' => Abilities::output(
								self::types(
									array(
										'id'          => 'string',
										'label'       => 'string',
										'description' => 'string',
										'section'     => 'string',
										'where'       => 'string',
										'type'        => 'string',
										'min'         => 'integer',
										'max'         => 'integer',
									)
								) + array(
									'value'   => $value,
									'default' => $value,
									'choices' => array(
										'type'  => 'array',
										'items' => Abilities::output(
											self::types(
												array(
													'value' => 'string',
													'label' => 'string',
												)
											)
										),
									),
								),
								array( 'id', 'label', 'section', 'type', 'value', 'default' )
							),
						),
						'total'    => array( 'type' => 'integer' ),
					),
					array( 'settings', 'total' )
				),
				'callback'    => static function ( array $input ) {
					$settings = SettingsCatalog::read( (string) ( $input['section'] ?? '' ), (string) ( $input['search'] ?? '' ) );
					return array(
						'settings' => $settings,
						'total'    => count( $settings ),
					);
				},
			),
			'career-board/update-settings' => array(
				'label'       => __( 'Update settings', 'wp-career-board' ),
				'description' => __( 'Change one or more settings by id. When one value is not accepted, nothing is changed and the reason is returned. The result lists the old and new values, so a change can be put back.', 'wp-career-board' ),
				'annotations' => self::marks( false, false, true, false ),
				'input'       => Abilities::input(
					array(
						'settings' => array(
							'type'                 => 'object',
							'minProperties'        => 1,
							'additionalProperties' => $value,
							'description'          => __( 'New values keyed by setting id, for example {"jobs_per_page": 24}. Read ids and accepted values with get-settings.', 'wp-career-board' ),
						),
						'dry_run'  => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => __( 'Check the values and list what would change, without saving.', 'wp-career-board' ),
						),
					),
					array( 'settings' )
				),
				'output'      => Abilities::output(
					array(
						'changed' => array(
							'type'  => 'array',
							'items' => Abilities::output(
								array(
									'id'  => array( 'type' => 'string' ),
									'old' => $value,
									'new' => $value,
								),
								array( 'id', 'old', 'new' )
							),
						),
						'dry_run' => array( 'type' => 'boolean' ),
					),
					array( 'changed', 'dry_run' )
				),
				'callback'    => static function ( array $input ) {
					$dry_run = ! empty( $input['dry_run'] );
					$changed = SettingsCatalog::save( $input['settings'], $dry_run );
					return is_wp_error( $changed ) ? $changed : array(
						'changed' => $changed,
						'dry_run' => $dry_run,
					);
				},
			),
		);
	}
}
