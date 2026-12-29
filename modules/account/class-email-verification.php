<?php
/**
 * Email verification for accounts created through the plugin's sign-up forms.
 *
 * @package WP_Career_Board
 * @since   1.8.0
 */

declare( strict_types=1 );

namespace WCB\Modules\Account;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * When the `require_email_verification` setting is on (default for new
 * installs), a new candidate or employer account stays signed out until the
 * link in the "Confirm your email" message is opened. Signing in, including
 * the mobile app's password exchange, is refused until then. Existing users
 * and accounts created elsewhere (wp-admin, other plugins) are unaffected:
 * only accounts carrying {@see self::META} are blocked.
 *
 * @since 1.8.0
 */
class EmailVerification {

	/**
	 * User meta holding the hashed token and its issue time.
	 *
	 * @since 1.8.0
	 * @var string
	 */
	public const META = '_wcb_email_unverified';

	/**
	 * How long a link stays valid.
	 *
	 * @since 1.8.0
	 * @var int
	 */
	private const TTL = 7 * DAY_IN_SECONDS;

	/**
	 * Cookie marking the browser that registered (see maybe_verify()).
	 *
	 * @since 1.8.1
	 */
	private const BROWSER_COOKIE = 'wcb_verify_browser';

	/**
	 * A resent link is sent at most this often per account.
	 *
	 * @var int
	 */
	private const RESEND_EVERY = MINUTE_IN_SECONDS;

	/**
	 * Markup allowed in the messages that carry the resend link.
	 *
	 * @var array<string, array<string, bool>>
	 */
	private const LINK_HTML = array(
		'a' => array( 'href' => true ),
	);

	/**
	 * Register the link handler and the sign-in block.
	 *
	 * @since 1.8.0
	 * @return void
	 */
	public function boot(): void {
		add_action( 'template_redirect', array( $this, 'maybe_verify' ), 0 );
		add_action( 'template_redirect', array( $this, 'maybe_resend' ), 0 );
		add_filter( 'wp_authenticate_user', array( $this, 'block_unverified' ), 20, 2 );
		add_filter( 'login_message', array( $this, 'confirmed_message' ) );
		add_filter( 'buddynext_member_hold_meta_keys', array( $this, 'hold_in_community' ) );
		// First, so the account is no longer held when BuddyNext decides on its welcome.
		add_action( 'buddynext_user_verified', array( $this, 'confirmed_in_community' ), 1 );
	}

