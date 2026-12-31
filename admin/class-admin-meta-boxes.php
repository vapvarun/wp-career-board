<?php
/**
 * Admin meta boxes — registers and saves custom fields for wcb_job CPT.
 *
 * Provides editable fields for: salary range, remote flag, application deadline,
 * and company name. These correspond directly to the post-meta keys used by the
 * REST API and the frontend blocks.
 *
 * @package WP_Career_Board
 * @since   1.0.0
 */

declare( strict_types=1 );

namespace WCB\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers meta boxes on the wcb_job and wcb_company edit screens and saves submitted values.
 *
 * @since 1.0.0
 */
class AdminMetaBoxes {

	/**
	 * Nonce action for the job details meta box.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const NONCE_ACTION = 'wcb_job_meta_boxes';

	/**
	 * Nonce field name for the job details meta box.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const NONCE_NAME = 'wcb_job_meta_nonce';

	/**
	 * Nonce action for the company meta boxes.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const COMPANY_NONCE_ACTION = 'wcb_company_meta_boxes';

	/**
	 * Nonce field name for the company meta boxes.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const COMPANY_NONCE_NAME = 'wcb_company_meta_nonce';


	/**
	 * Whether a past deadline was refused during this request.
	 *
	 * @since 1.8.4
	 * @var bool
	 */
	private bool $past_deadline = false;

	/**
	 * Fields whose typed web address was refused during this request.
	 *
	 * @since 1.8.4
	 * @var string[]
	 */
	private array $refused_urls = array();

	/**
	 * Whether this save refused an Apply Email that is not an email address.
	 *
	 * @since 1.9.4
	 * @var bool
	 */
	private bool $refused_email = false;

	/**
	 * Whether a founding year typed on the company screen was refused.
	 *
	 * @since 1.8.7
	 * @var bool
	 */
	private bool $bad_founded = false;

	/**
	 * Why a co-owner typed on the company screen was not added (a WP_Error code).
	 *
	 * @since 1.8.6
	 * @var string
	 */
	private string $owner_error = '';

