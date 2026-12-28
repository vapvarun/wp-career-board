<?php
/**
 * What an administrator's AI tools can do on the job board, registered on the
 * WordPress Abilities API (REST, MCP and the AI chat read it from there).
 *
 * @package WP_Career_Board
 * @since   1.0.0
 */

declare( strict_types=1 );

namespace WCB\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one registry for Free and Pro. AbilityRows holds Free's rows; Pro and
 * add-ons add theirs on `wcb_abilities`.
 *
 * A row names the REST route or the service that already does the job, so the
 * rules live there and nowhere else. Every ability is for administrators only,
 * and a route still runs its own permission check. Member permissions are in
 * Access.
 *
 * @since 1.0.0
 */
final class Abilities {

	/**
	 * The product's ability category and name prefix.
	 */
	public const CATEGORY = 'career-board';

	/**
	 * Whether an administrator has banned (suspended) this member.
	 *
	 * @since 1.8.2
	 * @deprecated 1.8.7 Use Access::is_banned().
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function is_banned( int $user_id ): bool {
		_deprecated_function( __METHOD__, '1.8.7', '\WCB\Core\Access::is_banned()' );
		return Access::is_banned( $user_id );
	}

	/**
	 * Register the ability category.
	 *
	 * Must be called on the `wp_abilities_api_categories_init` action (WP 6.9+).
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function register_category(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		$args = array(
			'label'       => __( 'WP Career Board', 'wp-career-board' ),
			'description' => __( 'Jobs, companies, applications, settings and setup of the job board.', 'wp-career-board' ),
		);
		wp_register_ability_category( self::CATEGORY, $args );

		// A Pro older than 1.8.7 registers its permissions as abilities in the old category.
		if ( apply_filters( 'wcb_pro_active', false ) && ! has_filter( 'wcb_access_rules' ) ) {
			wp_register_ability_category( 'wcb', $args );
		}
	}

	/**
	 * Register every ability.
	 *
	 * Must be called on the `wp_abilities_api_init` action (WP 6.9+).
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function register_abilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		foreach ( self::rows() as $name => $row ) {
			wp_register_ability( $name, self::definition( (string) $name, $row ) );
		}
	}

	/**
	 * Every row, keyed by ability name.
	 *
	 * @since 1.8.7
	 * @return array<string, array<string, mixed>>
	 */
	public static function rows(): array {
		/**
		 * Filter the abilities of the job board.
		 *
		 * Each row, keyed `career-board/<verb>-<noun>`:
		 * - label, description: translated text.
		 * - annotations: readonly, destructive, idempotent, open_world. All four,
		 *   true to what the action does; core picks the HTTP method from them.
		 * - input, output: JSON schemas, see Abilities::input() and output().
		 * - rest: array( METHOD, '/wcb/v1/path/{input_key}' ), or
		 *   callback: a function that takes the input array and returns the
		 *   result or a WP_Error.
		 * - confirm: true when the caller must send `confirm: true`.
		 * - check: a function that takes the input array and returns a WP_Error when a
		 *   name in it is unknown, where the route would leave it out without a word.
		 * - previous: a GET route, or a function that takes the input array, whose
		 *   current values of the changed fields are returned as `previous`, for an
		 *   action that overwrites.
		 * - send_as: input name => the name the route knows it by.
		 * - list: true when the route answers a bare list; returned as `items`.
		 * - hide: result fields to leave out, such as a link that needs no sign-in.
		 * - more: for a list, a function that takes the input array and returns the
		 *   admin screen with the whole list; the answer has it as `more_url`.
		 * - excerpt: row fields of a list that are cut to 200 characters.
		 * A list, an ability that takes per_page, returns 10 rows when none is asked,
		 * and rows from a route hold only the fields of the output schema.
		 *
		 * @since 1.8.7
		 *
		 * @param array<string, array<string, mixed>> $rows Abilities keyed by name.
		 */
		return (array) apply_filters( 'wcb_abilities', AbilityRows::all() );
	}

	/**
	 * Input schema: an object that takes only the named properties.
	 *
	 * @since 1.8.7
	 *
	 * @param array<string, array<string, mixed>> $properties Property schemas.
	 * @param string[]                            $required   Required properties.
	 * @return array<string, mixed>
	 */
	public static function input( array $properties = array(), array $required = array() ): array {
		$schema = array(
			'type'                 => 'object',
			'properties'           => $properties ? $properties : new \ArrayObject(), // {} in JSON: AI tools refuse an empty list here.
			'additionalProperties' => false,
		);
		if ( $required ) {
			$schema['required'] = $required;
		} else {
			$schema['default'] = array();
		}
		return $schema;
	}

