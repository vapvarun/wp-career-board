<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- hyphenated endpoint name follows project autoloader convention.
/**
 * Employers REST endpoint — company CRUD and job listing.
 *
 * @package WP_Career_Board
 * @since   1.0.0
 */

declare( strict_types=1 );

namespace WCB\Api\Endpoints;

use WCB\Api\RestController;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles /wcb/v1/employers REST routes.
 *
 * Employer profile (wcb_company) create, read, update, and job listing.
 * All permission checks use the Abilities API.
 *
 * @since 1.0.0
 */
final class EmployersEndpoint extends RestController {

	/**
	 * Company fields that hold a web address (saved through Text::web_url()).
	 *
	 * @since 1.8.4
	 */
	private const LINK_PARAMS = array( 'website', 'linkedin', 'twitter' );

	/**
	 * Register all employer routes.
	 *
	 * @since  1.0.0
	 * @return void
	 */
	public function register_routes(): void {
		// `required: true` is intentionally NOT declared on these args — same
		// reason as candidates/register: a logged-in user with no role should
		// be promote-only (no new credentials needed) and `required` would
		// short-circuit with 400 before `register_employer()` runs. The
		// callback validates the not-logged-in branch explicitly.
		register_rest_route(
			$this->namespace,
			'/employers/register',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'register_employer' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'first_name'   => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'last_name'    => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'email'        => array(
						'type'              => 'string',
						'format'            => 'email',
						'sanitize_callback' => array( \WCB\Core\Text::class, 'email' ),
					),
					'company_name' => array(
						'type'              => 'string',
						'sanitize_callback' => static fn( $value ): string => \WCB\Core\Text::line_to_save( (string) $value ),
					),
					'password'     => array(
						'type' => 'string',
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/employers',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_item' ),
				'permission_callback' => array( $this, 'create_item_permissions_check' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/employers/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => '__return_true',
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'delete_item_permissions_check' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/employers/(?P<id>\d+)/main',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'set_main' ),
				'permission_callback' => array( $this, 'update_item_permissions_check' ),
			)
		);

		// Co-owners (1.8.6): everyone who runs the company sees them; only its
		// creator (or an admin) adds or removes one.
		register_rest_route(
			$this->namespace,
			'/employers/(?P<id>\d+)/owners',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_owners' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'add_owner' ),
					'permission_callback' => array( $this, 'delete_item_permissions_check' ),
					'args'                => array(
						'user_id' => array(
							'type'              => 'integer',
							'required'          => true,
							'minimum'           => 1,
							'sanitize_callback' => 'absint',
							'validate_callback' => 'rest_validate_request_arg',
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/employers/(?P<id>\d+)/owners/(?P<user_id>\d+)',
			array(
				'methods'             => \WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'remove_owner' ),
				'permission_callback' => array( $this, 'delete_item_permissions_check' ),
			)
		);
		register_rest_route(
			$this->namespace,
			'/employers/(?P<id>\d+)/owners/search',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'search_owners' ),
				'permission_callback' => array( $this, 'delete_item_permissions_check' ),
				'args'                => array(
					'search' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/employers/me/companies',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_my_companies' ),
				'permission_callback' => array( $this, 'get_my_jobs_permissions_check' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/employers/(?P<id>\d+)/jobs',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_jobs' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			$this->namespace,
			'/employers/(?P<id>\d+)/applications',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_applications' ),
				'permission_callback' => array( $this, 'get_applications_permissions_check' ),
				'args'                => self::pagination_args(),
			)
		);

		register_rest_route(
			$this->namespace,
			'/employers/(?P<id>\d+)/logo',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'upload_logo' ),
				'permission_callback' => array( $this, 'update_item_permissions_check' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/employers/me/jobs',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_my_jobs' ),
				'permission_callback' => array( $this, 'get_my_jobs_permissions_check' ),
				'args'                => self::pagination_args() + self::company_filter_args() + array(
					'orderby' => array(
						'description'       => __( 'Sort order: newest first, most applicants first, or soonest closing date first.', 'wp-career-board' ),
						'type'              => 'string',
						'enum'              => array( 'date', 'applicants', 'deadline' ),
						'default'           => 'date',
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_key',
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/employers/me/applications',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_my_applications' ),
				'permission_callback' => array( $this, 'get_my_jobs_permissions_check' ),
				'args'                => self::pagination_args() + self::company_filter_args() + array(
					// Applications received in the last N days (the Overview's 'New This Week').
					'since_days' => array(
						'description'       => __( 'Only applications received in the last N days (0 = any time).', 'wp-career-board' ),
						'type'              => 'integer',
						'default'           => 0,
						'minimum'           => 0,
						'maximum'           => 365,
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	// --- Route callbacks --------------------------------------------------------

	/**
	 * Register a new employer user with a company profile.
	 *
	 * Open endpoint — requires no authentication.
	 * Creates a WordPress user, assigns the wcb_employer role, creates a
	 * wcb_company post, and logs the new user in via auth cookies.
	 *
	 * @since 1.0.0
	 *
	 * @param  \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function register_employer( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$refused = $this->refused_value( $request );
		if ( $refused ) {
			return $refused;
		}
		$company_name = (string) $request->get_param( 'company_name' );

		// Logged-in user without the employer role: just promote them and create their company.
		if ( is_user_logged_in() ) {
			$user = wp_get_current_user();
			if ( in_array( 'wcb_employer', (array) $user->roles, true ) ) {
				return new \WP_Error(
					'wcb_already_employer',
					__( 'You are already registered as an employer.', 'wp-career-board' ),
					array( 'status' => 409 )
				);
			}
			if ( in_array( 'wcb_candidate', (array) $user->roles, true ) ) {
				return new \WP_Error(
					'wcb_candidate_account',
					__( 'Your account is already registered as a candidate. Use a different account to post jobs.', 'wp-career-board' ),
					array( 'status' => 409 )
				);
			}
			if ( '' === trim( $company_name ) ) {
				return new \WP_Error(
					'wcb_missing_company',
					__( 'Company name is required.', 'wp-career-board' ),
					array( 'status' => 400 )
				);
			}
			\WCB\Core\Roles::grant_member_role( $user, 'wcb_employer' );
			$user_id = $user->ID;

			$company_id = wp_insert_post(
				array(
					'post_type'   => 'wcb_company',
					'post_title'  => wp_slash( $company_name ),
					'post_status' => 'publish',
					'post_author' => $user_id,
				)
			);
			if ( $company_id && ! is_wp_error( $company_id ) ) {
				update_user_meta( $user_id, '_wcb_company_id', $company_id );
				$reg_meta = array(
					'website'  => '_wcb_website',
					'industry' => '_wcb_industry',
					'size'     => '_wcb_company_size',
					'hq'       => '_wcb_hq_location',
				);
				foreach ( $reg_meta as $param => $meta_key ) {
					$val = $request->get_param( $param );
					if ( $val ) {
						update_post_meta( $company_id, $meta_key, wp_slash( 'website' === $param ? \WCB\Core\Text::web_url( (string) $val ) : sanitize_text_field( (string) $val ) ) );
					}
				}
				\WCB\Core\Locations::sync_company_hq( (int) $company_id, (string) $request->get_param( 'hq' ) );
			}
			$resolved_company_id = ( $company_id && ! is_wp_error( $company_id ) ) ? (int) $company_id : 0;
			do_action( 'wcb_employer_registered', $user_id, $resolved_company_id );

			$dashboard_id  = \WCB\Admin\Pages::get_id( 'employer_dashboard_page' );
			$dashboard_url = $dashboard_id > 0
				? (string) get_permalink( $dashboard_id )
				: home_url( '/' );

			return rest_ensure_response(
				array(
					'user_id'       => $user_id,
					'company_id'    => $resolved_company_id,
					'dashboard_url' => $dashboard_url,
				)
			);
		}

		if ( ! get_option( 'users_can_register', false ) ) {
			return new \WP_Error(
				'wcb_registration_disabled',
				__( 'User registration is currently disabled.', 'wp-career-board' ),
				array( 'status' => 403 )
			);
		}

		$first_name = (string) $request->get_param( 'first_name' );
		$last_name  = (string) $request->get_param( 'last_name' );
		$email      = (string) $request->get_param( 'email' );
		$password   = (string) $request->get_param( 'password' );
		$cn_input   = (string) $request->get_param( 'company_name' );

		$missing = array();
		if ( '' === trim( $first_name ) ) {
			$missing[] = 'first_name';
		}
		if ( '' === trim( $email ) ) {
			$missing[] = 'email';
		}
		if ( '' === trim( $cn_input ) ) {
			$missing[] = 'company_name';
		}
		if ( '' === $password ) {
			$missing[] = 'password';
		}
		if ( ! empty( $missing ) ) {
			return new \WP_Error(
				'wcb_missing_params',
				sprintf(
					/* translators: %s: comma-separated list of missing field names. */
					__( 'Missing required fields: %s', 'wp-career-board' ),
					implode( ', ', $missing )
				),
				array( 'status' => 400 )
			);
		}

		// The sign-up limit counts every attempt, including one for an address that
		// already has an account; checked after it, the 409 would be a free probe.
		$username = sanitize_user( strtolower( $first_name . '.' . $last_name ), true );
		if ( ! $username ) {
			$username = sanitize_user( strtolower( $email ), true );
		}
		if ( username_exists( $username ) ) {
			$username = $username . wp_rand( 100, 999 );
		}

		$wcb_guard = $this->registration_guard( $request, $username, $email );
		if ( $wcb_guard instanceof \WP_Error ) {
			return $wcb_guard;
		}

		if ( email_exists( $email ) ) {
			return new \WP_Error(
				'wcb_email_exists',
				__( 'An account with this email address already exists.', 'wp-career-board' ),
				array( 'status' => 409 )
			);
		}

		if ( strlen( $password ) < 8 ) {
			return new \WP_Error(
				'wcb_weak_password',
				__( 'Password must be at least 8 characters.', 'wp-career-board' ),
				array( 'status' => 400 )
			);
		}

		$user_id = wp_insert_user(
			array(
				'user_login'   => $username,
				'user_email'   => $email,
				'user_pass'    => $password,
				'first_name'   => wp_slash( $first_name ),
				'last_name'    => wp_slash( $last_name ),
				'display_name' => wp_slash( trim( $first_name . ' ' . $last_name ) ),
				'meta_input'   => \WCB\Modules\Account\EmailVerification::signup_meta(),
			)
		);

		if ( is_wp_error( $user_id ) ) {
			return new \WP_Error(
				'wcb_registration_failed',
				$user_id->get_error_message(),
				array( 'status' => 500 )
			);
		}
		// Created on the site's default role, then given ours on top of it.
		\WCB\Core\Roles::grant_member_role( new \WP_User( (int) $user_id ), 'wcb_employer' );

		// Create the employer's company profile and link it to the user. Not public while
		// the account is held back: EmployersModule::publish_held_company() does that later.
		$company_id = wp_insert_post(
			array(
				'post_type'   => 'wcb_company',
				'post_title'  => wp_slash( $company_name ),
				'post_status' => \WCB\Modules\Account\EmailVerification::sign_in_refusal( (int) $user_id ) ? 'draft' : 'publish',
				'post_author' => $user_id,
			)
		);

		if ( $company_id && ! is_wp_error( $company_id ) ) {
			update_user_meta( $user_id, '_wcb_company_id', $company_id );

			$reg_meta = array(
				'website'  => '_wcb_website',
				'industry' => '_wcb_industry',
				'size'     => '_wcb_company_size',
				'hq'       => '_wcb_hq_location',
			);
			foreach ( $reg_meta as $param => $meta_key ) {
				$val = $request->get_param( $param );
				if ( $val ) {
					update_post_meta( $company_id, $meta_key, wp_slash( 'website' === $param ? \WCB\Core\Text::web_url( (string) $val ) : sanitize_text_field( (string) $val ) ) );
				}
			}
			\WCB\Core\Locations::sync_company_hq( (int) $company_id, (string) $request->get_param( 'hq' ) );
		}

		// Authenticate the new user immediately.
		// With verification on, the account stays signed out until the
		// emailed link is opened (EmailVerification handles it).
		$wcb_verify = \WCB\Modules\Account\EmailVerification::is_required();
		$wcb_note   = '';
		if ( $wcb_verify ) {
			\WCB\Modules\Account\EmailVerification::start( (int) $user_id );
		} else {
			$wcb_note = \WCB\Modules\Account\EmailVerification::sign_in( (int) $user_id );
		}

		$resolved_company_id = ( $company_id && ! is_wp_error( $company_id ) ) ? (int) $company_id : 0;
		do_action( 'wcb_employer_registered', $user_id, $resolved_company_id );

		$dashboard_id  = \WCB\Admin\Pages::get_id( 'employer_dashboard_page' );
		$dashboard_url = $dashboard_id > 0
			? (string) get_permalink( $dashboard_id )
			: home_url( '/' );

		return rest_ensure_response(
			array(
				'user_id'               => $user_id,
				'company_id'            => $resolved_company_id,
				'dashboard_url'         => $dashboard_url,
				'verification_required' => $wcb_verify,
				// Why the new member is not signed in yet (waiting for approval, say); '' when they are.
				'sign_in_note'          => $wcb_note,
			)
		);
	}

