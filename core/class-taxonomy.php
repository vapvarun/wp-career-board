<?php
/**
 * Job taxonomy terms in the order the site owner set.
 *
 * Every dropdown, chip list and filter that lists categories, types,
 * locations, experience levels or tags reads its terms here, so ordering and
 * parent/child nesting behave the same on every surface.
 *
 * @package WP_Career_Board
 * @since   1.8.1
 */

declare( strict_types=1 );

namespace WCB\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ordered, nested term options for the job taxonomies.
 *
 * @since 1.8.1
 */
final class Taxonomy {

	/**
	 * Term meta key holding the admin-set position (lower first).
	 */
	public const ORDER_META = 'wcb_order';

	/**
	 * Term query argument: sort in the order of the website's own lists.
	 */
	public const SITE_ORDER = 'wcb_site_order';

	/**
	 * Taxonomies that get an Order field.
	 */
	public const TAXONOMIES = array( 'wcb_category', 'wcb_job_type', 'wcb_location', 'wcb_experience', 'wcb_tag' );

	/**
	 * Default seniority positions for experience levels the admin has not
	 * ordered, matched on slug words, so "Entry" never sorts after "Executive".
	 */
	private const SENIORITY = array(
		'intern'     => 10,
		'internship' => 10,
		'entry'      => 20,
		'junior'     => 30,
		'mid'        => 40,
		'senior'     => 50,
		'lead'       => 60,
		'principal'  => 70,
		'staff'      => 70,
		'manager'    => 80,
		'director'   => 90,
		'executive'  => 100,
	);

