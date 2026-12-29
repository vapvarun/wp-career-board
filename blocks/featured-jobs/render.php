<?php
/**
 * Block render: wp-career-board/featured-jobs — static server-rendered featured job grid.
 *
 * WordPress injects:
 *   $attributes  (array)    Block attributes defined in block.json.
 *   $content     (string)   Inner block content (empty for this block).
 *   $block       (WP_Block) Block instance object.
 *
 * No Interactivity API — content is fully static.
 *
 * @package WP_Career_Board
 * @since   1.0.0
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

$wcb_per_page     = (int) ( $attributes['perPage'] ?? 3 );
$wcb_title        = trim( (string) ( $attributes['title'] ?? __( 'Featured Jobs', 'wp-career-board' ) ) ); // Cleared by the owner = no heading.
$wcb_show_all     = (bool) ( $attributes['showViewAll'] ?? true );
$wcb_view_all_url = trim( (string) ( $attributes['viewAllUrl'] ?? '' ) );

if ( ! $wcb_view_all_url ) {
	$wcb_archive_page_id = \WCB\Admin\Pages::get_id( 'jobs_archive_page' );
	$wcb_view_all_url    = $wcb_archive_page_id > 0
		? (string) get_permalink( $wcb_archive_page_id )
		: '';
}

$wcb_featured_posts = get_posts(
	\WCB\Core\Blocks::exclude(
		array(
			'post_type'   => 'wcb_job',
			'post_status' => 'publish',
			'numberposts' => $wcb_per_page,
			'meta_key'    => '_wcb_featured', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'  => '1',            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		),
		get_current_user_id()
	)
);

if ( empty( $wcb_featured_posts ) ) {
	if ( current_user_can( 'edit_posts' ) ) { // phpcs:ignore -- admin-UI empty-state hint, not a security gate; no Abilities API equivalent for "can edit posts in general".
		?>
		<div <?php echo get_block_wrapper_attributes( array( 'class' => 'wcb-featured-jobs' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
			<div class="wcb-empty-state wcb-empty-state--plain">
				<span class="wcb-empty-state__icon" aria-hidden="true"><?php echo \WCB\Core\Icon::svg( 'inbox' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped inside helper. ?></span>
				<p class="wcb-empty-state__body"><?php esc_html_e( 'No featured jobs to display. Mark jobs as featured in the editor.', 'wp-career-board' ); ?></p>
			</div>
		</div>
		<?php
	}
	return;
}
?>
<div <?php echo get_block_wrapper_attributes( array( 'class' => 'wcb-featured-jobs' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
	<?php if ( '' !== $wcb_title ) : ?>
		<h2 class="wcb-featured-title"><?php echo esc_html( $wcb_title ); ?></h2>
	<?php endif; ?>

	<div class="wcb-featured-grid">
		<?php \WCB\Core\CompanyMetaShape::prime_for_jobs( $wcb_featured_posts ); ?>
		<?php foreach ( $wcb_featured_posts as $wcb_post ) : ?>
			<?php
			$wcb_feat_company = \WCB\Core\Text::title( \WCB\Core\CompanyMetaShape::name_for_job( $wcb_post ) );
			$wcb_feat_logo    = \WCB\Core\CompanyMetaShape::logo_url( \WCB\Core\CompanyMetaShape::for_job( $wcb_post ) );
			$wcb_feat_type    = implode( wp_get_list_item_separator(), \WCB\Core\Taxonomy::names( get_the_terms( $wcb_post->ID, 'wcb_job_type' ) ) );
			$wcb_feat_cur     = (string) get_post_meta( $wcb_post->ID, '_wcb_salary_currency', true );
			$wcb_feat_salary  = \WCB\Core\SalaryFormat::format(
				(string) get_post_meta( $wcb_post->ID, '_wcb_salary_min', true ),
				(string) get_post_meta( $wcb_post->ID, '_wcb_salary_max', true ),
				'' !== $wcb_feat_cur ? $wcb_feat_cur : \WCB\Modules\Jobs\JobsMeta::default_currency(),
				(string) get_post_meta( $wcb_post->ID, '_wcb_salary_type', true )
			);
			?>
			<article class="wcb-featured-card">
				<div class="wcb-avatar<?php echo $wcb_feat_logo ? ' wcb-avatar--logo' : ''; ?>" aria-hidden="true">
					<?php if ( $wcb_feat_logo ) : ?>
						<img src="<?php echo esc_url( $wcb_feat_logo ); ?>" alt="" loading="lazy" decoding="async" />
					<?php else : ?>
						<span><?php echo esc_html( \WCB\Core\CompanyMetaShape::initials( $wcb_feat_company, $wcb_post->post_title ) ); ?></span>
					<?php endif; ?>
				</div>
				<h3 class="wcb-featured-card-title">
					<a href="<?php echo esc_url( get_permalink( $wcb_post->ID ) ); ?>">
						<?php echo esc_html( $wcb_post->post_title ); ?>
					</a>
				</h3>

				<?php if ( $wcb_feat_company ) : ?>
					<p class="wcb-featured-company"><?php echo esc_html( $wcb_feat_company ); ?></p>
				<?php endif; ?>

				<?php
				$wcb_feat_loc_terms = \WCB\Core\Locations::place_names( get_the_terms( $wcb_post->ID, 'wcb_location' ) );
				/*
				 * The separator between list items is user-facing punctuation, not
				 * markup: ja/zh want the ideographic comma, ar wants the Arabic
				 * comma, and several locales drop the trailing space. Reuse WP core's
				 * locale-aware separator (wp_get_list_item_separator(), WP 6.0+) so it
				 * resolves against core's own catalog instead of an untranslated
				 * plugin-domain key.
				 */
				$wcb_feat_location = implode( wp_get_list_item_separator(), $wcb_feat_loc_terms );
				if ( $wcb_feat_location ) :
					?>
					<p class="wcb-featured-location"><?php echo esc_html( $wcb_feat_location ); ?></p>
				<?php endif; ?>

				<?php if ( $wcb_feat_type || $wcb_feat_salary ) : ?>
					<p class="wcb-featured-facts">
						<?php if ( $wcb_feat_type ) : ?>
							<span class="wcb-badge wcb-badge--type"><?php echo esc_html( $wcb_feat_type ); ?></span>
						<?php endif; ?>
						<?php if ( $wcb_feat_salary ) : ?>
							<span class="wcb-featured-salary"><?php echo esc_html( $wcb_feat_salary ); ?></span>
						<?php endif; ?>
					</p>
				<?php endif; ?>

				<a class="wcb-featured-link" href="<?php echo esc_url( get_permalink( $wcb_post->ID ) ); ?>">
					<?php esc_html_e( 'View job', 'wp-career-board' ); ?>
				</a>
			</article>
		<?php endforeach; ?>
	</div>

	<?php if ( $wcb_show_all && $wcb_view_all_url ) : ?>
		<a class="wcb-widget-view-all" href="<?php echo esc_url( $wcb_view_all_url ); ?>">
			<?php esc_html_e( 'View all jobs', 'wp-career-board' ); ?>
			<span class="wcb-widget-view-all-arrow" aria-hidden="true"><?php echo is_rtl() ? '&larr;' : '&rarr;'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static HTML entity, direction-aware. ?></span>
		</a>
	<?php endif; ?>
</div>