	/**
	 * Refuse a link that is not a web address, or a founding year that is not one,
	 * before anything is saved.
	 *
	 * @since 1.8.7
	 *
	 * @param \WP_REST_Request $request    Request.
	 * @param int              $company_id Company being edited, 0 for a new one.
	 * @return \WP_Error|null
	 */
	private function refused_value( \WP_REST_Request $request, int $company_id = 0 ): ?\WP_Error {
		foreach ( self::LINK_PARAMS as $param ) {
			$value = $request->get_param( $param );
			if ( is_string( $value ) && \WCB\Core\Text::is_refused_url( $value ) ) {
				return new \WP_Error( 'rest_invalid_param', \WCB\Core\Text::web_url_error(), array( 'status' => 400 ) );
			}
		}
		$founded = $request->get_param( 'founded' );
		$why     = null === $founded ? '' : \WCB\Core\CompanyMetaShape::founded_error( is_scalar( $founded ) ? sanitize_text_field( (string) $founded ) : 'x', $company_id );
		if ( '' !== $why ) {
			return new \WP_Error( 'rest_invalid_param', $why, array( 'status' => 400 ) );
		}
		return null;
	}

	/**
	 * Create a new company profile for the current employer.
	 *
	 * @since 1.0.0
	 *
	 * @param  \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_item( $request ): \WP_REST_Response|\WP_Error {
		$refused = $this->refused_value( $request );
		if ( $refused ) {
			return $refused;
		}
		$name = \WCB\Core\Text::line_to_save( (string) $request->get_param( 'name' ) );
		if ( empty( $name ) ) {
			return new \WP_Error(
				'wcb_missing_name',
				__( 'Company name is required.', 'wp-career-board' ),
				array( 'status' => 400 )
			);
		}

		// An administrator can create it for an employer.
		$owner_id = get_current_user_id();
		$for      = absint( $request->get_param( 'owner_id' ) );
		if ( $for && $for !== $owner_id && $this->check_ability( 'wcb/manage-settings' ) ) {
			if ( ! user_can( $for, 'wcb_post_jobs' ) ) {
				return new \WP_Error( 'wcb_owner_not_employer', __( 'That person does not have an Employer account.', 'wp-career-board' ), array( 'status' => 400 ) );
			}
			$owner_id = $for;
		}

		$make_main  = (bool) $request->get_param( 'make_main' ) || 0 === \WCB\Core\CompanyMetaShape::resolve_company_id( $owner_id );
		$company_id = wp_insert_post(
			array(
				'post_type'    => 'wcb_company',
				'post_title'   => wp_slash( $name ),
				'post_content' => wp_slash( wp_kses_post( (string) ( $request->get_param( 'description' ) ?? '' ) ) ),
				'post_status'  => 'publish',
				'post_author'  => $owner_id,
			),
			true
		);

		if ( is_wp_error( $company_id ) ) {
			return $company_id;
		}

		$meta_map = array(
			'website'      => '_wcb_website',
			'industry'     => '_wcb_industry',
			'size'         => '_wcb_company_size',
			'tagline'      => '_wcb_tagline',
			'hq'           => '_wcb_hq_location',
			'company_type' => '_wcb_company_type',
			'founded'      => '_wcb_founded',
			'linkedin'     => '_wcb_linkedin',
			'twitter'      => '_wcb_twitter',
		);
		foreach ( $meta_map as $param => $meta_key ) {
			$value = $request->get_param( $param );
			if ( null !== $value ) {
				$value = match ( true ) {
					in_array( $param, self::LINK_PARAMS, true ) => \WCB\Core\Text::web_url( (string) $value ),
					'tagline' === $param                       => \WCB\Core\Text::line_to_save( (string) $value ),
					default                                    => sanitize_text_field( (string) $value ),
				};
				update_post_meta( $company_id, $meta_key, wp_slash( 'company_type' === $param ? \WCB\Core\CompanyMetaShape::type_slug( $value ) : $value ) );
			}
		}
		$hq_value = $request->get_param( 'hq' );
		if ( null !== $hq_value ) {
			\WCB\Core\Locations::sync_company_hq( (int) $company_id, (string) $hq_value );
		}
		// New companies start at trust level "new".
		update_post_meta( $company_id, '_wcb_trust_level', 'new' );

		// It becomes the main company only when asked or when there is none:
		// adding a second company used to switch the main one silently.
		if ( $make_main ) {
			update_user_meta( $owner_id, '_wcb_company_id', $company_id );

			// Adopt any jobs the employer posted before this company existed — they
			// never got _wcb_company_id (JobsEndpoint only stamps it when the user
			// already has a company), so without this they stay invisible in My Jobs
			// once the dashboard queries by company.
			$this->backfill_orphan_jobs( $owner_id, (int) $company_id );
		}

		return rest_ensure_response( $this->prepare_company( get_post( $company_id ) ) );
	}

	/**
	 * Retrieve a single company profile.
	 *
	 * @since 1.0.0
	 *
	 * @param  \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_item( $request ): \WP_REST_Response|\WP_Error {
		$post = get_post( (int) $request['id'] );
		// A company that is not published (a draft, or hidden by a ban) is its owner's and the admin's only.
		if ( ! $post || 'wcb_company' !== $post->post_type
			|| ( 'publish' !== $post->post_status && get_current_user_id() !== (int) $post->post_author && ! $this->check_ability( 'wcb/manage-settings' ) )
			|| \WCB\Modules\Employers\EmployersModule::is_hidden_company( $post, get_current_user_id() ) ) {
			return new \WP_Error(
				'wcb_not_found',
				__( 'Company not found.', 'wp-career-board' ),
				array( 'status' => 404 )
			);
		}
		$data = $this->prepare_company( $post );
		// Per viewer, so read here and never stored with the company.
		$data['is_bookmarked'] = in_array( (string) $post->ID, (array) get_user_meta( get_current_user_id(), '_wcb_company_bookmark', false ), true );
		return rest_ensure_response( $data );
	}

	/**
	 * Update a company profile.
	 *
	 * @since 1.0.0
	 *
	 * @param  \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_item( $request ): \WP_REST_Response|\WP_Error {
		$post = get_post( (int) $request['id'] );
		if ( ! $post || 'wcb_company' !== $post->post_type ) {
			return new \WP_Error(
				'wcb_not_found',
				__( 'Company not found.', 'wp-career-board' ),
				array( 'status' => 404 )
			);
		}

		$refused = $this->refused_value( $request, (int) $post->ID );
		if ( $refused ) {
			return $refused;
		}

		$data = array( 'ID' => $post->ID );
		$name = $request->get_param( 'name' );
		if ( null !== $name ) {
			$data['post_title'] = \WCB\Core\Text::title_to_save( (string) $name, $post->post_title );
			if ( '' === trim( $data['post_title'] ) ) {
				return new \WP_Error( 'wcb_missing_name', __( 'Company name is required.', 'wp-career-board' ), array( 'status' => 400 ) );
			}
		}
		$custom = $request->get_param( 'custom_fields' );
		if ( is_array( $custom ) ) {
			$wcb_field_error = \WCB\Core\FormCustomFields::required_error( (array) apply_filters( 'wcb_company_form_fields', array(), (int) $post->ID ), $custom, (int) $post->ID );
			if ( $wcb_field_error ) {
				return $wcb_field_error;
			}
		}
		$desc = $request->get_param( 'description' );
		if ( null !== $desc ) {
			$data['post_content'] = wp_kses_post( (string) $desc );
		}
		$changed  = count( $data ) > 1;
		$is_admin = $this->check_ability( 'wcb/manage-settings' );

		// A logo that is already in the media library; 0 takes it away.
		$logo_id = $request->get_param( 'logo_id' );
		if ( null !== $logo_id && $is_admin ) {
			if ( absint( $logo_id ) && ! wp_attachment_is_image( absint( $logo_id ) ) ) {
				return new \WP_Error( 'wcb_logo_not_image', __( 'That is not an image in the media library.', 'wp-career-board' ), array( 'status' => 400 ) );
			}
			absint( $logo_id ) ? set_post_thumbnail( $post->ID, absint( $logo_id ) ) : delete_post_thumbnail( $post->ID );
			$changed = true;
		}
		$featured = $request->get_param( 'featured' );
		if ( null !== $featured && $is_admin ) {
			update_post_meta( $post->ID, '_wcb_featured', rest_sanitize_boolean( $featured ) ? '1' : '0' );
			$changed = true;
		}

		$meta_map = array(
			'website'      => '_wcb_website',
			'industry'     => '_wcb_industry',
			'size'         => '_wcb_company_size',
			'tagline'      => '_wcb_tagline',
			'hq'           => '_wcb_hq_location',
			'company_type' => '_wcb_company_type',
			'founded'      => '_wcb_founded',
			'linkedin'     => '_wcb_linkedin',
			'twitter'      => '_wcb_twitter',
		);
		foreach ( $meta_map as $param => $meta_key ) {
			$value = $request->get_param( $param );
			if ( null !== $value ) {
				$value = match ( true ) {
					in_array( $param, self::LINK_PARAMS, true ) => \WCB\Core\Text::web_url( (string) $value ),
					'tagline' === $param                       => \WCB\Core\Text::line_to_save( (string) $value ),
					default                                    => sanitize_text_field( (string) $value ),
				};
				update_post_meta( $post->ID, $meta_key, wp_slash( 'company_type' === $param ? \WCB\Core\CompanyMetaShape::type_slug( $value ) : $value ) );
				$changed = true;
			}
		}
		$hq_value = $request->get_param( 'hq' );
		if ( null !== $hq_value ) {
			\WCB\Core\Locations::sync_company_hq( (int) $post->ID, (string) $hq_value );
			$changed = true;
		}

		// Persist filter-injected custom fields (Pro Field Builder + add-ons).
		if ( is_array( $custom ) ) {
			$groups = (array) apply_filters( 'wcb_company_form_fields', array(), (int) $post->ID );
			\WCB\Core\FormCustomFields::save_values( $groups, (int) $post->ID, $custom );
			$changed = true;
		}

		// Fire save_post_wcb_company for any change — including meta-only edits —
		// so the /companies list cache (invalidated on that hook) rebuilds.
		// Without this, a tagline/industry/size/hq-only save leaves the public
		// company directory serving stale brand data until the transient expires.
		if ( $changed ) {
			wp_update_post( wp_slash( $data ) );
		}

		// Adopt any of the owner's still-unlinked jobs. Create-time backfill only
		// covers employers who had orphans on the day they made the company; a job
		// orphaned afterwards (e.g. posted while the reciprocal user meta was
		// missing) needs a later hook, and editing the profile is the one action
		// every employer performs.
		$this->backfill_orphan_jobs( (int) $post->post_author, (int) $post->ID );

		return rest_ensure_response( $this->prepare_company( get_post( $post->ID ) ) );
	}

	/**
	 * List jobs for the currently authenticated employer.
	 *
	 * When the employer has a linked company, delegates to get_jobs() so the
	 * response shape is identical (includes appCount, editUrl, etc.). When no
	 * company exists yet the employer may still have pending/published jobs
	 * (posted before they created a profile), so we query directly by author.
	 *
	 * @since 1.0.0
	 *
	 * @param  \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	/**
	 * Job statuses an employer/admin may see for their own company vs the public.
	 *
	 * Single source of truth (R1) — a new lifecycle status is added here, not in
	 * each query. Previously this allowlist was duplicated across three sites in
	 * this endpoint, so a new status silently missed some views. Public + static
	 * since 1.8.0 so `CommunityNotificationContract::job_visible()` answers the
	 * same way instead of carrying a second copy of this allowlist.
	 *
	 * @since 1.8.0 Public + static (was private).
	 *
	 * @param bool $is_owner_or_admin Viewer owns the company or is an admin.
	 * @return string[]
	 */
	public static function owner_visible_statuses( bool $is_owner_or_admin ): array {
		return $is_owner_or_admin
			? array( 'publish', 'pending', 'draft', 'wcb_closed', 'wcb_expired' )
			: array( 'publish' );
	}

