<?php
/**
 * The lists an owner keeps for jobs (categories, job types, locations,
 * experience levels, tags) and the company industries, one entry at a time.
 *
 * @package WP_Career_Board
 * @since   1.9.0
 */

declare( strict_types=1 );

namespace WCB\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Terms go through the functions the term screens use, industries through the
 * route their settings screen uses. Who may do it is the caller's check.
 *
 * @since 1.9.0
 */
final class Terms {

	/**
	 * What each list is called, and its taxonomy.
	 */
	public const KINDS = array(
		'category'   => 'wcb_category',
		'job_type'   => 'wcb_job_type',
		'location'   => 'wcb_location',
		'experience' => 'wcb_experience',
		'tag'        => 'wcb_tag',
	);

	/**
	 * One page of a list, in the order of the website's own lists.
	 *
	 * @since 1.9.0
	 *
	 * @param array<string, mixed> $input kind, and optionally search, page, per_page.
	 * @return array<string, mixed>
	 */
	public static function find( array $input ): array {
		$per   = (int) ( $input['per_page'] ?? 20 );
		$page  = (int) ( $input['page'] ?? 1 );
		$args  = array(
			'taxonomy'   => self::KINDS[ $input['kind'] ],
			'hide_empty' => false,
			'search'     => (string) ( $input['search'] ?? '' ),
		);
		$total = (int) wp_count_terms( $args );
		$terms = get_terms(
			$args + array(
				'number'             => $per,
				'offset'             => ( $page - 1 ) * $per,
				'orderby'            => 'name',
				Taxonomy::SITE_ORDER => true,
			)
		);
		return array(
			'terms'    => array_map( array( self::class, 'row' ), is_array( $terms ) ? $terms : array() ),
			'total'    => $total,
			'pages'    => (int) ceil( $total / $per ),
			'has_more' => $page * $per < $total,
		);
	}

	/**
	 * Add a term, or change the fields that were sent.
	 *
	 * @since 1.9.0
	 *
	 * @param array<string, mixed> $input kind, id to change one, and name, slug, description, parent_id, order.
	 * @return array<string, mixed>|\WP_Error The term, with the replaced values in `previous` after a change.
	 */
	public static function save( array $input ): array|\WP_Error {
		$taxonomy = self::KINDS[ $input['kind'] ];
		$before   = array();
		if ( isset( $input['id'] ) ) {
			$term = get_term( (int) $input['id'], $taxonomy );
			if ( ! $term instanceof \WP_Term ) {
				return self::not_found();
			}
			$before = self::row( $term );
		}

		$parent_id = (int) ( $input['parent_id'] ?? 0 );
		if ( $parent_id > 0 && ( ! is_taxonomy_hierarchical( $taxonomy ) || ! get_term( $parent_id, $taxonomy ) instanceof \WP_Term ) ) {
			return new \WP_Error( 'wcb_bad_parent', __( 'That parent is not in this list. Only categories and locations have parents.', 'wp-career-board' ), array( 'status' => 400 ) );
		}

		$args = array_intersect_key( $input, array_flip( array( 'name', 'slug', 'description' ) ) );
		if ( isset( $input['parent_id'] ) ) {
			$args['parent'] = $parent_id;
		}
		$args = wp_slash( $args );
		$done = $before
			? wp_update_term( (int) $input['id'], $taxonomy, $args )
			: wp_insert_term( (string) ( $args['name'] ?? '' ), $taxonomy, $args );
		if ( is_wp_error( $done ) ) {
			$done->add_data( array( 'status' => in_array( $done->get_error_code(), array( 'term_exists', 'duplicate_term_slug' ), true ) ? 409 : 400 ) );
			return $done;
		}
		$id = (int) $done['term_id'];
		if ( isset( $input['order'] ) ) {
			Taxonomy::set_order( $id, (int) $input['order'] < 0 ? null : (int) $input['order'] );
		}

		$row = self::row( get_term( $id, $taxonomy ) );
		return $before ? $row + array( 'previous' => (object) array_diff_key( array_intersect_key( $before, $input ), array( 'id' => 0 ) ) ) : $row;
	}