	/**
	 * Output schema: an object; a route may send more properties than it names.
	 *
	 * @since 1.8.7
	 *
	 * @param array<string, array<string, mixed>> $properties Property schemas.
	 * @param string[]                            $required   Properties always present.
	 * @return array<string, mixed>
	 */
	public static function output( array $properties, array $required = array() ): array {
		return array_filter(
			array(
				'type'       => 'object',
				'properties' => $properties,
				'required'   => $required,
			)
		);
	}

	/**
	 * A row as wp_register_ability() arguments.
	 *
	 * @param string               $name Ability name.
	 * @param array<string, mixed> $row  Row, see rows().
	 * @return array<string, mixed>
	 */
	private static function definition( string $name, array $row ): array {
		$input  = (array) $row['input'];
		$output = (array) $row['output'];
		if ( ! empty( $row['confirm'] ) ) {
			$input['properties']['confirm'] = array(
				'type'        => 'boolean',
				'enum'        => array( true ),
				'description' => __( 'Must be true: this replaces or removes something live, reaches people or another service, or changes credits.', 'wp-career-board' ),
			);
			$input['required']              = array_merge( $input['required'] ?? array(), array( 'confirm' ) );
			unset( $input['default'] );
		}
		if ( ! empty( $row['previous'] ) ) {
			$output['properties']['previous'] = array(
				'type'        => 'object',
				'description' => __( 'The values before this change.', 'wp-career-board' ),
			);
		}
		if ( isset( $row['more'] ) ) {
			$output['properties']['more_url'] = array(
				'type'        => 'string',
				'description' => __( 'Admin screen with the whole list. Give this link when has_more is true. It keeps the search and the filters that screen has, so its results can differ a little.', 'wp-career-board' ),
			);
		}
		$row['input'] = $input;

		return array(
			'label'               => (string) $row['label'],
			'description'         => (string) $row['description'],
			'category'            => self::CATEGORY,
			'input_schema'        => $input,
			'output_schema'       => $output,
			// First and for every row: administrators only. A route's own check runs when it is dispatched.
			'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
			'execute_callback'    => static fn( $given = array() ) => self::run( $row, (array) $given ),
			'meta'                => array(
				/**
				 * Filter whether an ability is offered to REST, MCP and AI chat clients.
				 *
				 * @since 1.8.7
				 *
				 * @param bool   $offered Whether clients can see and run it.
				 * @param string $name    Ability name.
				 */
				'public'       => (bool) apply_filters( 'wcb_ability_public', true, $name ),
				// WordPress before 7.1 does not read `public`.
				'show_in_rest' => (bool) apply_filters( 'wcb_ability_public', true, $name ),
				'annotations'  => (array) $row['annotations'],
			),
		);
	}