	/**
	 * Register the order meta and the Order field on each term screen.
	 *
	 * @return void
	 */
	public static function boot(): void {
		add_action(
			'init',
			static function (): void {
				foreach ( self::TAXONOMIES as $taxonomy ) {
					register_term_meta(
						$taxonomy,
						self::ORDER_META,
						array(
							'type'              => 'integer',
							'single'            => true,
							'sanitize_callback' => 'absint',
							'show_in_rest'      => true,
						)
					);
					add_action( $taxonomy . '_add_form_fields', array( self::class, 'render_add_field' ) );
					add_action( $taxonomy . '_edit_form_fields', array( self::class, 'render_edit_field' ) );
					add_action( 'created_' . $taxonomy, array( self::class, 'save_order' ) );
					add_action( 'edited_' . $taxonomy, array( self::class, 'save_order' ) );
					add_filter( 'manage_edit-' . $taxonomy . '_columns', array( self::class, 'add_order_column' ) );
					add_filter( 'manage_edit-' . $taxonomy . '_sortable_columns', array( self::class, 'add_order_column_sort' ) );
					add_filter( 'manage_' . $taxonomy . '_custom_column', array( self::class, 'render_order_column' ), 10, 3 );
					add_filter( 'rest_' . $taxonomy . '_query', array( self::class, 'rest_site_order' ), 10, 2 );
				}
			},
			20
		);
		add_action( 'quick_edit_custom_box', array( self::class, 'render_quick_edit_field' ), 10, 3 );
		add_action( 'pre_get_terms', array( self::class, 'sort_by_order' ) );
		add_filter( 'terms_clauses', array( self::class, 'order_ties_by_name' ), 10, 3 );
		add_filter( 'terms_clauses', array( self::class, 'site_order_clauses' ), 10, 3 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_term_list_script' ) );
	}

	/**
	 * Order column on the term list, so the sort is visible without opening
	 * each term (Basecamp 10417521347).
	 *
	 * @param array<string, string> $columns List columns.
	 * @return array<string, string>
	 */
	public static function add_order_column( array $columns ): array {
		$columns[ self::ORDER_META ] = __( 'Order', 'wp-career-board' );
		return $columns;
	}

	/**
	 * Make the Order column sortable.
	 *
	 * @param array<string, string> $columns Sortable columns.
	 * @return array<string, string>
	 */
	public static function add_order_column_sort( array $columns ): array {
		$columns[ self::ORDER_META ] = self::ORDER_META;
		return $columns;
	}

	/**
	 * Order cell: the number, or a dash when the term sorts by name. Term
	 * meta is primed for the whole page by the list query.
	 *
	 * @param string $content Cell content.
	 * @param string $column  Column slug.
	 * @param int    $term_id Term ID.
	 * @return string
	 */
	public static function render_order_column( $content, string $column, int $term_id ): string {
		if ( self::ORDER_META !== $column ) {
			return (string) $content;
		}
		$order = (string) get_term_meta( $term_id, self::ORDER_META, true );
		return '' === $order ? '<span aria-hidden="true">&#8212;</span><span class="screen-reader-text">' . esc_html__( 'Sorted by name', 'wp-career-board' ) . '</span>' : esc_html( $order );
	}

	/**
	 * Order field in the term list's Quick Edit; core's inline save fires
	 * edited_{taxonomy}, so save_order() stores it.
	 *
	 * @param string $column    Column slug.
	 * @param string $screen    'edit-tags' on a term list.
	 * @param string $taxonomy  Taxonomy slug.
	 * @return void
	 */
	public static function render_quick_edit_field( string $column, string $screen, string $taxonomy = '' ): void {
		if ( 'edit-tags' !== $screen || self::ORDER_META !== $column || ! in_array( $taxonomy, self::TAXONOMIES, true ) ) {
			return;
		}
		?>
		<fieldset>
			<div class="inline-edit-col">
				<label>
					<span class="title"><?php esc_html_e( 'Order', 'wp-career-board' ); ?></span>
					<span class="input-text-wrap"><input type="number" name="wcb_order" class="ptitle" min="0" step="1" value="" /></span>
				</label>
			</div>
		</fieldset>
		<?php
	}

	/**
	 * Sort the term list by Order when its column header is clicked; terms
	 * with no Order keep their place after the ordered ones.
	 *
	 * @param \WP_Term_Query $query Term query.
	 * @return void
	 */
	public static function sort_by_order( \WP_Term_Query $query ): void {
		$vars = &$query->query_vars;
		if ( self::ORDER_META !== ( $vars['orderby'] ?? '' ) || ! array_intersect( (array) $vars['taxonomy'], self::TAXONOMIES ) ) {
			return;
		}
		// A get_terms_args change reaches neither the meta query nor the ORDER BY,
		// and core builds ORDER BY from the meta query before it re-parses
		// query_vars, so set both here (Basecamp 10417521347).
		$vars['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- admin list sort, one page.
			'relation'  => 'OR',
			'wcb_order' => array(
				'key'  => self::ORDER_META,
				'type' => 'NUMERIC',
			),
			'no_order'  => array(
				'key'     => self::ORDER_META,
				'compare' => 'NOT EXISTS',
			),
		);
		$query->meta_query->parse_query_vars( $vars );
	}

	/**
	 * Terms with the same Order (or none) follow by name.
	 *
	 * @param array<string, string> $clauses    Query clauses.
	 * @param string[]              $taxonomies Taxonomies queried.
	 * @param array<string, mixed>  $args       Query args.
	 * @return array<string, string>
	 */
	public static function order_ties_by_name( array $clauses, array $taxonomies, array $args ): array {
		if ( self::ORDER_META === ( $args['orderby'] ?? '' ) && '' !== $clauses['orderby'] && array_intersect( $taxonomies, self::TAXONOMIES ) ) {
			$clauses['orderby'] .= ' ' . $clauses['order'] . ', t.name';
			$clauses['order']    = 'ASC';
		}
		return $clauses;
	}

	/**
	 * A REST list that names no sort comes in the website's order, so an app
	 * needs no rule of its own.
	 *
	 * @since 1.8.7
	 * @param array<string, mixed> $args    Term query arguments.
	 * @param \WP_REST_Request     $request Request.
	 * @return array<string, mixed>
	 */
	public static function rest_site_order( array $args, \WP_REST_Request $request ): array {
		// Not get_param(): that also returns the route's default, "name".
		$asked = $request->get_query_params();
		if ( ! isset( $asked['orderby'] ) && ! isset( $asked['order'] ) ) {
			$args[ self::SITE_ORDER ] = true;
		}
		return $args;
	}

	/**
	 * Sort a term query by position(), then by name. In SQL, because a page of
	 * terms sorted after the read would hold the wrong terms.
	 *
	 * @since 1.8.7
	 * @param array<string, string> $clauses    Query clauses.
	 * @param string[]              $taxonomies Taxonomies queried.
	 * @param array<string, mixed>  $args       Query args.
	 * @return array<string, string>
	 */
	public static function site_order_clauses( array $clauses, array $taxonomies, array $args ): array {
		// A count has no ORDER BY.
		if ( empty( $args[ self::SITE_ORDER ] ) || '' === $clauses['orderby'] ) {
			return $clauses;
		}
		global $wpdb;
		// A subquery and not a join: a term with two order rows stays one row.
		$position = $wpdb->prepare( "SELECT MIN( CAST( wcb_o.meta_value AS SIGNED ) ) FROM {$wpdb->termmeta} wcb_o WHERE wcb_o.term_id = t.term_id AND wcb_o.meta_key = %s AND wcb_o.meta_value <> ''", self::ORDER_META );
		$default  = (string) PHP_INT_MAX;
		if ( array( 'wcb_experience' ) === array_values( $taxonomies ) ) {
			$levels = '';
			foreach ( self::SENIORITY as $word => $place ) {
				$levels .= $wpdb->prepare( " WHEN CONCAT( '-', t.slug, '-' ) LIKE %s THEN %d", '%-' . $wpdb->esc_like( $word ) . '-%', $place );
			}
			$default = "CASE{$levels} ELSE {$default} END";
		}
		$clauses['orderby'] = "ORDER BY COALESCE( ( {$position} ), {$default} ) ASC, t.name";
		$clauses['order']   = 'ASC';
		return $clauses;
	}

	/**
	 * Quick Edit prefill script on the five term lists.
	 *
	 * @param string $hook Admin page hook.
	 * @return void
	 */
	public static function enqueue_term_list_script( string $hook ): void {
		$screen = get_current_screen();
		if ( 'edit-tags.php' !== $hook || ! $screen || ! in_array( $screen->taxonomy, self::TAXONOMIES, true ) ) {
			return;
		}
		wp_enqueue_script( 'wcb-term-order', WCB_URL . 'assets/js/admin/term-order.js', array( 'inline-edit-tax' ), WCB_VERSION, true );
	}

	/**
	 * Terms of a taxonomy, ordered and (for nested taxonomies) in tree order.
	 *
	 * @param string $taxonomy   Taxonomy slug.
	 * @param bool   $hide_empty Skip terms with no jobs (parents of used terms stay).
	 * @return array<int, object{id:int, slug:string, name:string, depth:int, parent:int, parent_name:string, label:string}>
	 */
	public static function options( string $taxonomy, bool $hide_empty = false ): array {
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => $hide_empty,
			)
		);
		if ( ! is_array( $terms ) ) {
			return array();
		}