	/**
	 * Why a closed job was closed for its owner, when it wasn't their doing.
	 *
	 * @since 1.8.1
	 *
	 * @param \WP_Post $job Job post.
	 * @return string '' when there is nothing to explain.
	 */
	private static function closed_note( \WP_Post $job ): string {
		if ( 'company_removed' !== get_post_meta( $job->ID, \WCB\Modules\Employers\EmployersModule::CLOSED_REASON, true ) ) {
			return '';
		}
		return match ( $job->post_status ) {
			'wcb_closed' => __( 'Closed because its company was removed. Edit it to choose another company, then reopen it.', 'wp-career-board' ),
			'draft'      => __( 'Back to draft because its company was removed. Edit it to choose another company, then submit it for review.', 'wp-career-board' ),
			default      => '',
		};
	}

	/**
	 * Whether a job is a rejected listing — kept as a draft carrying a
	 * rejection reason (set by the moderation reject endpoint). Single source
	 * of truth so both My-Jobs builders label/flag it consistently.
	 *
	 * @since 1.2.0
	 * @param \WP_Post $post Job post.
	 * @return bool
	 */
	public static function is_rejected_job( \WP_Post $post ): bool {
		// The marker's presence is the signal, not its text: the reject dialog's
		// reason is optional, and an empty reason used to read as "never
		// rejected", letting the employer republish straight past moderation.
		return 'draft' === $post->post_status
			&& metadata_exists( 'post', $post->ID, '_wcb_rejection_reason' );
	}

