<?php
/**
 * Trade a member's ordinary WordPress login for an Application Password.
 *
 * WordPress core will not do this exchange: its Basic auth handler validates
 * against stored application passwords ONLY, so the core route that mints one
 * already requires one, and every core path to a member's FIRST credential
 * runs through a wp-admin screen under cookie auth. Candidates and employers
 * have a WordPress password and expect to type it — this is what lets them.
 *
 * NOT a second authentication system. `wp_authenticate()` does the actual
 * authentication, exactly as wp-login.php does, so every `authenticate` filter
 * on the site still runs — security plugins, membership gates and 2FA all get
 * their say. This class only decides what to hand back once core has said yes.
 *
 * A member whose account is paused for deletion still signs in: the app is
 * where they cancel it. The pause itself refuses every change they would make
 * (AccountDeletionService::refuse_paused_writes and Access::can).
 *
 * THE RISK, STATED PLAINLY: this route accepts a real account password, which
 * makes it a brute-force oracle in a way wp-login.php is not (that page
 * inherits whatever protection the site has installed). It is therefore
 * TLS-gated, rate-limited per IP AND per username before any credential is
 * read (failures only — an honest member's typo is cleared on success), capped
 * per IP on TOTAL attempts so even a slow distributed probe is bounded,
 * uniform in its failure message so it cannot enumerate accounts, closed when
 * the owner turns it off or the app itself is off, refused for a member with a
 * second factor (their factor runs on the website), and silent about the
 * password in every log and error path.
 *
 * @package WP_Career_Board
 * @since   1.7.2
 */

declare( strict_types=1 );

namespace WCB\Auth;

use WP_Error;
use WP_User;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The credentials-for-app-password exchange.
 *
 * @since 1.7.2
 */
final class AppCredentials {

	/**
	 * Failed attempts allowed per bucket before lockout.
	 *
	 * @var int
	 */
	private const MAX_FAILURES = 5;

	/**
	 * Failure-count window (and lockout length) in seconds.
	 *
	 * @var int
	 */
	private const FAILURE_WINDOW = 900;

	/**
	 * Failed attempts allowed per IP before lockout, in the same window.
	 *
	 * Higher than the per-login limit because one address can be a whole office or a shared network. A success
	 * never counts, so signing in cannot lock out the people behind the same address.
	 *
	 * @var int
	 */
	private const MAX_IP_FAILURES = 30;

	/**
	 * Error codes that mean "those credentials were wrong".
	 *
	 * Anything else from `wp_authenticate()` means the site rejected the
	 * sign-in for its OWN reason — a second factor, a security plugin — which
	 * is a different answer and gets a different status. Collapsed so the
	 * response cannot answer "does this account exist?".
	 *
	 * @var string[]
	 */
	private const CREDENTIAL_FAILURE_CODES = array(
		'invalid_username',
		'invalid_email',
		'incorrect_password',
		'authentication_failed',
	);

	/**
	 * Stop auth cookies for the rest of a request an application password signed in. Last, so no other
	 * filter turns them back on.
	 */
	public static function no_cookies_for_app_keys(): void {
		add_filter( 'send_auth_cookies', array( self::class, 'block_auth_cookies' ), PHP_INT_MAX );
	}

	/**
	 * The app-key cookie stop. Named, so no temporary `__return_false` someone removes takes it off too.
	 *
	 * @return bool Always false.
	 */
	public static function block_auth_cookies(): bool {
		return false;
	}

	/**
	 * Is the credentials exchange available on this site?
	 *
	 * ON BY DEFAULT since 1.9.1 (owner, 2026-12-29: every Wbcom app signs in the
	 * same way). Two things must hold: the app itself is on (`AppConnect::app_enabled()`,
	 * the same answer `settings/app-config` advertises, so advertised and enforced
	 * state cannot drift), and the owner has not switched App Password Sign-In off.
	 * Only a key that was never saved takes the default; a stored 0 stays off.
	 *
	 * The route still accepts real account passwords, so every guard stays: TLS,
	 * per-IP and per-account lockout, a per-IP ceiling, one uniform failure
	 * message, and members with a second factor sent to the website.
	 *
	 * @since 1.7.2
	 * @since 1.9.1 Defaults to on; closed whenever the app is off.
	 * @return bool
	 */
	public static function is_enabled(): bool {
		$on = AppConnect::app_enabled() && \WCB\Admin\Settings::bool( 'app_password_login' );

		/**
		 * Filter whether members may exchange a WordPress password for an
		 * Application Password.
		 *
		 * @since 1.7.2
		 *
		 * @param bool $on Whether the exchange is available.
		 */
		return (bool) apply_filters( 'wcb_app_password_login_enabled', $on );
	}

