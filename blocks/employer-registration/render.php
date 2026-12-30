<?php
/**
 * Block render: wp-career-board/employer-registration — unified sign-up form with role picker.
 *
 * Step 1: Choose role (Candidate / Employer)
 * Step 2: Fill in details (company name shown only for employers)
 * Step 3: Success — redirect to appropriate dashboard
 *
 * @package WP_Career_Board
 * @since   1.0.0
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

$wcb_user         = is_user_logged_in() ? wp_get_current_user() : null;
$wcb_user_roles   = $wcb_user ? (array) $wcb_user->roles : array();
$wcb_is_employer  = in_array( 'wcb_employer', $wcb_user_roles, true );
$wcb_is_candidate = in_array( 'wcb_candidate', $wcb_user_roles, true );

// Logged-in users who already have a WCB role get a contextual notice + dashboard link.
// Logged-in users without a role fall through to the form so they can pick one.
if ( $wcb_user && ( $wcb_is_employer || $wcb_is_candidate ) ) {
	$wcb_dash_page_key = $wcb_is_employer ? 'employer_dashboard_page' : 'candidate_dashboard_page';
	$wcb_dash_page_id  = \WCB\Admin\Settings::int( $wcb_dash_page_key, 0 );
	$wcb_dashboard_url = $wcb_dash_page_id > 0
		? (string) get_permalink( $wcb_dash_page_id )
		: '';
	$wcb_role_label    = $wcb_is_employer
		? __( 'You\'re registered as an employer.', 'wp-career-board' )
		: __( 'You\'re registered as a candidate.', 'wp-career-board' );
	?>
	<div <?php echo get_block_wrapper_attributes( array( 'class' => 'wcb-employer-reg wcb-employer-reg--logged-in' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
		<p class="wcb-reg-notice">
			<?php echo esc_html( $wcb_role_label ); ?>
			<?php if ( $wcb_dashboard_url ) : ?>
				<a href="<?php echo esc_url( $wcb_dashboard_url ); ?>" class="wcb-reg-link">
					<?php esc_html_e( 'Go to your dashboard', 'wp-career-board' ); ?>
					<?php
					// Decorative glyph only; the link text carries the meaning.
					// "Forward" points right in LTR and left in RTL, so it must mirror.
					?>
					<span aria-hidden="true"><?php echo is_rtl() ? '&#8592;' : '&#8594;'; ?></span>
				</a>
			<?php endif; ?>
		</p>
	</div>
	<?php
	return;
}

// WordPress ships with "Anyone can register" off. The form used to render
// anyway and only failed after the visitor had filled every field.
if ( ! $wcb_user && ! get_option( 'users_can_register' ) ) {
	$wcb_gate = array(
		'icon'    => 'user-x',
		'title'   => __( 'Employer registration', 'wp-career-board' ),
		'message' => __( 'New account registration is closed on this site. If you already have an account, sign in. Otherwise, contact the site owner to get one.', 'wp-career-board' ),
		'actions' => array(
			array(
				'label'   => __( 'Sign in', 'wp-career-board' ),
				'url'     => wp_login_url( (string) get_permalink() ),
				'primary' => true,
			),
		),
	);
	echo '<div ' . get_block_wrapper_attributes( array( 'class' => 'wcb-employer-reg wcb-employer-reg--closed' ) ) . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wrapper attributes escaped by core.
	require WCB_DIR . 'templates/parts/dashboard-gate.php';
	echo '</div>';
	return;
}

$wcb_login_url    = wp_login_url( get_permalink() ?? '' );
$wcb_is_logged_in = (bool) $wcb_user;
$wcb_first_name   = $wcb_user ? \WCB\Core\Text::title( (string) $wcb_user->first_name ) : '';
$wcb_last_name    = $wcb_user ? \WCB\Core\Text::title( (string) $wcb_user->last_name ) : '';
$wcb_user_email   = $wcb_user ? (string) $wcb_user->user_email : '';

if ( $wcb_user && '' === trim( $wcb_first_name . $wcb_last_name ) ) {
	$display        = \WCB\Core\Text::title( (string) $wcb_user->display_name );
	$parts          = preg_split( '/\s+/', trim( $display ), 2 );
	$wcb_first_name = $parts[0] ?? '';
	$wcb_last_name  = $parts[1] ?? '';
}

// Resume building and candidate search ship in Pro's Resumes module.
$wcb_resumes_enabled = (bool) apply_filters( 'wcb_pro_resumes_enabled', false );

/*
 * Company-size buckets. The slugs are the machine contract stored in
 * `_wcb_company_size` post meta and filtered against by the company archive —
 * never translate the array KEYS. Only the labels are user-facing.
 *
 * The slug set is intentionally identical to the one used by the employer
 * dashboard and the company archive filter, so a company registered here is
 * matchable by that filter and editable in that dashboard.
 */