	/**
	 * Delete a term. The jobs that had it stay, without it.
	 *
	 * @since 1.9.0
	 *
	 * @param array<string, mixed> $input kind and id.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function delete( array $input ): array|\WP_Error {
		$taxonomy = self::KINDS[ $input['kind'] ];
		$term     = get_term( (int) $input['id'], $taxonomy );
		if ( ! $term instanceof \WP_Term ) {
			return self::not_found();
		}
		if ( Locations::is_reserved( $term ) ) {
			return new \WP_Error( 'wcb_reserved_location', __( 'Remote and Other are built in and cannot be deleted. You can rename them.', 'wp-career-board' ), array( 'status' => 409 ) );
		}
		$done = wp_delete_term( $term->term_id, $taxonomy );
		return true === $done ? array(
			'deleted' => true,
			'id'      => $term->term_id,
			'name'    => Taxonomy::plain( $term->name ),
			'jobs'    => $term->count,
		) : new \WP_Error( 'wcb_not_done', __( 'That did not work. Please try again.', 'wp-career-board' ), array( 'status' => 500 ) );
	}

	/**
	 * Add, rename, move or remove one industry. The rest of the list is sent
	 * back as it is, through the route that checks and saves the whole list.
	 *
	 * @since 1.9.0
	 *
	 * @param string               $action create, update or delete.
	 * @param array<string, mixed> $input  label and position; slug to change one; move_to on delete.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function industry( string $action, array $input ): array|\WP_Error {
		$list = Industries::registry();
		$slug = 'create' === $action ? sanitize_key( sanitize_title( (string) $input['label'] ) ) : (string) $input['slug'];
		if ( 'create' === $action ) {
			if ( '' === $slug ) {
				return new \WP_Error( 'wcb_bad_label', __( 'That name has no letters or numbers to make a slug of.', 'wp-career-board' ), array( 'status' => 400 ) );
			}
			if ( isset( $list[ $slug ] ) ) {
				return new \WP_Error( 'wcb_industry_exists', __( 'That industry is already in the list.', 'wp-career-board' ), array( 'status' => 409 ) );
			}
		} elseif ( ! isset( $list[ $slug ] ) ) {
			return self::not_found();
		}

		$before = array(
			'label'    => $list[ $slug ] ?? '',
			'position' => 1 + (int) array_search( $slug, array_keys( $list ), true ),
		);
		$body   = array();
		if ( 'delete' === $action ) {
			unset( $list[ $slug ] );
			if ( isset( $input['move_to'] ) ) {
				$body['removals'] = array(
					array(
						'slug'   => $slug,
						'action' => '' === $input['move_to'] ? 'clear' : 'reassign',
						'target' => $input['move_to'],
					),
				);
			}
		} else {
			$list[ $slug ] = $input['label'] ?? $list[ $slug ];
			if ( isset( $input['position'] ) ) {
				$entry = array( $slug => $list[ $slug ] );
				unset( $list[ $slug ] );
				$at   = (int) $input['position'] - 1;
				$list = array_slice( $list, 0, $at, true ) + $entry + array_slice( $list, $at, null, true );
			}
		}
		$body['industries'] = array_map(
			static fn( $key, string $label ): array => array(
				'slug'  => (string) $key,
				'label' => $label,
			),
			array_keys( $list ),
			$list
		);

		$request = new \WP_REST_Request( 'POST', '/wcb/v1/admin/industries' );
		$request->set_body_params( $body );
		$response = rest_do_request( $request );
		if ( $response->is_error() ) {
			return $response->as_error();
		}
		$saved = (array) $response->get_data();
		return array(
			'slug'            => $slug,
			'industries'      => $saved['industries'],
			'companies_moved' => (int) $saved['moved'],
		) + ( 'update' === $action ? array( 'previous' => (object) array_intersect_key( $before, $input ) ) : array() );
	}

	/**
	 * A term as plain values.
	 *
	 * @param \WP_Term $term Term.
	 * @return array<string, mixed>
	 */
	private static function row( \WP_Term $term ): array {
		$order = get_term_meta( $term->term_id, Taxonomy::ORDER_META, true );
		return array(
			'id'          => $term->term_id,
			'name'        => Taxonomy::plain( $term->name ),
			'slug'        => $term->slug,
			'description' => Taxonomy::plain( $term->description ),
			'parent_id'   => $term->parent,
			'order'       => '' === $order ? -1 : (int) $order,
			'jobs'        => $term->count,
		);
	}

	/**
	 * The refusal for an entry that is not in the list.
	 *
	 * @return \WP_Error
	 */
	private static function not_found(): \WP_Error {
		return new \WP_Error( 'wcb_not_found', __( 'That entry is not in this list.', 'wp-career-board' ), array( 'status' => 404 ) );
	}
}