	/**
	 * Is password sign-in actually available to a client right now?
	 *
	 * What `settings/app-config` advertises (`password_login`, `auth.password`): the owner's switch, the app
	 * being on, and a secure connection (core issues no Application Passwords without one). The route itself
	 * refuses on the same conditions, so the app never shows a form that can only answer 403.
	 *
	 * @since 1.9.1
	 * @return bool
	 */
	public static function sign_in_offered(): bool {
		return self::is_enabled() && wp_is_application_passwords_available();
	}

	/**
	 * Exchange credentials for an Application Password.
	 *
	 * @since 1.7.2
	 *
	 * @param string $username Username or email.
	 * @param string $password The member's account password.
	 * @param string $app_name Label shown in the member's profile.
	 * @param string $app_id   Stable per-install id; `AppConnect`'s pruner
	 *                         keys reconnect-replacement on it.
	 * @return array|WP_Error { user_login, password, app_id, app_password: { username, password } } or an error.
	 */
	public static function exchange( string $username, string $password, string $app_name, string $app_id ) {
		if ( ! self::is_enabled() ) {
			// Name the real cause: a missing Pro or licence is not the owner's switch.
			$reason = AppConnect::off_reason();
			return new WP_Error(
				'wcb_app_passwords_off',
				match ( $reason ) {
					'pro_inactive'     => __( 'App sign-in needs WP Career Board Pro, which is not active on this site. Ask the site owner.', 'wp-career-board' ),
					'licence_inactive' => __( 'App sign-in needs an active WP Career Board Pro licence on this site. Ask the site owner.', 'wp-career-board' ),
					default            => __( 'This site has turned off app sign-in. Ask the site owner to enable it.', 'wp-career-board' ),
				},
				array(
					'status' => 403,
					'reason' => '' !== $reason ? $reason : 'switched_off',
				)
			);
		}

		// Core refuses to issue Application Passwords without TLS, and so must
		// we: this request carries the real account password. A local dev
		// environment is the documented exception, and it is core's own.
		if ( ! wp_is_application_passwords_available() ) {
			return new WP_Error(
				'wcb_app_passwords_off',
				__( 'This site cannot issue app passwords. It needs a secure (https) connection.', 'wp-career-board' ),
				array( 'status' => 403 )
			);
		}

		// A blank login or password never reaches wp_authenticate(): core would fall through to cookie auth
		// for it. wp-login.php treats a password of '0' as missing too, hence empty().
		if ( empty( $username ) || empty( trim( $password ) ) ) {
			return self::login_failed();
		}

		// The password field takes the account password only, as wp-login.php does. On a REST
		// request core would also accept an application password here, so a leaked, revocable
		// app credential could be exchanged for a fresh one that outlives its revoke.
		add_filter( 'application_password_is_api_request', '__return_false', PHP_INT_MAX );
		// Core's cookie check would answer for a request that carries a valid auth cookie; this route
		// authenticates what was typed and nothing else.
		$cookie_prio = has_filter( 'authenticate', 'wp_authenticate_cookie' );
		if ( false !== $cookie_prio ) {
			remove_filter( 'authenticate', 'wp_authenticate_cookie', $cookie_prio );
		}
		try {
			$user = wp_authenticate( $username, $password );
		} finally {
			remove_filter( 'application_password_is_api_request', '__return_false', PHP_INT_MAX );
			if ( false !== $cookie_prio ) {
				add_filter( 'authenticate', 'wp_authenticate_cookie', $cookie_prio, 3 );
			}
		}

		if ( is_wp_error( $user ) ) {
			return self::translate_auth_error( $user );
		}

		if ( ! $user instanceof WP_User ) {
			return self::login_failed();
		}

		// `wp_authenticate()` does not log anyone in, but a site's own filters
		// may have primed a session. The app is a stateless client; the
		// credential it gets back IS the session.
		wp_clear_auth_cookie();

		// A password is one factor. A member with a second one signs in through core's
		// authorize screen, where their two-factor plugin runs; minting here would walk
		// them past it. Not a failed attempt: the password was right.
		if ( self::requires_interactive( $user ) ) {
			return self::second_factor_error();
		}

		if ( ! wp_is_application_passwords_available_for_user( $user ) ) {
			return new WP_Error(
				'wcb_app_passwords_off',
				__( 'App sign-in is not available for this account.', 'wp-career-board' ),
				array( 'status' => 403 )
			);
		}

		// This door is ours, so the mint replaces the install's older rows:
		// AppConnect::forget_older_installs() acts only on a marked mint.
		AppConnect::note_own_connect( (int) $user->ID, (string) $app_id );
		$created = \WP_Application_Passwords::create_new_application_password(
			$user->ID,
			array(
				'name'   => $app_name,
				'app_id' => $app_id,
			)
		);

		if ( is_wp_error( $created ) ) {
			return new WP_Error(
				'wcb_app_passwords_off',
				__( 'This site could not issue an app password. Ask the site owner to check their settings.', 'wp-career-board' ),
				array( 'status' => 403 )
			);
		}

		/**
		 * Fires after a member exchanges their password for an app credential.
		 *
		 * The credential itself is deliberately NOT passed: a listener that
		 * logged it would undo the reason this class is careful.
		 *
		 * @since 1.7.2
		 *
		 * @param int    $user_id  Member who signed in.
		 * @param string $app_id   Stable per-install id.
		 * @param string $app_name Label stored on the credential.
		 */
		do_action( 'wcb_app_credential_issued', $user->ID, $app_id, $app_name );

		return array(
			'user_login'   => $user->user_login,
			'password'     => $created[0],
			'app_id'       => $app_id,
			// The shape the shared app sign-in screen reads. The keys above stay for apps already installed.
			'app_password' => array(
				'username' => $user->user_login,
				'password' => $created[0],
			),
		);
	}