	/**
	 * Boot the meta box module.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function boot(): void {
		add_action( 'add_meta_boxes', array( $this, 'register_meta_boxes' ) );
		add_action( 'save_post_wcb_job', array( $this, 'save_job_meta' ), 10, 2 );
		add_filter( 'redirect_post_location', array( $this, 'flag_refused_values' ) );
		add_action( 'admin_notices', array( $this, 'render_refused_notice' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'show_refused_notice_in_block_editor' ) );
		add_action( 'save_post_wcb_company', array( $this, 'save_company_meta' ), 10, 2 );
		add_filter( 'wp_insert_post_data', array( $this, 'keep_company_owner' ), 10, 2 );
		// wcb_application is managed via REST; no save_post hook needed.
	}

	/**
	 * Register all meta boxes for wcb_job and wcb_company post types.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function register_meta_boxes(): void {
		add_meta_box(
			'wcb-job-details',
			__( 'Job Details', 'wp-career-board' ),
			array( $this, 'render_job_details_box' ),
			'wcb_job',
			'normal',
			'high'
		);

		add_meta_box(
			'wcb-company-details',
			__( 'Company Details', 'wp-career-board' ),
			array( $this, 'render_company_details_box' ),
			'wcb_company',
			'normal',
			'high'
		);

		add_meta_box(
			'wcb-company-social',
			__( 'Social Links', 'wp-career-board' ),
			array( $this, 'render_company_social_box' ),
			'wcb_company',
			'side',
			'default'
		);

		add_meta_box(
			'wcb-company-owners',
			__( 'Co-owners', 'wp-career-board' ),
			array( $this, 'render_company_owners_box' ),
			'wcb_company',
			'side',
			'default'
		);
		$this->enqueue_owners_script();

		add_meta_box(
			'wcb-company-trust',
			__( 'Trust &amp; Visibility', 'wp-career-board' ),
			array( $this, 'render_company_trust_box' ),
			'wcb_company',
			'side',
			'high'
		);

		add_meta_box(
			'wcb-job-rejection',
			__( 'Rejection reason', 'wp-career-board' ),
			array( $this, 'render_job_rejection_box' ),
			'wcb_job',
			'side',
			'default'
		);

		add_meta_box(
			'wcb-application-overview',
			__( 'Application', 'wp-career-board' ),
			array( $this, 'render_application_overview_box' ),
			'wcb_application',
			'normal',
			'high'
		);

		add_meta_box(
			'wcb-application-status',
			__( 'Status', 'wp-career-board' ),
			array( $this, 'render_application_status_box' ),
			'wcb_application',
			'side',
			'high'
		);

		// An application is never published: its one status is the hiring status
		// above. Core's Publish (Status, Visibility), Slug, Discussion and Custom
		// Fields boxes only add a second status and controls that do nothing here.
		foreach ( array( 'submitdiv', 'slugdiv', 'commentstatusdiv', 'commentsdiv', 'postcustom' ) as $core_box ) {
			remove_meta_box( $core_box, 'wcb_application', 'normal' );
			remove_meta_box( $core_box, 'wcb_application', 'side' );
		}
	}

	/**
	 * Render the composite Application overview metabox.
	 *
	 * Composes ApplicantCard, CoverLetter, CustomAnswers, ResumePreview and
	 * StatusTimeline widgets via the WidgetRegistry so the same UI is reusable
	 * as [wcb_widget] shortcodes.
	 *
	 * @since 1.1.0
	 *
	 * @param \WP_Post $post Current post.
	 * @return void
	 */
	public function render_application_overview_box( \WP_Post $post ): void {
		$registry = \WCB\Core\Widgets\WidgetRegistry::instance();
		$args     = array( 'application_id' => $post->ID );

		$ids = array(
			'application/applicant-card',
			'application/cover-letter',
			'application/custom-answers',
			'application/resume-preview',
			'application/status-timeline',
		);

		foreach ( $ids as $widget_id ) {
			echo $registry->render( $widget_id, $args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- widgets escape internally.
		}
	}

	/**
	 * Render the side Status metabox — changer + quick actions.
	 *
	 * @since 1.1.0
	 *
	 * @param \WP_Post $post Current post.
	 * @return void
	 */
	public function render_application_status_box( \WP_Post $post ): void {
		$registry = \WCB\Core\Widgets\WidgetRegistry::instance();
		$args     = array( 'application_id' => $post->ID );
		echo $registry->render( 'application/status-changer', $args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $registry->render( 'application/quick-actions', $args );  // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Render the Rejection Reason meta box on the job edit screen (read-only).
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_Post $post The current post object.
	 * @return void
	 */
	public function render_job_rejection_box( \WP_Post $post ): void {
		$reason = (string) get_post_meta( $post->ID, '_wcb_rejection_reason', true );
		if ( '' === $reason ) {
			echo '<p class="wcb-audit-log-empty">' . esc_html__( 'No rejection reason recorded.', 'wp-career-board' ) . '</p>';
			return;
		}
		echo '<p style="margin:0;">' . esc_html( $reason ) . '</p>';
	}

	/**
	 * Render the Job Details meta box.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_Post $post The current post object.
	 * @return void
	 */
	public function render_job_details_box( \WP_Post $post ): void {
		wp_enqueue_script_module( '@wcb/fields' ); // Checks the Apply URL as it is typed, and settles the closing date against No expiry; the block editor saves without a page load.
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME );

		$wcb_salary_min          = (string) get_post_meta( $post->ID, '_wcb_salary_min', true );
		$wcb_salary_max          = (string) get_post_meta( $post->ID, '_wcb_salary_max', true );
		$wcb_currency_catalog    = AdminSettings::get_currency_catalog();
		$wcb_salary_currency_raw = strtoupper( (string) get_post_meta( $post->ID, '_wcb_salary_currency', true ) );
		$wcb_salary_currency     = array_key_exists( $wcb_salary_currency_raw, $wcb_currency_catalog ) ? $wcb_salary_currency_raw : \WCB\Modules\Jobs\JobsMeta::sanitize_currency( '' );
		$wcb_salary_type_raw     = (string) get_post_meta( $post->ID, '_wcb_salary_type', true );
		$wcb_salary_type         = in_array( $wcb_salary_type_raw, array( 'yearly', 'monthly', 'hourly' ), true ) ? $wcb_salary_type_raw : 'yearly';
		$wcb_remote              = '1' === (string) get_post_meta( $post->ID, '_wcb_remote', true );
		$wcb_featured            = '1' === (string) get_post_meta( $post->ID, '_wcb_featured', true );
		$wcb_deadline            = \WCB\Core\JobDeadline::day( $post->ID ); // The picker shows the day in the site's timezone.
		// A saved job without a deadline was made evergreen; a new one starts on the default.
		$wcb_no_expiry    = '' === $wcb_deadline && 'auto-draft' !== $post->post_status;
		$wcb_apply_url    = \WCB\Core\Text::web_url( (string) get_post_meta( $post->ID, '_wcb_apply_url', true ) );
		$wcb_apply_email  = (string) get_post_meta( $post->ID, '_wcb_apply_email', true );
		$wcb_company_id   = (int) get_post_meta( $post->ID, '_wcb_company_id', true );
		$wcb_company_name = (string) get_post_meta( $post->ID, '_wcb_company_name', true );

		// Fall back to the employer's linked company when no company is selected
		// yet. Resolved through CompanyMetaShape so an employer whose company was
		// created by import/admin/migration (post-side link only) still
		// pre-selects correctly instead of landing on "- Select a company -".
		$wcb_company_guessed = ! $wcb_company_id && ! \WCB\Core\CompanyMetaShape::imported_from_wpjm( $post->ID );
		if ( $wcb_company_guessed ) {
			$wcb_company_id = \WCB\Core\CompanyMetaShape::resolve_company_id( (int) $post->post_author );
		}

		// Every published company, 100 a page, so a site with thousands still
		// lists them all (a fixed cap silently hid the rest). Titles come from
		// the fetched rows, not one query per option.
		$wcb_companies = array();
		for ( $wcb_page = 1; ; $wcb_page++ ) {
			$wcb_batch = get_posts(
				array(
					'post_type'              => 'wcb_company',
					'post_status'            => 'publish',
					'posts_per_page'         => 100,
					'paged'                  => $wcb_page,
					'orderby'                => 'title',
					'order'                  => 'ASC',
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);
			foreach ( $wcb_batch as $wcb_company_post ) {
				$wcb_companies[ (int) $wcb_company_post->ID ] = $wcb_company_post->post_title;
			}
			if ( count( $wcb_batch ) < 100 ) {
				break;
			}
		}

		// A guessed company that is wizard sample data is not offered while a real one exists:
		// the owner would save a real job against a company that Remove Sample Data deletes.
		if ( $wcb_company_guessed && $wcb_company_id && \WCB\Demo\SampleData::is_sample( $wcb_company_id )
			&& array_filter( array_keys( $wcb_companies ), static fn ( $wcb_id ) => ! \WCB\Demo\SampleData::is_sample( (int) $wcb_id ) ) ) {
			$wcb_company_id = 0;
		}

		// The list is published-only, so a job linked to a pending/draft company
		// would render with "- Select a company -" selected and lose the link on
		// the next Update. Keep the linked company selectable.
		if ( $wcb_company_id && ! isset( $wcb_companies[ $wcb_company_id ] ) ) {
			$wcb_companies[ $wcb_company_id ] = get_the_title( $wcb_company_id );
		}
		?>
		<div class="wcb-meta-grid">
			<div>
				<label for="wcb_salary_currency"><?php esc_html_e( 'Currency', 'wp-career-board' ); ?></label>
				<select id="wcb_salary_currency" name="wcb_salary_currency">
					<?php foreach ( $wcb_currency_catalog as $wcb_code => $wcb_meta ) : ?>
						<option value="<?php echo esc_attr( $wcb_code ); ?>" <?php selected( $wcb_salary_currency, $wcb_code ); ?>>
							<?php
							printf(
								/* translators: 1: currency code, for example USD. 2: currency symbol, for example the dollar sign. */
								esc_html__( '%1$s (%2$s)', 'wp-career-board' ),
								esc_html( (string) $wcb_code ),
								esc_html( (string) $wcb_meta['symbol'] )
							);
							?>
						</option>
					<?php endforeach; ?>
				</select>
			</div>
			<div>
				<label for="wcb_salary_type"><?php esc_html_e( 'Per', 'wp-career-board' ); ?></label>
				<select id="wcb_salary_type" name="wcb_salary_type">
					<option value="yearly" <?php selected( $wcb_salary_type, 'yearly' ); ?>><?php esc_html_e( 'Year', 'wp-career-board' ); ?></option>
					<option value="monthly" <?php selected( $wcb_salary_type, 'monthly' ); ?>><?php esc_html_e( 'Month', 'wp-career-board' ); ?></option>
					<option value="hourly" <?php selected( $wcb_salary_type, 'hourly' ); ?>><?php esc_html_e( 'Hour', 'wp-career-board' ); ?></option>
				</select>
			</div>
			<div>
				<label for="wcb_salary_min"><?php esc_html_e( 'Salary Min', 'wp-career-board' ); ?></label>
				<input
					type="number"
					id="wcb_salary_min"
					name="wcb_salary_min"
					value="<?php echo esc_attr( $wcb_salary_min ); ?>"
					min="0"
					max="<?php echo esc_attr( (string) \WCB\Modules\Jobs\JobsMeta::MAX_SALARY ); ?>"
					step="any"
					placeholder="e.g. 60000"
				/>
			</div>
			<div>
				<label for="wcb_salary_max"><?php esc_html_e( 'Salary Max', 'wp-career-board' ); ?></label>
				<input
					type="number"
					id="wcb_salary_max"
					name="wcb_salary_max"
					value="<?php echo esc_attr( $wcb_salary_max ); ?>"
					min="0"
					max="<?php echo esc_attr( (string) \WCB\Modules\Jobs\JobsMeta::MAX_SALARY ); ?>"
					step="any"
					placeholder="e.g. 90000"
				/>
			</div>
			<div>
				<label for="wcb_deadline"><?php esc_html_e( 'Application Deadline', 'wp-career-board' ); ?></label>
				<input
					type="date"
					id="wcb_deadline"
					name="wcb_deadline"
					value="<?php echo esc_attr( $wcb_deadline ); ?>"
					<?php echo '' === $wcb_deadline || $wcb_deadline >= \WCB\Core\Time::today() ? 'min="' . esc_attr( \WCB\Core\Time::today() ) . '"' : ''; ?>
				/>
				<p class="description"><?php esc_html_e( 'Leave empty to use the board\'s listing length.', 'wp-career-board' ); ?></p>
				<label>
					<input type="checkbox" name="wcb_no_expiry" value="1" <?php checked( $wcb_no_expiry ); ?> />
					<?php esc_html_e( 'No expiry (stays open until closed)', 'wp-career-board' ); ?>
				</label>
			</div>
			<div>
				<label for="wcb_apply_url"><?php esc_html_e( 'Apply URL', 'wp-career-board' ); ?></label>
				<input type="text" inputmode="url" id="wcb_apply_url" name="wcb_apply_url" value="<?php echo esc_attr( $wcb_apply_url ); ?>" placeholder="https://" />
				<p class="wcb-field-error wcb-field-error--url" id="wcb_apply_url-error" role="alert"><?php echo esc_html( \WCB\Core\Text::web_url_error( true ) ); ?></p>
			</div>
			<div>
				<label for="wcb_apply_email"><?php esc_html_e( 'Apply Email', 'wp-career-board' ); ?></label>
				<input type="email" id="wcb_apply_email" name="wcb_apply_email" value="<?php echo esc_attr( $wcb_apply_email ); ?>" />
			</div>
			<div>
				<label for="wcb_company_id"><?php esc_html_e( 'Company', 'wp-career-board' ); ?></label>
				<?php if ( $wcb_companies ) : ?>
					<select id="wcb_company_id" name="wcb_company_id">
						<option value="0"><?php esc_html_e( ' -  Select a company  - ', 'wp-career-board' ); ?></option>
						<?php foreach ( $wcb_companies as $wcb_cid => $wcb_company_title ) : ?>
							<option value="<?php echo esc_attr( (string) $wcb_cid ); ?>" <?php selected( $wcb_company_id, $wcb_cid ); ?>>
								<?php echo esc_html( (string) $wcb_company_title ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				<?php else : ?>
					<p class="description">
						<?php
						printf(
							/* translators: %s: URL to add a new company */
							esc_html__( 'No companies yet. %s', 'wp-career-board' ),
							'<a href="' . esc_url( admin_url( 'post-new.php?post_type=wcb_company' ) ) . '">' . esc_html__( 'Add one', 'wp-career-board' ) . '</a>'
						);
						?>
					</p>
					<input type="text" id="wcb_company_name" name="wcb_company_name" aria-label="<?php esc_attr_e( 'Company name', 'wp-career-board' ); ?>" value="<?php echo esc_attr( $wcb_company_name ); ?>" placeholder="<?php esc_attr_e( 'Company name (displayed on listing)', 'wp-career-board' ); ?>" />
				<?php endif; ?>
			</div>
			<div class="wcb-meta-full">
				<label>
					<input
						type="checkbox"
						name="wcb_remote"
						value="1"
						<?php checked( $wcb_remote ); ?>
					/>
					<?php esc_html_e( 'Remote-friendly position', 'wp-career-board' ); ?>
				</label>
			</div>
			<div class="wcb-meta-full">
				<label>
					<input
						type="checkbox"
						name="wcb_featured"
						value="1"
						<?php checked( $wcb_featured ); ?>
					/>
					<?php esc_html_e( 'Featured listing', 'wp-career-board' ); ?>
				</label>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the Company Details meta box.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_Post $post The current post object.
	 * @return void
	 */
	public function render_company_details_box( \WP_Post $post ): void {
		wp_nonce_field( self::COMPANY_NONCE_ACTION, self::COMPANY_NONCE_NAME );
		// The block editor saves meta boxes without a page load, so the redirect notice never shows: check the address as it is typed.
		wp_enqueue_script_module( '@wcb/fields' );

		$wcb_company_featured = '1' === (string) get_post_meta( $post->ID, '_wcb_featured', true );
		$wcb_website          = (string) get_post_meta( $post->ID, '_wcb_website', true );
		$wcb_tagline          = \WCB\Core\Text::title( (string) get_post_meta( $post->ID, '_wcb_tagline', true ) );
		$wcb_industry         = (string) get_post_meta( $post->ID, '_wcb_industry', true );
		$wcb_company_size     = (string) get_post_meta( $post->ID, '_wcb_company_size', true );
		$wcb_company_type     = \WCB\Core\CompanyMetaShape::type_slug( (string) get_post_meta( $post->ID, '_wcb_company_type', true ) );
		$wcb_founded          = (string) get_post_meta( $post->ID, '_wcb_founded', true );
		$wcb_hq_location      = (string) get_post_meta( $post->ID, '_wcb_hq_location', true );

		$wcb_industries = \WCB\Core\Industries::all();

		$wcb_sizes = array(
			''          => __( ' -  Select size  - ', 'wp-career-board' ),
			'1-10'      => __( '1-10 employees', 'wp-career-board' ),
			'11-50'     => __( '11-50 employees', 'wp-career-board' ),
			'51-200'    => __( '51-200 employees', 'wp-career-board' ),
			'201-500'   => __( '201-500 employees', 'wp-career-board' ),
			'501-1000'  => __( '501-1,000 employees', 'wp-career-board' ),
			'1001-5000' => __( '1,001-5,000 employees', 'wp-career-board' ),
			'5001+'     => __( '5,001+ employees', 'wp-career-board' ),
		);

		$wcb_types = array( '' => __( ' -  Select type  - ', 'wp-career-board' ) ) + \WCB\Core\CompanyMetaShape::types();
		?>
		<div class="wcb-company-meta-grid">
			<div class="wcb-meta-full">
				<label>
					<input
						type="checkbox"
						name="wcb_company_featured"
						value="1"
						<?php checked( $wcb_company_featured ); ?>
					/>
					<?php esc_html_e( 'Featured company', 'wp-career-board' ); ?>
				</label>
			</div>

			<div class="wcb-meta-row wcb-meta-full">
				<label for="wcb_tagline"><?php esc_html_e( 'Tagline / Slogan', 'wp-career-board' ); ?></label>
				<input
					type="text"
					id="wcb_tagline"
					name="wcb_tagline"
					value="<?php echo esc_attr( $wcb_tagline ); ?>"
					placeholder="<?php esc_attr_e( 'e.g. Building a better future, one product at a time', 'wp-career-board' ); ?>"
				/>
				<p class="description"><?php esc_html_e( 'Short company motto shown below the name.', 'wp-career-board' ); ?></p>
			</div>

			<div class="wcb-meta-row wcb-meta-full">
				<label for="wcb_website"><?php esc_html_e( 'Website URL', 'wp-career-board' ); ?></label>
				<input
					type="text"
					inputmode="url"
					id="wcb_website"
					name="wcb_website"
					value="<?php echo esc_attr( $wcb_website ); ?>"
					placeholder="https://"
				/>
				<p class="wcb-field-error wcb-field-error--url" id="wcb_website-error" role="alert"><?php echo esc_html( \WCB\Core\Text::web_url_error() ); ?></p>
			</div>

			<div class="wcb-meta-row">
				<label for="wcb_industry"><?php esc_html_e( 'Industry', 'wp-career-board' ); ?></label>
				<select id="wcb_industry" name="wcb_industry">
					<?php foreach ( $wcb_industries as $wcb_val => $wcb_label ) : ?>
						<option value="<?php echo esc_attr( $wcb_val ); ?>" <?php selected( $wcb_industry, $wcb_val ); ?>>
							<?php echo esc_html( $wcb_label ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			</div>

			<div class="wcb-meta-row">
				<label for="wcb_company_type"><?php esc_html_e( 'Company Type', 'wp-career-board' ); ?></label>
				<select id="wcb_company_type" name="wcb_company_type">
					<?php foreach ( $wcb_types as $wcb_val => $wcb_label ) : ?>
						<option value="<?php echo esc_attr( $wcb_val ); ?>" <?php selected( $wcb_company_type, $wcb_val ); ?>>
							<?php echo esc_html( $wcb_label ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			</div>

			<div class="wcb-meta-row">
				<label for="wcb_company_size"><?php esc_html_e( 'Company size', 'wp-career-board' ); ?></label>
				<select id="wcb_company_size" name="wcb_company_size">
					<?php foreach ( $wcb_sizes as $wcb_val => $wcb_label ) : ?>
						<option value="<?php echo esc_attr( $wcb_val ); ?>" <?php selected( $wcb_company_size, $wcb_val ); ?>>
							<?php echo esc_html( $wcb_label ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			</div>

			<div class="wcb-meta-row">
				<label for="wcb_founded"><?php esc_html_e( 'Founded Year', 'wp-career-board' ); ?></label>
				<input
					type="number"
					id="wcb_founded"
					name="wcb_founded"
					value="<?php echo esc_attr( $wcb_founded ); ?>"
					min="1800"
					max="<?php echo esc_attr( (string) \WCB\Core\CompanyMetaShape::founded_years()[1] ); ?>"
					placeholder="e.g. 2012"
				/>
			</div>

			<div class="wcb-meta-row wcb-meta-full">
				<label for="wcb_hq_location"><?php esc_html_e( 'Headquarters Location', 'wp-career-board' ); ?></label>
				<input
					type="text"
					id="wcb_hq_location"
					name="wcb_hq_location"
					value="<?php echo esc_attr( $wcb_hq_location ); ?>"
					placeholder="<?php esc_attr_e( 'e.g. San Francisco, CA, USA', 'wp-career-board' ); ?>"
				/>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the Company Social Links meta box.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_Post $post The current post object.
	 * @return void
	 */
	public function render_company_social_box( \WP_Post $post ): void {
		$wcb_linkedin = (string) get_post_meta( $post->ID, '_wcb_linkedin', true );
		$wcb_twitter  = (string) get_post_meta( $post->ID, '_wcb_twitter', true );
		?>
		<div class="wcb-social-links">
			<div class="wcb-social-row">
				<label for="wcb_linkedin">
					<svg width="16" height="16" viewBox="0 0 24 24" fill="#0a66c2" aria-hidden="true"><path d="M20.447 20.452h-3.554v-5.569c0-1.328-.027-3.037-1.852-3.037-1.853 0-2.136 1.445-2.136 2.939v5.667H9.351V9h3.414v1.561h.046c.477-.9 1.637-1.85 3.37-1.85 3.601 0 4.267 2.37 4.267 5.455v6.286zM5.337 7.433a2.062 2.062 0 01-2.063-2.065 2.064 2.064 0 112.063 2.065zm1.782 13.019H3.555V9h3.564v11.452zM22.225 0H1.771C.792 0 0 .774 0 1.729v20.542C0 23.227.792 24 1.771 24h20.451C23.2 24 24 23.227 24 22.271V1.729C24 .774 23.2 0 22.222 0h.003z"/></svg>
					<?php esc_html_e( 'LinkedIn URL', 'wp-career-board' ); ?>
				</label>
				<input type="text" inputmode="url" id="wcb_linkedin" name="wcb_linkedin" value="<?php echo esc_attr( $wcb_linkedin ); ?>" placeholder="https://linkedin.com/company/…" />
				<p class="wcb-field-error wcb-field-error--url" id="wcb_linkedin-error" role="alert"><?php echo esc_html( \WCB\Core\Text::web_url_error() ); ?></p>
			</div>
			<div class="wcb-social-row">
				<label for="wcb_twitter">
					<svg width="16" height="16" viewBox="0 0 24 24" fill="#000" aria-hidden="true"><path d="M18.244 2.25h3.308l-7.227 8.26 8.502 11.24H16.17l-4.714-6.231-5.401 6.231H2.748l7.73-8.835L1.254 2.25H8.08l4.259 5.63 5.905-5.63zm-1.161 17.52h1.833L7.084 4.126H5.117z"/></svg>
					<?php esc_html_e( 'X (Twitter) URL', 'wp-career-board' ); ?>
				</label>
				<input type="text" inputmode="url" id="wcb_twitter" name="wcb_twitter" value="<?php echo esc_attr( $wcb_twitter ); ?>" placeholder="https://x.com/…" />
				<p class="wcb-field-error wcb-field-error--url" id="wcb_twitter-error" role="alert"><?php echo esc_html( \WCB\Core\Text::web_url_error() ); ?></p>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the Company Trust & Visibility meta box.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_Post $post The current post object.
	 * @return void
	 */
	public function render_company_trust_box( \WP_Post $post ): void {
		$wcb_trust          = (string) get_post_meta( $post->ID, '_wcb_trust_level', true );
		$wcb_trusted_labels = array(
			''         => __( 'None', 'wp-career-board' ),
			'verified' => __( 'Verified ✓', 'wp-career-board' ),
			'trusted'  => __( 'Trusted ★', 'wp-career-board' ),
			'premium'  => __( 'Premium ◆', 'wp-career-board' ),
		);
		?>
		<div class="wcb-trust-box">
			<label for="wcb_trust_level"><?php esc_html_e( 'Trust Level', 'wp-career-board' ); ?></label>
			<select id="wcb_trust_level" name="wcb_trust_level">
				<?php foreach ( $wcb_trusted_labels as $wcb_val => $wcb_label ) : ?>
					<option value="<?php echo esc_attr( $wcb_val ); ?>" <?php selected( $wcb_trust, $wcb_val ); ?>>
						<?php echo esc_html( $wcb_label ); ?>
					</option>
				<?php endforeach; ?>
			</select>
			<p class="description"><?php esc_html_e( '"Verified" shows the checkmark badge on job listings.', 'wp-career-board' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Add co-owners from the Co-owners box through REST, with the reason when it
	 * is refused. The block editor saves meta boxes in the background and never
	 * shows the redirect notice save_company_meta() leaves; without JS the
	 * field still saves with the post. Enqueued at registration, before the
	 * header prints scripts in both editors.
	 *
	 * @since 1.8.6
	 * @return void
	 */
	private function enqueue_owners_script(): void {
		wp_enqueue_script( 'wp-api-fetch' );
		wp_add_inline_script(
			'wp-api-fetch',
			'(function(){var t=' . wp_json_encode(
				array(
					'company' => (int) get_the_ID(),
					'unknown' => __( 'No account matches that email or username, so no co-owner was added.', 'wp-career-board' ),
					/* translators: %s: the new co-owner's display name. */
					'added'   => __( '%s is now a co-owner.', 'wp-career-board' ),
					'remove'  => __( '(tick to remove)', 'wp-career-board' ),
					'failed'  => __( 'The co-owner could not be added. Try again.', 'wp-career-board' ),
				)
			) . ';function el(s){return document.querySelector(s);}function say(m){el(".wcb-owner-status").textContent=m;}function add(){var input=el("#wcb_add_owner"),btn=el(".wcb-add-owner-btn"),box=el(".wcb-owners-box"),v=input.value.trim();if(!v||btn.disabled){return;}btn.disabled=true;say("");wp.apiFetch({path:"/wp/v2/users?context=edit&per_page=20&search="+encodeURIComponent(v)}).then(function(users){var l=v.toLowerCase(),u=users.find(function(x){return (x.email||"").toLowerCase()===l||(x.username||"").toLowerCase()===l;});if(!u){throw{message:t.unknown};}return wp.apiFetch({path:"/wcb/v1/employers/"+t.company+"/owners",method:"POST",data:{user_id:u.id}}).then(function(){var li=document.createElement("li"),lab=document.createElement("label"),cb=document.createElement("input"),d=document.createElement("span");cb.type="checkbox";cb.name="wcb_remove_owners[]";cb.value=String(u.id);d.className="description";d.textContent=t.remove;lab.append(cb," "+u.name+" ",d);li.append(lab);box.append(li);input.value="";say(t.added.replace("%s",u.name));});}).catch(function(e){say(e&&e.message?e.message:t.failed);}).finally(function(){btn.disabled=false;});}function show(){var b=el(".wcb-add-owner-btn");if(b){b.hidden=false;}}document.readyState==="loading"?document.addEventListener("DOMContentLoaded",show):show();document.addEventListener("click",function(e){if(e.target.closest&&e.target.closest(".wcb-add-owner-btn")){add();}});document.addEventListener("keydown",function(e){if(e.key==="Enter"&&e.target.id==="wcb_add_owner"){e.preventDefault();add();}});})();'
		);
	}

	/**
	 * Co-owners box: everyone who runs the company, a remove tick for each
	 * co-owner and a field to add one (saved with the company).
	 *
	 * @since 1.8.6
	 *
	 * @param \WP_Post $post Company post.
	 * @return void
	 */
	public function render_company_owners_box( \WP_Post $post ): void {
		?>
		<ul class="wcb-owners-box">
			<?php foreach ( \WCB\Modules\Employers\EmployersModule::company_owners( $post->ID ) as $wcb_owner ) : ?>
				<li>
					<?php if ( $wcb_owner['creator'] ) : ?>
						<strong><?php echo esc_html( $wcb_owner['name'] ); ?></strong> <span class="description"><?php esc_html_e( 'Created the company', 'wp-career-board' ); ?></span>
					<?php else : ?>
						<label><input type="checkbox" name="wcb_remove_owners[]" value="<?php echo esc_attr( (string) $wcb_owner['id'] ); ?>" /> <?php echo esc_html( $wcb_owner['name'] ); ?> <span class="description"><?php esc_html_e( '(tick to remove)', 'wp-career-board' ); ?></span></label>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
		<p>
			<label for="wcb_add_owner"><?php esc_html_e( 'Add a co-owner', 'wp-career-board' ); ?></label>
			<input type="text" id="wcb_add_owner" name="wcb_add_owner" class="widefat" autocomplete="off" placeholder="<?php esc_attr_e( 'Email or username', 'wp-career-board' ); ?>" />
			<button type="button" class="button wcb-add-owner-btn" hidden><?php esc_html_e( 'Add co-owner', 'wp-career-board' ); ?></button>
		</p>
		<p class="wcb-owner-status" role="status" aria-live="polite"></p>
		<p class="description"><?php esc_html_e( 'Only Employer accounts can be co-owners. They see and edit every job whose Company field names this company.', 'wp-career-board' ); ?></p>
		<?php
	}

	/**
	 * Save job meta values when the post is saved.
	 *
	 * @since 1.0.0
	 *
	 * @param int      $post_id Post ID being saved.
	 * @param \WP_Post $post    Post object.
	 * @return void
	 */
	public function save_job_meta( int $post_id, \WP_Post $post ): void {
		// Bail on autosaves and revisions.
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( 'revision' === $post->post_type ) {
			return;
		}

		// Verify nonce.
		$nonce = isset( $_POST[ self::NONCE_NAME ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE_NAME ] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return;
		}

		// Check permission.
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		// Every value passes through the sanitizer JobsMeta registers for its
		// key, the same rule REST, the frontend form and importers use.
		foreach ( array( 'salary_currency', 'salary_type', 'salary_min', 'salary_max', 'apply_url', 'apply_email' ) as $field ) {
			$value = isset( $_POST[ 'wcb_' . $field ] ) ? trim( (string) wp_unslash( $_POST[ 'wcb_' . $field ] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by the registered meta callback.
			if ( '' === $value && in_array( $field, array( 'apply_url', 'apply_email', 'salary_min', 'salary_max' ), true ) ) {
				delete_post_meta( $post_id, '_wcb_' . $field );
				continue;
			}
			// Keep the stored address and say so, rather than saving an empty field.
			if ( 'apply_url' === $field && \WCB\Core\Text::is_refused_url( $value ) ) {
				$this->refused_urls[] = 'apply_url';
				continue;
			}
			if ( 'apply_email' === $field && ! is_email( $value ) ) {
				$this->refused_email = true;
				continue;
			}
			update_post_meta( $post_id, '_wcb_' . $field, wp_slash( $value ) );
		}
		\WCB\Modules\Jobs\JobsMeta::order_salary( $post_id );

		// Deadline: empty means the board's listing length, unless the admin
		// ticked No expiry (owner decision, 1.8.1).
		$deadline = isset( $_POST['wcb_deadline'] ) ? sanitize_text_field( wp_unslash( $_POST['wcb_deadline'] ) ) : '';
		if ( ! empty( $_POST['wcb_no_expiry'] ) && in_array( $deadline, array( '', \WCB\Core\JobDeadline::day( $post_id ) ), true ) ) {
			$deadline = ''; // A date just chosen beats the box, which comes ticked on a job without one.
		} elseif ( '' === $deadline ) {
			$deadline = \WCB\Core\JobDeadline::default_end_for_board( (int) get_post_meta( $post_id, '_wcb_board_id', true ) );
		}
		// A new past date is refused, as REST and the front form do; the job keeps
		// the deadline it had, so an ended job stays editable.
		if ( \WCB\Core\JobDeadline::is_new_past( $deadline, (string) get_post_meta( $post_id, '_wcb_deadline', true ) ) ) {
			$this->past_deadline = true;
			// A new job with nothing stored gets the board default, as an empty
			// field does, so a refused date never leaves a job that cannot expire.
			if ( ! metadata_exists( 'post', $post_id, '_wcb_deadline' ) ) {
				update_post_meta( $post_id, '_wcb_deadline', \WCB\Core\JobDeadline::default_end_for_board( (int) get_post_meta( $post_id, '_wcb_board_id', true ) ) );
			}
		} else {
			update_post_meta( $post_id, '_wcb_deadline', $deadline );
		}

		// Company — prefer the select dropdown; fall back to the text input shown when no companies exist.
		$company_id = isset( $_POST['wcb_company_id'] ) ? absint( $_POST['wcb_company_id'] ) : 0;
		if ( $company_id > 0 && \WCB\Modules\Employers\EmployersModule::company_left( $post_id ) === $company_id ) {
			// The author changed and the company box did not: the job already moved with its new employer.
			$company_id = 0;
		} elseif ( $company_id > 0 ) {
			$company_post = get_post( $company_id );
			if ( $company_post instanceof \WP_Post && 'wcb_company' === $company_post->post_type ) {
				update_post_meta( $post_id, '_wcb_company_id', $company_id );
				update_post_meta( $post_id, '_wcb_company_name', wp_slash( $company_post->post_title ) );
			}
		} elseif ( isset( $_POST['wcb_company_name'] ) ) {
			// Fallback text input (shown only when no wcb_company posts exist yet).
			$company_name = \WCB\Core\Text::line_to_save( (string) wp_unslash( $_POST['wcb_company_name'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- line_to_save() sanitizes it.
			delete_post_meta( $post_id, '_wcb_company_id' );
			if ( '' !== $company_name ) {
				update_post_meta( $post_id, '_wcb_company_name', wp_slash( $company_name ) );
			} else {
				delete_post_meta( $post_id, '_wcb_company_name' );
			}
		} elseif ( (int) get_post_meta( $post_id, '_wcb_company_id', true ) > 0 ) {
			// The select was shown and the admin deliberately chose
			// "- Select a company -" on a job that had a company. Honour the unlink.
			delete_post_meta( $post_id, '_wcb_company_id' );
			delete_post_meta( $post_id, '_wcb_company_name' );
		} elseif ( ! \WCB\Core\CompanyMetaShape::imported_from_wpjm( $post_id ) ) {
			// Unlinked job saved with nothing selected — adopt the author's company
			// rather than leaving it orphaned. Without this an admin pressing Update
			// on an employer's job permanently strips the link the REST create just
			// stamped, and the job vanishes from the employer's company-scoped
			// My Jobs list.
			$author_company_id = \WCB\Core\CompanyMetaShape::resolve_company_id( (int) $post->post_author );
			if ( $author_company_id > 0 ) {
				update_post_meta( $post_id, '_wcb_company_id', $author_company_id );
				// Raw post_title, never get_the_title(): the latter runs the `the_title`
				// filters, and core's convert_chars() turns "&" into the entity
				// "&#038;". This meta is a denormalised copy of the title that the job
				// card echoes as text, so a stored entity renders literally — a company
				// called "Marks & Spencer" showed as "Marks &#038; Spencer".
				$wcb_author_company = get_post( $author_company_id );
				update_post_meta( $post_id, '_wcb_company_name', $wcb_author_company ? wp_slash( $wcb_author_company->post_title ) : '' );
			}
		}

		// Remote flag.
		$remote = isset( $_POST['wcb_remote'] ) && '1' === $_POST['wcb_remote'] ? '1' : '0';
		update_post_meta( $post_id, '_wcb_remote', $remote );

		// Featured flag.
		$featured = isset( $_POST['wcb_featured'] ) && '1' === $_POST['wcb_featured'] ? '1' : '0';
		update_post_meta( $post_id, '_wcb_featured', $featured );
	}

	/**
	 * Keep a company's owner when an admin saves it in wp-admin.
	 *
	 * A company has no author box, and core's edit_post() hands a post with no author
	 * field to the person saving it, so any admin edit (a typo, a trust level) made the
	 * admin the owner and locked the employer out of their own company. A real owner
	 * change goes through post_author_override or code, which this leaves alone.
	 *
	 * @since 1.8.4
	 *
	 * @param array<string, mixed> $data    Slashed post data about to be saved.
	 * @param array<string, mixed> $postarr Raw data passed to wp_insert_post().
	 * @return array<string, mixed>
	 */
	public function keep_company_owner( array $data, array $postarr ): array {
		$id = (int) ( $postarr['ID'] ?? 0 );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- reads which form is saving; the form's own nonce is checked by core.
		$from_form = isset( $_POST['action'] ) && in_array( $_POST['action'], array( 'editpost', 'inline-save' ), true ) && empty( $_POST['post_author_override'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( $id > 0 && 'wcb_company' === ( $data['post_type'] ?? '' ) && $from_form ) {
			$data['post_author'] = (int) get_post_field( 'post_author', $id );
		}
		return $data;
	}

	/**
	 * Flag the redirect when a web address or a past deadline was refused.
	 *
	 * @since 1.8.4
	 *
	 * @param string $location Redirect URL after the save.
	 * @return string
	 */
	public function flag_refused_values( string $location ): string {
		if ( $this->refused_urls ) {
			$location = add_query_arg( 'wcb_bad_url', implode( ',', $this->refused_urls ), $location );
		}
		if ( $this->bad_founded ) {
			$location = add_query_arg( 'wcb_bad_founded', 1, $location );
		}
		if ( '' !== $this->owner_error ) {
			$location = add_query_arg( 'wcb_owner_error', $this->owner_error, $location );
		}
		if ( $this->refused_email ) {
			$location = add_query_arg( 'wcb_bad_email', 1, $location );
		}
		return $this->past_deadline ? add_query_arg( 'wcb_deadline_past', 1, $location ) : $location;
	}

	/**
	 * Show the refusal in the block editor, which saves the boxes in the background
	 * and drops the page that render_refused_notice() wrote it on.
	 *
	 * @since 1.8.7
	 *
	 * @return void
	 */
	public function show_refused_notice_in_block_editor(): void {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->post_type, array( 'wcb_job', 'wcb_company' ), true ) ) {
			return;
		}
		wp_enqueue_script( 'wp-notices' );
		wp_add_inline_script(
			'wp-api-fetch',
			"wp.apiFetch.use( ( options, next ) => {
				const saved = next( options );
				if ( String( options.url || '' ).includes( 'meta-box-loader' ) ) {
					saved.then( ( reply ) => reply.clone().text() ).then( ( html ) => {
						const why = [ ...new DOMParser().parseFromString( html, 'text/html' ).querySelectorAll( '.wcb-refused p' ) ].map( ( p ) => p.textContent.trim() ).join( ' ' );
						const notices = wp.data.dispatch( 'core/notices' );
						why ? notices.createWarningNotice( why, { id: 'wcb-refused' } ) : notices.removeNotice( 'wcb-refused' );
					} ).catch( () => {} );
				}
				return saved;
			} );"
		);
	}

	/**
	 * Tell the admin why a web address or deadline was not saved.
	 *
	 * @since 1.8.4
	 *
	 * @return void
	 */
	public function render_refused_notice(): void {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->post_type, array( 'wcb_job', 'wcb_company' ), true ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display flags only.
		if ( isset( $_GET['wcb_bad_url'] ) ) {
			$wcb_apply = in_array( 'apply_url', explode( ',', sanitize_text_field( wp_unslash( $_GET['wcb_bad_url'] ) ) ), true );
			echo '<div class="notice notice-warning wcb-notice wcb-refused is-dismissible"><p>' . esc_html__( 'The web address was not saved, so the previous one is kept.', 'wp-career-board' ) . ' ' . esc_html( \WCB\Core\Text::web_url_error( $wcb_apply ) ) . '</p></div>';
		}
		if ( 'wcb_company' === $screen->post_type && isset( $_GET['wcb_bad_founded'] ) ) {
			echo '<div class="notice notice-warning wcb-notice wcb-refused is-dismissible"><p>' . esc_html( \WCB\Core\CompanyMetaShape::founded_error( 'x' ) ) . ' ' . esc_html__( 'The previous one is kept.', 'wp-career-board' ) . '</p></div>';
		}
		if ( 'wcb_company' === $screen->post_type && isset( $_GET['wcb_owner_error'] ) ) {
			$wcb_owner_messages = array(
				'wcb_owner_unknown'      => __( 'No account matches that email or username, so no co-owner was added.', 'wp-career-board' ),
				'wcb_owner_not_employer' => __( 'That account is not an Employer account. Only Employer accounts can be co-owners.', 'wp-career-board' ),
				'wcb_owner_exists'       => __( 'That person already runs this company.', 'wp-career-board' ),
				/* translators: %d: most co-owners a company can have. */
				'wcb_owner_limit'        => sprintf( __( 'A company can have up to %d co-owners.', 'wp-career-board' ), \WCB\Modules\Employers\EmployersModule::MAX_COMPANY_OWNERS ),
			);
			$wcb_owner_code     = sanitize_key( wp_unslash( $_GET['wcb_owner_error'] ) );
			if ( isset( $wcb_owner_messages[ $wcb_owner_code ] ) ) {
				echo '<div class="notice notice-warning wcb-notice wcb-refused is-dismissible"><p>' . esc_html( $wcb_owner_messages[ $wcb_owner_code ] ) . '</p></div>';
			}
		}
		if ( 'wcb_job' === $screen->post_type && isset( $_GET['wcb_bad_email'] ) ) {
			echo '<div class="notice notice-warning wcb-notice wcb-refused is-dismissible"><p>' . esc_html__( 'The Apply Email is not an email address, so it was not saved and the previous one is kept.', 'wp-career-board' ) . '</p></div>';
		}
		if ( 'wcb_job' === $screen->post_type && isset( $_GET['wcb_deadline_past'] ) ) {
			echo '<div class="notice notice-warning wcb-notice wcb-refused is-dismissible"><p>' . esc_html__( 'The deadline is in the past, so it was not saved. Choose today or a later date.', 'wp-career-board' ) . '</p></div>';
		}
		// phpcs:enable
	}

	/**
	 * Save company meta values when the post is saved.
	 *
	 * @since 1.0.0
	 *
	 * @param int      $post_id Post ID being saved.
	 * @param \WP_Post $post    Post object.
	 * @return void
	 */
	public function save_company_meta( int $post_id, \WP_Post $post ): void {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( 'revision' === $post->post_type ) {
			return;
		}

		$nonce = isset( $_POST[ self::COMPANY_NONCE_NAME ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::COMPANY_NONCE_NAME ] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::COMPANY_NONCE_ACTION ) ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		// Co-owners box (1.8.6): through the same rules as the dashboard and REST.
		foreach ( array_map( 'absint', (array) wp_unslash( $_POST['wcb_remove_owners'] ?? array() ) ) as $wcb_owner_id ) {
			\WCB\Modules\Employers\EmployersModule::remove_company_owner( $post_id, $wcb_owner_id );
		}
		$wcb_add_owner = sanitize_text_field( wp_unslash( $_POST['wcb_add_owner'] ?? '' ) );
		if ( '' !== $wcb_add_owner ) {
			$wcb_owner_user = get_user_by( is_email( $wcb_add_owner ) ? 'email' : 'login', $wcb_add_owner );
			$wcb_added      = \WCB\Modules\Employers\EmployersModule::add_company_owner( $post_id, $wcb_owner_user instanceof \WP_User ? $wcb_owner_user->ID : 0 );
			if ( is_wp_error( $wcb_added ) ) {
				$this->owner_error = $wcb_added->get_error_code();
			}
		}

		$allowed_sizes = array_merge( array( '' ), \WCB\Core\CompanyMetaShape::size_keys() );
		$allowed_trust = array( '', 'verified', 'trusted', 'premium' );

		$wcb_text_fields = array(
			'wcb_website'     => '_wcb_website',
			'wcb_tagline'     => '_wcb_tagline',
			'wcb_industry'    => '_wcb_industry',
			'wcb_founded'     => '_wcb_founded',
			'wcb_hq_location' => '_wcb_hq_location',
			'wcb_linkedin'    => '_wcb_linkedin',
			'wcb_twitter'     => '_wcb_twitter',
		);
		foreach ( $wcb_text_fields as $wcb_post_key => $wcb_meta_key ) {
			$wcb_value = isset( $_POST[ $wcb_post_key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $wcb_post_key ] ) ) : '';
			if ( 'wcb_tagline' === $wcb_post_key ) {
				$wcb_value = \WCB\Core\Text::line_to_save( (string) wp_unslash( $_POST[ $wcb_post_key ] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- line_to_save() sanitizes.
			}
			if ( in_array( $wcb_post_key, array( 'wcb_website', 'wcb_linkedin', 'wcb_twitter' ), true ) ) {
				if ( \WCB\Core\Text::is_refused_url( $wcb_value ) ) {
					$this->refused_urls[] = $wcb_post_key;
					continue;
				}
				$wcb_value = \WCB\Core\Text::web_url( $wcb_value );
			}
			if ( 'wcb_founded' === $wcb_post_key && '' !== \WCB\Core\CompanyMetaShape::founded_error( $wcb_value, $post_id ) ) {
				$this->bad_founded = true;
				continue;
			}
			update_post_meta( $post_id, $wcb_meta_key, wp_slash( $wcb_value ) );
		}

		// Mirror the HQ value into the wcb_location taxonomy so the employer's
		// job-form dropdown finds it. Idempotent on slug.
		$wcb_hq_input = isset( $_POST['wcb_hq_location'] ) ? sanitize_text_field( wp_unslash( $_POST['wcb_hq_location'] ) ) : '';
		\WCB\Core\Locations::sync_company_hq( $post_id, $wcb_hq_input );

		$wcb_size = isset( $_POST['wcb_company_size'] ) ? sanitize_text_field( wp_unslash( $_POST['wcb_company_size'] ) ) : '';
		if ( in_array( $wcb_size, $allowed_sizes, true ) ) {
			update_post_meta( $post_id, '_wcb_company_size', $wcb_size );
		}

		$wcb_type = isset( $_POST['wcb_company_type'] ) ? \WCB\Core\CompanyMetaShape::type_slug( sanitize_text_field( wp_unslash( $_POST['wcb_company_type'] ) ) ) : '';
		update_post_meta( $post_id, '_wcb_company_type', $wcb_type );

		$wcb_trust = isset( $_POST['wcb_trust_level'] ) ? sanitize_text_field( wp_unslash( $_POST['wcb_trust_level'] ) ) : '';
		if ( in_array( $wcb_trust, $allowed_trust, true ) ) {
			update_post_meta( $post_id, '_wcb_trust_level', $wcb_trust );
		}

		$wcb_featured = isset( $_POST['wcb_company_featured'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['wcb_company_featured'] ) ) ? '1' : '0';
		update_post_meta( $post_id, '_wcb_featured', $wcb_featured );
	}
}
