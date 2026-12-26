<?php
/**
 * The Wbcom Collection offer: one card on the Integrations page, one sale line beside the Pro button.
 *
 * @package WP_Career_Board
 */

declare( strict_types=1 );

namespace WCB\Integrations\Companions;

use WCB\Core\Time;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the offer. Never both on one screen: one page sells Pro, the other the Collection.
 */
final class CollectionOffer {

	/** When the sale ends: 12 January 2027, 23:59:59 India time. */
	private const SALE_ENDS = '2027-01-12T18:29:59Z';

	private const SALE_CODE = 'XMASSALE';

	/** Product logos shown on the card, from the plugin's companion logo folder. */
	private const LOGOS = array( 'buddynext', 'wpmediaverse', 'jetonomy', 'wb-gamification', 'learnomy', 'eventonomy', 'wb-listora', 'wp-career-board' );

	/** The paid plugins in the Collection: folder of the free plugin => name of its Pro edition. */
	private const PRO = array(
		'buddynext'       => 'BuddyNext Pro',
		'wpmediaverse'    => 'MediaVerse Pro',
		'jetonomy'        => 'Jetonomy Pro',
		'learnomy'        => 'Learnomy Pro',
		'eventonomy'      => 'Eventonomy Pro',
		'wb-listora'      => 'Listora Pro',
		'wp-career-board' => 'WP Career Board Pro',
	);

	/**
	 * Whether the sale is running.
	 *
	 * @param int|null $now Unix time, defaults to now.
	 * @return bool
	 */
	public static function on_sale( ?int $now = null ): bool {
		return ( $now ?? time() ) <= (int) strtotime( self::SALE_ENDS );
	}

	/**
	 * The Collection page, tagged with where the click came from.
	 *
	 * @param int|null $now Unix time, defaults to now.
	 * @return string
	 */
	public static function url( ?int $now = null ): string {
		return add_query_arg(
			array(
				'utm_source'   => 'wp-career-board',
				'utm_medium'   => 'integrations',
				'utm_campaign' => self::on_sale( $now ) ? 'xmas-2026' : 'collection',
			),
			'https://wbcomdesigns.com/downloads/wbcom-collection/'
		);
	}

	/**
	 * The Collection card, worded for what this site already has. The sale line and code show only
	 * while the sale runs, and a site with every Pro plugin sees no card.
	 *
	 * @param int|null      $now   Unix time, defaults to now.
	 * @param string[]|null $owned Keys of self::PRO present here, defaults to the plugins folder.
	 * @return void
	 */
	public static function render_card( ?int $now = null, ?array $owned = null ): void {
		$owned ??= self::owned();
		$has     = array_intersect_key( self::PRO, array_flip( $owned ) );
		if ( count( $has ) === count( self::PRO ) ) {
			return;
		}
		?>
		<section class="wcb-offer" aria-labelledby="wcb-offer-title">
			<div class="wcb-offer__body">
				<?php if ( self::on_sale( $now ) ) : ?>
					<p class="wcb-offer__sale"><?php esc_html_e( 'Limited time: 25% off', 'wp-career-board' ); ?></p>
				<?php endif; ?>
				<h2 class="wcb-offer__title" id="wcb-offer-title"><?php esc_html_e( 'The whole Wbcom Collection. One lifetime license.', 'wp-career-board' ); ?></h2>
				<p class="wcb-offer__desc">
					<?php
					if ( $has ) {
						/* translators: %s: list of product names, e.g. BuddyNext Pro and Jetonomy Pro. */
						echo esc_html( sprintf( __( 'You already have %s. The Collection adds every other Pro plugin and our community themes. Pay once.', 'wp-career-board' ), wp_sprintf( '%l', $has ) ) );
					} else {
						esc_html_e( 'BuddyNext Pro, forums, media, courses, events, listings, jobs and our community themes. Pay once.', 'wp-career-board' );
					}
					?>
				</p>
				<div class="wcb-offer__logos" aria-hidden="true">
					<?php foreach ( $has ? array_keys( array_diff_key( self::PRO, $has ) ) : self::LOGOS as $logo ) : ?>
						<img src="<?php echo esc_url( WCB_URL . 'integrations/companions/logos/' . $logo . '.svg' ); ?>" alt="" width="30" height="30" />
					<?php endforeach; ?>
				</div>
			</div>
			<div class="wcb-offer__action">
				<a class="wcb-offer__button" href="<?php echo esc_url( self::url( $now ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'See the Wbcom Collection', 'wp-career-board' ); ?></a>
				<?php if ( self::on_sale( $now ) ) : ?>
					<p class="wcb-offer__code"><?php esc_html_e( 'Code', 'wp-career-board' ); ?> <code><?php echo esc_html( self::SALE_CODE ); ?></code></p>
				<?php endif; ?>
			</div>
		</section>
		<?php
	}

	/**
	 * The sale line where the offer is Pro itself. Nothing outside the sale.
	 *
	 * @param int|null $now Unix time, defaults to now.
	 * @return void
	 */
	public static function render_pro_sale_line( ?int $now = null ): void {
		if ( ! self::on_sale( $now ) ) {
			return;
		}
		?>
		<p class="wcb-offer wcb-offer--line">
			<?php
			printf(
				/* translators: %s: coupon code. */
				esc_html__( 'Limited time: 25%% off Pro with code %s', 'wp-career-board' ),
				'<code>' . esc_html( self::SALE_CODE ) . '</code>'
			);
			?>
		</p>
		<?php
	}

	/**
	 * Where to switch Pro on when it is installed but off, or '' when there is nothing to switch on.
	 *
	 * @return string
	 */
	public static function activate_pro_url(): string {
		$file = 'wp-career-board-pro/wp-career-board-pro.php';
		if ( ! file_exists( WP_PLUGIN_DIR . '/' . $file ) || ! current_user_can( 'activate_plugin', $file ) ) {
			return '';
		}
		return wp_nonce_url( admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( $file ) ), 'activate-plugin_' . $file );
	}

	/**
	 * The Pro plugins present on this site, switched on or not.
	 *
	 * @return string[]
	 */
	private static function owned(): array {
		return array_values(
			array_filter(
				array_keys( self::PRO ),
				static fn( string $slug ): bool => file_exists( WP_PLUGIN_DIR . "/{$slug}-pro/{$slug}-pro.php" )
			)
		);
	}
}