	/**
	 * Is this bucket (ip:… or user:…) currently locked out?
	 *
	 * @since 1.7.2
	 *
	 * @param string $bucket Bucket key.
	 * @return bool
	 */
	public static function is_locked_out( string $bucket ): bool {
		$data = get_transient( self::failure_key( $bucket ) );

		if ( ! is_array( $data ) ) {
			return false;
		}

		$count = isset( $data['count'] ) ? (int) $data['count'] : 0;
		$start = isset( $data['start'] ) ? (int) $data['start'] : 0;

		$max = str_starts_with( $bucket, 'ip:' ) ? self::max_ip_failures() : self::max_failures();

		return $count >= $max && ( time() - $start ) < self::FAILURE_WINDOW;
	}

	/**
	 * Failed attempts allowed per bucket before lockout.
	 *
	 * Filterable because the right ceiling is a property of the site, not of
	 * this plugin: a board behind SSO with three staff accounts and a public
	 * board with fifty thousand members do not want the same number, and an
	 * owner who has to edit a constant to find out will not tune it at all.
	 *
	 * @since 1.7.2
	 *
	 * @return int
	 */
	private static function max_failures(): int {
		/**
		 * Filter how many failed sign-ins a bucket tolerates before lockout.
		 *
		 * @since 1.7.2
		 *
		 * @param int $max Default 5.
		 */
		return max( 1, (int) apply_filters( 'wcb_app_password_max_failures', self::MAX_FAILURES ) );
	}

	/**
	 * Failed attempts allowed per IP per window.
	 *
	 * See `client_ip()` for why a proxied site collapses every member onto one address.
	 *
	 * @since 1.9.1
	 *
	 * @return int
	 */
	private static function max_ip_failures(): int {
		/**
		 * Filter how many failed sign-ins one IP address tolerates before lockout.
		 *
		 * @since 1.9.1
		 *
		 * @param int $max Default 30.
		 */
		return max( 1, (int) apply_filters( 'wcb_app_password_max_ip_failures', self::MAX_IP_FAILURES ) );
	}