	/**
	 * Run a row for the current user.
	 *
	 * @param array<string, mixed> $row   Row, see rows().
	 * @param array<string, mixed> $input Validated input.
	 * @return mixed|\WP_Error
	 */
	private static function run( array $row, array $input ) {
		// GET and DELETE bring every value as text.
		$input = (array) rest_sanitize_value_from_schema( $input, $row['input'], 'input' );
		if ( ! empty( $row['confirm'] ) ) {
			unset( $input['confirm'] );
		}

		$wrong = isset( $row['check'] ) ? call_user_func( $row['check'], $input ) : null;
		if ( is_wp_error( $wrong ) ) {
			return $wrong;
		}

		$paged = isset( $row['input']['properties']['per_page'] );
		if ( $paged ) {
			$input += array(
				'page'     => 1,
				'per_page' => AbilityRows::PER_PAGE,
			);
		}
		$asked = $input;

		if ( isset( $row['callback'] ) ) {
			$result = call_user_func( $row['callback'], $input );
			return $paged && is_array( $result ) ? self::listed( $result, $row, $asked ) : $result;
		}

		$previous = array();
		if ( ! empty( $row['previous'] ) ) {
			$before = is_string( $row['previous'] ) ? self::request( 'GET', $row['previous'], $input, true ) : call_user_func( $row['previous'], $input );
			if ( is_wp_error( $before ) ) {
				return $before;
			}
			$previous = array_intersect_key( $before, array_diff_key( $input, array( 'id' => 0 ) ) );
		}

		foreach ( (array) ( $row['send_as'] ?? array() ) as $given => $param ) {
			if ( isset( $input[ $given ] ) ) {
				$input[ $param ] = $input[ $given ];
				unset( $input[ $given ] );
			}
		}

		$result = self::request( $row['rest'][0], $row['rest'][1], $input );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! empty( $row['list'] ) ) {
			$result = array( 'items' => array_values( $result ) );
		}
		$result = self::without( $result, (array) ( $row['hide'] ?? array() ) );
		if ( $paged ) {
			$result = self::listed( self::trimmed( $result, (array) $row['output']['properties'] ), $row, $asked );
		}
		// Numbers read from a table are text; give the types the schema promises.
		$result = (array) rest_sanitize_value_from_schema( $result, $row['output'], 'output' );
		if ( ! empty( $row['previous'] ) ) {
			$result['previous'] = (object) $previous;
		}
		return $result;
	}

	/**
	 * A list from a route with only the fields its output schema names.
	 *
	 * @param array<string|int, mixed>            $result Answer of the route.
	 * @param array<string, array<string, mixed>> $schema Output properties.
	 * @return array<string|int, mixed>
	 */
	private static function trimmed( array $result, array $schema ): array {
		$result = array_intersect_key( $result, $schema );
		foreach ( $result as $key => $rows ) {
			$fields = $schema[ $key ]['items']['properties'] ?? array();
			if ( $fields && is_array( $rows ) ) {
				$result[ $key ] = array_map( static fn( $item ): array => array_intersect_key( (array) $item, $fields ), $rows );
			}
		}
		return $result;
	}

	/**
	 * A list as every list ability answers it: short texts, whether there is more, and where.
	 *
	 * @param array<string|int, mixed> $result Rows and total.
	 * @param array<string, mixed>     $row    Row, see rows().
	 * @param array<string, mixed>     $asked  Input with page and per_page.
	 * @return array<string|int, mixed>
	 */
	private static function listed( array $result, array $row, array $asked ): array {
		foreach ( $result as $key => $items ) {
			foreach ( is_array( $items ) ? $items : array() as $i => $item ) {
				foreach ( (array) ( $row['excerpt'] ?? array() ) as $field ) {
					$text = $item[ $field ] ?? '';
					if ( is_string( $text ) && mb_strlen( $text ) > 200 ) {
						$result[ $key ][ $i ][ $field ] = rtrim( mb_substr( $text, 0, 200 ) ) . '…';
					}
				}
			}
		}
		$result += array( 'has_more' => (int) $asked['page'] * (int) $asked['per_page'] < (int) ( $result['total'] ?? 0 ) );
		if ( isset( $row['more'] ) ) {
			$result['more_url'] = (string) call_user_func( $row['more'], $asked );
		}
		return $result;
	}

	/**
	 * Ask a REST route, in process and as the current user, so its own
	 * validation, permission check and gates apply.
	 *
	 * @param string               $method    HTTP method.
	 * @param string               $route     Route with `{key}` placeholders.
	 * @param array<string, mixed> $input     Values.
	 * @param bool                 $path_only Send only the values the path names.
	 * @return array<string|int, mixed>|\WP_Error
	 */
	private static function request( string $method, string $route, array $input, bool $path_only = false ) {
		$path = (string) preg_replace_callback(
			'/\{(\w+)\}/',
			static function ( array $m ) use ( &$input ): string {
				$value = $input[ $m[1] ] ?? '';
				unset( $input[ $m[1] ] );
				return rawurlencode( (string) $value );
			},
			$route
		);

		$request = new \WP_REST_Request( $method, $path );
		if ( ! $path_only ) {
			'GET' === $method ? $request->set_query_params( $input ) : $request->set_body_params( $input );
		}
		$response = rest_do_request( $request );
		if ( $response->is_error() ) {
			return $response->as_error();
		}
		$data  = (array) $response->get_data();
		$total = $response->get_headers()['X-WP-Total'] ?? null;
		if ( null !== $total && ! array_is_list( $data ) ) {
			// Some routes send the total only as a header.
			$data += array(
				'total' => (int) $total,
				'pages' => (int) ( $response->get_headers()['X-WP-TotalPages'] ?? 1 ),
			);
		}
		return $data;
	}

	/**
	 * A result without some fields, at any depth.
	 *
	 * @param array<string|int, mixed> $data Result.
	 * @param string[]                 $keys Field names to drop.
	 * @return array<string|int, mixed>
	 */
	private static function without( array $data, array $keys ): array {
		if ( ! $keys ) {
			return $data;
		}
		$data = array_diff_key( $data, array_flip( $keys ) );
		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) ) {
				$data[ $key ] = self::without( $value, $keys );
			}
		}
		return $data;
	}
}