$wcb_reg_size_options = array(
	'1-10'      => __( '1-10 employees', 'wp-career-board' ),
	'11-50'     => __( '11-50 employees', 'wp-career-board' ),
	'51-200'    => __( '51-200 employees', 'wp-career-board' ),
	'201-500'   => __( '201-500 employees', 'wp-career-board' ),
	'501-1000'  => __( '501-1,000 employees', 'wp-career-board' ),
	'1001-5000' => __( '1,001-5,000 employees', 'wp-career-board' ),
	'5000+'     => __( '5,000+ employees', 'wp-career-board' ),
);

wp_interactivity_state(
	'wcb-employer-registration',
	array(
		'apiBase'         => untrailingslashit( rest_url( 'wcb/v1' ) ),
		'nonce'           => wp_create_nonce( 'wp_rest' ),
		'role'            => '',
		'firstName'       => $wcb_first_name,
		'lastName'        => $wcb_last_name,
		'email'           => $wcb_user_email,
		'companyName'     => '',
		'companyWebsite'  => '',
		'companyIndustry' => '',
		'companySize'     => '',
		'companyHq'       => '',
		'password'        => '',
		'isLoggedIn'      => $wcb_is_logged_in,
		'submitting'      => false,
		'submitted'       => false,
		'error'           => '',
		'invalidField'    => '',
		'fieldError'      => '',
		'dashboardUrl'    => '',
		'verifyPending'   => false,
		'signInNote'      => '',
		'resendSent'      => false,
		'resendMessage'   => '',
		/*
		 * Strings consumed by view.js. view.js is a script module and cannot load
		 * JED translation files, so every user-facing string it renders must be
		 * seeded here. Keys must match the t( 'key', … ) reads in view.js exactly.
		 */
		'i18n'            => array(
			// A signed-in member keeps their account and only gains a role (Basecamp 10431435128).
			'roleTitleCandidate' => $wcb_user ? __( 'Set Up Your Candidate Profile', 'wp-career-board' ) : __( 'Create a Candidate Account', 'wp-career-board' ),
			'roleTitleEmployer'  => $wcb_user ? __( 'Set Up Your Employer Profile', 'wp-career-board' ) : __( 'Create an Employer Account', 'wp-career-board' ),
			'emailLabel'         => __( 'Email', 'wp-career-board' ),
			'emailLabelWork'     => __( 'Work Email', 'wp-career-board' ),
			'errorMissingFields' => __( 'Please fill in all required fields.', 'wp-career-board' ),
			'errorFirstName'     => __( 'Enter your first name.', 'wp-career-board' ),
			'errorLastName'      => __( 'Enter your last name.', 'wp-career-board' ),
			'errorEmail'         => __( 'Enter a valid email address.', 'wp-career-board' ),
			'errorCompanyName'   => __( 'Enter your company name.', 'wp-career-board' ),
			'errorPassword'      => __( 'Use at least 8 characters.', 'wp-career-board' ),
			'errorRegistration'  => __( 'Registration failed. Please try again.', 'wp-career-board' ),
			'errorConnection'    => __( 'Connection error. Please check your network and try again.', 'wp-career-board' ),
			'resendDone'         => __( 'We sent you a new link. It can take a minute to arrive.', 'wp-career-board' ),
		),
	)
);
?>
<div
	<?php echo get_block_wrapper_attributes( array( 'class' => 'wcb-employer-reg' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
	data-wp-interactive="wcb-employer-registration"
>
	<?php /* ── Success state ── */ ?>
	<div class="wcb-reg-success wcb-hidden" data-wp-class--wcb-hidden="!state.submitted">
		<h2 class="wcb-reg-success-title"><?php echo $wcb_user ? esc_html__( 'Your profile is ready!', 'wp-career-board' ) : esc_html__( 'Account created!', 'wp-career-board' ); ?></h2>
		<div class="wcb-hidden" data-wp-class--wcb-hidden="!state.verifyPending">
			<p><?php esc_html_e( 'Check your inbox: we sent you a link to confirm your email address. Open it to sign in.', 'wp-career-board' ); ?></p>
			<button type="button" class="wcb-btn wcb-btn--secondary" data-wp-on--click="actions.resendVerification" data-wp-bind--disabled="state.resendSent">
				<?php esc_html_e( 'Resend the link', 'wp-career-board' ); ?>
			</button>
			<p class="wcb-field-hint" role="status" data-wp-text="state.resendMessage"></p>
		</div>
		<p role="status" data-wp-text="state.signInNote"></p>
		<div data-wp-class--wcb-hidden="state.notSignedIn">
		<p data-wp-class--wcb-hidden="state.isCandidate">
			<?php echo $wcb_user ? esc_html__( 'Your account can now post jobs. Set up your company profile to get started.', 'wp-career-board' ) : esc_html__( 'You are now logged in as an employer. Set up your company profile to start posting jobs.', 'wp-career-board' ); ?>
		</p>
		<p data-wp-class--wcb-hidden="!state.isCandidate">
			<?php
			if ( $wcb_resumes_enabled ) {
				echo $wcb_user ? esc_html__( 'Your account can now apply to jobs. Start browsing jobs and building your resume.', 'wp-career-board' ) : esc_html__( 'You are now logged in as a candidate. Start browsing jobs and building your resume.', 'wp-career-board' );
			} else {
				echo $wcb_user ? esc_html__( 'Your account can now apply to jobs. Start browsing jobs.', 'wp-career-board' ) : esc_html__( 'You are now logged in as a candidate. Start browsing jobs.', 'wp-career-board' );
			}
			?>
		</p>
		<a class="wcb-btn wcb-btn--primary" data-wp-bind--href="state.dashboardUrl">
			<?php esc_html_e( 'Go to Dashboard', 'wp-career-board' ); ?>
			<?php
			// Decorative glyph only; the link text carries the meaning.
			// "Forward" points right in LTR and left in RTL, so it must mirror.
			?>
			<span aria-hidden="true"><?php echo is_rtl() ? '&#8592;' : '&#8594;'; ?></span>
		</a>
		</div>
	</div>

	<?php /* ── Step 1: Role picker ── */ ?>
	<div class="wcb-reg-form-wrap" data-wp-class--wcb-hidden="state.submitted">
		<div class="wcb-role-picker" data-wp-class--wcb-hidden="state.role">
			<h1 class="wcb-reg-title">
				<?php
				/* translators: %s: site name. */
				echo esc_html( sprintf( __( 'Join %s', 'wp-career-board' ), get_bloginfo( 'name' ) ) );
				?>
			</h1>
			<?php if ( ! $wcb_is_logged_in ) : ?>
			<p class="wcb-reg-subtitle">
				<?php esc_html_e( 'Already have an account?', 'wp-career-board' ); ?>
				<a href="<?php echo esc_url( $wcb_login_url ); ?>" class="wcb-reg-link"><?php esc_html_e( 'Sign in', 'wp-career-board' ); ?></a>
			</p>
			<?php endif; ?>
			<p class="wcb-role-prompt"><?php esc_html_e( 'I want to…', 'wp-career-board' ); ?></p>
			<div class="wcb-role-options">
				<button type="button" class="wcb-role-card" data-wp-on--click="actions.selectCandidate" aria-label="<?php esc_attr_e( 'Find a Job', 'wp-career-board' ); ?>">
					<span class="wcb-role-icon" aria-hidden="true"><?php echo \WCB\Core\Icon::svg( 'briefcase' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped inside helper. ?></span>
					<span class="wcb-role-label"><?php esc_html_e( 'Find a Job', 'wp-career-board' ); ?></span>
					<span class="wcb-role-desc"><?php echo $wcb_resumes_enabled ? esc_html__( 'Browse jobs, apply, and build your resume', 'wp-career-board' ) : esc_html__( 'Browse jobs, apply, and track your applications', 'wp-career-board' ); ?></span>
				</button>
				<button type="button" class="wcb-role-card" data-wp-on--click="actions.selectEmployer" aria-label="<?php esc_attr_e( 'Hire Talent', 'wp-career-board' ); ?>">
					<span class="wcb-role-icon" aria-hidden="true"><?php echo \WCB\Core\Icon::svg( 'building-2' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped inside helper. ?></span>
					<span class="wcb-role-label"><?php esc_html_e( 'Hire Talent', 'wp-career-board' ); ?></span>
					<span class="wcb-role-desc"><?php echo $wcb_resumes_enabled ? esc_html__( 'Post jobs, manage applications, and find candidates', 'wp-career-board' ) : esc_html__( 'Post jobs, review applicants, and manage hiring', 'wp-career-board' ); ?></span>
				</button>
			</div>
		</div>

		<?php /* ── Step 2: Registration form ── */ ?>
		<div class="wcb-hidden" data-wp-class--wcb-hidden="!state.role">
			<div class="wcb-reg-header-row">
				<button type="button" class="wcb-reg-back" data-wp-on--click="actions.backToRolePicker" aria-label="<?php esc_attr_e( 'Back', 'wp-career-board' ); ?>">
					<?php
					// Decorative glyph only — the accessible name is the aria-label above.
					// "Back" points left in LTR and right in RTL, so the glyph must mirror.
					?>
					<span aria-hidden="true"><?php echo is_rtl() ? '&#8594;' : '&#8592;'; ?></span>
				</button>
				<div>
					<h2 class="wcb-reg-title" data-wp-text="state.roleTitle"></h2>
					<?php if ( ! $wcb_is_logged_in ) : ?>
					<p class="wcb-reg-subtitle">
						<?php esc_html_e( 'Already have an account?', 'wp-career-board' ); ?>
						<a href="<?php echo esc_url( $wcb_login_url ); ?>" class="wcb-reg-link"><?php esc_html_e( 'Sign in', 'wp-career-board' ); ?></a>
					</p>
					<?php endif; ?>
				</div>
			</div>

			<form class="wcb-reg-form" novalidate data-wp-on--submit="actions.submit">
				<?php /* Honeypot - hidden from sighted users and ARIA; bot-only field. */ ?>
				<input type="text" name="wcb_hp_reg" id="wcb-hp-reg" style="display:none!important" tabindex="-1" autocomplete="off" aria-hidden="true" aria-label="<?php esc_attr_e( 'Leave this field blank', 'wp-career-board' ); ?>" />

				<?php if ( ! $wcb_is_logged_in ) : ?>
				<div class="wcb-reg-row">
					<div class="wcb-field-group" data-wp-context='{"field":"firstName"}'>
						<label class="wcb-field-label" for="wcb-reg-first-name"><?php esc_html_e( 'First Name', 'wp-career-board' ); ?> <span class="wcb-required" aria-hidden="true">*</span></label>
						<input
							id="wcb-reg-first-name"
							type="text"
							class="wcb-field-input"
							autocomplete="given-name"
							required
							aria-required="true"
							data-wp-bind--value="state.firstName"
							data-wcb-field="firstName"
							data-wp-on--input="actions.updateField"
							data-wp-bind--aria-invalid="state.fieldInvalid"
							aria-describedby="wcb-reg-first-name-error"
						/>
						<p class="wcb-field-error" id="wcb-reg-first-name-error" role="alert" hidden data-wp-bind--hidden="!state.fieldInvalid" data-wp-text="state.fieldError"></p>
					</div>
					<div class="wcb-field-group" data-wp-context='{"field":"lastName"}'>
						<label class="wcb-field-label" for="wcb-reg-last-name"><?php esc_html_e( 'Last Name', 'wp-career-board' ); ?> <span class="wcb-required" aria-hidden="true">*</span></label>
						<input
							id="wcb-reg-last-name"
							type="text"
							class="wcb-field-input"
							autocomplete="family-name"
							required
							aria-required="true"
							data-wp-bind--value="state.lastName"
							data-wcb-field="lastName"
							data-wp-on--input="actions.updateField"
							data-wp-bind--aria-invalid="state.fieldInvalid"
							aria-describedby="wcb-reg-last-name-error"
						/>
						<p class="wcb-field-error" id="wcb-reg-last-name-error" role="alert" hidden data-wp-bind--hidden="!state.fieldInvalid" data-wp-text="state.fieldError"></p>
					</div>
				</div>

				<div class="wcb-field-group" data-wp-context='{"field":"email"}'>
					<label class="wcb-field-label" for="wcb-reg-email"><span data-wp-text="state.emailLabel"></span> <span class="wcb-required" aria-hidden="true">*</span></label>
					<input
						id="wcb-reg-email"
						type="email"
						class="wcb-field-input"
						autocomplete="email"
						required
						aria-required="true"
						data-wp-bind--value="state.email"
						data-wcb-field="email"
						data-wp-on--input="actions.updateField"
						data-wp-bind--aria-invalid="state.fieldInvalid"
						aria-describedby="wcb-reg-email-error"
					/>
					<p class="wcb-field-error" id="wcb-reg-email-error" role="alert" hidden data-wp-bind--hidden="!state.fieldInvalid" data-wp-text="state.fieldError"></p>
				</div>
				<?php else : ?>
				<p class="wcb-reg-logged-in-note">
					<?php
					/* translators: %s: user's display name. */
					echo esc_html( sprintf( __( 'Continuing as %s. Your account will be linked to this role.', 'wp-career-board' ), $wcb_user->display_name ) );
					?>
				</p>
				<?php endif; ?>

				<div class="wcb-field-group" data-wp-class--wcb-hidden="state.isCandidate" data-wp-context='{"field":"companyName"}'>
					<label class="wcb-field-label" for="wcb-reg-company"><?php esc_html_e( 'Company name', 'wp-career-board' ); ?> <span class="wcb-required" aria-hidden="true">*</span></label>
					<input
						id="wcb-reg-company"
						type="text"
						class="wcb-field-input"
						autocomplete="organization"
						data-wp-bind--required="!state.isCandidate"
						data-wp-bind--aria-required="!state.isCandidate"
						data-wp-bind--value="state.companyName"
						data-wcb-field="companyName"
						data-wp-on--input="actions.updateField"
						data-wp-bind--aria-invalid="state.fieldInvalid"
						aria-describedby="wcb-reg-company-error"
					/>
					<p class="wcb-field-error" id="wcb-reg-company-error" role="alert" hidden data-wp-bind--hidden="!state.fieldInvalid" data-wp-text="state.fieldError"></p>
				</div>
				<div class="wcb-field-group" data-wp-class--wcb-hidden="state.isCandidate">
					<label class="wcb-field-label" for="wcb-reg-website"><?php esc_html_e( 'Company website', 'wp-career-board' ); ?></label>
					<input id="wcb-reg-website" type="url" class="wcb-field-input" placeholder="https://"
						data-wp-bind--value="state.companyWebsite" data-wp-on--input="actions.updateField" data-wcb-field="companyWebsite" />
				</div>
				<div class="wcb-field-row" data-wp-class--wcb-hidden="state.isCandidate">
					<div class="wcb-field-group wcb-field-half">
						<label class="wcb-field-label" for="wcb-reg-industry"><?php esc_html_e( 'Industry', 'wp-career-board' ); ?></label>
						<select id="wcb-reg-industry" class="wcb-field-input"
							data-wp-bind--value="state.companyIndustry" data-wp-on--change="actions.updateField" data-wcb-field="companyIndustry">
							<?php foreach ( \WCB\Core\Industries::all() as $wcb_reg_ind_val => $wcb_reg_ind_label ) : ?>
								<option value="<?php echo esc_attr( $wcb_reg_ind_val ); ?>">
									<?php echo esc_html( $wcb_reg_ind_label ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</div>
					<div class="wcb-field-group wcb-field-half">
						<label class="wcb-field-label" for="wcb-reg-size"><?php esc_html_e( 'Company size', 'wp-career-board' ); ?></label>
						<select id="wcb-reg-size" class="wcb-field-input"
							data-wp-bind--value="state.companySize" data-wp-on--change="actions.updateField" data-wcb-field="companySize">
							<option value=""><?php esc_html_e( 'Select…', 'wp-career-board' ); ?></option>
							<?php foreach ( $wcb_reg_size_options as $wcb_reg_size_val => $wcb_reg_size_label ) : ?>
								<option value="<?php echo esc_attr( $wcb_reg_size_val ); ?>">
									<?php echo esc_html( $wcb_reg_size_label ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</div>
				</div>
				<div class="wcb-field-group" data-wp-class--wcb-hidden="state.isCandidate">
					<label class="wcb-field-label" for="wcb-reg-hq"><?php esc_html_e( 'Headquarters', 'wp-career-board' ); ?></label>
					<input id="wcb-reg-hq" type="text" class="wcb-field-input" placeholder="<?php esc_attr_e( 'e.g. San Francisco, CA', 'wp-career-board' ); ?>"
						data-wp-bind--value="state.companyHq" data-wp-on--input="actions.updateField" data-wcb-field="companyHq" />
				</div>

				<?php if ( ! $wcb_is_logged_in ) : ?>
				<div class="wcb-field-group" data-wp-context='{"field":"password"}'>
					<label class="wcb-field-label" for="wcb-reg-password"><?php esc_html_e( 'Password', 'wp-career-board' ); ?> <span class="wcb-required" aria-hidden="true">*</span></label>
					<input
						id="wcb-reg-password"
						type="password"
						class="wcb-field-input"
						autocomplete="new-password"
						required
						aria-required="true"
						data-wp-bind--value="state.password"
						data-wcb-field="password"
						data-wp-on--input="actions.updateField"
						data-wp-bind--aria-invalid="state.fieldInvalid"
						aria-describedby="wcb-reg-password-error"
					/>
					<p class="wcb-field-error" id="wcb-reg-password-error" role="alert" hidden data-wp-bind--hidden="!state.fieldInvalid" data-wp-text="state.fieldError"></p>
					<span class="wcb-form-hint"><?php esc_html_e( 'Minimum 8 characters', 'wp-career-board' ); ?></span>
				</div>
				<?php endif; ?>

				<p class="wcb-reg-error" role="alert" data-wp-class--wcb-hidden="!state.error" data-wp-text="state.error"></p>

				<button
					type="submit"
					class="wcb-btn wcb-btn--primary wcb-btn--full"
					data-wp-bind--disabled="state.submitting"
				>
					<span data-wp-class--wcb-hidden="state.submitting"><?php echo $wcb_user ? esc_html__( 'Continue', 'wp-career-board' ) : esc_html__( 'Create Account', 'wp-career-board' ); ?></span>
					<span data-wp-class--wcb-hidden="!state.submitting"><?php echo $wcb_user ? esc_html__( 'Saving…', 'wp-career-board' ) : esc_html__( 'Creating account…', 'wp-career-board' ); ?></span>
				</button>

				<?php if ( get_privacy_policy_url() ) : // Empty until the site publishes its privacy page. ?>
				<p class="wcb-reg-terms">
					<?php
					printf(
						$wcb_user
							/* translators: 1: privacy policy link open, 2: link close */
							? esc_html__( 'By continuing you agree to our %1$sPrivacy Policy%2$s.', 'wp-career-board' )
							/* translators: 1: privacy policy link open, 2: link close */
							: esc_html__( 'By creating an account you agree to our %1$sPrivacy Policy%2$s.', 'wp-career-board' ),
						'<a href="' . esc_url( (string) get_privacy_policy_url() ) . '" target="_blank" rel="noopener noreferrer">',
						'</a>'
					);
					?>
				</p>
				<?php endif; ?>
			</form>
		</div>
	</div>
</div>