	/**
	 * The client's address, as well as this site can know it.
	 *
	 * `REMOTE_ADDR` is the only value a PHP process can trust, and on a direct
	 * connection it is right. Behind Cloudflare, a load balancer or any reverse
	 * proxy it is the PROXY's address — identical for every visitor — which
	 * turns the per-IP ceiling from a brute-force bound into a site-wide outage:
	 * twenty sign-ins an hour for the entire membership, then everyone is locked
	 * out. That is a worse failure than the one the ceiling prevents.
	 *
	 * Forwarded headers are NOT read by default, because anyone can send one and
	 * a spoofed header makes the limiter trivially bypassable — the opposite
	 * mistake. So the owner names their trusted header, which is the only party
	 * that knows the proxy in front of their own site: Settings > Anti-Spam >
	 * Visitor IP address, or in code:
	 *
	 *     add_filter( 'wcb_client_ip_header', fn() => 'HTTP_CF_CONNECTING_IP' );
	 *
	 * The rightmost address is taken (the hop the site's own proxy appended;
	 * anything left of it is written by the client) and validated, so a
	 * malformed header degrades to REMOTE_ADDR rather than poisoning a bucket
	 * key with attacker-chosen text.
	 *
	 * @since 1.7.2
	 *
	 * @return string
	 */
	public static function client_ip(): string {
		/**
		 * Filter which `$_SERVER` key carries the real client IP, for every
		 * per-IP limit and count in the plugin. Defaults to the owner's choice
		 * in Settings > Advanced > Visitor IP address.
		 *
		 * @since 1.8.0
		 *
		 * @param string $header A `$_SERVER` key, or '' for REMOTE_ADDR only.
		 */
		$header = (string) apply_filters( 'wcb_client_ip_header', \WCB\Admin\Settings::string( 'client_ip_header', '' ) );
		// Kept for sites that set it before 1.8.0; runs after the general filter.
		$header = (string) apply_filters( 'wcb_app_password_client_ip_header', $header );

		if ( '' !== $header && ! empty( $_SERVER[ $header ] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated by rest_is_ip_address below; sanitize_text_field would not make a bad IP good.
			$raw  = (string) wp_unslash( $_SERVER[ $header ] );
			$hops = array_map( 'trim', explode( ',', $raw ) );
			// X-Forwarded-For is "client, proxy1, proxy2": the client writes the
			// left end, so only hops the site's own proxies appended (the right
			// end) can be trusted. Single-value headers have one entry anyway.
			/**
			 * Filter how many proxies the site runs behind, counted from the
			 * server outwards. 1 (the default) reads the right-most hop; 2 reads
			 * the one before it, for a CDN in front of a load balancer.
			 *
			 * @since 1.8.2
			 *
			 * @param int $trusted_hops Proxies that append to the header.
			 */
			$trusted = max( 1, (int) apply_filters( 'wcb_client_ip_trusted_hops', 1 ) );
			$ip      = (string) $hops[ max( 0, count( $hops ) - $trusted ) ];

			if ( '' !== $ip && rest_is_ip_address( $ip ) ) {
				return self::ip_bucket( $ip );
			}
		}

		if ( empty( $_SERVER['REMOTE_ADDR'] ) ) {
			return 'unknown';
		}

		$remote = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );

		return rest_is_ip_address( $remote ) ? self::ip_bucket( $remote ) : 'unknown';
	}