	/**
	 * Why an account may not sign in now, or null when it may.
	 *
	 * Asks core's `wp_authenticate_user`, as a password sign-in does, so an
	 * account another plugin holds back (BuddyNext's approval, a block list)
	 * gets no session from a sign-up form or a confirmation link either.
	 *
	 * @since 1.8.7
	 * @param int $user_id Account ID.
	 * @return \WP_Error|null
	 */
	public static function sign_in_refusal( int $user_id ): ?\WP_Error {
		// Ours first: block_unverified() only answers someone who typed the right password.
		if ( self::is_required() && self::is_pending( $user_id ) ) {
			return new \WP_Error( 'wcb_email_unverified', __( 'Please confirm your email address first. We sent you a link when you signed up.', 'wp-career-board' ) );
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
		$checked = apply_filters( 'wp_authenticate_user', get_userdata( $user_id ), '' );
		return is_wp_error( $checked ) ? $checked : null;
	}

	/**
	 * Sign in the member who just registered or confirmed, unless they may not.
	 *
	 * @since 1.8.7
	 * @param int $user_id Account ID.
	 * @return string Why they are not signed in, as plain text; '' when they are.
	 */
	public static function sign_in( int $user_id ): string {
		$refusal = self::sign_in_refusal( $user_id );
		if ( $refusal ) {
			return wp_strip_all_tags( $refusal->get_error_message() );
		}
		wp_set_current_user( $user_id );
		wp_set_auth_cookie( $user_id, false );
		return '';
	}

	/**
	 * BuddyNext's verification service while it sends the confirmation email
	 * for new accounts; null when Career Board has to send its own.
	 *
	 * Only a BuddyNext that drops a link once the address changes (1.3.5)
	 * counts: before that its link did not prove the current address.
	 *
	 * @return object|null
	 */
	private static function community_verifier(): ?object {
		if ( ! class_exists( '\BuddyNext\Auth\VerificationService' ) ) {
			return null;
		}
		$service = new \BuddyNext\Auth\VerificationService();
		return method_exists( $service, 'drop_tokens' ) && $service::is_required() ? $service : null;
	}

	/**
	 * `buddynext_user_verified`: the address is confirmed there, so it is here too.
	 *
	 * This action, not `buddynext_email_verified`: it also fires when an
	 * administrator confirms the member by hand.
	 *
	 * @since 1.8.7
	 * @param mixed $user_id Account ID.
	 * @return void
	 */
	public function confirmed_in_community( $user_id ): void {
		if ( self::is_pending( (int) $user_id ) && self::community_verifier() ) {
			self::release( (int) $user_id );
		}
	}

	/**
	 * `buddynext_member_hold_meta_keys`: BuddyNext does not list or welcome an
	 * account that still has to confirm its email.
	 *
	 * Only while verification is on: switching it off lets waiting accounts sign
	 * in (see block_unverified()), so they are listed again too.
	 *
	 * @since 1.8.7
	 * @param mixed $keys User meta keys that hold a member back.
	 * @return mixed
	 */
	public function hold_in_community( $keys ) {
		if ( is_array( $keys ) && self::is_required() ) {
			$keys[] = self::META;
		}
		return $keys;
	}

	/**
	 * User meta for a new account that must confirm its email, for the
	 * `meta_input` of wp_insert_user(): the mark has to be there before
	 * `user_register` fires, or other plugins greet the account as a member.
	 * start() then puts the link's token in it.
	 *
	 * @since 1.8.7
	 * @return array<string, string>
	 */
	public static function signup_meta(): array {
		return self::is_required() ? array( self::META => '1' ) : array();
	}

	/**
	 * Sign-in screen for a member whose link was opened in another browser:
	 * it says the address is confirmed, so they know the link worked
	 * (Basecamp 10422002927).
	 *
	 * @since 1.8.2
	 * @param int $user_id Account ID.
	 * @return string
	 */
	private static function confirmed_login_url( int $user_id ): string {
		return add_query_arg( 'wcb_verified', '1', wp_login_url( self::dashboard_url( $user_id ) ) );
	}

	/**
	 * `login_message`: the "email confirmed" line on that screen.
	 *
	 * @since 1.8.2
	 * @param mixed  $message Existing message HTML.
	 * @return mixed
	 */
	public function confirmed_message( $message ) {
		if ( ! is_string( $message ) ) {
			return $message; // Another filter handed back a non-string: pass it on untouched.
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		if ( ! isset( $_GET['wcb_verified'] ) ) {
			return $message;
		}
		return $message . '<p class="message">' . esc_html__( 'Your email address is confirmed. Sign in to continue.', 'wp-career-board' ) . '</p>';
	}

	/**
	 * Whether new sign-ups must confirm their email.
	 *
	 * @since 1.8.0
	 * @return bool
	 */
	public static function is_required(): bool {
		// Only while the confirmation email itself is on: switching that email
		// off with verification still required would lock every new member out.
		return \WCB\Admin\Settings::bool( 'require_email_verification', false )
			&& ( new \WCB\Modules\Notifications\Emails\EmailVerifyAccount() )->is_enabled();
	}

	/**
	 * Mark an account unverified and send the confirmation link.
	 *
	 * While BuddyNext verifies emails too, its link is the one the member gets.
	 *
	 * @since 1.8.0
	 * @param int  $user_id New account.
	 * @param bool $again   Whether the member asked for a new link; BuddyNext mails the first one at sign-up.
	 * @return void
	 */
	public static function start( int $user_id, bool $again = false ): void {
		$token = wp_generate_password( 32, false, false );
		update_user_meta(
			$user_id,
			self::META,
			array(
				'hash'  => wp_hash( $token ),
				'time'  => time(),
				'email' => self::email_hash( $user_id ),
			)
		);

		$community = self::community_verifier();
		// It refuses to send again when the address already counts as confirmed there: ours goes out then.
		if ( $community && ( ! $again || ! is_wp_error( $community->resend( $user_id ) ) ) ) {
			return;
		}

		// Remember the browser that asked, so the link signs in only there
		// (see maybe_verify()).
		if ( ! headers_sent() ) {
			setcookie(
				self::BROWSER_COOKIE,
				wp_hash( $token . '|browser' ),
				array(
					'expires'  => time() + self::TTL,
					'path'     => COOKIEPATH,
					'domain'   => COOKIE_DOMAIN,
					'secure'   => is_ssl(),
					'httponly' => true,
					'samesite' => 'Lax',
				)
			);
		}

		/**
		 * Fires when a new account needs to confirm its email.
		 *
		 * The "Confirm your email" email listens here.
		 *
		 * @since 1.8.0
		 *
		 * @param int    $user_id    Account ID.
		 * @param string $verify_url Link that confirms the address and signs the member in.
		 */
		do_action( 'wcb_email_verification_requested', $user_id, add_query_arg( 'wcb_verify', $user_id . '.' . $token, home_url( '/' ) ) );
	}

	/**
	 * Whether an account still has to confirm its email.
	 *
	 * @since 1.8.0
	 * @param int $user_id Account ID.
	 * @return bool
	 */
	public static function is_pending( int $user_id ): bool {
		return metadata_exists( 'user', $user_id, self::META );
	}

	/**
	 * `wp_authenticate_user`: refuse sign-in until the email is confirmed.
	 *
	 * Core runs this before it checks the password, so the answer is only given
	 * to someone who knows it. A wrong password falls through to core's normal
	 * error, which does not say whether the account exists or is unconfirmed.
	 *
	 * @since 1.8.0
	 * @param \WP_User|\WP_Error $user     User being authenticated.
	 * @param string             $password Password that was typed.
	 * @return \WP_User|\WP_Error
	 */
	public function block_unverified( \WP_User|\WP_Error $user, string $password = '' ): \WP_User|\WP_Error {
		// Only while verification is on: switching it off releases accounts
		// already waiting, and their pending mark stays for when it is back on.
		if ( $user instanceof \WP_User && self::is_required() && self::is_pending( $user->ID ) && wp_check_password( $password, $user->user_pass, $user->ID ) ) {
			return new \WP_Error(
				'wcb_email_unverified',
				__( 'Please confirm your email address first. We sent you a link when you signed up.', 'wp-career-board' ) . ' ' . self::resend_link( $user->ID )
			);
		}
		return $user;
	}

	/**
	 * `template_redirect`: handle `?wcb_verify=<user>.<token>`.
	 *
	 * @since 1.8.0
	 * @return void
	 */
	public function maybe_verify(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the token in the link is the proof.
		if ( ! isset( $_GET['wcb_verify'] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the token in the link is the proof.
		$parts   = explode( '.', sanitize_text_field( wp_unslash( $_GET['wcb_verify'] ) ), 2 );
		$user_id = (int) $parts[0];
		$token   = (string) ( $parts[1] ?? '' );
		$pending = get_user_meta( $user_id, self::META, true );

		// Opened again after it worked (or pre-fetched by a mail scanner): the
		// account is already confirmed, so send the member on to sign in.
		if ( ! is_array( $pending ) && get_userdata( $user_id ) ) {
			wp_safe_redirect( self::confirmed_login_url( $user_id ) );
			exit;
		}

		if ( ! self::confirm( $user_id, $token ) ) {
			wp_die(
				wp_kses( esc_html__( 'This confirmation link is invalid or has expired.', 'wp-career-board' ) . ' ' . self::resend_link( $user_id ), self::LINK_HTML ),
				esc_html__( 'Link expired', 'wp-career-board' ),
				array( 'response' => 400 )
			);
		}

		// Confirmed, but another plugin still holds the account back: say why.
		$refusal = self::sign_in_refusal( $user_id );
		if ( $refusal ) {
			wp_die(
				esc_html( __( 'Your email address is confirmed.', 'wp-career-board' ) . ' ' . wp_strip_all_tags( $refusal->get_error_message() ) ),
				esc_html__( 'Email confirmed', 'wp-career-board' ),
				array(
					'response'  => 200,
					'link_url'  => esc_url( home_url( '/' ) ),
					'link_text' => esc_html( get_bloginfo( 'name' ) ),
				)
			);
		}

		// Sign in only the browser that created the account. Anywhere else the
		// address is confirmed and the member signs in normally, so opening
		// someone else's link can never sign you into their account.
		$browser = isset( $_COOKIE[ self::BROWSER_COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::BROWSER_COOKIE ] ) ) : '';
		if ( '' === $browser || ! hash_equals( wp_hash( $token . '|browser' ), $browser ) ) {
			wp_safe_redirect( self::confirmed_login_url( $user_id ) );
			exit;
		}
		setcookie( self::BROWSER_COOKIE, '', time() - HOUR_IN_SECONDS, COOKIEPATH, COOKIE_DOMAIN, is_ssl(), true );

		self::sign_in( $user_id );

		wp_safe_redirect( self::dashboard_url( $user_id ) );
		exit;
	}

	/**
	 * Confirm the account's address with the token from its link.
	 *
	 * @since 1.8.7
	 * @param int    $user_id Account ID.
	 * @param string $token   Token from the link.
	 * @return bool False when the link is wrong, expired, or was sent to another address than the account has now.
	 */
	public static function confirm( int $user_id, string $token ): bool {
		$pending = get_user_meta( $user_id, self::META, true );
		// A link sent before 1.8.7 does not say which address it went to.
		$sent_to = is_array( $pending ) ? (string) ( $pending['email'] ?? '' ) : '';
		$valid   = is_array( $pending )
			&& '' !== $token
			&& hash_equals( (string) ( $pending['hash'] ?? '' ), wp_hash( $token ) )
			&& time() - (int) ( $pending['time'] ?? 0 ) < self::TTL
			&& ( '' === $sent_to || hash_equals( $sent_to, self::email_hash( $user_id ) ) );
		if ( ! $valid ) {
			return false;
		}

		self::release( $user_id );

		// One confirmation is enough: BuddyNext marks the address confirmed too,
		// and sends its welcome from there.
		if ( '' !== $sent_to && class_exists( '\BuddyNext\Auth\VerificationService' ) ) {
			$community = new \BuddyNext\Auth\VerificationService();
			// BuddyNext before 1.1.5 has no such method.
			if ( method_exists( $community, 'mark_verified' ) ) {
				$community->mark_verified( $user_id );
			}
		}
		return true;
	}

	/**
	 * Let a confirmed account in.
	 *
	 * @param int $user_id Account ID.
	 * @return void
	 */
	private static function release( int $user_id ): void {
		delete_user_meta( $user_id, self::META );

		/**
		 * Fires when a member proves they own their email address.
		 *
		 * Guest applications sent from that address are claimed here.
		 *
		 * @since 1.8.0
		 *
		 * @param int $user_id Account ID.
		 */
		do_action( 'wcb_email_verified', $user_id );
	}

	/**
	 * Fingerprint of the address an account has now.
	 *
	 * @param int $user_id Account ID.
	 * @return string
	 */
	private static function email_hash( int $user_id ): string {
		$user = get_userdata( $user_id );
		return wp_hash( 'wcb_verify_email|' . strtolower( $user ? $user->user_email : '' ) );
	}

	/**
	 * The member's dashboard: where they land after confirming, and where they cancel an account deletion.
	 *
	 * @since 1.8.0
	 * @param int $user_id Account ID.
	 * @return string
	 */
	public static function dashboard_url( int $user_id ): string {
		$user     = get_userdata( $user_id );
		$page_key = $user && in_array( 'wcb_employer', (array) $user->roles, true ) ? 'employer_dashboard_page' : 'candidate_dashboard_page';
		$page_id  = \WCB\Admin\Settings::int( $page_key, 0 );
		return $page_id > 0 ? (string) get_permalink( $page_id ) : home_url( '/' );
	}

	/**
	 * A "send me a new link" link for a pending account, or '' when there is
	 * nothing to resend. It carries a signed token, so it works for the person
	 * who is looking at it and cannot be built for another account.
	 *
	 * @since 1.8.0
	 * @param int $user_id Account ID.
	 * @return string HTML link.
	 */
	private static function resend_link( int $user_id ): string {
		$pending = $user_id > 0 ? get_user_meta( $user_id, self::META, true ) : '';
		if ( ! is_array( $pending ) ) {
			return '';
		}
		$url = add_query_arg( 'wcb_resend', $user_id . '.' . self::resend_token( $user_id, (int) ( $pending['time'] ?? 0 ) ), home_url( '/' ) );
		return sprintf( '<a href="%s">%s</a>', esc_url( $url ), esc_html__( 'Send me a new link', 'wp-career-board' ) );
	}

	/**
	 * Signature of a resend request: account and the moment its current link was made.
	 *
	 * @param int $user_id Account ID.
	 * @param int $time    When the pending link was made.
	 * @return string
	 */
	private static function resend_token( int $user_id, int $time ): string {
		return wp_hash( 'wcb_resend|' . $user_id . '|' . $time );
	}

	/**
	 * Send a fresh link for a resend request from a page the member is on.
	 *
	 * @since 1.8.0
	 * @param string $request "<user>.<token>" from the link.
	 * @return bool True when a new link was sent; false when the request is not
	 *              valid, the account is no longer pending, or one went out a minute ago.
	 */
	public static function resend_by_link( string $request ): bool {
		$parts   = explode( '.', $request, 2 );
		$user_id = (int) $parts[0];
		$pending = $user_id > 0 ? get_user_meta( $user_id, self::META, true ) : '';
		if ( ! is_array( $pending ) || ! hash_equals( self::resend_token( $user_id, (int) ( $pending['time'] ?? 0 ) ), (string) ( $parts[1] ?? '' ) ) ) {
			return false;
		}
		// Nobody can fill an inbox by reloading the link.
		if ( time() - (int) ( $pending['time'] ?? 0 ) < self::RESEND_EVERY ) {
			return false;
		}
		self::start( $user_id, true );
		return true;
	}

	/**
	 * `template_redirect`: handle `?wcb_resend=<user>.<token>` from the sign-in
	 * message or the expired-link page.
	 *
	 * @since 1.8.0
	 * @return void
	 */
	public function maybe_resend(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the signed token in the link is the proof.
		if ( ! isset( $_GET['wcb_resend'] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the signed token in the link is the proof.
		$sent = self::resend_by_link( sanitize_text_field( wp_unslash( $_GET['wcb_resend'] ) ) );
		wp_die(
			$sent
				? wp_kses( esc_html__( 'We sent you a new confirmation link. It can take a minute to arrive.', 'wp-career-board' ) . ' <a href="' . esc_url( wp_login_url() ) . '">' . esc_html__( 'Back to sign in', 'wp-career-board' ) . '</a>', self::LINK_HTML )
				: wp_kses( esc_html__( 'A link was sent a moment ago, or this request is no longer valid. Check your inbox, or sign in to ask again.', 'wp-career-board' ) . ' <a href="' . esc_url( wp_login_url() ) . '">' . esc_html__( 'Back to sign in', 'wp-career-board' ) . '</a>', self::LINK_HTML ),
			esc_html__( 'Confirmation link', 'wp-career-board' ),
			array( 'response' => 200 )
		);
	}

	/**
	 * Send a fresh link to a pending account.
	 *
	 * Silent when the address has no pending account, so the route can't be
	 * used to find out who is registered.
	 *
	 * @since 1.8.0
	 * @param string $email Address typed by the member.
	 * @return void
	 */
	public static function resend( string $email ): void {
		$user = get_user_by( 'email', $email );
		if ( $user instanceof \WP_User && self::is_pending( $user->ID ) ) {
			self::start( $user->ID, true );
		}
	}
}
