<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- hyphenated admin class name follows project autoloader convention.
/**
 * Admin Jobs list — full WP_List_Table with search, status tabs, pagination,
 * sortable columns, row actions, and bulk approve/trash.
 *
 * @package WP_Career_Board
 * @since   1.0.0
 */

declare( strict_types=1 );

namespace WCB\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * WP_List_Table subclass for wcb_job posts.
 *
 * Registered as the `wcb-jobs` submenu callback via render().
 *
 * @since 1.0.0
 */
class AdminJobs extends \WP_List_Table {

	use SearchBox;

	use ListEmptyState;

	/**
	 * Application counts for the jobs on this page, keyed by job ID.
	 *
	 * @since 1.8.4
	 * @var array<int,int>
	 */
	private array $application_counts = array();

	/**
	 * Constructor — configure singular/plural labels.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => __( 'job', 'wp-career-board' ),
				'plural'   => __( 'jobs', 'wp-career-board' ),
				'ajax'     => false,
			)
		);
	}

	// -------------------------------------------------------------------------
	// Page entrypoint
	// -------------------------------------------------------------------------

	/**
	 * Called by the admin menu callback — processes bulk actions, prepares
	 * items, then renders the full page.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function render(): void {
		$this->prepare_items();
		?>
		<div class="wrap wcb-admin wcb-jobs-list">
			<h1 class="screen-reader-text"><?php esc_html_e( 'Jobs', 'wp-career-board' ); ?></h1>
			<div class="wcb-page-header">
				<div class="wcb-page-header__left">
					<h2 class="wcb-page-header__title">
						<i data-lucide="briefcase"></i>
						<?php esc_html_e( 'Jobs', 'wp-career-board' ); ?>
					</h2>
					<p class="wcb-page-header__desc"><?php esc_html_e( 'Manage job listings, approve pending submissions, and track active postings.', 'wp-career-board' ); ?></p>
				</div>
				<div class="wcb-page-header__actions">
					<?php if ( \WCB\Core\Access::can( 'wcb/post-jobs' ) ) : ?>
						<a href="<?php echo esc_url( admin_url( 'post-new.php?post_type=wcb_job' ) ); ?>" class="wcb-btn wcb-btn--primary">
							<i data-lucide="plus" class="wcb-icon--sm"></i>
							<?php esc_html_e( 'Add New', 'wp-career-board' ); ?>
						</a>
					<?php endif; ?>
				</div>
			</div>

			<?php $this->late_notice(); ?>
			<?php $this->trash_notice( 'wcb-jobs', 'job', 'bulk-jobs' ); ?>
			<?php if ( $this->other_company_view() ) : ?>
				<div class="notice wcb-notice notice-info">
					<p><?php esc_html_e( 'The employer of these jobs does not run the company named on them, often because the job was handed over before version 1.9.0. Whoever runs that company can still edit the job and read its applicants. If that is wrong, open the job and choose the right company. No job is moved automatically.', 'wp-career-board' ); ?></p>
				</div>
			<?php endif; ?>
			<?php $this->views(); ?>

			<?php if ( $this->author_filter() > 0 ) : ?>
				<p class="wcb-list-filters">
					<?php
					$this->filter_chip(
						/* translators: %s: employer display name */
						sprintf( __( 'Employer: %s', 'wp-career-board' ), (string) get_the_author_meta( 'display_name', $this->author_filter() ) ),
						array( 'author' ),
						__( 'Show all employers', 'wp-career-board' )
					);
					?>
				</p>
			<?php endif; ?>

			<form method="get">
				<?php $this->hidden_inputs( 'wcb-jobs', $this->view_args() ); ?>
				<?php $this->render_tax_filters(); ?>
				<?php $this->render_search_box( 'wcb-job', __( 'Search jobs', 'wp-career-board' ), __( 'Job title or company…', 'wp-career-board' ) ); ?>
				<?php $this->display(); ?>
			</form>
		</div>
		<?php
	}

	// -------------------------------------------------------------------------
	// Column definitions
	// -------------------------------------------------------------------------

	/**
	 * Define all visible columns.
	 *
	 * @since 1.0.0
	 * @return array<string,string>
	 */
	public function get_columns(): array {
		return array(
			'cb'           => sprintf( '<input type="checkbox" aria-label="%s" />', esc_attr__( 'Select all jobs', 'wp-career-board' ) ),
			'title'        => __( 'Title', 'wp-career-board' ),
			'status'       => __( 'Status', 'wp-career-board' ),
			'flags'        => __( 'Flags', 'wp-career-board' ),
			'company'      => __( 'Company', 'wp-career-board' ),
			'applications' => __( 'Applications', 'wp-career-board' ),
			'author'       => __( 'Author', 'wp-career-board' ),
			'date'         => __( 'Date', 'wp-career-board' ),
		);
	}

	/**
	 * Define sortable columns.
	 *
	 * @since 1.0.0
	 * @return array<string,array<int,mixed>>
	 */
	protected function get_sortable_columns(): array {
		return array(
			'title' => array( 'title', false ),
			'date'  => array( 'date', true ),
		);
	}

	/**
	 * Return available bulk actions.
	 *
	 * @since 1.0.0
	 * @return array<string,string>
	 */
	protected function get_bulk_actions(): array {
		// The Trash view offers what a trashed job can become, like core's lists.
		if ( $this->is_trash_view() ) {
			return \WCB\Core\Access::can( 'wcb/manage-settings' )
				? array(
					'untrash' => __( 'Restore', 'wp-career-board' ),
					'delete'  => __( 'Delete Permanently', 'wp-career-board' ),
				)
				: array();
		}

		$actions = array(
			'approve' => __( 'Approve', 'wp-career-board' ),
		);
		// Moderators can clear report flags — same approve/reject contract.
		if ( \WCB\Core\Access::can( 'wcb/moderate-jobs' ) ) {
			$actions['resolve_flag'] = __( 'Dismiss flags', 'wp-career-board' );
		}
		// Trash is destructive and only admins should reach it. Board
		// Moderators see Approve only — their contract is approve/reject,
		// not deletion.
		if ( \WCB\Core\Access::can( 'wcb/manage-settings' ) ) {
			$actions['trash'] = __( 'Move to Trash', 'wp-career-board' );
		}
		return $actions;
	}

	// -------------------------------------------------------------------------
	// Data preparation
	// -------------------------------------------------------------------------

	/**
	 * Query jobs and configure pagination.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function prepare_items(): void {
		$per_page     = 20;
		$current_page = $this->get_pagenum();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status_filter = isset( $_GET['post_status'] ) ? sanitize_text_field( wp_unslash( $_GET['post_status'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$orderby = isset( $_GET['orderby'] ) ? sanitize_text_field( wp_unslash( $_GET['orderby'] ) ) : 'date';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$order = isset( $_GET['order'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_GET['order'] ) ) ) : 'DESC';
		$order = in_array( $order, array( 'ASC', 'DESC' ), true ) ? $order : 'DESC';

		// Jobs go through moderation, so 'pending' is a valid status here.
		// Companies (class-admin-companies.php) don't moderate, so their list omits 'pending' by design.
		// wcb_expired (cron-expired) and wcb_closed (employer-closed) are
		// surfaced here so admins can audit and republish past-deadline listings
		// without forcing the employer to close-then-reopen.
		$every            = \WCB\Api\Endpoints\EmployersEndpoint::owner_visible_statuses( true );
		$allowed_statuses = array_merge( $every, array( 'trash' ) );
		$post_status      = in_array( $status_filter, $allowed_statuses, true )
			? $status_filter
			: $every;

		$query_args = array(
			'post_type'      => 'wcb_job',
			'post_status'    => $post_status,
			'posts_per_page' => $per_page,
			'paged'          => $current_page,
			'orderby'        => $orderby,
			'order'          => $order,
		);

		if ( $search ) {
			$query_args['s'] = $search;
		}
		if ( $this->author_filter() > 0 ) {
			$query_args['author'] = $this->author_filter();
		}
		$tax_query = array();
		foreach ( $this->tax_filters() as $taxonomy => $slug ) {
			$tax_query[] = array(
				'taxonomy' => $taxonomy,
				'field'    => 'slug',
				'terms'    => $slug,
			);
		}
		if ( $tax_query ) {
			$query_args['tax_query'] = $tax_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- indexed term_relationships join, paged.
		}

		// "Flagged" view — jobs with open report flags, regardless of status.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['wcb_flag'] ) && 'open' === sanitize_key( wp_unslash( $_GET['wcb_flag'] ) ) ) {
			$query_args['post_status'] = $allowed_statuses;
			$query_args['meta_key']    = '_wcb_flag_status'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			$query_args['meta_value']  = 'open'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		} elseif ( $this->awaiting_view() ) {
			// "Awaiting payment" view — approved, waiting for the employer's credits.
			$query_args['post_status'] = 'pending';
			$query_args['meta_key']    = \WCB\Modules\Jobs\JobPayment::AWAITING; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			$query_args['meta_value']  = '1'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		} elseif ( $this->other_company_view() ) {
			$query_args['wcb_other_company'] = true;
			$query_args['cache_results']     = false; // Core's result cache does not notice a company linked to an account.
		}

		add_filter( 'posts_where', array( self::class, 'other_company_where' ), 10, 2 );
		$query       = new \WP_Query( $query_args );
		$this->items = $query->posts;

		$this->application_counts = self::application_counts( wp_list_pluck( $this->items, 'ID' ) );

		$this->set_pagination_args(
			array(
				'total_items' => $query->found_posts,
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $query->found_posts / $per_page ),
			)
		);

		$this->_column_headers = array(
			$this->get_columns(),
			array(), // Hidden columns.
			$this->get_sortable_columns(),
			'title', // Primary column.
		);
	}

	// -------------------------------------------------------------------------
	// Status tabs
	// -------------------------------------------------------------------------

	/**
	 * Build the status-filter view links shown above the table.
	 *
	 * @since 1.0.0
	 * @return array<string,string>
	 */
	protected function get_views(): array {
		$author = $this->author_filter();
		$counts = $author > 0 ? $this->author_counts( $author ) : wp_count_posts( 'wcb_job' );
		$every  = \WCB\Api\Endpoints\EmployersEndpoint::owner_visible_statuses( true );
		$all    = array_sum( array_intersect_key( (array) $counts, array_flip( $every ) ) );
		// Views keep the employer filter (Career Board > Employers links here).
		$base_url = $author > 0 ? add_query_arg( 'author', $author, admin_url( 'admin.php?page=wcb-jobs' ) ) : admin_url( 'admin.php?page=wcb-jobs' );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$current = isset( $_GET['post_status'] ) ? sanitize_text_field( wp_unslash( $_GET['post_status'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$flag_active = isset( $_GET['wcb_flag'] ) && 'open' === sanitize_key( wp_unslash( $_GET['wcb_flag'] ) );

		$views = array();

		$awaiting_active = $this->awaiting_view();
		$other_active    = $this->other_company_view();

		$views['all'] = sprintf(
			'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
			esc_url( $base_url ),
			'' === $current && ! $flag_active && ! $awaiting_active && ! $other_active ? ' class="current"' : '',
			esc_html__( 'All', 'wp-career-board' ),
			$all
		);

		$statuses = array(
			'publish'     => __( 'Published', 'wp-career-board' ),
			'future'      => __( 'Scheduled', 'wp-career-board' ),
			'pending'     => __( 'Pending Review', 'wp-career-board' ),
			'draft'       => __( 'Draft', 'wp-career-board' ),
			'wcb_expired' => __( 'Expired', 'wp-career-board' ),
			'wcb_closed'  => __( 'Closed', 'wp-career-board' ),
			'trash'       => __( 'Trash', 'wp-career-board' ),
		);

		foreach ( $statuses as $slug => $label ) {
			$count = isset( $counts->$slug ) ? (int) $counts->$slug : 0;
			if ( 0 === $count && $current !== $slug ) {
				continue;
			}
			$views[ $slug ] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
				esc_url( add_query_arg( 'post_status', $slug, $base_url ) ),
				$current === $slug ? ' class="current"' : '',
				esc_html( $label ),
				$count
			);
		}

		// "Flagged" view — count jobs with an open report flag. Shown only when
		// there are flagged jobs or the filter is already active.
		$flagged_query = new \WP_Query(
			array(
				'post_type'      => 'wcb_job',
				'post_status'    => $every,
				'meta_key'       => '_wcb_flag_status', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => 'open', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'author'         => $author,
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);
		$flagged_count = (int) $flagged_query->found_posts;
		if ( $flagged_count > 0 || $flag_active ) {
			$views['flagged'] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
				esc_url( add_query_arg( 'wcb_flag', 'open', $base_url ) ),
				$flag_active ? ' class="current"' : '',
				esc_html__( 'Flagged', 'wp-career-board' ),
				$flagged_count
			);
		}

		// "Awaiting payment" view — approved jobs whose employer can't pay yet.
		$awaiting_query = new \WP_Query(
			array(
				'post_type'      => 'wcb_job',
				'post_status'    => 'pending',
				'meta_key'       => \WCB\Modules\Jobs\JobPayment::AWAITING, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'author'         => $author,
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);
		$awaiting_count = (int) $awaiting_query->found_posts;
		if ( $awaiting_count > 0 || $awaiting_active ) {
			$views['awaiting_payment'] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
				esc_url( add_query_arg( 'wcb_payment', 'awaiting', $base_url ) ),
				$awaiting_active ? ' class="current"' : '',
				esc_html__( 'Awaiting payment', 'wp-career-board' ),
				$awaiting_count
			);
		}

		// "Another company" view — the employer does not run the company the job names.
		$other_count = self::other_company_count( $author );
		if ( $other_count > 0 || $other_active ) {
			$views['other_company'] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
				esc_url( add_query_arg( 'wcb_company', 'other', $base_url ) ),
				$other_active ? ' class="current"' : '',
				esc_html__( 'Another company', 'wp-career-board' ),
				$other_count
			);
		}

		return $views;
	}

	// -------------------------------------------------------------------------
	// Empty state
	// -------------------------------------------------------------------------

	/**
	 * Message shown when the jobs list is empty.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function no_items(): void {
		if ( $this->list_filtered( array( 's', 'post_status', 'author', 'wcb_flag', 'wcb_payment', 'wcb_company', 'wcb_category', 'wcb_job_type', 'wcb_location' ) ) ) {
			$this->filtered_empty_state( 'briefcase', __( 'No jobs match your filters', 'wp-career-board' ), 'wcb-jobs' );
			return;
		}
		?>
		<div class="wcb-empty-state">
			<i data-lucide="briefcase" class="wcb-empty-state__icon"></i>
			<p class="wcb-empty-state__title"><?php esc_html_e( 'No jobs yet', 'wp-career-board' ); ?></p>
			<p class="wcb-empty-state__desc"><?php esc_html_e( 'Post your first job listing to get started.', 'wp-career-board' ); ?></p>
			<a href="<?php echo esc_url( admin_url( 'post-new.php?post_type=wcb_job' ) ); ?>" class="wcb-btn wcb-btn--primary">
				<?php esc_html_e( 'Add New Job', 'wp-career-board' ); ?>
			</a>
		</div>
		<?php
	}

	// -------------------------------------------------------------------------
	// Column renderers
	// -------------------------------------------------------------------------

	/**
	 * Checkbox column.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_Post $item Current row post object.
	 * @return string
	 */
	protected function column_cb( $item ): string {
		return sprintf(
			'<label class="screen-reader-text" for="cb-select-%1$d">%2$s</label><input type="checkbox" id="cb-select-%1$d" name="job[]" value="%1$d">',
			(int) $item->ID,
			esc_html__( 'Select job', 'wp-career-board' )
		);
	}

	/**
	 * Title column with row actions.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_Post $item Current row post object.
	 * @return string
	 */
	protected function column_title( $item ): string {
		// Board Moderators can read the queue but can't open the post-edit
		// screen (no edit_posts cap), so don't surface the Edit affordance
		// to them — clicking it would land on a "you don't have permission"
		// screen. Admins keep both the title link and the row action.
		$can_edit  = \WCB\Core\Access::can( 'wcb/manage-settings' ) && current_user_can( 'edit_post', $item->ID );
		$edit_link = $can_edit ? (string) get_edit_post_link( $item->ID ) : '';
		$view_link = (string) get_permalink( $item->ID );

		$out = $can_edit
			? sprintf(
				'<strong><a class="row-title" href="%s">%s</a></strong>',
				esc_url( $edit_link ),
				esc_html( get_the_title( $item ) )
			)
			: sprintf( '<strong>%s</strong>', esc_html( get_the_title( $item ) ) );

		$row_actions = array();
		if ( $can_edit ) {
			$row_actions['edit'] = sprintf(
				'<a href="%s">%s</a>',
				esc_url( $edit_link ),
				esc_html__( 'Edit', 'wp-career-board' )
			);
		}

		if ( 'publish' === $item->post_status ) {
			$row_actions['view'] = sprintf(
				'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
				esc_url( $view_link ),
				esc_html__( 'View', 'wp-career-board' )
			);
		}

		if ( 'pending' === $item->post_status ) {
			$row_actions['wcb_approve'] = sprintf(
				'<button type="button" class="button-link wcb-approve-job" data-job-id="%d">%s</button>',
				(int) $item->ID,
				esc_html__( 'Approve', 'wp-career-board' )
			);
			$row_actions['wcb_reject']  = sprintf(
				'<button type="button" class="button-link wcb-reject-job" data-job-id="%d">%s</button>',
				(int) $item->ID,
				esc_html__( 'Reject', 'wp-career-board' )
			);
		}

		// Resolve-flag actions appear on jobs with open report flags, for
		// users holding the moderation ability. Both reuse
		// ModerationModule::resolve_job_flags() via process_flag_action().
		if ( 'open' === (string) get_post_meta( $item->ID, '_wcb_flag_status', true )
			&& \WCB\Core\Access::can( 'wcb/moderate-jobs' ) ) {
			$dismiss_link               = wp_nonce_url(
				add_query_arg(
					array(
						'page'             => 'wcb-jobs',
						'wcb_resolve_flag' => 'dismiss',
						'job'              => $item->ID,
					),
					admin_url( 'admin.php' )
				),
				'wcb_resolve_flag_' . $item->ID
			);
			$row_actions['wcb_dismiss'] = sprintf(
				'<a href="%s">%s</a>',
				esc_url( $dismiss_link ),
				esc_html__( 'Dismiss flag', 'wp-career-board' )
			);

			$unpublish_link               = wp_nonce_url(
				add_query_arg(
					array(
						'page'             => 'wcb-jobs',
						'wcb_resolve_flag' => 'unpublish',
						'job'              => $item->ID,
					),
					admin_url( 'admin.php' )
				),
				'wcb_resolve_flag_' . $item->ID
			);
			$row_actions['wcb_unpublish'] = sprintf(
				'<a href="%s" class="submitdelete">%s</a>',
				esc_url( $unpublish_link ),
				esc_html__( 'Unpublish', 'wp-career-board' )
			);
		}

		// Trash / restore / delete row actions stay admin-only. A Board
		// Moderator's contract is approve/reject — they don't get to clear
		// pending submissions or recover trashed ones.
		if ( \WCB\Core\Access::can( 'wcb/manage-settings' ) ) {
			if ( 'trash' !== $item->post_status ) {
				$trash_link = get_delete_post_link( $item->ID );
				if ( $trash_link ) {
					$row_actions['trash'] = sprintf(
						'<a href="%s" class="submitdelete">%s</a>',
						esc_url( $trash_link ),
						esc_html__( 'Trash', 'wp-career-board' )
					);
				}
			} else {
				$restore_link           = wp_nonce_url(
					admin_url( 'post.php?action=untrash&post=' . $item->ID ),
					'untrash-post_' . $item->ID
				);
				$row_actions['restore'] = sprintf(
					'<a href="%s">%s</a>',
					esc_url( $restore_link ),
					esc_html__( 'Restore', 'wp-career-board' )
				);
				$delete_link            = get_delete_post_link( $item->ID, '', true );
				if ( $delete_link ) {
					$row_actions['delete'] = sprintf(
						'<a href="%s" class="submitdelete">%s</a>',
						esc_url( $delete_link ),
						esc_html__( 'Delete Permanently', 'wp-career-board' )
					);
				}
			}
		}

		$out .= $this->row_actions( $row_actions );
		return $out;
	}

	/**
	 * Employer the list is narrowed to (Career Board > Employers links here), 0 for all.
	 *
	 * @since 1.8.2
	 * @return int
	 */
	/**
	 * Taxonomies offered as filters, query arg => label.
	 *
	 * @since 1.8.5
	 * @return array<string,string>
	 */
	private function tax_filter_labels(): array {
		return array(
			'wcb_category' => __( 'All categories', 'wp-career-board' ),
			'wcb_job_type' => __( 'All job types', 'wp-career-board' ),
			'wcb_location' => __( 'All locations', 'wp-career-board' ),
		);
	}

	/**
	 * The taxonomy filters in the request, as taxonomy => term slug.
	 *
	 * @since 1.8.5
	 * @return array<string,string>
	 */
	private function tax_filters(): array {
		$out = array();
		foreach ( array_keys( $this->tax_filter_labels() ) as $taxonomy ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
			$slug = isset( $_GET[ $taxonomy ] ) ? sanitize_title( wp_unslash( $_GET[ $taxonomy ] ) ) : '';
			if ( '' !== $slug ) {
				$out[ $taxonomy ] = $slug;
			}
		}
		return $out;
	}

	/**
	 * Category, job type and location dropdowns above the list.
	 *
	 * Each lists the 200 most-used terms (a site with thousands of locations
	 * must not print thousands of options); the term already chosen is always
	 * included. Submitting the form with the search box applies them.
	 *
	 * @since 1.8.5
	 * @return void
	 */
	private function render_tax_filters(): void {
		$current = $this->tax_filters();
		$shown   = false;
		echo '<div class="wcb-list-filters wcb-list-filters--select">';
		foreach ( $this->tax_filter_labels() as $taxonomy => $all_label ) {
			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => true,
					'orderby'    => 'count',
					'order'      => 'DESC',
					'number'     => 200,
				)
			);
			$terms = is_wp_error( $terms ) ? array() : $terms;
			if ( isset( $current[ $taxonomy ] ) && ! in_array( $current[ $taxonomy ], wp_list_pluck( $terms, 'slug' ), true ) ) {
				$picked = get_term_by( 'slug', $current[ $taxonomy ], $taxonomy );
				if ( $picked ) {
					$terms[] = $picked;
				}
			}
			if ( ! $terms ) {
				continue;
			}
			$shown = true;
			usort( $terms, static fn( $a, $b ) => strcasecmp( $a->name, $b->name ) );
			printf( '<label class="screen-reader-text" for="wcb-filter-%1$s">%2$s</label>', esc_attr( $taxonomy ), esc_html( $all_label ) );
			printf( '<select id="wcb-filter-%1$s" name="%1$s">', esc_attr( $taxonomy ) );
			printf( '<option value="">%s</option>', esc_html( $all_label ) );
			foreach ( $terms as $term ) {
				printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $term->slug ), selected( $current[ $taxonomy ] ?? '', $term->slug, false ), esc_html( $term->name ) );
			}
			echo '</select>';
		}
		if ( $shown ) {
			submit_button( __( 'Filter', 'wp-career-board' ), '', '', false );
		}
		echo '</div>';
	}

	private function author_filter(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
		return isset( $_GET['author'] ) ? absint( $_GET['author'] ) : 0;
	}

	/**
	 * One employer's job counts per status, in the shape wp_count_posts() returns.
	 *
	 * @since 1.8.2
	 * @param int $author Employer user ID.
	 * @return object
	 */
	private function author_counts( int $author ): object {
		$counts = new \stdClass();
		foreach ( array_merge( \WCB\Api\Endpoints\EmployersEndpoint::owner_visible_statuses( true ), array( 'trash' ) ) as $status ) {
			$counts->$status = ( new \WP_Query(
				array(
					'post_type'      => 'wcb_job',
					'post_status'    => $status,
					'author'         => $author,
					'posts_per_page' => 1,
					'fields'         => 'ids',
				)
			) )->found_posts;
		}
		return $counts;
	}

	/**
	 * Whether the "Awaiting payment" view is active.
	 *
	 * @since 1.8.0
	 * @return bool
	 */
	private function awaiting_view(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view filter.
		return isset( $_GET['wcb_payment'] ) && 'awaiting' === sanitize_key( wp_unslash( $_GET['wcb_payment'] ) );
	}

	/**
	 * Whether the "Another company" view is active.
	 *
	 * @since 1.9.0
	 * @return bool
	 */
	private function other_company_view(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view filter.
		return isset( $_GET['wcb_company'] ) && 'other' === sanitize_key( wp_unslash( $_GET['wcb_company'] ) );
	}

	/**
	 * How many jobs name a company their employer does not run.
	 *
	 * @since 1.9.0
	 *
	 * @param int $author Only this employer's jobs, 0 for all.
	 * @return int
	 */
	public static function other_company_count( int $author = 0 ): int {
		add_filter( 'posts_where', array( self::class, 'other_company_where' ), 10, 2 );
		$query = new \WP_Query(
			array(
				'post_type'         => 'wcb_job',
				'post_status'       => \WCB\Api\Endpoints\EmployersEndpoint::owner_visible_statuses( true ),
				'author'            => $author,
				'posts_per_page'    => 1,
				'fields'            => 'ids',
				'wcb_other_company' => true,
				'cache_results'     => false, // Core's result cache does not notice a company linked to an account.
			)
		);
		return (int) $query->found_posts;
	}

	/**
	 * Keep the jobs that name a company their employer does not run: EmployersModule::owned_companies() in SQL.
	 *
	 * An administrator posts for other companies, so their jobs are left out.
	 *
	 * @since 1.9.0
	 *
	 * @param string    $where Conditions so far.
	 * @param \WP_Query $query Query.
	 * @return string
	 */
	public static function other_company_where( $where, $query ) {
		if ( ! $query->get( 'wcb_other_company' ) ) {
			return $where;
		}
		global $wpdb;
		$admins = array_map(
			'intval',
			get_users(
				array(
					'capability' => 'manage_options',
					'fields'     => 'ID',
				)
			)
		);
		$where .= " AND EXISTS ( SELECT 1 FROM {$wpdb->postmeta} jc INNER JOIN {$wpdb->posts} co ON co.ID = jc.meta_value AND co.post_type = 'wcb_company'
			WHERE jc.post_id = {$wpdb->posts}.ID AND jc.meta_key = '_wcb_company_id' AND co.post_author <> {$wpdb->posts}.post_author
			AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} cw WHERE cw.post_id = co.ID AND cw.meta_key = '_wcb_company_owner' AND cw.meta_value = {$wpdb->posts}.post_author )
			AND NOT EXISTS ( SELECT 1 FROM {$wpdb->usermeta} uc WHERE uc.user_id = {$wpdb->posts}.post_author AND uc.meta_key = '_wcb_company_id' AND uc.meta_value = co.ID ) )";
		return $admins ? $where . " AND {$wpdb->posts}.post_author NOT IN (" . implode( ',', $admins ) . ')' : $where;
	}

	/**
	 * Status column — coloured badge.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_Post $item Current row post object.
	 * @return string
	 */
	protected function column_status( $item ): string {
		$labels = array(
			'publish'     => __( 'Published', 'wp-career-board' ),
			'future'      => __( 'Scheduled', 'wp-career-board' ),
			'pending'     => __( 'Pending', 'wp-career-board' ),
			'draft'       => __( 'Draft', 'wp-career-board' ),
			'wcb_expired' => __( 'Expired', 'wp-career-board' ),
			'wcb_closed'  => __( 'Closed', 'wp-career-board' ),
			'trash'       => __( 'Trash', 'wp-career-board' ),
		);
		$status = $item->post_status;
		$label  = $labels[ $status ] ?? ucfirst( $status );
		if ( 'pending' === $status && \WCB\Modules\Jobs\JobPayment::is_awaiting( $item->ID ) ) {
			$label = __( 'Awaiting payment', 'wp-career-board' );
		}
		$hidden = \WCB\Modules\Moderation\HiddenContent::reason( $item->ID );
		if ( 'ban' === $hidden ) {
			$label = __( 'Hidden: employer banned', 'wp-career-board' );
		} elseif ( 'reports' === $hidden ) {
			$label = __( 'Hidden: reported', 'wp-career-board' );
		}

		$badge_map = array(
			'publish'     => 'success',
			'pending'     => 'warn',
			'draft'       => 'default',
			'wcb_expired' => 'warn',
			'wcb_closed'  => 'default',
			'trash'       => 'danger',
		);
		$badge_var = $badge_map[ $status ] ?? 'default';
		if ( '' !== $hidden ) {
			$badge_var = 'danger';
		}

		$badge = sprintf(
			'<span class="wcb-badge wcb-badge--%s">%s</span>',
			esc_attr( $badge_var ),
			esc_html( $label )
		);
		// A live job with no location and not remote is left out of Google for Jobs (Google rejects it).
		if ( 'publish' === $status && '' === $hidden && \WCB\Admin\Settings::bool( 'job_schema_enabled', true ) && ! \WCB\Modules\Seo\SeoModule::has_location( $item ) ) {
			$badge .= sprintf(
				' <span class="wcb-badge wcb-badge--warn" title="%s">%s</span>',
				esc_attr__( 'Google will not list this job until you add a city or mark it remote.', 'wp-career-board' ),
				esc_html__( 'No location', 'wp-career-board' )
			);
		}
		return $badge;
	}

	/**
	 * Flags column — open report count with the top reason as a tooltip.
	 *
	 * @since 1.2.1
	 *
	 * @param \WP_Post $item Current row post object.
	 * @return string
	 */
	protected function column_flags( $item ): string {
		if ( 'open' !== (string) get_post_meta( $item->ID, '_wcb_flag_status', true ) ) {
			return '—';
		}

		$count = (int) get_post_meta( $item->ID, '_wcb_flag_count', true );
		if ( $count < 1 ) {
			return '—';
		}

		$reasons = get_post_meta( $item->ID, '_wcb_flag_reasons', true );
		$top     = '';
		if ( is_array( $reasons ) && $reasons ) {
			arsort( $reasons );
			$labels = \WCB\Modules\Moderation\ModerationModule::report_reasons();
			$top    = $labels[ (string) array_key_first( $reasons ) ] ?? '';
		}

		return sprintf(
			'<span class="wcb-badge wcb-badge--danger" title="%s">%s</span>',
			esc_attr( $top ),
			esc_html( sprintf( /* translators: %d: number of reports. */ _n( '%d report', '%d reports', $count, 'wp-career-board' ), $count ) )
		);
	}

	/**
	 * Company column — reads `_wcb_company_name` postmeta.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_Post $item Current row post object.
	 * @return string
	 */
	protected function column_company( $item ): string {
		return self::company_cell( (int) $item->ID );
	}

	/**
	 * Count the applications for a page of jobs in one grouped query.
	 *
	 * Counts published applications, the set the Applications screen lists as All.
	 *
	 * @since 1.8.4
	 * @param int[] $job_ids Job IDs on the page.
	 * @return array<int,int> Count keyed by job ID; jobs with none are absent.
	 */
	private static function application_counts( array $job_ids ): array {
		$job_ids = array_map( 'intval', $job_ids );
		if ( ! $job_ids ) {
			return array();
		}
		global $wpdb;
		$in = implode( ',', array_fill( 0, count( $job_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one grouped read for the page; placeholders are generated.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT pm.meta_value AS job_id, COUNT(*) AS n FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = '_wcb_job_id' AND pm.meta_value IN ( {$in} ) AND p.post_type = 'wcb_application' AND p.post_status = 'publish' GROUP BY pm.meta_value", $job_ids ) );
		// phpcs:enable
		$counts = array();
		foreach ( (array) $rows as $row ) {
			$counts[ (int) $row->job_id ] = (int) $row->n;
		}
		return $counts;
	}

	/**
	 * Applications column: the count, linking to that job's applications.
	 *
	 * @since 1.8.4
	 * @param \WP_Post $item Current row post object.
	 * @return string
	 */
	protected function column_applications( $item ): string {
		return self::applications_cell( (int) $item->ID, $this->application_counts[ (int) $item->ID ] ?? 0 );
	}

	/**
	 * A job's company name for a list cell.
	 *
	 * @since 1.8.4
	 * @param int $job_id Job ID.
	 * @return string Escaped HTML.
	 */
	private static function company_cell( int $job_id ): string {
		$name = (string) get_post_meta( $job_id, '_wcb_company_name', true );
		return $name ? esc_html( $name ) : '—';
	}

	/**
	 * A job's application count for a list cell, linking to its applications.
	 *
	 * @since 1.8.4
	 * @param int $job_id Job ID.
	 * @param int $count  Application count.
	 * @return string Escaped HTML.
	 */
	private static function applications_cell( int $job_id, int $count ): string {
		if ( 0 === $count ) {
			return '0';
		}
		return sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'admin.php?page=wcb-applications&job_id=' . $job_id ) ),
			esc_html( number_format_i18n( $count ) )
		);
	}

	/**
	 * Company and Applications on the WordPress Jobs list (edit.php?post_type=wcb_job),
	 * after the title, so both job lists show them.
	 *
	 * @since 1.8.4
	 * @param array<string,string> $columns Columns.
	 * @return array<string,string>
	 */
	public static function core_list_columns( array $columns ): array {
		$out = array();
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'title' === $key ) {
				$out['wcb_company']      = __( 'Company', 'wp-career-board' );
				$out['wcb_applications'] = __( 'Applications', 'wp-career-board' );
			}
		}
		return $out;
	}

	/**
	 * Print a Company or Applications cell on the WordPress Jobs list. The
	 * counts for the whole page come from one grouped query on the first cell.
	 *
	 * @since 1.8.4
	 * @param string $column  Column key.
	 * @param int    $post_id Job ID.
	 * @return void
	 */
	public static function core_list_column( string $column, int $post_id ): void {
		static $counts = null;
		if ( 'wcb_company' === $column ) {
			echo self::company_cell( $post_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in company_cell().
		} elseif ( 'wcb_applications' === $column ) {
			$counts ??= self::application_counts( wp_list_pluck( (array) ( $GLOBALS['wp_query']->posts ?? array() ), 'ID' ) );
			echo self::applications_cell( $post_id, $counts[ $post_id ] ?? 0 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in applications_cell().
		}
	}

	/**
	 * Author column.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_Post $item Current row post object.
	 * @return string
	 */
	protected function column_author( $item ): string {
		return esc_html( (string) get_the_author_meta( 'display_name', (int) $item->post_author ) );
	}

	/**
	 * Date column.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_Post $item Current row post object.
	 * @return string
	 */
	protected function column_date( $item ): string {
		return esc_html( \WCB\Core\Time::date_label( \WCB\Core\Time::post_date_utc( $item ) ) );
	}

	/**
	 * Default column fallback.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_Post $item        Current row post object.
	 * @param string   $column_name Column slug.
	 * @return string
	 */
	public function column_default( $item, $column_name ): string {
		return '';
	}

	// -------------------------------------------------------------------------
	// Bulk action handler
	// -------------------------------------------------------------------------

	/**
	 * Handle bulk approve and trash actions.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function process_bulk_action(): void {
		$action = $this->current_action();
		if ( ! $action ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'bulk-jobs' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$job_ids = isset( $_GET['job'] ) ? array_map( 'intval', (array) $_GET['job'] ) : array();
		if ( empty( $job_ids ) ) {
			return;
		}

		// Approve runs on the wcb/moderate-jobs ability so Board Moderators
		// (who lack edit_post) can fire it. Trash stays on edit_post +
		// wcb_manage_settings — only admins clear pending submissions.
		$can_approve = \WCB\Core\Access::can( 'wcb/moderate-jobs' );
		$can_trash   = \WCB\Core\Access::can( 'wcb/manage-settings' );
		$late        = array();
		$done        = array();
		$this->undo_keeps_status();
		foreach ( $job_ids as $job_id ) {
			// The IDs come from the request: a moderator's approve used to
			// publish any post on the site, not only jobs.
			if ( 'wcb_job' !== get_post_type( $job_id ) ) {
				continue;
			}
			if ( 'approve' === $action ) {
				if ( ! $can_approve ) {
					continue;
				}
				// Same rule as the Approve button: published now it would be closed at once.
				if ( 'publish' !== get_post_status( $job_id ) && \WCB\Core\JobDeadline::has_passed( $job_id ) ) {
					$late[] = $job_id;
					continue;
				}
				// wcb_job_approved fires via EmailJobApproved::on_status_transition()
				// on the transition_post_status hook triggered by wp_update_post().
				wp_update_post(
					array(
						'ID'          => $job_id,
						'post_status' => 'publish',
					)
				);
			} elseif ( 'resolve_flag' === $action ) {
				if ( ! $can_approve ) {
					continue;
				}
				\WCB\Modules\Moderation\ModerationModule::resolve_job_flags( $job_id, 'dismiss' );
			} elseif ( 'trash' === $action ) {
				if ( ! $can_trash || ! current_user_can( 'edit_post', $job_id ) ) {
					continue;
				}
				if ( true === \WCB\Core\Trash::run( 'trash', 'job', $job_id ) ) {
					$done[] = $job_id;
				}
			} elseif ( 'untrash' === $action ) {
				if ( ! $can_trash || ! current_user_can( 'edit_post', $job_id ) ) {
					continue;
				}
				if ( true === \WCB\Core\Trash::run( 'untrash', 'job', $job_id ) ) {
					$done[] = $job_id;
				}
			} elseif ( 'delete' === $action ) {
				if ( ! $can_trash || ! current_user_can( 'delete_post', $job_id ) ) {
					continue;
				}
				if ( true === \WCB\Core\Trash::run( 'delete', 'job', $job_id ) ) {
					$done[] = $job_id;
				}
			}
		}

		// Back to the view the action ran on, so a Trash cleanup stays in Trash.
		$args = $this->view_args() + $this->trash_result( $action, $done );
		if ( $late ) {
			$args['wcb_late'] = implode( ',', $late );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=wcb-jobs' ) ) );
		exit;
	}

	/**
	 * Name the jobs a bulk approve left out because their closing date has passed.
	 *
	 * @since 1.8.7
	 * @return void
	 */
	private function late_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: names jobs this moderator can already see.
		$ids = isset( $_GET['wcb_late'] ) ? wp_parse_id_list( sanitize_text_field( wp_unslash( $_GET['wcb_late'] ) ) ) : array();
		if ( ! $ids || ! \WCB\Core\Access::can( 'wcb/moderate-jobs' ) ) {
			return;
		}
		_prime_post_caches( $ids, false, false );
		$ids = array_filter( $ids, static fn( int $id ): bool => 'wcb_job' === get_post_type( $id ) );
		if ( ! $ids ) {
			return;
		}
		?>
		<div class="notice wcb-notice notice-warning">
			<p><?php esc_html_e( 'Not approved, because the closing date has passed. The employer needs to set a new date first:', 'wp-career-board' ); ?></p>
			<ul class="ul-disc">
				<?php foreach ( $ids as $id ) : ?>
					<?php $edit = get_edit_post_link( $id ); ?>
					<li><?php echo $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( get_the_title( $id ) ) . '</a>' : esc_html( get_the_title( $id ) ); ?></li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}

	/**
	 * The status and employer filters of the current view.
	 *
	 * @since 1.8.2
	 * @return array<string, string>
	 */
	private function view_args(): array {
		return $this->list_args( array( 'post_status', 'author', 'wcb_company' ) );
	}

	/**
	 * Handle single-job resolve-flag row-action links.
	 *
	 * Runs on load-{page}, before any output, so the redirect can send headers. Each link carries its own per-job nonce
	 * and delegates to ModerationModule::resolve_job_flags() so the admin and
	 * REST surfaces share one implementation.
	 *
	 * @since 1.2.1
	 * @return void
	 */
	public function process_flag_action(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$resolve = isset( $_GET['wcb_resolve_flag'] ) ? sanitize_key( wp_unslash( $_GET['wcb_resolve_flag'] ) ) : '';
		if ( '' === $resolve ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$job_id = isset( $_GET['job'] ) ? (int) $_GET['job'] : 0;
		if ( ! $job_id ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'wcb_resolve_flag_' . $job_id ) ) {
			return;
		}

		if ( ! \WCB\Core\Access::can( 'wcb/moderate-jobs' ) ) {
			return;
		}

		\WCB\Modules\Moderation\ModerationModule::resolve_job_flags(
			$job_id,
			'unpublish' === $resolve ? 'unpublish' : 'dismiss'
		);

		wp_safe_redirect( admin_url( 'admin.php?page=wcb-jobs&wcb_flag=open' ) );
		exit;
	}
}