	/**
	 * Stamp _wcb_company_id onto jobs the user posted before they had a company.
	 *
	 * A job created before the company existed never received the postmeta, so it
	 * stayed invisible once My Jobs switched to querying by company. Idempotent.
	 * Drained in batches of 500 — an agency account can carry thousands of jobs,
	 * so the old unbounded fetch was a memory/time hazard on a request that also
	 * has to return a REST response. Every fetched row is stamped, so the
	 * orphan set strictly shrinks and the loop terminates.
	 *
	 * @since 1.2.0
	 * @param int $user_id    Employer user ID.
	 * @param int $company_id The company just linked to that user.
	 * @return void
	 */
	private function backfill_orphan_jobs( int $user_id, int $company_id ): void {
		if ( $user_id <= 0 || $company_id <= 0 ) {
			return;
		}

		// Raw title, not get_the_title(): this value is written to post meta and
		// rendered on job cards. the_title filters (wptexturize) would persist
		// "Smith &#038; Sons" into the database permanently (Basecamp 10300166572).
		$company_name = (string) get_post_field( 'post_title', $company_id );

		do {
			$orphans = get_posts(
				array(
					'post_type'      => 'wcb_job',
					'author'         => $user_id,
					'post_status'    => 'any',
					// phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- bounded drain; every row fetched is stamped, so the set shrinks each pass.
					'posts_per_page' => 500,
					'fields'         => 'ids',
					'no_found_rows'  => true,
					'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one-off backfill bounded to a single author's jobs.
						array(
							'relation' => 'OR',
							array(
								'key'     => '_wcb_company_id',
								'compare' => 'NOT EXISTS',
							),
							array(
								'key'     => '_wcb_company_id',
								'value'   => array( '', '0' ),
								'compare' => 'IN',
							),
						),
						// An imported job's author may list for several shops: see imported_from_wpjm().
						array(
							'relation' => 'OR',
							array(
								'key'     => '_wcb_migrated_source',
								'compare' => 'NOT EXISTS',
							),
							array(
								'key'     => '_wcb_migrated_source',
								'value'   => 'wp-job-manager',
								'compare' => '!=',
							),
						),
					),
				)
			);

			$batch_size = count( $orphans );
			foreach ( $orphans as $job_id ) {
				update_post_meta( (int) $job_id, '_wcb_company_id', $company_id );
				update_post_meta( (int) $job_id, '_wcb_company_name', $company_name );
			}
		} while ( 500 === $batch_size );
	}

	public function get_my_jobs( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$company_id = $this->requested_company( $request );
		if ( is_wp_error( $company_id ) ) {
			return $company_id;
		}

		// Dashboard scope (EmployersModule::job_scope_sql()): jobs the employer
		// posted or that belong to any company they run, not just the primary one.
		global $wpdb;
		list( $paged, $per_page ) = self::paging( $request );
		$wcb_form_url             = $this->get_job_form_page_url();
		$wcb_statuses             = self::owner_visible_statuses( true );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $where is prepared; the page query adds only LIMIT/OFFSET.
		$where = $wpdb->prepare(
			"job.post_type = 'wcb_job' AND job.post_status IN ( " . implode( ', ', array_fill( 0, count( $wcb_statuses ), '%s' ) ) . ' )',
			...$wcb_statuses
		) . ' AND ' . \WCB\Modules\Employers\EmployersModule::job_scope_sql( get_current_user_id(), 'job', $company_id );

		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} job WHERE {$where}" );
		// Sorts join by indexed keys only (meta_key, post_id); applicants is one grouped
		// count, the same "any _wcb_job_id row" rule as each row's appCount.
		list( $join, $order ) = match ( (string) $request->get_param( 'orderby' ) ) {
			'applicants' => array(
				"LEFT JOIN ( SELECT meta_value AS job_id, COUNT(*) AS cnt FROM {$wpdb->postmeta} WHERE meta_key = '_wcb_job_id' GROUP BY meta_value ) ac ON ac.job_id = CAST( job.ID AS CHAR )",
				'COALESCE( ac.cnt, 0 ) DESC, ',
			),
			// Open deadlines soonest first; none or already passed go last.
			'deadline'   => array(
				"LEFT JOIN {$wpdb->postmeta} dl ON dl.post_id = job.ID AND dl.meta_key = '_wcb_deadline'",
				$wpdb->prepare( "( dl.meta_value IS NULL OR dl.meta_value = '' OR dl.meta_value < %s ) ASC, dl.meta_value ASC, ", gmdate( 'Y-m-d H:i:s' ) ),
			),
			default      => array( '', '' ),
		};
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT job.ID FROM {$wpdb->posts} job {$join} WHERE {$where} ORDER BY {$order}job.post_date DESC, job.ID DESC LIMIT %d OFFSET %d",
				$per_page,
				( $paged - 1 ) * $per_page
			)
		);
		// phpcs:enable
		$posts = $ids
			? get_posts(
				array(
					'post_type'      => 'wcb_job',
					'post_status'    => $wcb_statuses,
					'post__in'       => array_map( 'intval', $ids ),
					'orderby'        => 'post__in',
					'posts_per_page' => count( $ids ),
				)
			)
			: array();

		// Batch-count applications for this page of jobs in ONE query.
		$wcb_job_ids    = wp_list_pluck( $posts, 'ID' );
		$wcb_app_counts = array();
		if ( ! empty( $wcb_job_ids ) ) {
			$wcb_placeholders = implode( ',', array_fill( 0, count( $wcb_job_ids ), '%d' ) );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$wcb_rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT meta_value AS job_id, COUNT(*) AS cnt FROM {$wpdb->postmeta} WHERE meta_key = '_wcb_job_id' AND meta_value IN ({$wcb_placeholders}) GROUP BY meta_value",
					...$wcb_job_ids
				)
			);
			// phpcs:enable
			foreach ( (array) $wcb_rows as $wcb_row ) {
				$wcb_app_counts[ (int) $wcb_row->job_id ] = (int) $wcb_row->cnt;
			}
		}

		// Views in the last 30 days, also one query for the page (the owner's own jobs only).
		$wcb_view_counts = \WCB\Modules\Jobs\JobViewsRetention::counts( $wcb_job_ids );

		// Whether publishing a draft sends it to review, per board (one filter run per board on the page).
		$wcb_review_boards  = array();
		$wcb_goes_to_review = static function ( \WP_Post $p ) use ( &$wcb_review_boards ): bool {
			if ( self::is_rejected_job( $p ) ) {
				return true; // A rejected job always goes back to review.
			}
			$board = (int) get_post_meta( $p->ID, '_wcb_board_id', true );
			if ( ! isset( $wcb_review_boards[ $board ] ) ) {
				$wcb_review_boards[ $board ] = 'pending' === JobsEndpoint::default_status( new \WP_REST_Request( 'POST', '/wcb/v1/jobs' ), $board );
			}
			return $wcb_review_boards[ $board ];
		};

		$items = array_map(
			static function ( \WP_Post $p ) use ( $wcb_form_url, $wcb_app_counts, $wcb_view_counts, $wcb_goes_to_review ): array {
				$location_terms = \WCB\Core\Locations::place_names( get_the_terms( $p->ID, 'wcb_location' ) );
				$type_terms     = \WCB\Core\Taxonomy::names( get_the_terms( $p->ID, 'wcb_job_type' ) );
				$deadline_raw   = \WCB\Core\JobDeadline::get( $p->ID );
				$status_labels  = self::job_status_labels();
				// Mirror the public-facing 'closed' / 'expired' status used by
				// the dashboard JS; matches the inverse mapping in
				// JobsEndpoint::get_item().
				$rejected      = self::is_rejected_job( $p );
				$public_status = match ( $p->post_status ) {
					'wcb_closed'  => 'closed',
					'wcb_expired' => 'expired',
					default       => $p->post_status,
				};
				// Past its deadline but not swept yet (or expiry is paused on this
				// site): it takes no applications, so it is not "Published".
				if ( 'publish' === $public_status && \WCB\Core\JobDeadline::has_passed( $p->ID ) ) {
					$public_status = 'expired';
				}
				return self::with_snake_keys(
					array(
						'id'               => $p->ID,
						'title'            => \WCB\Core\Text::title( $p->post_title ),
						'status'           => $rejected ? 'rejected' : $public_status,
						'statusLabel'      => $rejected ? __( 'Rejected', 'wp-career-board' ) : ( 'expired' === $public_status ? $status_labels['wcb_expired'] : ( $status_labels[ $p->post_status ] ?? ucfirst( $p->post_status ) ) ),
						'rejected'         => $rejected,
						'closedNote'       => self::closed_note( $p ),
						'awaiting_payment' => \WCB\Modules\Jobs\JobPayment::is_awaiting( $p->ID ),
						'featured'         => '1' === get_post_meta( $p->ID, '_wcb_featured', true ),
						// Core 404s a pending or draft job, even for its author: no link.
						'permalink'        => in_array( $p->post_status, \WCB\Modules\Jobs\JobsExpiry::PAGE_STATUSES, true ) ? get_permalink( $p->ID ) : '',
						// The draft's publish action says what it really does on this board.
						'publishLabel'     => 'draft' === $p->post_status && $wcb_goes_to_review( $p ) ? __( 'Submit for review', 'wp-career-board' ) : __( 'Publish', 'wp-career-board' ),
						'editUrl'          => add_query_arg( 'edit', $p->ID, $wcb_form_url ),
						'pipelineUrl'      => (string) apply_filters( 'wcb_job_pipeline_url', '', $p->ID ),
						'appCount'         => $wcb_app_counts[ $p->ID ] ?? 0,
						'appLabel'         => ( $wcb_app_counts[ $p->ID ] ?? 0 ) > 0
							? sprintf(
								/* translators: %s: number of applicants, already localised. */
								_n( '%s applicant', '%s applicants', (int) $wcb_app_counts[ $p->ID ], 'wp-career-board' ),
								number_format_i18n( (int) $wcb_app_counts[ $p->ID ] )
							)
							: __( 'No applicants', 'wp-career-board' ),
						'viewLabel'        => sprintf(
							/* translators: %s: number of views in the last 30 days, already localised. */
							_n( '%s view in 30 days', '%s views in 30 days', $wcb_view_counts[ $p->ID ] ?? 0, 'wp-career-board' ),
							number_format_i18n( $wcb_view_counts[ $p->ID ] ?? 0 )
						),
						// A job nobody can see yet says why, instead of "0 views".
						'statusNote'       => match ( true ) {
							$rejected                       => '',
							'draft' === $p->post_status && metadata_exists( 'post', $p->ID, \WCB\Modules\Moderation\ModerationModule::RETURNED ) => __( 'Returned by the site. Edit it and submit again.', 'wp-career-board' ),
							'draft' === $p->post_status     => __( 'Not submitted yet', 'wp-career-board' ),
							'pending' === $p->post_status && \WCB\Core\JobDeadline::has_passed( $p->ID ) => __( 'The closing date has passed. Set a new date so the job can go live.', 'wp-career-board' ),
							'pending' === $p->post_status && ! \WCB\Modules\Jobs\JobPayment::is_awaiting( $p->ID ) => sprintf(
								/* translators: %s: the date the job was submitted, already formatted for the site. */
								__( 'Waiting for review · submitted %s', 'wp-career-board' ),
								// Sent to review on its last save, not when it was first published.
								\WCB\Core\Time::date_label( \WCB\Core\Time::post_modified_utc( $p ) )
							),
							default                         => '',
						},
						'location'         => implode( ', ', $location_terms ),
						'type'             => implode( ', ', $type_terms ),
						'deadline'         => '' !== $deadline_raw ? $deadline_raw : null,
						'deadline_day'     => '' !== $deadline_raw ? \WCB\Core\Time::date_input( $deadline_raw ) : null,

					)
				);
			},
			$posts
		);

		return $this->build_envelope( 'jobs', $items, $total, (int) ceil( $total / $per_page ), $paged );
	}

	/**
	 * List published jobs belonging to a company.
	 *
	 * @since 1.0.0
	 *
	 * @param  \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_jobs( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$company = get_post( (int) $request['id'] );
		if ( ! $company || 'wcb_company' !== $company->post_type || \WCB\Modules\Employers\EmployersModule::is_hidden_company( $company, get_current_user_id() ) ) {
			return new \WP_Error(
				'wcb_not_found',
				__( 'Company not found.', 'wp-career-board' ),
				array( 'status' => 404 )
			);
		}

		// Public endpoint — only expose published jobs; owner/admin also see pending/draft.
		$is_owner    = is_user_logged_in() && \WCB\Core\CompanyMetaShape::resolve_company_id( get_current_user_id() ) === (int) $company->ID;
		$is_admin    = $this->check_ability( 'wcb/manage-settings' );
		$post_status = self::owner_visible_statuses( $is_owner || $is_admin );

		$per_page = min( (int) ( $request->get_param( 'per_page' ) ?? 20 ), 100 );
		$paged    = max( (int) ( $request->get_param( 'page' ) ?? 1 ), 1 );

		$query = new \WP_Query(
			\WCB\Core\Blocks::exclude(
				array(
					'post_type'      => 'wcb_job',
					'post_status'    => $post_status,
					'posts_per_page' => $per_page,
					'paged'          => $paged,
					'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
						array(
							'key'     => '_wcb_company_id',
							'value'   => (int) $company->ID,
							'compare' => '=',
							'type'    => 'NUMERIC',
						),
					),
				),
				$is_owner || $is_admin ? 0 : get_current_user_id()
			)
		);

		// Fetch application counts for all retrieved jobs in one query.
		$job_ids    = wp_list_pluck( $query->posts, 'ID' );
		$app_counts = array();
		if ( ! empty( $job_ids ) ) {
			global $wpdb;
			$placeholders = implode( ',', array_fill( 0, count( $job_ids ), '%d' ) );
         // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$sql  = $wpdb->prepare( "SELECT meta_value AS job_id, COUNT(*) AS cnt FROM {$wpdb->postmeta} WHERE meta_key = '_wcb_job_id' AND meta_value IN ({$placeholders}) GROUP BY meta_value", ...$job_ids );
			$rows = $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
         // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			foreach ( $rows as $row ) {
				$app_counts[ (int) $row->job_id ] = (int) $row->cnt;
			}
		}

		$wcb_job_form_url = $this->get_job_form_page_url();

		$items = array_map(
			static function ( \WP_Post $p ) use ( $app_counts, $wcb_job_form_url ): array {
				$location_terms = \WCB\Core\Locations::place_names( get_the_terms( $p->ID, 'wcb_location' ) );
				$type_terms     = \WCB\Core\Taxonomy::names( get_the_terms( $p->ID, 'wcb_job_type' ) );
				$app_count      = $app_counts[ $p->ID ] ?? 0;
				$deadline_raw   = \WCB\Core\JobDeadline::get( $p->ID );

				$status_labels = self::job_status_labels();

				$rejected      = self::is_rejected_job( $p );
				$public_status = match ( $p->post_status ) {
					'wcb_closed'  => 'closed',
					'wcb_expired' => 'expired',
					default       => $p->post_status,
				};
				// Past its deadline but not swept yet (or expiry is paused on this
				// site): it takes no applications, so it is not "Published".
				if ( 'publish' === $public_status && \WCB\Core\JobDeadline::has_passed( $p->ID ) ) {
					$public_status = 'expired';
				}

				return self::with_snake_keys(
					array(
						'id'               => $p->ID,
						'title'            => \WCB\Core\Text::title( $p->post_title ),
						'status'           => $rejected ? 'rejected' : $public_status,
						'statusLabel'      => $rejected ? __( 'Rejected', 'wp-career-board' ) : ( 'expired' === $public_status ? $status_labels['wcb_expired'] : ( $status_labels[ $p->post_status ] ?? ucfirst( $p->post_status ) ) ),
						'rejected'         => $rejected,
						'closedNote'       => self::closed_note( $p ),
						'awaiting_payment' => \WCB\Modules\Jobs\JobPayment::is_awaiting( $p->ID ),
						'featured'         => '1' === get_post_meta( $p->ID, '_wcb_featured', true ),
						// Core 404s a pending or draft job, even for its author: no link.
						'permalink'        => in_array( $p->post_status, \WCB\Modules\Jobs\JobsExpiry::PAGE_STATUSES, true ) ? get_permalink( $p->ID ) : '',
						'editUrl'          => add_query_arg( 'edit', $p->ID, $wcb_job_form_url ),
						'pipelineUrl'      => (string) apply_filters( 'wcb_job_pipeline_url', '', $p->ID ),
						'appCount'         => $app_count,
						'appLabel'         => $app_count > 0
						? sprintf(
							/* translators: %s: number of applicants, already localised. */
							_n( '%s applicant', '%s applicants', $app_count, 'wp-career-board' ),
							number_format_i18n( $app_count )
						)
						: __( 'No applicants', 'wp-career-board' ),
						'location'         => implode( ', ', $location_terms ),
						'type'             => implode( ', ', $type_terms ),
						'deadline'         => '' !== $deadline_raw ? $deadline_raw : null,
						'deadline_day'     => '' !== $deadline_raw ? \WCB\Core\Time::date_input( $deadline_raw ) : null,

					)
				);
			},
			$query->posts
		);

		// Applicant counts are the company's business, not the public's.
		if ( ! $is_owner && ! $is_admin ) {
			$items = array_map( static fn ( array $item ): array => array_diff_key( $item, array_flip( array( 'appCount', 'appLabel' ) ) ), $items );
		}

		return $this->build_envelope( 'jobs', $items, (int) $query->found_posts, (int) $query->max_num_pages, $paged );
	}

	/**
	 * Return all applications across all jobs owned by the given company.
	 *
	 * @since 1.0.0
	 *
	 * @param  \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_applications( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$company = get_post( (int) $request['id'] );
		if ( ! $company || 'wcb_company' !== $company->post_type ) {
			return new \WP_Error(
				'wcb_not_found',
				__( 'Company not found.', 'wp-career-board' ),
				array( 'status' => 404 )
			);
		}

		// Previous implementation materialised every job ID for this company
		// (`posts_per_page = -1`) then `WHERE pm.meta_value IN (...)`. At an
		// enterprise scale (a company with 5000+ posted jobs) that path
		// allocated thousands of integers per request just to hand them
		// straight back into a SQL IN clause. The JOIN below jumps directly
		// from application -> job -> company via two indexed postmeta lookups
		// in one query. Statuses kept identical so closed/expired jobs still
		// surface their applicant pipeline in the employer dashboard.
		global $wpdb;
		$company_id = (int) $company->ID;
		// Owner viewing their own company's applications — same status allowlist
		// as the other employer views (R1: single source of truth).
		$wcb_statuses = self::owner_visible_statuses( true );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $from is prepared below; the page query adds only LIMIT/OFFSET.
		$from = $wpdb->prepare(
			"FROM {$wpdb->posts} app
			 INNER JOIN {$wpdb->postmeta} pm_job
			        ON pm_job.post_id = app.ID AND pm_job.meta_key = '_wcb_job_id'
			 INNER JOIN {$wpdb->posts} job
			        ON job.ID = CAST(pm_job.meta_value AS UNSIGNED) AND job.post_type = 'wcb_job'
			       AND job.post_status IN ( " . implode( ', ', array_fill( 0, count( $wcb_statuses ), '%s' ) ) . " )
			 INNER JOIN {$wpdb->postmeta} pm_co
			        ON pm_co.post_id = job.ID AND pm_co.meta_key = '_wcb_company_id'
			 WHERE app.post_type   = 'wcb_application'
			   AND app.post_status = 'publish'
			   AND pm_co.meta_value = %s",
			...array_merge( $wcb_statuses, array( (string) $company_id ) )
		);

		$total = (int) $wpdb->get_var( "SELECT COUNT(*) {$from}" );

		list( $paged, $per_page ) = self::paging( $request );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT app.ID, app.post_date {$from} ORDER BY app.post_date DESC LIMIT %d OFFSET %d",
				$per_page,
				( $paged - 1 ) * $per_page
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $this->build_applications_response( (array) $rows, $request, $total, $paged, $per_page );
	}

	/**
	 * Applications across the employer's dashboard scope: jobs they posted or
	 * that belong to any company they run (EmployersModule::job_scope_sql()),
	 * optionally narrowed to one of those companies with `company_id`.
	 *
	 * @since 1.7.0
	 * @since 1.8.1 Covers every company the employer runs; `company_id` filter.
	 *
	 * @param  \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_my_applications( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$company_id = $this->requested_company( $request );
		if ( is_wp_error( $company_id ) ) {
			return $company_id;
		}

		global $wpdb;
		$from  = \WCB\Modules\Employers\EmployersModule::applications_scope_sql( get_current_user_id(), $company_id );
		$since = (int) $request->get_param( 'since_days' );
		if ( $since > 0 ) {
			// Same cut-off as dashboard_counts()' new_apps, so the list matches the figure.
			$from .= $wpdb->prepare( ' AND app.post_date_gmt >= %s', gmdate( 'Y-m-d H:i:s', time() - $since * DAY_IN_SECONDS ) );
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $from is prepared; the page query adds only LIMIT/OFFSET.
		// Per-status totals over every job in scope (the Applications chips), before the status filter.
		$by_status = $wpdb->get_results(
			"SELECT COALESCE( NULLIF( st.meta_value, '' ), 'submitted' ) AS status, COUNT(*) AS cnt
			 FROM ( SELECT app.ID {$from} ) scoped
			 LEFT JOIN {$wpdb->postmeta} st ON st.post_id = scoped.ID AND st.meta_key = '_wcb_status'
			 GROUP BY status",
			ARRAY_A
		);
		$counts    = array(
			'total'     => 0,
			'by_status' => array(),
		);
		foreach ( (array) $by_status as $row ) {
			$counts['by_status'][ (string) $row['status'] ] = (int) $row['cnt'];
			$counts['total']                               += (int) $row['cnt'];
		}

		$status = sanitize_key( (string) $request->get_param( 'status' ) );
		if ( '' !== $status ) {
			$statuses = \WCB\Modules\Applications\ApplicationStatus::filter_statuses( $status );
			$from    .= $wpdb->prepare(
				" AND COALESCE( NULLIF( ( SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = app.ID AND meta_key = '_wcb_status' LIMIT 1 ), '' ), 'submitted' ) IN ( " . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ' )',
				...$statuses
			);
		}
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) {$from}" );

		list( $paged, $per_page ) = self::paging( $request );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT app.ID, app.post_date {$from} ORDER BY app.post_date DESC LIMIT %d OFFSET %d",
				$per_page,
				( $paged - 1 ) * $per_page
			)
		);
		// phpcs:enable

		$response = $this->build_applications_response( (array) $rows, $request, $total, $paged, $per_page );
		$data     = (array) $response->get_data();
		// Same shape as a job's list (JobsEndpoint::get_applications), so the
		// Applications view pages and counts "All jobs" the same way (1.8.1).
		$data['has_more'] = ( $paged * $per_page ) < $total;
		$data['counts']   = $counts;
		$response->set_data( $data );
		return $response;
	}

	/**
	 * Build the standard applications list response from raw {ID, post_date} rows.
	 *
	 * Shared by the company-scoped (get_applications) and author-scoped
	 * (get_my_applications) callbacks so both return an identical envelope and
	 * apply the same cache-priming + wcb_rest_prepare_application filter.
	 *
	 * @since 1.7.0
	 *
	 * @param  array<int, object> $rows    Rows carrying ->ID (and ->post_date).
	 * @param  \WP_REST_Request   $request Full request object.
	 * @return \WP_REST_Response
	 */
	private function build_applications_response( array $rows, \WP_REST_Request $request, int $total, int $paged, int $per_page ): \WP_REST_Response {
		$pages = $per_page > 0 ? (int) ceil( $total / $per_page ) : 0;

		if ( empty( $rows ) ) {
			return $this->build_envelope( 'applications', array(), $total, $pages, $paged );
		}

		// Prime meta cache once for the application IDs so the per-row
		// get_post_meta calls below resolve from cache instead of issuing a
		// query each. Matches the cache-priming pattern used by job-listings.
		$wcb_app_ids = array_map( static fn( $r ) => (int) $r->ID, $rows );
		update_postmeta_cache( $wcb_app_ids );

		// Batch-prime the related candidate users + job posts + application posts
		// so the loop's get_user_by() / get_the_title() / get_post() calls are
		// all cache hits instead of one query per row (N+1). The candidate/job
		// IDs are already in the meta cache primed above.
		$wcb_candidate_ids = array();
		$wcb_job_ids       = array();
		foreach ( $wcb_app_ids as $wcb_app_id ) {
			$wcb_cid = (int) get_post_meta( $wcb_app_id, '_wcb_candidate_id', true );
			$wcb_jid = (int) get_post_meta( $wcb_app_id, '_wcb_job_id', true );
			if ( $wcb_cid > 0 ) {
				$wcb_candidate_ids[] = $wcb_cid;
			}
			if ( $wcb_jid > 0 ) {
				$wcb_job_ids[] = $wcb_jid;
			}
		}
		if ( $wcb_candidate_ids ) {
			cache_users( array_unique( $wcb_candidate_ids ) );
		}
		if ( $wcb_job_ids ) {
			_prime_post_caches( array_unique( $wcb_job_ids ), false, false );
		}
		_prime_post_caches( $wcb_app_ids, false, false );

		// Field groups are resolved per job, memoised across rows — the filter can
		// hit the DB (Pro Field Builder), and a 500-row page must not re-run it
		// once per application.
		$wcb_groups_memo = array();
		$wcb_photos      = \WCB\Modules\Candidates\CandidatesModule::application_photo_resumes( array_filter( array_map( 'get_post', $wcb_app_ids ) ) );

		$items = array_map(
			static function ( object $row ) use ( $request, &$wcb_groups_memo, $wcb_photos ): array {
				$app_id = (int) $row->ID;
				$job_id = (int) get_post_meta( $app_id, '_wcb_job_id', true );

				if ( ! isset( $wcb_groups_memo[ $job_id ] ) ) {
					$wcb_groups_memo[ $job_id ] = (array) apply_filters( 'wcb_application_form_fields_groups', array(), $job_id );
				}
				// Same fields as a job's own list (JobsEndpoint), plus which job it is.
				$prepared = array(
					'job_id'    => $job_id,
					'job_title' => $job_id > 0 ? \WCB\Core\Text::title( (string) get_post_field( 'post_title', $job_id ) ) : '',
				) + JobsEndpoint::employer_application_item( get_post( $app_id ), $wcb_groups_memo[ $job_id ], $wcb_photos );

				$application_post = get_post( $app_id );

				/** This filter is documented in api/endpoints/class-applications-endpoint.php */
				return (array) apply_filters( 'wcb_rest_prepare_application', $prepared, $application_post, $request, 'employer' );
			},
			$rows
		);

		return $this->build_envelope( 'applications', $items, $total, $pages, $paged );
	}

	/**
	 * The `page` / `per_page` args every paginated list on this endpoint shares.
	 *
	 * Declared rather than read loosely from the request so an out-of-range
	 * `per_page` is rejected by the schema instead of reaching a LIMIT clause.
	 *
	 * @since 1.7.2
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function pagination_args(): array {
		// validate_callback is explicit on purpose: `minimum` / `maximum` in a
		// route arg are inert without it — core only runs schema validation for
		// args that name a validator — so declaring a ceiling and omitting this
		// advertises a limit nothing enforces.
		return array(
			'page'     => array(
				'type'              => 'integer',
				'default'           => 1,
				'minimum'           => 1,
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'absint',
			),
			'per_page' => array(
				'type'              => 'integer',
				'default'           => 20,
				'minimum'           => 1,
				'maximum'           => 100,
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'absint',
			),
		);
	}

	/**
	 * The optional `company_id` filter on the employer's own lists.
	 *
	 * @since 1.8.1
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function company_filter_args(): array {
		return array(
			'company_id' => array(
				'type'              => 'integer',
				'default'           => 0,
				'minimum'           => 0,
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'absint',
			),
		);
	}

	/**
	 * The `company_id` filter, refused unless the employer runs that company.
	 *
	 * @since 1.8.1
	 *
	 * @param  \WP_REST_Request $request Full request object.
	 * @return int|\WP_Error Company ID, 0 for all companies.
	 */
	private function requested_company( \WP_REST_Request $request ): int|\WP_Error {
		$company_id = (int) $request->get_param( 'company_id' );
		if ( $company_id > 0 && ! isset( \WCB\Modules\Employers\EmployersModule::owned_companies( get_current_user_id() )[ $company_id ] ) ) {
			return new \WP_Error( 'wcb_company_forbidden', __( 'You do not manage this company.', 'wp-career-board' ), array( 'status' => 403 ) );
		}
		return $company_id;
	}

	/**
	 * Resolve the requested page window.
	 *
	 * @since 1.7.2
	 *
	 * @param  \WP_REST_Request $request Full request object.
	 * @return array{0:int,1:int} [ paged, per_page ]
	 */
	private static function paging( \WP_REST_Request $request ): array {
		$paged    = max( 1, (int) $request->get_param( 'page' ) );
		$per_page = (int) $request->get_param( 'per_page' );
		$per_page = $per_page > 0 ? min( 100, $per_page ) : 20;

		return array( $paged, $per_page );
	}

	/**
	 * Wrap a list page in the standard envelope. Shared across this endpoint's
	 * three list responses (me/jobs, company/jobs, employer/applications).
	 *
	 * @since 1.1.0
	 *
	 * @param  string                           $items_key Resource key, e.g. "jobs".
	 * @param  array<int, array<string, mixed>> $items     Prepared rows.
	 * @param  int                              $total     Total matches.
	 * @param  int                              $pages     Total page count.
	 * @param  int                              $paged     Current page.
	 * @return \WP_REST_Response
	 */
	private function build_envelope( string $items_key, array $items, int $total, int $pages, int $paged ): \WP_REST_Response {
		$response = rest_ensure_response(
			array(
				$items_key => $items,
				'total'    => $total,
				'pages'    => $pages,
				'has_more' => $paged < $pages,
			)
		);
		$this->with_paging( $response, $total, $pages );
		return $response;
	}

	/**
	 * Check if the current user can view applications for the given company.
	 *
	 * @since 1.0.0
	 *
	 * @param  \WP_REST_Request $request Full request object.
	 * @return bool|\WP_Error
	 */
	public function get_applications_permissions_check( \WP_REST_Request $request ): bool|\WP_Error {
		$post = get_post( (int) $request['id'] );
		// The author, or anyone who runs the company: the job-level routes already let a
		// co-owner in, so the company-level one must too.
		$runs     = $post && ( $this->is_current_user( (int) $post->post_author )
			|| isset( \WCB\Modules\Employers\EmployersModule::owned_companies( get_current_user_id() )[ (int) $post->ID ] ) );
		$is_owner = $runs && $this->check_ability( 'wcb/view-applications' );
		$is_admin = $this->check_ability( 'wcb/manage-settings' );
		return ( $is_owner || $is_admin ) ? true : $this->permission_error();
	}

	/**
	 * Check if the current user can list their own jobs.
	 *
	 * Intended for the employer dashboard "My Jobs" tab.
	 *
	 * @since 1.0.0
	 *
	 * @param  \WP_REST_Request $request Full request object.
	 * @return bool|\WP_Error
	 */
	public function get_my_jobs_permissions_check( \WP_REST_Request $request ): bool|\WP_Error {
		return $this->check_ability( 'wcb/access-employer-dashboard' ) ? true : $this->permission_error();
	}

	/**
	 * Upload a logo image and set it as the company post thumbnail.
	 *
	 * @since 1.0.0
	 *
	 * @param  \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function upload_logo( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post = get_post( (int) $request['id'] );
		if ( ! $post || 'wcb_company' !== $post->post_type ) {
			return new \WP_Error(
				'wcb_not_found',
				__( 'Company not found.', 'wp-career-board' ),
				array( 'status' => 404 )
			);
		}

     // phpcs:ignore WordPress.Security.NonceVerification.Missing -- REST API verifies nonce via X-WP-Nonce header in permission_callback.
		if ( empty( $_FILES['logo'] ) ) {
			return new \WP_Error(
				'wcb_no_file',
				__( 'No file uploaded.', 'wp-career-board' ),
				array( 'status' => 400 )
			);
		}

		$attachment_id = \WCB\Core\ImageUpload::handle( 'logo', $post->ID );
		if ( is_wp_error( $attachment_id ) ) {
			return $attachment_id;
		}

		set_post_thumbnail( $post->ID, $attachment_id );

		return rest_ensure_response(
			array( 'logo_url' => (string) get_the_post_thumbnail_url( $post->ID, 'medium' ) )
		);
	}

	// --- Permission callbacks ---------------------------------------------------

	/**
	 * Check if the current user can create a company.
	 *
	 * @since 1.0.0
	 *
	 * @param  \WP_REST_Request $request Full request object.
	 * @return bool|\WP_Error
	 */
	public function create_item_permissions_check( $request ): bool|\WP_Error {
		return $this->check_ability( 'wcb/manage-company' ) ? true : $this->permission_error();
	}

	/**
	 * Check if the current user can update the given company.
	 *
	 * Allows the company author or an admin.
	 *
	 * @since 1.0.0
	 *
	 * @param  \WP_REST_Request $request Full request object.
	 * @return bool|\WP_Error
	 */
	public function update_item_permissions_check( $request ): bool|\WP_Error {
		$post = get_post( (int) $request['id'] );
		if ( ! $post || 'wcb_company' !== $post->post_type ) {
			return $this->company_not_found();
		}
		// Anyone who runs the company (its creator or a named co-owner) edits it.
		$is_owner = isset( \WCB\Modules\Employers\EmployersModule::owned_companies( get_current_user_id() )[ $post->ID ] )
		&& $this->check_ability( 'wcb/manage-company' );
		$is_admin = $this->check_ability( 'wcb/manage-settings' );
		return ( $is_owner || $is_admin ) ? true : $this->permission_error();
	}

	/**
	 * The id names no company (missing, or another post type such as a job).
	 *
	 * @since 1.8.6
	 * @return \WP_Error
	 */
	private function company_not_found(): \WP_Error {
		return new \WP_Error( 'wcb_company_not_found', __( 'No company found with that ID.', 'wp-career-board' ), array( 'status' => 404 ) );
	}

	/**
	 * Only a company's creator (or an admin) removes it: removing closes its
	 * jobs, and a colleague who runs it must not close the creator's.
	 *
	 * @since 1.8.1
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @return bool|\WP_Error
	 */
	public function delete_item_permissions_check( $request ): bool|\WP_Error {
		$post = get_post( (int) $request['id'] );
		if ( ! $post || 'wcb_company' !== $post->post_type ) {
			return $this->company_not_found();
		}
		$is_creator = $this->is_current_user( (int) $post->post_author ) && $this->check_ability( 'wcb/manage-company' );
		return ( $is_creator || $this->check_ability( 'wcb/manage-settings' ) ) ? true : $this->permission_error();
	}

	/**
	 * GET /employers/me/companies: the companies the employer runs.
	 *
	 * @since 1.8.1
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response
	 */
	public function get_my_companies( \WP_REST_Request $request ): \WP_REST_Response {
		return rest_ensure_response( array( 'companies' => \WCB\Modules\Employers\EmployersModule::company_cards( get_current_user_id() ) ) );
	}

	/**
	 * GET /employers/{id}/owners: the company's creator and co-owners.
	 *
	 * @since 1.8.6
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response
	 */
	public function get_owners( \WP_REST_Request $request ): \WP_REST_Response {
		return rest_ensure_response( array( 'owners' => \WCB\Modules\Employers\EmployersModule::company_owners( (int) $request['id'] ) ) );
	}

	/**
	 * POST /employers/{id}/owners: name an employer a co-owner.
	 *
	 * @since 1.8.6
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function add_owner( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$added = \WCB\Modules\Employers\EmployersModule::add_company_owner( (int) $request['id'], (int) $request->get_param( 'user_id' ) );
		return is_wp_error( $added ) ? $added : $this->get_owners( $request );
	}

	/**
	 * DELETE /employers/{id}/owners/{user_id}: take a co-owner off the company.
	 *
	 * @since 1.8.6
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function remove_owner( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		if ( (int) get_post_field( 'post_author', (int) $request['id'] ) === (int) $request['user_id'] ) {
			return new \WP_Error( 'wcb_owner_is_creator', __( 'The person who created the company cannot be removed from it.', 'wp-career-board' ), array( 'status' => 409 ) );
		}
		if ( ! \WCB\Modules\Employers\EmployersModule::remove_company_owner( (int) $request['id'], (int) $request['user_id'] ) ) {
			return new \WP_Error( 'wcb_owner_not_found', __( 'That person is not a co-owner of this company, or was already removed.', 'wp-career-board' ), array( 'status' => 404 ) );
		}
		return $this->get_owners( $request );
	}

	/**
	 * GET /employers/{id}/owners/search: employers the creator may add.
	 *
	 * @since 1.8.6
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response
	 */
	public function search_owners( \WP_REST_Request $request ): \WP_REST_Response {
		return rest_ensure_response( array( 'results' => \WCB\Modules\Employers\EmployersModule::company_owner_candidates( (int) $request['id'], (string) $request->get_param( 'search' ) ) ) );
	}

	/**
	 * POST /employers/{id}/main: make a company the employer's main one (the
	 * one Post a Job preselects and the sidebar shows).
	 *
	 * @since 1.8.1
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function set_main( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id   = (int) $request['id'];
		$user = get_current_user_id();
		if ( ! isset( \WCB\Modules\Employers\EmployersModule::owned_companies( $user )[ $id ] ) ) {
			return new \WP_Error( 'wcb_company_not_yours', __( 'You can only choose a company you run.', 'wp-career-board' ), array( 'status' => 403 ) );
		}
		if ( ! in_array( get_post_status( $id ), \WCB\Modules\Employers\EmployersModule::LIVE_COMPANY, true ) ) {
			return new \WP_Error( 'wcb_company_offline', __( 'This company is not published, so it can\'t be your main company.', 'wp-career-board' ), array( 'status' => 409 ) );
		}
		update_user_meta( $user, '_wcb_company_id', $id );
		return rest_ensure_response( array( 'companies' => \WCB\Modules\Employers\EmployersModule::company_cards( $user ) ) );
	}

	/**
	 * DELETE /employers/{id}: remove a company. It goes to the trash, which
	 * closes its jobs (EmployersModule::on_status_change()); an admin can
	 * restore it. A removed main company hands "main" to another one.
	 *
	 * @since 1.8.1
	 *
	 * @param \WP_REST_Request $request Full request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_item( $request ): \WP_REST_Response|\WP_Error {
		$id   = (int) $request['id'];
		$user = get_current_user_id();
		if ( 'trash' !== get_post_status( $id ) && ! wp_trash_post( $id ) ) {
			return new \WP_Error( 'wcb_company_not_removed', __( 'The company could not be removed. Please try again.', 'wp-career-board' ), array( 'status' => 500 ) );
		}
		if ( (int) get_user_meta( $user, '_wcb_company_id', true ) === $id ) {
			$next = array_key_first( \WCB\Modules\Employers\EmployersModule::owned_companies( $user ) );
			if ( null !== $next ) {
				update_user_meta( $user, '_wcb_company_id', (int) $next );
			} else {
				delete_user_meta( $user, '_wcb_company_id' );
			}
		}
		return rest_ensure_response( array( 'companies' => \WCB\Modules\Employers\EmployersModule::company_cards( $user ) ) );
	}

	// --- Helpers ----------------------------------------------------------------

	/**
	 * Resolve the permalink of the page containing the wcb/job-form block.
	 *
	 * Searches published pages for the block comment. Falls back to home_url()
	 * when no matching page is found. Called once per get_jobs() invocation.
	 *
	 * @since  1.0.0
	 * @return string Absolute URL.
	 */
	private function get_job_form_page_url(): string {
		$post_job_page_id = \WCB\Admin\Pages::get_id( 'post_job_page' );
		if ( $post_job_page_id > 0 ) {
			return (string) get_permalink( $post_job_page_id );
		}

		$pages = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				's'              => '<!-- wp:wp-career-board/job-form',
			)
		);
		return ! empty( $pages ) ? (string) get_permalink( $pages[0]->ID ) : home_url( '/' );
	}

	/**
	 * Shape a WP_Post (wcb_company) into the REST response array.
	 *
	 * @since 1.0.0
	 *
	 * @param  \WP_Post|null $post Company post object.
	 * @return array<string, mixed>
	 */
	private function prepare_company( ?\WP_Post $post ): array {
		if ( ! $post ) {
			return array();
		}
		$logo        = get_the_post_thumbnail_url( $post->ID, 'medium' );
		$trust_level = (string) get_post_meta( $post->ID, '_wcb_trust_level', true );
		$trust_level = $trust_level ? $trust_level : 'new';
		$trust_info  = \WCB\Core\CompanyMetaShape::trust_badge_info( $trust_level );

		// Shared shape, not a second hand-rolled read: this route used to return
		// `industry` and `size` as bare slugs while /companies returned them
		// alongside localised labels, so the same company read as "technology"
		// here and "Technology & Software" there. CompanyMetaShape's own
		// docblock records that fix landing in 1.5.1 — it reached the list
		// endpoint and never reached this one.
		$shape     = \WCB\Core\CompanyMetaShape::serialize( $post->ID );
		$job_count = \WCB\Core\CompanyMetaShape::open_job_counts( array( $post->ID ) )[ $post->ID ] ?? 0;

		$data = array(
			'id'               => $post->ID,
			'name'             => \WCB\Core\Text::title( $post->post_title ),
			'description'      => $post->post_content,
			'description_html' => \WCB\Core\Text::company_description( $post ),
			'logo'             => $logo ? $logo : '',
			'logo_id'          => (int) get_post_thumbnail_id( $post->ID ),
			'featured'         => '1' === get_post_meta( $post->ID, '_wcb_featured', true ),
			'initials'         => \WCB\Core\CompanyMetaShape::initials( $post->post_title ),
			'tagline'          => $shape['tagline'],
			'website'          => \WCB\Core\Text::web_url( (string) get_post_meta( $post->ID, '_wcb_website', true ) ),
			'industry'         => $shape['industry'],
			'industry_label'   => $shape['industry_label'],
			'size'             => $shape['size'],
			'size_label'       => $shape['size_label'],
			'hq'               => $shape['hq'],
			'company_type'     => \WCB\Core\CompanyMetaShape::type_slug( (string) get_post_meta( $post->ID, '_wcb_company_type', true ) ),
			'founded'          => (string) get_post_meta( $post->ID, '_wcb_founded', true ),
			'linkedin'         => \WCB\Core\Text::web_url( (string) get_post_meta( $post->ID, '_wcb_linkedin', true ) ),
			'twitter'          => \WCB\Core\Text::web_url( (string) get_post_meta( $post->ID, '_wcb_twitter', true ) ),
			'trust_level'      => $trust_level,
			'trust_label'      => $trust_info['label'] ?? '',
			'trust_icon'       => $trust_info['icon'] ?? '',
			'verified'         => null !== $trust_info,
			'permalink'        => get_permalink( $post->ID ),
			'job_count'        => $job_count,
			'jobs_label'       => \WCB\Core\CompanyMetaShape::open_jobs_label( $job_count ),
		);

		// Employer endpoint shapes a company sub-resource — fires the same
		// canonical filter as class-companies-endpoint so extension authors
		// only have to hook one place.
		return (array) apply_filters( 'wcb_rest_prepare_company', $data, $post, null );
	}

	/**
	 * Translated label for each job status shown on the employer dashboard.
	 *
	 * @since 1.8.2
	 * @return array<string, string>
	 */
	private static function job_status_labels(): array {
		return array(
			'publish'     => __( 'Published', 'wp-career-board' ),
			'draft'       => __( 'Draft', 'wp-career-board' ),
			'pending'     => __( 'Pending', 'wp-career-board' ),
			'private'     => __( 'Private', 'wp-career-board' ),
			'wcb_closed'  => __( 'Closed', 'wp-career-board' ),
			'wcb_expired' => __( 'Expired', 'wp-career-board' ),
		);
	}
}