	/**
	 * The unit one visitor is counted as: an IPv4 address, or an IPv6 /64.
	 *
	 * A device owns a whole /64 and can take a new address in it per request, so
	 * counting the full IPv6 address gave it a fresh bucket every time and made
	 * every per-IP limit and the view count meaningless. An IPv4-mapped IPv6
	 * address is the IPv4 one.
	 *
	 * @since 1.8.6
	 *
	 * @param string $ip A valid IP address.
	 * @return string
	 */
	private static function ip_bucket( string $ip ): string {
		$bin = false !== strpos( $ip, ':' ) ? inet_pton( $ip ) : false;
		if ( false === $bin || 16 !== strlen( $bin ) ) {
			return $ip;
		}
		if ( str_starts_with( $bin, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
			return (string) inet_ntop( substr( $bin, 12 ) );
		}
		return (string) inet_ntop( substr( $bin, 0, 8 ) . str_repeat( "\0", 8 ) );
	}

	/**
	 * The visitor IP as stored in the job-view and GDPR logs: a keyed hash.
	 *
	 * A bare sha256 of an IPv4 address can be reversed by trying all 4 billion
	 * values; keying it with the site's own secret makes the stored value
	 * useless without the site. The same IP gives the same value on the same
	 * site, so the one-view-per-visitor-per-day count still works. Never store
	 * the raw IP.
	 *
	 * @since 1.8.5
	 *
	 * @return string 64 hex characters.
	 */
	public static function client_ip_hash(): string {
		return hash_hmac( 'sha256', self::client_ip(), wp_salt( 'auth' ) );
	}

	/**
	 * Count a rejected CREDENTIAL against a bucket.
	 *
	 * Only wrong passwords count — a 2FA hand-off or a
	 * disabled switch are all "your password was fine", and counting those
	 * would lock out members who did nothing wrong.
	 *
	 * @since 1.7.2
	 *
	 * @param string $bucket Bucket key.
	 * @return void
	 */
	public static function record_failure( string $bucket ): void {
		$key  = self::failure_key( $bucket );
		$data = get_transient( $key );

		$start = is_array( $data ) && isset( $data['start'] ) ? (int) $data['start'] : 0;

		if ( ! is_array( $data ) || ( time() - $start ) >= self::FAILURE_WINDOW ) {
			$data = array(
				'count' => 0,
				'start' => time(),
			);
		}

		$data['count'] = ( isset( $data['count'] ) ? (int) $data['count'] : 0 ) + 1;

		// ponytail: read-modify-write on a transient: concurrent bursts pass without a persistent object cache; upgrade is an atomic counter.
		set_transient( $key, $data, self::FAILURE_WINDOW );
	}

	/**
	 * An honest member who mistyped twice should not carry those failures.
	 *
	 * @since 1.7.2
	 *
	 * @param string $bucket Bucket key.
	 * @return void
	 */
	public static function clear_failures( string $bucket ): void {
		delete_transient( self::failure_key( $bucket ) );
	}

	/**
	 * Transient key for a bucket's failure counter.
	 *
	 * @since 1.7.2
	 *
	 * @param string $bucket Bucket key.
	 * @return string
	 */
	private static function failure_key( string $bucket ): string {
		return 'wcb_apw_fail_' . md5( wp_salt() . $bucket );
	}

	/**
	 * Decide what a failed `wp_authenticate()` actually means.
	 *
	 * A wrong password and "this site wants a second factor" are different
	 * answers and must not collapse into one: reporting a 2FA block as a bad
	 * password sends the member round a failing loop; reporting it as success
	 * walks them past a factor the owner configured. Known credential codes
	 * become a uniform 401; everything else becomes a 409 telling the app to
	 * hand off to the interactive flow, which CAN complete a second step.
	 *
	 * @since 1.7.2
	 *
	 * @param WP_Error $error The error `wp_authenticate()` returned.
	 * @return WP_Error
	 */
	private static function translate_auth_error( WP_Error $error ): WP_Error {
		foreach ( $error->get_error_codes() as $code ) {
			if ( in_array( $code, self::CREDENTIAL_FAILURE_CODES, true ) ) {
				// Uniform on purpose: `invalid_username` vs
				// `incorrect_password` is exactly the oracle that answers
				// "does this account exist?".
				return self::login_failed();
			}
		}

		// Only reached with the right password (EmailVerification::block_unverified),
		// so it tells a stranger nothing. No link in the text: an app shows it as is
		// and offers POST /auth/verify-email/resend.
		if ( in_array( 'wcb_email_unverified', $error->get_error_codes(), true ) ) {
			return new WP_Error(
				'wcb_email_unverified',
				__( 'Please confirm your email address first. We sent you a link when you signed up.', 'wp-career-board' ),
				array( 'status' => 403 )
			);
		}

		return self::second_factor_error();
	}

	/**
	 * The one answer for a wrong login or password: telling them apart says whether an account exists.
	 *
	 * @since 1.9.1
	 *
	 * @return WP_Error
	 */
	public static function login_failed(): WP_Error {
		return new WP_Error(
			'wcb_login_failed',
			__( 'The username or password you entered is incorrect.', 'wp-career-board' ),
			array( 'status' => 401 )
		);
	}

	/**
	 * The answer that sends a member to the website for their second step.
	 *
	 * @since 1.9.1
	 *
	 * @return WP_Error
	 */
	private static function second_factor_error(): WP_Error {
		return new WP_Error(
			'wcb_second_factor',
			__( 'This site needs another step to sign you in. Use the WordPress approval screen instead.', 'wp-career-board' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * May the password form serve this member, given who owns sign-in on the site?
	 *
	 * Our own bridge: yes. BuddyNext: only when it CONFIRMS this member has no second
	 * factor. Any other owner, or BuddyNext without its 2FA service, fails closed.
	 *
	 * @since 1.9.1
	 *
	 * @return bool
	 */
	private static function owner_allows_password(): bool {
		$owner = (string) ( AppConnect::bridge_info()['owner'] ?? '' );

		return 'wp-career-board' === $owner
			|| ( 'buddynext' === $owner && self::buddynext_two_factor_known() );
	}

	/**
	 * Can BuddyNext's second factor be asked on this site?
	 *
	 * @since 1.9.1
	 *
	 * @return bool
	 */
	private static function buddynext_two_factor_known(): bool {
		return is_callable( array( '\\BuddyNext\\Auth\\TwoFactorService', 'is_enabled' ) )
			&& is_callable( array( '\\BuddyNext\\Auth\\TwoFactorService', 'is_required_for' ) );
	}

	/**
	 * Does a second-factor plugin on this site want a step after the password for this member?
	 *
	 * Asked of every member, whoever owns the bridge: each plugin's second step runs after the password check, so
	 * wp_authenticate() succeeds for them. Every plugin is asked through callables inside try/catch, and a plugin
	 * that throws counts as yes. For any plugin not listed here, use `wcb_app_password_requires_interactive`
	 * or turn the app's password sign-in off.
	 *
	 * @param WP_User $user The member who passed the password check.
	 * @return bool
	 */
	private static function has_second_factor( \WP_User $user ): bool {
		$id   = (int) $user->ID;
		$asks = array(
			static function () use ( $id, $user ): bool {
				if ( ! class_exists( '\\BuddyNext\\Auth\\TwoFactorService' ) ) {
					return false;
				}
				if ( ! is_callable( array( '\\BuddyNext\\Auth\\TwoFactorService', 'is_enabled' ) ) || ! is_callable( array( '\\BuddyNext\\Auth\\TwoFactorService', 'is_required_for' ) ) ) {
					return true;
				}
				return (bool) call_user_func( array( '\\BuddyNext\\Auth\\TwoFactorService', 'is_enabled' ), $id ) || (bool) call_user_func( array( '\\BuddyNext\\Auth\\TwoFactorService', 'is_required_for' ), $user );
			},
			// A plugin whose class is here but whose expected method is not callable is a version we cannot ask: count it as yes.
			static function () use ( $id ): bool {
				if ( ! class_exists( 'Two_Factor_Core' ) ) {
					return false;
				}
				return ! is_callable( array( 'Two_Factor_Core', 'is_user_using_two_factor' ) ) || (bool) call_user_func( array( 'Two_Factor_Core', 'is_user_using_two_factor' ), $id );
			},
			static function () use ( $user ): bool {
				if ( ! class_exists( '\\WordfenceLS\\Controller_Users' ) ) {
					return false;
				}
				if ( ! is_callable( array( '\\WordfenceLS\\Controller_Users', 'shared' ) ) ) {
					return true;
				}
				$wf = call_user_func( array( '\\WordfenceLS\\Controller_Users', 'shared' ) );
				if ( ! is_callable( array( $wf, 'has_2fa_active' ) ) || ! is_callable( array( $wf, 'requires_2fa' ) ) ) {
					return true;
				}
				return (bool) $wf->has_2fa_active( $user ) || (bool) $wf->requires_2fa( $user );
			},
			static function () use ( $id ): bool {
				if ( ! class_exists( '\\WP2FA\\Admin\\Helpers\\User_Helper' ) ) {
					return false;
				}
				if ( ! is_callable( array( '\\WP2FA\\Admin\\Helpers\\User_Helper', 'is_user_using_two_factor' ) ) || ! is_callable( array( '\\WP2FA\\Admin\\Helpers\\User_Helper', 'is_enforced' ) ) ) {
					return true;
				}
				return (bool) call_user_func( array( '\\WP2FA\\Admin\\Helpers\\User_Helper', 'is_user_using_two_factor' ), $id )
					|| (bool) call_user_func( array( '\\WP2FA\\Admin\\Helpers\\User_Helper', 'is_enforced' ), $id, true );
			},
			static function () use ( $id ): bool {
				if ( ! class_exists( 'ITSEC_Two_Factor' ) || ! is_callable( array( 'ITSEC_Two_Factor', 'get_instance' ) ) ) {
					return false;
				}
				$solid = call_user_func( array( 'ITSEC_Two_Factor', 'get_instance' ) );
				return ( is_callable( array( $solid, 'is_user_using_two_factor' ) ) && (bool) $solid->is_user_using_two_factor( $id ) )
					|| ( is_callable( array( $solid, 'user_requires_two_factor' ) ) && (bool) $solid->user_requires_two_factor( $id ) );
			},
			static function () use ( $id ): bool {
				$simba = $GLOBALS['simba_two_factor_authentication'] ?? null;
				return is_object( $simba ) && is_callable( array( $simba, 'is_activated_for_user' ) ) && (bool) $simba->is_activated_for_user( $id )
					&& ( ( is_callable( array( $simba, 'is_activated_by_user' ) ) && (bool) $simba->is_activated_by_user( $id ) )
						|| ( is_callable( array( $simba, 'is_required_for_user' ) ) && (bool) $simba->is_required_for_user( $id ) ) );
			},
			static function () use ( $user ): bool {
				// Looked up by name: Shield is optional and its function is not known to static analysis.
				$getter = 'shield_security_get_plugin';
				if ( ! function_exists( $getter ) ) {
					return false;
				}
				// @phpstan-ignore-next-line -- Shield is optional; its function and component tree are not typed for us.
				$shield = $getter();
				return (bool) $shield->getController()->comps->mfa->isSubjectToLoginIntent( $user );
			},
			// miniOrange and Loginizer are site-wide: their step applies to every member.
			static fn(): bool => defined( 'MO2F_VERSION' ) && ( 1 === (int) get_site_option( 'mo2f_activate_plugin', 1 ) || 1 === (int) get_site_option( 'mo2f_allow_user_optin' ) ),
			static function (): bool {
				if ( ! defined( 'LOGINIZER_VERSION' ) ) {
					return false;
				}
				$conf = (array) get_option( 'loginizer_2fa', array() );
				foreach ( array( '2fa_app', '2fa_email', '2fa_email_force', '2fa_passkey', 'question' ) as $key ) {
					if ( ! empty( $conf[ $key ] ) ) {
						return true;
					}
				}
				return false;
			},
		);

		foreach ( $asks as $ask ) {
			try {
				if ( $ask() ) {
					return true;
				}
			} catch ( \Throwable $e ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Does this member have a second factor that only the website can complete?
	 *
	 * BuddyNext's is asked whoever owns the bridge; the owner rule only fails closed.
	 *
	 * BuddyNext, Two Factor, Wordfence Login Security and WP 2FA run their second
	 * step AFTER the password check, so `wp_authenticate()` succeeds for those
	 * members. Administrators and editors always sign in on the website.
	 *
	 * @since 1.9.1
	 *
	 * @param WP_User $user The member who passed the password check.
	 * @return bool
	 */
	private static function requires_interactive( WP_User $user ): bool {
		// Fails closed: staff accounts always sign in on the website, and so does every member of a
		// site where another plugin owns sign-in and we cannot ask whether it has a second factor.
		$needs = user_can( $user, 'manage_options' ) || user_can( $user, 'edit_others_posts' )
			|| ! self::owner_allows_password()
			|| self::has_second_factor( $user );

		/**
		 * Filter whether a member must sign in through the website instead of the
		 * app's password form, e.g. because another plugin gives them a second factor.
		 *
		 * @since 1.9.1
		 *
		 * @param bool    $needs Whether the member has a second factor.
		 * @param WP_User $user  The member.
		 */
		return (bool) apply_filters( 'wcb_app_password_requires_interactive', $needs, $user );
	}
}