		$terms    = self::sort( $terms );
		$children = array();
		$ids      = wp_list_pluck( $terms, 'term_id' );
		foreach ( $terms as $term ) {
			// A parent outside this list (deleted) would hide the term; show it at the top level.
			$parent                = in_array( $term->parent, $ids, true ) ? $term->parent : 0;
			$children[ $parent ][] = $term;
		}

		$out   = array();
		$names = array_map( array( self::class, 'plain' ), wp_list_pluck( $terms, 'name', 'term_id' ) );
		$walk  = static function ( int $parent_id, int $depth ) use ( &$walk, &$out, $children, $names ): void {
			foreach ( $children[ $parent_id ] ?? array() as $term ) {
				$out[] = (object) array(
					'id'          => (int) $term->term_id,
					'slug'        => $term->slug,
					'name'        => self::plain( $term->name ),
					'depth'       => $depth,
					'parent'      => $parent_id,
					// Child names repeat across groups ("Other", "Management"): search shows whose.
					'parent_name' => (string) ( $names[ $parent_id ] ?? '' ),
					'label'       => str_repeat( '— ', $depth ) . self::plain( $term->name ),
				);
				$walk( (int) $term->term_id, $depth + 1 );
			}
		};
		$walk( 0, 0 );
		return $out;
	}

	/**
	 * A term name as plain text.
	 *
	 * WordPress stores term names HTML-encoded ("R&D" is saved as "R&amp;D").
	 * PHP output hides that because esc_html() does not double-encode, but
	 * text written by data-wp-text, the REST API or the app shows the entity.
	 * Every name that leaves as text goes through here; PHP still escapes it
	 * on output.
	 *
	 * @since 1.8.3
	 * @param string $name Stored term name.
	 * @return string
	 */
	public static function plain( string $name ): string {
		return html_entity_decode( $name, ENT_QUOTES | ENT_HTML5, 'UTF-8' ); // decode-ok: returns text; PHP escapes it, scripts write it as text.
	}

	/**
	 * Plain-text names of a get_the_terms() or wp_get_object_terms() result.
	 *
	 * @since 1.8.3
	 * @param mixed $terms WP_Term[], names (string[]), false or WP_Error.
	 * @return string[]
	 */
	public static function names( $terms ): array {
		if ( ! is_array( $terms ) ) {
			return array();
		}
		return array_map( static fn( $t ): string => self::plain( $t instanceof \WP_Term ? $t->name : (string) $t ), array_values( $terms ) );
	}

	/**
	 * Term IDs for typed words, creating the ones that do not exist yet.
	 *
	 * For free-form taxonomies (job tags, resume skills). WordPress matches words
	 * by slug, and "C", "C++" and "C#" share the slug "c", so all three became
	 * "C". Here the name decides first, in any letter case. The slug still joins
	 * spellings ("node js" and "Node.js"), unless the + and # signs differ.
	 *
	 * @since 1.8.7
	 * @param array  $words    Typed words. An integer is a term ID; text never is, so "2026" is a word.
	 * @param string $taxonomy Taxonomy slug.
	 * @return int[] Each term once, in the order typed.
	 */
	public static function ids_for_words( array $words, string $taxonomy ): array {
		$signs = static fn( string $text ): string => (string) preg_replace( '/[^+#]/', '', $text );
		$ids   = array();
		foreach ( $words as $word ) {
			if ( is_int( $word ) ) {
				$term = get_term( $word, $taxonomy );
				if ( $term instanceof \WP_Term ) {
					$ids[] = $term->term_id;
				}
				continue;
			}
			$word = is_scalar( $word ) ? trim( Text::line_to_save( (string) $word ) ) : '';
			if ( '' === $word ) {
				continue;
			}
			$term = get_term_by( 'name', $word, $taxonomy );
			if ( ! $term ) {
				$term = get_term_by( 'slug', sanitize_title( $word ), $taxonomy );
				if ( $term && $signs( $word ) !== $signs( self::plain( $term->name ) ) ) {
					// Not the same word: "go" is not "Go++", which may hold the slug "go". A slug nobody would
					// type still counts, for forms and API clients that send back what they read: a numbered
					// one ("c-2" for "C#"), or one whose name has a comma (the job form splits at commas).
					$sent_back = $word === $term->slug && ( sanitize_title( $term->name ) !== $term->slug || str_contains( $term->name, ',' ) );
					$term      = $sent_back ? $term : false;
				}
			}
			if ( $term instanceof \WP_Term ) {
				$ids[] = $term->term_id;
				continue;
			}
			$new = wp_insert_term( wp_slash( $word ), $taxonomy );
			if ( ! is_wp_error( $new ) ) {
				$ids[] = (int) $new['term_id'];
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Terms in dropdown order: the admin's Order, then by name.
	 *
	 * @since 1.8.2
	 * @param \WP_Term[] $terms Terms.
	 * @return \WP_Term[]
	 */
	public static function sort( array $terms ): array {
		usort(
			$terms,
			static fn( \WP_Term $a, \WP_Term $b ): int => array( self::position( $a ), strtolower( $a->name ) ) <=> array( self::position( $b ), strtolower( $b->name ) )
		);
		return $terms;
	}

	/**
	 * Sort position: the admin's Order, else a seniority guess for experience
	 * levels, else last (then by name).
	 *
	 * @param \WP_Term $term Term.
	 * @return int
	 */
	private static function position( \WP_Term $term ): int {
		$order = get_term_meta( $term->term_id, self::ORDER_META, true );
		if ( '' !== $order ) {
			return (int) $order;
		}
		if ( 'wcb_experience' === $term->taxonomy ) {
			// Whole slug words only: "international-programs" is not an intern level.
			$words = explode( '-', $term->slug );
			foreach ( self::SENIORITY as $word => $position ) {
				if ( in_array( $word, $words, true ) ) {
					return $position;
				}
			}
		}
		return PHP_INT_MAX;
	}

	/**
	 * "in Parent" after a child category in a searchable list. Part of the
	 * checkbox's name for screen readers, shown on screen while searching.
	 *
	 * @since 1.8.1
	 * @param string $parent_name Parent category name ('' for a top-level one).
	 * @return string Escaped HTML.
	 */
	public static function parent_note( string $parent_name ): string {
		if ( '' === $parent_name ) {
			return '';
		}
		/* translators: %s: parent category name, e.g. "in Hospitality & Tourism". */
		return '<span class="wcb-filter-parent">' . esc_html( sprintf( __( 'in %s', 'wp-career-board' ), $parent_name ) ) . '</span>';
	}

	/**
	 * Live region after a searchable list; filterList() writes the message
	 * into it when a search hides every row.
	 *
	 * @since 1.8.1
	 * @return string Escaped HTML.
	 */
	public static function no_match_note(): string {
		return '<p class="wcb-filter-empty" role="status" data-message="' . esc_attr__( 'No categories match.', 'wp-career-board' ) . '"></p>';
	}

	/**
	 * Order field on the Add term form.
	 *
	 * @return void
	 */
	public static function render_add_field(): void {
		?>
		<div class="form-field">
			<label for="wcb-term-order"><?php esc_html_e( 'Order', 'wp-career-board' ); ?></label>
			<input type="number" id="wcb-term-order" name="wcb_order" min="0" step="1" value="" />
			<p><?php esc_html_e( 'Lower numbers show first in dropdowns and filters. Leave empty to sort by name.', 'wp-career-board' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Order field on the Edit term form.
	 *
	 * @param \WP_Term $term Term being edited.
	 * @return void
	 */
	public static function render_edit_field( \WP_Term $term ): void {
		?>
		<tr class="form-field">
			<th scope="row"><label for="wcb-term-order"><?php esc_html_e( 'Order', 'wp-career-board' ); ?></label></th>
			<td>
				<input type="number" id="wcb-term-order" name="wcb_order" min="0" step="1" value="<?php echo esc_attr( (string) get_term_meta( $term->term_id, self::ORDER_META, true ) ); ?>" />
				<p class="description"><?php esc_html_e( 'Lower numbers show first in dropdowns and filters. Leave empty to sort by name.', 'wp-career-board' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Save the Order field. Core has already checked the nonce and the
	 * user's right to manage the term before these hooks fire.
	 *
	 * @param int $term_id Term ID.
	 * @return void
	 */
	public static function save_order( int $term_id ): void {
		if ( ! isset( $_POST['wcb_order'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by core's term screen.
			return;
		}
		$order = trim( sanitize_text_field( wp_unslash( $_POST['wcb_order'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		self::set_order( $term_id, '' === $order ? null : absint( $order ) );
	}

	/**
	 * Set the position of a term.
	 *
	 * @since 1.9.0
	 *
	 * @param int      $term_id Term ID.
	 * @param int|null $order   Position, the lowest first; null to sort by name.
	 * @return void
	 */
	public static function set_order( int $term_id, ?int $order ): void {
		if ( null === $order ) {
			delete_term_meta( $term_id, self::ORDER_META );
			return;
		}
		update_term_meta( $term_id, self::ORDER_META, $order );
	}
}
