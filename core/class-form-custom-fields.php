<?php
/**
 * Shared renderer + initial-state helper for filter-driven custom fields
 * across Career Board's form blocks.
 *
 * Forms in this plugin expose a filter family for site owners / Pro Field
 * Builder to inject custom fields:
 *   - wcb_job_form_fields          (post-a-job)
 *   - wcb_application_form_fields_groups (apply form)
 *   - wcb_company_form_fields      (company profile)
 *   - wcb_candidate_form_fields    (candidate profile)
 *   - wcb_resume_form_fields       (resume builder family)
 *
 * Each filter returns an array of groups in the shape:
 *
 *   array(
 *     array(
 *       'id'     => 'partner',
 *       'label'  => 'Partner association',
 *       'fields' => array(
 *         array(
 *           'key'         => '_wcb_partner_id',
 *           'label'       => 'Partner',
 *           'type'        => 'text|textarea|email|tel|url|number|date|select|checkbox|radio|multiselect',
 *           'required'    => true|false,
 *           'placeholder' => 'optional',
 *           'description' => 'optional hint',
 *           'options'     => array( 'val' => 'label' ),
 *         ),
 *       ),
 *     ),
 *   )
 *
 * This helper:
 *   - Validates the group shape.
 *   - Outputs Interactivity-API-bound inputs that two-way bind into
 *     state.customFields via the supplied `updateCustomField` action.
 *   - Provides load_values() to seed initial state from existing post meta.
 *
 * @package WP_Career_Board
 * @since   1.1.1
 */

declare( strict_types=1 );

namespace WCB\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Static helper used by every form block that opens a custom-field filter.
 *
 * @since 1.1.1
 */
final class FormCustomFields {

	/**
	 * Field types whose answer is a web address: checked on save, shown as a link.
	 *
	 * The one list every surface reads (validation, sanitising, display).
	 *
	 * @since 1.8.5
	 * @var string[]
	 */
	public const LINK_TYPES = array( 'url', 'video_url', 'file' );

	/**
	 * Field types answered from the field's own choices, after normalise_field().
	 *
	 * @since 1.8.5
	 * @var string[]
	 */
	public const CHOICE_TYPES = array( 'select', 'radio', 'multiselect' );

	/**
	 * Most pieces split_choices() reads from one answer.
	 *
	 * @since 1.8.5
	 * @var int
	 */
	public const MAX_CHOICE_PARTS = 200;

	/**
	 * Whether a field type's answer is a web address.
	 *
	 * @since 1.8.5
	 *
	 * @param string $type Field type.
	 * @return bool
	 */
	public static function is_link_type( string $type ): bool {
		return in_array( $type, self::LINK_TYPES, true );
	}

	/**
	 * A multi-choice answer as its list of choices.
	 *
	 * Answers are stored comma-joined, and a choice may itself hold a comma
	 * ("Dallas, TX"), so a stored value is matched against the field's own
	 * choices, longest first, instead of being cut at every comma. Fragments
	 * that match no choice are kept as typed; with no choices it is a plain split.
	 *
	 * The value can come from a guest request, so the work is bounded: with
	 * choices, at most as many pieces as every choice ticked can make (each
	 * choice plus the commas inside it, plus a margin), a size the site owner's
	 * field sets, not the request; without choices, MAX_CHOICE_PARTS. The rest
	 * is dropped, and a join only spans as many commas as the longest choice holds.
	 *
	 * @since 1.8.5
	 * @since 1.8.6 The cap counts the commas inside choices, so a long list of
	 *              "Town, ST" choices no longer loses its last ticks.
	 *
	 * @param mixed                $value   Array of choices, or the stored comma-joined string.
	 * @param array<string,string> $options The field's choices, value => label.
	 * @return string[]
	 */
	public static function split_choices( mixed $value, array $options = array() ): array {
		$cap = $options
			? count( $options ) + array_sum( array_map( static fn ( $choice ): int => substr_count( (string) $choice, ',' ), array_keys( $options ) ) ) + 20
			: self::MAX_CHOICE_PARTS;
		if ( is_array( $value ) ) {
			$items = array_map( static fn ( $v ): string => trim( is_scalar( $v ) ? (string) $v : '' ), array_slice( $value, 0, $cap ) );
			return array_values( array_filter( $items, static fn ( string $v ): bool => '' !== $v ) );
		}
		// The limit keeps the unread rest in one last piece, which is dropped.
		$parts = array_slice( explode( ',', is_scalar( $value ) ? (string) $value : '', $cap + 1 ), 0, $cap );
		if ( ! $options ) {
			return array_values( array_filter( array_map( 'trim', $parts ), static fn ( string $v ): bool => '' !== $v ) );
		}
		$known = array_flip( array_map( 'strval', array_keys( $options ) ) );
		$width = max( array_map( static fn ( $choice ): int => substr_count( (string) $choice, ',' ), array_keys( $options ) ) );
		$items = array();
		$count = count( $parts );
		$next  = 0;
		for ( $i = 0; $i < $count; $i = $next ) {
			$next = $i + 1;
			$item = trim( $parts[ $i ] );
			for ( $j = min( $count, $i + $width + 1 ); $j > $next; --$j ) {
				$joined = trim( implode( ',', array_slice( $parts, $i, $j - $i ) ) );
				if ( isset( $known[ $joined ] ) ) {
					$item = $joined;
					$next = $j;
					break;
				}
			}
			if ( '' !== $item ) {
				$items[] = $item;
			}
		}
		return $items;
	}

	/**
	 * Render the job field groups of every board a job form can pick.
	 *
	 * Each group is printed once, with the boards it shows on in its
	 * `groupBoards` context, and hidden unless the form's selected board is
	 * one of them, so switching board in the picker swaps the groups without
	 * a reload (Basecamp 10439586892). The form's store needs an
	 * `isGroupOnBoard` getter, seeded server-side with {@see self::group_on_board()}.
	 *
	 * @since 1.8.2
	 *
	 * @param int[]  $board_ids Boards the form can post to.
	 * @param string $update_fn JS action bound on input.
	 * @param string $id_prefix DOM id prefix.
	 * @param int    $owner_id  Job being edited (0 = new).
	 * @return int[] Boards that have at least one group.
	 */
	public static function render_job_groups_by_board( array $board_ids, string $update_fn, string $id_prefix, int $owner_id = 0 ): array {
		$groups = array();
		$boards = array();
		foreach ( array_unique( array_map( 'intval', $board_ids ) ) as $board_id ) {
			foreach ( (array) apply_filters( 'wcb_job_form_fields', array(), $board_id ) as $group ) {
				$key              = isset( $group['id'] ) ? 'g' . $group['id'] : md5( (string) wp_json_encode( $group ) );
				$groups[ $key ]   = $group;
				$boards[ $key ][] = $board_id;
			}
		}
		foreach ( $groups as $key => $group ) {
			printf( '<div data-wp-context="%s" data-wp-bind--hidden="!state.isGroupOnBoard">', esc_attr( (string) wp_json_encode( array( 'groupBoards' => $boards[ $key ] ) ) ) );
			self::render_groups( array( $group ), $update_fn, $id_prefix, $owner_id );
			echo '</div>';
		}
		return $boards ? array_values( array_unique( array_merge( ...array_values( $boards ) ) ) ) : array();
	}

	/**
	 * Server half of a job form's `isGroupOnBoard` getter.
	 *
	 * @since 1.8.2
	 *
	 * @param int $board_id The form's selected board.
	 * @return bool
	 */
	public static function group_on_board( int $board_id ): bool {
		$context = wp_interactivity_get_context();
		return in_array( $board_id, (array) ( $context['groupBoards'] ?? array() ), true );
	}

	/**
	 * Output Interactivity-API-bound markup for an array of field groups.
	 *
	 * The one renderer for every custom-field form, the apply form included.
	 *
	 * @since 1.1.1
	 *
	 * @param array<int, array<string, mixed>> $groups    Field groups from a filter.
	 * @param string                           $update_fn JS action name to bind on input
	 *                                                    (default: updateCustomField).
	 * @param string                           $id_prefix DOM id prefix to keep ids stable
	 *                                                    when multiple forms render on
	 *                                                    one page (default: wcb-custom).
	 * @param int                              $owner_id  Post / user id to pre-fill from.
	 *                                                    Only the `radio` field type needs
	 *                                                    this — it has no single element to
	 *                                                    two-way bind, so the saved option's
	 *                                                    `checked` is set server-side. Other
	 *                                                    types pre-fill via the form's seeded
	 *                                                    state.customFields. 0 = create mode.
	 * @param string                           $reader    'post_meta' | 'user_meta' for the
	 *                                                    radio pre-fill lookup.
	 * @return void
	 */
	public static function render_groups( array $groups, string $update_fn = 'updateCustomField', string $id_prefix = 'wcb-custom', int $owner_id = 0, string $reader = 'post_meta' ): void {
		if ( empty( $groups ) ) {
			return;
		}

		// radio and multiselect both need a server-side pre-fill (see the
		// $owner_id doc above) — neither has a single element to two-way
		// bind. Skip the meta read entirely when no group contains one.
		$values        = array();
		$needs_prefill = false;
		foreach ( $groups as $group ) {
			if ( ! is_array( $group ) || empty( $group['fields'] ) || ! is_array( $group['fields'] ) ) {
				continue;
			}
			foreach ( $group['fields'] as $field ) {
				// normalise_field(), not normalise_type(): a checkbox with choices
				// is a multi-choice field and needs the pre-fill too.
				$field_type = is_array( $field ) ? self::normalise_field( $field )['type'] : '';
				if ( 'radio' === $field_type || 'multiselect' === $field_type ) {
					$needs_prefill = true;
					break 2;
				}
			}
		}
		if ( $needs_prefill && $owner_id > 0 ) {
			$values = self::load_values( $groups, $owner_id, $reader );
		}

		echo '<div class="wcb-form-custom-fields">';
		foreach ( $groups as $group ) {
			if ( ! is_array( $group ) || empty( $group['fields'] ) || ! is_array( $group['fields'] ) ) {
				continue;
			}

			if ( ! empty( $group['label'] ) ) {
				echo '<h3 class="wcb-form-custom-fields__heading">' . esc_html( (string) $group['label'] ) . '</h3>';
			}

			foreach ( $group['fields'] as $field ) {
				if ( ! is_array( $field ) ) {
					continue;
				}
				$normalised = self::normalise_field( $field );
				if ( '' === $normalised['key'] || '' === $normalised['type'] ) {
					continue;
				}
				self::render_field( $normalised, $update_fn, $id_prefix, $values[ $normalised['key'] ] ?? '' );
			}
		}
		echo '</div>';
	}

	/**
	 * Required fields left empty, as key => label.
	 *
	 * @since 1.8.0
	 *
	 * @param array<int, array<string, mixed>> $groups Field groups.
	 * @param array<string, mixed>             $values Submitted values.
	 * @return array<string, string>
	 */
	public static function missing_required( array $groups, array $values ): array {
		$missing = array();
		foreach ( $groups as $group ) {
			foreach ( (array) ( is_array( $group ) ? ( $group['fields'] ?? array() ) : array() ) as $field ) {
				if ( ! is_array( $field ) || empty( $field['required'] ) ) {
					continue;
				}
				$field = self::normalise_field( $field );
				$key   = $field['key'];
				if ( '' === $key ) {
					continue;
				}
				$value = $values[ $key ] ?? ( $values[ $key . '__from' ] ?? ( $values[ $key . '__min' ] ?? '' ) );
				$value = self::choice_value( $field, $value );
				$empty = is_array( $value ) ? ! array_filter( $value, static fn ( $v ): bool => '' !== trim( (string) $v ) ) : '' === trim( (string) $value ) || ( 'checkbox' === $field['type'] && in_array( strtolower( (string) $value ), array( '0', 'false', 'off' ), true ) );
				if ( $empty ) {
					$missing[ $key ] = '' !== $field['label'] ? $field['label'] : $key;
				}
			}
		}
		return $missing;
	}

	/**
	 * The error for required fields left empty, or null when none are.
	 *
	 * One answer for every form: jobs, companies, candidates, resumes and
	 * application questions. Values already saved count, so a partial
	 * update does not have to resubmit every field.
	 *
	 * @since 1.8.2
	 *
	 * @param array<int, array<string, mixed>> $groups     Field groups the form shows.
	 * @param array<string, mixed>             $submitted  Submitted values.
	 * @param int                              $owner_id   Record being updated, 0 on create.
	 * @param string                           $reader     'post_meta' | 'user_meta'.
	 * @param string                           $key_prefix Meta key prefix the values use.
	 * @return \WP_Error|null
	 */
	public static function required_error( array $groups, array $submitted, int $owner_id = 0, string $reader = 'post_meta', string $key_prefix = '' ): ?\WP_Error {
		$stored  = self::load_values( $groups, $owner_id, $reader, $key_prefix );
		$refused = self::refused_answer( $groups, $submitted, $stored );
		if ( $refused ) {
			return $refused;
		}
		$missing = self::missing_required( $groups, array_merge( $stored, $submitted ) );
		if ( ! $missing ) {
			return null;
		}
		return new \WP_Error(
			'wcb_required_fields',
			/* translators: %s: comma-separated field labels. */
			sprintf( __( 'Please answer: %s', 'wp-career-board' ), implode( ', ', $missing ) ),
			array(
				'status' => 400,
				'fields' => array_keys( $missing ),
			)
		);
	}

	/**
	 * Refuse an answer the field cannot hold, instead of saving it empty.
	 *
	 * @since 1.8.4
	 * @since 1.8.7 Numbers, emails and dates too, and both halves of a range. Public:
	 *              an import checks one value without asking for the required ones.
	 *
	 * @param array<int, array<string, mixed>> $groups    Field groups the form shows.
	 * @param array<string, mixed>             $submitted Submitted values.
	 * @param array<string, string>            $stored    What is saved now, as load_values() returns it.
	 * @return \WP_Error|null
	 */
	public static function refused_answer( array $groups, array $submitted, array $stored = array() ): ?\WP_Error {
		foreach ( $groups as $group ) {
			foreach ( (array) ( is_array( $group ) ? ( $group['fields'] ?? array() ) : array() ) as $raw_field ) {
				if ( ! is_array( $raw_field ) ) {
					continue;
				}
				$field = self::normalise_field( $raw_field );
				$parts = array( $field['key'] => $field['type'] );
				if ( 'date_range' === $field['type'] ) {
					$parts = array_fill_keys( array( $field['key'] . '__from', $field['key'] . '__to' ), 'date' );
				} elseif ( 'salary_range' === $field['type'] ) {
					$parts = array_fill_keys( array( $field['key'] . '__min', $field['key'] . '__max' ), 'number' );
				}
				$checks = array();
				foreach ( $parts as $key => $type ) {
					$checks[] = self::why_refused( $type, $submitted[ $key ] ?? '' );
				}
				if ( 2 === count( $parts ) ) {
					$checks[] = self::why_reversed( $parts, $submitted, $stored );
				}
				foreach ( $checks as $why ) {
					if ( '' !== $why ) {
						return new \WP_Error(
							'rest_invalid_param',
							/* translators: 1: field label, 2: the sentence explaining what the answer looks like. */
							sprintf( __( '%1$s: %2$s', 'wp-career-board' ), '' !== $field['label'] ? $field['label'] : $field['key'], $why ),
							array(
								'status' => 400,
								'fields' => array( $field['key'] ),
							)
						);
					}
				}
			}
		}
		return null;
	}

	/**
	 * Why a range is refused: its end is before its start, or its top below its bottom.
	 *
	 * A half that was not sent is read from what is stored. A range sent back
	 * unchanged is left alone, so an old one never blocks the rest of the form.
	 *
	 * @since 1.8.7
	 *
	 * @param array<string, string> $parts     The two sub-keys, first half first, with their type.
	 * @param array<string, mixed>  $submitted Submitted values.
	 * @param array<string, string> $stored    What is saved now.
	 * @return string The reason, or '' when the range is fine.
	 */
	private static function why_reversed( array $parts, array $submitted, array $stored ): string {
		$type   = (string) reset( $parts );
		$halves = array();
		$new    = false;
		foreach ( array_keys( $parts ) as $key ) {
			$raw      = $submitted[ $key ] ?? '';
			$was      = (string) ( $stored[ $key ] ?? '' );
			$half     = array_key_exists( $key, $submitted ) ? self::sanitise_value( $type, is_scalar( $raw ) ? (string) $raw : '' ) : $was;
			$new      = $new || $half !== $was;
			$halves[] = $half;
		}
		if ( ! $new || '' === $halves[0] || '' === $halves[1] ) {
			return '';
		}
		if ( 'date' === $type ) {
			return $halves[1] < $halves[0] ? __( 'The end date is before the start date.', 'wp-career-board' ) : '';
		}
		return (float) $halves[1] < (float) $halves[0] ? __( 'The highest amount is below the lowest.', 'wp-career-board' ) : '';
	}

	/**
	 * What a link, number, email or date answer should look like, when this one
	 * does not. Empty for a good answer, no answer, and every other type.
	 *
	 * @param string $type  Field type.
	 * @param mixed  $value Submitted value.
	 * @return string
	 */
	private static function why_refused( string $type, mixed $value ): string {
		if ( self::is_link_type( $type ) ) {
			return is_string( $value ) && Text::is_refused_url( $value ) ? Text::web_url_error() : '';
		}
		$hints = array(
			'number' => __( 'Enter a number, like 1500 or 1.5.', 'wp-career-board' ),
			'email'  => __( 'Enter an email address, like name@example.com.', 'wp-career-board' ),
			'date'   => __( 'Enter a date that exists, as year-month-day, like 2027-03-31.', 'wp-career-board' ),
		);
		if ( ! isset( $hints[ $type ] ) || ( is_scalar( $value ) ? '' === trim( (string) $value ) : ! $value ) ) {
			return '';
		}
		return '' === self::sanitise_value( $type, is_scalar( $value ) ? (string) $value : '' ) ? $hints[ $type ] : '';
	}

	/**
	 * The parts of a typed answer that are not choices of its field.
	 *
	 * Forms drop such an answer; an import reports it, so a stored answer is
	 * not emptied without a word. Empty for every other type.
	 *
	 * @since 1.8.7
	 *
	 * @param array<int, array<string, mixed>> $groups Field groups the form shows.
	 * @param string                           $key    Field key.
	 * @param string                           $value  Answer; several choices comma-joined.
	 * @return array{label:string,unknown:string[]}
	 */
	public static function unknown_choices( array $groups, string $key, string $value ): array {
		foreach ( $groups as $group ) {
			foreach ( (array) ( is_array( $group ) ? ( $group['fields'] ?? array() ) : array() ) as $raw_field ) {
				$field = self::normalise_field( (array) $raw_field );
				if ( sanitize_key( $key ) !== $field['key'] || ! in_array( $field['type'], self::CHOICE_TYPES, true ) || ! $field['options'] ) {
					continue;
				}
				$items = 'multiselect' === $field['type'] ? self::split_choices( $value, $field['options'] ) : array( $value );
				return array(
					'label'   => '' !== $field['label'] ? $field['label'] : $field['key'],
					// Only commas is no choice either.
					'unknown' => array_values( array_diff( $items ? $items : array( $value ), array_map( 'strval', array_keys( $field['options'] ) ) ) ),
				);
			}
		}
		return array(
			'label'   => '',
			'unknown' => array(),
		);
	}

	/**
	 * Drop answers that are not one of a choice field's options.
	 *
	 * Select, radio and multi-choice answers must be one of the field's own
	 * choices; anything else (a hand-crafted request, a stale form) is
	 * treated as unanswered. Other field types pass through unchanged.
	 *
	 * @since 1.8.0
	 *
	 * @param array{type:string,options:array<string,string>} $field Normalised field.
	 * @param mixed                                          $value Submitted value.
	 * @return mixed
	 */
	private static function choice_value( array $field, mixed $value ): mixed {
		if ( ! in_array( $field['type'], self::CHOICE_TYPES, true ) || ! $field['options'] ) {
			return $value;
		}
		$choices = array_map( 'strval', array_keys( $field['options'] ) );
		if ( 'multiselect' === $field['type'] ) {
			return array_values( array_intersect( self::split_choices( $value, $field['options'] ), $choices ) );
		}
		return is_scalar( $value ) && in_array( (string) $value, $choices, true ) ? (string) $value : '';
	}

	/**
	 * Coerce a field definition to the canonical {key,type,label,...}
	 * shape regardless of source. Accepts both the apply-form's
	 * documented contract (`key`/`type`) and Pro Field Builder's
	 * DB-row shape (`field_key`/`field_type`) so the renderer is
	 * defensive against any future hook.
	 *
	 * The one place a field's type is decided: a Field Builder "checkbox"
	 * with choices comes back as `multiselect`, so forms, display and the
	 * Pro job filters all treat it the same way.
	 *
	 * @since 1.1.1
	 * @since 1.8.5 Public, for the Pro job filters.
	 *
	 * @param array<string, mixed> $field Raw field row.
	 * @return array{key:string,type:string,label:string,required:bool,placeholder:string,description:string,options:array<string,string>,prefix:string,suffix:string}
	 */
	public static function normalise_field( array $field ): array {
		$key  = (string) ( $field['key'] ?? $field['field_key'] ?? '' );
		$type = (string) ( $field['type'] ?? $field['field_type'] ?? '' );

		// Options can come as JSON string (DB row) or array (filter contract).
		$raw_options = $field['options'] ?? array();
		if ( is_string( $raw_options ) && '' !== trim( $raw_options ) ) {
			$decoded     = json_decode( $raw_options, true );
			$raw_options = is_array( $decoded ) ? $decoded : array();
		}
		if ( ! is_array( $raw_options ) ) {
			$raw_options = array();
		}

		$options = self::normalise_options( $raw_options );
		$type    = self::normalise_type( $type );
		// A Field Builder "checkbox" with choices is a multi-choice question
		// (tick any of Day / Night), not a single on/off box.
		if ( 'checkbox' === $type && $options ) {
			$type = 'multiselect';
		}

		return array(
			'key'         => sanitize_key( $key ),
			'type'        => $type,
			'label'       => (string) ( $field['label'] ?? '' ),
			'required'    => ! empty( $field['required'] ),
			'placeholder' => (string) ( $field['placeholder'] ?? '' ),
			'description' => (string) ( $field['description'] ?? '' ),
			'options'     => $options,
			// Number fields only: shown around the answer, "$" 500 "per year".
			'prefix'      => sanitize_text_field( (string) ( $field['prefix'] ?? '' ) ),
			'suffix'      => sanitize_text_field( (string) ( $field['suffix'] ?? '' ) ),
		);
	}

	/**
	 * Convert a field's raw options to a value => label map.
	 *
	 * The Pro Field Builder stores choices as a flat list (['Alpha','Beta']),
	 * while the filter contract documented above uses a value => label map.
	 * Every renderer of a `select`/`radio`/`multiselect` field must call this
	 * first, or a flat list's numeric array index ends up as the stored
	 * answer instead of the choice itself.
	 *
	 * @since 1.8.0
	 *
	 * @param array<int|string,mixed> $raw_options Raw options from a field's filter/DB row.
	 * @return array<string,string> Value => label.
	 */
	public static function normalise_options( array $raw_options ): array {
		if ( array_is_list( $raw_options ) && array() !== $raw_options ) {
			$flat = array_map( 'strval', $raw_options );
			return array_combine( $flat, $flat );
		}
		return array_map( 'strval', $raw_options );
	}

	/**
	 * Map Pro Field Builder type slugs to the renderer's canonical vocabulary.
	 *
	 * The Field Builder DB stores `multi_select` (underscore); the renderer's
	 * historical contract uses `multiselect`. Other Field Builder types
	 * (date_range, salary_range, video_url, file, location, repeater,
	 * conditional) pass through unchanged and are handled by render_field().
	 *
	 * @since 1.4.5
	 *
	 * @param string $type Raw field type.
	 * @return string Canonical type.
	 */
	private static function normalise_type( string $type ): string {
		return 'multi_select' === $type ? 'multiselect' : $type;
	}

	/**
	 * Render a single field definition with type-aware controls.
	 *
	 * @since 1.1.1
	 *
	 * @param array<string, mixed> $field         Field definition.
	 * @param string               $update_fn     JS action name.
	 * @param string               $id_prefix     DOM id prefix.
	 * @param string               $current_value Saved value, used by the
	 *                                            `radio` and `multiselect`
	 *                                            types to set the matching
	 *                                            option(s) `checked`
	 *                                            server-side (multiselect is a
	 *                                            comma-separated list). Empty
	 *                                            in create mode and for every
	 *                                            other type.
	 * @return void
	 */
	private static function render_field( array $field, string $update_fn, string $id_prefix, string $current_value = '' ): void {
		$key    = (string) $field['key'];
		$type   = (string) $field['type'];
		$dom_id = $id_prefix . '-' . $key;

		$required_attr    = ! empty( $field['required'] ) ? ' required aria-required="true"' : '';
		$placeholder_attr = '' !== (string) $field['placeholder']
			? ' placeholder="' . esc_attr( (string) $field['placeholder'] ) . '"'
			: '';

		echo '<div class="wcb-form-field wcb-form-field--custom wcb-form-field--' . esc_attr( $type ) . '">';

		// Checkbox renders its label inline (after the box) — a lone label
		// above an empty checkbox reads as broken. Radio renders a group
		// label as a <span> (a <label for> can only target one input, not a
		// radio group). Every other type keeps the standard <label for>.
		// A choice group (radio, multi-choice) is named by a span its group
		// element points at with aria-labelledby: a <label for> can only
		// target one input.
		$is_group = 'radio' === $type || 'multiselect' === $type;
		if ( ! empty( $field['label'] ) && 'checkbox' !== $type ) {
			if ( $is_group ) {
				echo '<span class="wcb-form-label" id="' . esc_attr( $dom_id . '-label' ) . '">';
			} else {
				echo '<label class="wcb-form-label" for="' . esc_attr( $dom_id ) . '">';
			}
			echo esc_html( (string) $field['label'] );
			if ( ! empty( $field['required'] ) ) {
				echo ' <span class="wcb-required" aria-hidden="true">*</span>';
			}
			echo $is_group ? '</span>' : '</label>';
		}

		$value_bind = 'data-wp-bind--value="state.customFields.' . $key . '"';

		/*
		 * EscapeOutput is disabled for the field-render branches below. Every
		 * interpolated value is provably safe: $dom_id / $update_fn / $key go
		 * through esc_attr (and $key is already sanitize_key'd in
		 * normalise_field); $value_bind embeds that same sanitized $key;
		 * $required_attr and $placeholder_attr are literal-ternary strings
		 * ($placeholder_attr's only variable is wrapped in esc_attr at
		 * assignment). The sniff can't trace those across the concatenation,
		 * and a single-line phpcs:ignore can't cover these multi-line echoes.
		 */
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped
		if ( 'checkbox' === $type ) {
			// Boolean field. data-wp-bind--checked drives the box from
			// state.customFields[ key ]; save_values() persists '1' / '' so
			// the bound value stays JS-falsy when off (the string '0' is
			// truthy in JS, '' is not). Reuses the .wcb-checkbox-label
			// pattern the job forms already use — styled in the shared
			// frontend-components.css so it renders consistently wherever
			// this renderer is embedded (jobs, company, resume, application).
			echo '<label class="wcb-checkbox-label" for="' . esc_attr( $dom_id ) . '">';
			echo '<input type="checkbox" id="' . esc_attr( $dom_id ) . '" class="wcb-field" value="1"'
				. ' data-wp-on--change="actions.' . esc_attr( $update_fn ) . '"'
				. ' data-wcb-field="' . esc_attr( $key ) . '"'
				. ' data-wp-bind--checked="state.customFields.' . esc_attr( $key ) . '"'
				. $required_attr . ' />';
			echo '<span>' . esc_html( (string) $field['label'] );
			if ( ! empty( $field['required'] ) ) {
				echo ' <span class="wcb-required" aria-hidden="true">*</span>';
			}
			echo '</span></label>';
		} elseif ( 'textarea' === $type ) {
			echo '<textarea id="' . esc_attr( $dom_id ) . '" class="wcb-field" rows="4"'
				. ' data-wp-on--input="actions.' . esc_attr( $update_fn ) . '"'
				. ' data-wcb-field="' . esc_attr( $key ) . '"'
				. ' ' . $value_bind
				. $placeholder_attr . $required_attr . '></textarea>';
		} elseif ( 'select' === $type && ! empty( $field['options'] ) && is_array( $field['options'] ) ) {
			echo '<select id="' . esc_attr( $dom_id ) . '" class="wcb-field"'
				. ' data-wp-on--change="actions.' . esc_attr( $update_fn ) . '"'
				. ' data-wcb-field="' . esc_attr( $key ) . '"'
				. ' ' . $value_bind
				. $required_attr . '>';
			echo '<option value="">' . esc_html__( 'Select…', 'wp-career-board' ) . '</option>';
			foreach ( $field['options'] as $val => $label ) {
				echo '<option value="' . esc_attr( (string) $val ) . '">' . esc_html( (string) $label ) . '</option>';
			}
			echo '</select>';
		} elseif ( 'radio' === $type && ! empty( $field['options'] ) && is_array( $field['options'] ) ) {
			// A radio group has no single element to two-way bind, so it
			// doesn't use data-wp-bind. The browser keeps the group mutually
			// exclusive (shared `name`), data-wp-on--change pushes the picked
			// value into state.customFields via updateCustomField (radio hits
			// the same target.value path as text/select), and the saved
			// option's `checked` is set server-side from $current_value.
			echo '<div class="wcb-radio-group" role="radiogroup" aria-labelledby="' . esc_attr( $dom_id . '-label' ) . '">';
			$radio_index = 0;
			foreach ( $field['options'] as $val => $label ) {
				$radio_id      = $dom_id . '-' . $radio_index;
				$radio_checked = ( (string) $val === $current_value ) ? ' checked' : '';
				echo '<label class="wcb-radio-label" for="' . esc_attr( $radio_id ) . '">';
				echo '<input type="radio" id="' . esc_attr( $radio_id ) . '" class="wcb-field"'
					. ' name="' . esc_attr( $dom_id ) . '"'
					. ' value="' . esc_attr( (string) $val ) . '"'
					. ' data-wp-on--change="actions.' . esc_attr( $update_fn ) . '"'
					. ' data-wcb-field="' . esc_attr( $key ) . '"'
					. $radio_checked . $required_attr . ' />';
				echo '<span>' . esc_html( (string) $label ) . '</span>';
				echo '</label>';
				++$radio_index;
			}
			echo '</div>';
		} elseif ( 'multiselect' === $type && ! empty( $field['options'] ) && is_array( $field['options'] ) ) {
			// Multiple-choice checkbox group. Like radio it has no single
			// element to two-way bind: each box carries data-wcb-multi so
			// updateCustomField collects every checked sibling sharing the
			// field key into an array, and the saved options are `checked`
			// server-side from the comma-separated $current_value.
			// save_values() stores the result back as a CSV string, keeping
			// the single-meta-value model intact.
			$ms_selected = self::split_choices( $current_value, $field['options'] );
			echo '<div class="wcb-multiselect-group" role="group" aria-labelledby="' . esc_attr( $dom_id . '-label' ) . '">';
			$ms_index = 0;
			foreach ( $field['options'] as $val => $label ) {
				$ms_id      = $dom_id . '-' . $ms_index;
				$ms_checked = in_array( (string) $val, $ms_selected, true ) ? ' checked' : '';
				echo '<label class="wcb-checkbox-label" for="' . esc_attr( $ms_id ) . '">';
				echo '<input type="checkbox" id="' . esc_attr( $ms_id ) . '" class="wcb-field"'
					. ' value="' . esc_attr( (string) $val ) . '"'
					. ' data-wp-on--change="actions.' . esc_attr( $update_fn ) . '"'
					. ' data-wcb-field="' . esc_attr( $key ) . '"'
					. ' data-wcb-multi="1"'
					. $ms_checked . ' />';
				echo '<span>' . esc_html( (string) $label ) . '</span>';
				echo '</label>';
				++$ms_index;
			}
			echo '</div>';
		} elseif ( 'date_range' === $type || 'salary_range' === $type ) {
			// Composite two-part field. Each part is a normal scalar input bound
			// to a sub-key (key__from/key__to or key__min/key__max) so the
			// generic updateCustomField action handles it with no per-form JS.
			// save_values() recombines the parts into one JSON meta value and
			// load_values() splits them back out for pre-fill.
			$parts     = 'date_range' === $type
				? array(
					'from' => __( 'From', 'wp-career-board' ),
					'to'   => __( 'To', 'wp-career-board' ),
				)
				: array(
					'min' => __( 'Min', 'wp-career-board' ),
					'max' => __( 'Max', 'wp-career-board' ),
				);
			$part_type = 'date_range' === $type ? 'date' : 'number';
			echo '<div class="wcb-field-range wcb-field-range--' . esc_attr( $type ) . '">';
			$range_first = true;
			foreach ( $parts as $part => $part_label ) {
				$sub = $key . '__' . $part;
				echo '<label class="wcb-field-range__part">';
				echo '<span class="wcb-field-range__label">' . esc_html( (string) $part_label ) . '</span>';
				echo '<input type="' . esc_attr( $part_type ) . '" id="' . esc_attr( $dom_id . '-' . $part ) . '" class="wcb-field"'
					. ' data-wp-on--input="actions.' . esc_attr( $update_fn ) . '"'
					. ' data-wcb-field="' . esc_attr( $sub ) . '"'
					. ' data-wp-bind--value="state.customFields.' . esc_attr( $sub ) . '"'
					. ( $range_first ? $required_attr : '' ) . ' />';
				echo '</label>';
				$range_first = false;
			}
			echo '</div>';
		} elseif ( 'repeater' === $type ) {
			// Repeater-lite: one entry per line. save_values() converts the lines
			// to a JSON array and load_values() joins them back, so the value is a
			// real multi-row array without needing a per-form dynamic-row script.
			echo '<textarea id="' . esc_attr( $dom_id ) . '" class="wcb-field" rows="4"'
				. ' data-wp-on--input="actions.' . esc_attr( $update_fn ) . '"'
				. ' data-wcb-field="' . esc_attr( $key ) . '"'
				. ' ' . $value_bind
				. $placeholder_attr . $required_attr . '></textarea>';
			echo '<span class="wcb-field-hint">' . esc_html__( 'Enter one entry per line.', 'wp-career-board' ) . '</span>';
		} else {
			// Scalar inputs. video_url/file map to a URL control; location is a
			// free-text place field; tel/number/date/email use their native type;
			// everything else (incl. conditional) falls back to text.
			$type_map   = array(
				'video_url' => 'url',
				'file'      => 'url',
				'location'  => 'text',
			);
			$resolved   = $type_map[ $type ] ?? $type;
			$allowed    = array( 'text', 'email', 'tel', 'url', 'number', 'date' );
			$input_type = in_array( $resolved, $allowed, true ) ? $resolved : 'text';
			// A web address is a text input: the browser's url check rejects a bare
			// domain the server accepts, so @wcb/fields checks it with the server rule.
			echo '<input type="' . esc_attr( 'url' === $input_type ? 'text' : $input_type ) . '"'
				. ( 'url' === $input_type ? ' inputmode="url"' : '' )
				. ' id="' . esc_attr( $dom_id ) . '" class="wcb-field"'
				. ' data-wp-on--input="actions.' . esc_attr( $update_fn ) . '"'
				. ' data-wcb-field="' . esc_attr( $key ) . '"'
				. ' ' . $value_bind
				. $placeholder_attr . $required_attr . ' />';
			if ( 'url' === $input_type ) {
				wp_enqueue_script_module( '@wcb/fields' );
				// Shown while @wcb/fields marks the input aria-invalid; the save drops the value.
				echo '<p class="wcb-field-error wcb-field-error--url" id="' . esc_attr( $dom_id . '-error' ) . '">' . esc_html__( 'Enter a full web address, like https://example.com', 'wp-career-board' ) . '</p>';
			}
			if ( 'file' === $type ) {
				echo '<span class="wcb-field-hint">' . esc_html__( 'Paste a link to your file.', 'wp-career-board' ) . '</span>';
			}
		}
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped

		if ( ! empty( $field['description'] ) ) {
			echo '<span class="wcb-field-hint">' . esc_html( (string) $field['description'] ) . '</span>';
		}

		echo '</div>';
	}

	/**
	 * Refuse answers to fields the form does not have. save_values() leaves those
	 * out, which suits a page opened before a field was removed, but hides a
	 * mistyped key from an AI tool.
	 *
	 * @since 1.9.0
	 *
	 * @param array<int, array<string, mixed>> $groups Field-group definitions.
	 * @param array<string, mixed>             $values Submitted values.
	 * @return \WP_Error|null
	 */
	public static function unknown_keys( array $groups, array $values ): ?\WP_Error {
		$known = array();
		foreach ( $groups as $group ) {
			foreach ( (array) ( $group['fields'] ?? array() ) as $field ) {
				$known[] = self::normalise_field( (array) $field )['key'];
			}
		}
		$unknown = array_diff( array_map( 'strval', array_keys( $values ) ), $known );
		return $unknown ? new \WP_Error(
			'rest_invalid_param',
			/* translators: %s: field keys. */
			sprintf( __( 'The form has no field with this key: %s. Nothing was changed.', 'wp-career-board' ), implode( ', ', $unknown ) ),
			array( 'status' => 400 )
		) : null;
	}

	/**
	 * Persist submitted custom-field values to the owning post / user meta.
	 *
	 * The accepted shape is what every form's view.js sends in its submit
	 * body: an associative array keyed by sanitised field_key, with scalar
	 * values. Boolean checkbox values are coerced to '0' / '1'.
	 *
	 * Each value is also pushed through the `wcb_save_custom_field` filter
	 * so add-ons can validate / transform / reject specific keys without
	 * having to fork the renderer.
	 *
	 * @since 1.1.1
	 *
	 * @since 1.7.1 Added $key_prefix so callers with their own meta-key
	 *              convention (the applications endpoint writes
	 *              `_wcb_application_field_<key>`) can reuse this writer
	 *              instead of hand-rolling a second sanitiser.
	 *
	 * @param array<int, array<string, mixed>> $groups     Field-group definitions.
	 * @param int                              $owner_id   Post / user / row id to save into.
	 * @param array<string, mixed>             $values     Submitted values (untrusted).
	 * @param string                           $writer     'post_meta' | 'user_meta'.
	 * @param string                           $key_prefix Prepended to the meta key after sanitisation.
	 * @return int Number of values persisted.
	 */
	public static function save_values( array $groups, int $owner_id, array $values, string $writer = 'post_meta', string $key_prefix = '' ): int {
		if ( $owner_id <= 0 || empty( $groups ) ) {
			return 0;
		}

		$allowed_keys = array();
		$fields       = array();
		foreach ( $groups as $group ) {
			if ( ! is_array( $group ) || empty( $group['fields'] ) ) {
				continue;
			}
			foreach ( $group['fields'] as $field ) {
				if ( ! is_array( $field ) ) {
					continue;
				}
				$normalised = self::normalise_field( $field );
				if ( '' !== $normalised['key'] ) {
					$allowed_keys[ $normalised['key'] ] = $normalised['type'];
					$fields[ $normalised['key'] ]       = $normalised;
				}
			}
		}

		$count = 0;
		foreach ( $values as $key => $raw_value ) {
			$key = sanitize_key( (string) $key );
			if ( ! isset( $allowed_keys[ $key ] ) ) {
				continue;
			}

			$type      = $allowed_keys[ $key ];
			$sanitised = self::sanitise_value( $type, self::choice_value( $fields[ $key ], $raw_value ) );

			/**
			 * Filter a single custom-field value before it's written to meta.
			 *
			 * Return null to skip persistence (e.g. add-on validation rejecting
			 * the value); return any scalar to override.
			 *
			 * @since 1.1.1
			 *
			 * @param string|null $sanitised Sanitised value, or null to skip.
			 * @param string      $key       Field key.
			 * @param int         $owner_id  Owning entity id.
			 */
			$sanitised = apply_filters( 'wcb_save_custom_field', $sanitised, $key, $owner_id );
			if ( null === $sanitised ) {
				continue;
			}

			if ( 'user_meta' === $writer ) {
				update_user_meta( $owner_id, $key_prefix . $key, wp_slash( $sanitised ) );
			} else {
				update_post_meta( $owner_id, $key_prefix . $key, wp_slash( $sanitised ) );
			}
			++$count;
		}

		// Composite range fields are submitted as two sub-keys
		// (key__from/key__to or key__min/key__max) the loop above skips because
		// the bare key never appears in $values. Recombine each into one JSON
		// meta value. load_values() splits it back for pre-fill.
		foreach ( $allowed_keys as $range_key => $range_type ) {
			if ( 'date_range' !== $range_type && 'salary_range' !== $range_type ) {
				continue;
			}
			$parts = 'date_range' === $range_type ? array( 'from', 'to' ) : array( 'min', 'max' );
			$keys  = array( $range_key . '__' . $parts[0], $range_key . '__' . $parts[1] );
			if ( ! array_key_exists( $keys[0], $values ) && ! array_key_exists( $keys[1], $values ) ) {
				continue;
			}
			// A half that was not sent keeps its stored value; one sent empty is cleared.
			$halves    = $values + self::load_values( array( array( 'fields' => array( $fields[ $range_key ] ) ) ), $owner_id, $writer, $key_prefix );
			$part_type = 'date_range' === $range_type ? 'date' : 'number';
			$combined  = (string) wp_json_encode(
				array(
					$parts[0] => self::sanitise_value( $part_type, $halves[ $keys[0] ] ?? '' ),
					$parts[1] => self::sanitise_value( $part_type, $halves[ $keys[1] ] ?? '' ),
				)
			);

			/** This filter is documented above. */
			$combined = apply_filters( 'wcb_save_custom_field', $combined, $range_key, $owner_id );
			if ( null === $combined ) {
				continue;
			}

			if ( 'user_meta' === $writer ) {
				update_user_meta( $owner_id, $key_prefix . $range_key, wp_slash( $combined ) );
			} else {
				update_post_meta( $owner_id, $key_prefix . $range_key, wp_slash( $combined ) );
			}
			++$count;
		}

		return $count;
	}

	/**
	 * Sanitise a raw value based on the declared field type.
	 *
	 * @since 1.1.1
	 *
	 * @param string $type      Field type.
	 * @param mixed  $raw_value Raw value from request.
	 * @return string
	 */
	private static function sanitise_value( string $type, mixed $raw_value ): string {
		// Checkbox first — it accepts a bool (JS sends target.checked) or any
		// truthy string shape, and must store '' (not '0') when off so the
		// data-wp-bind--checked binding stays falsy in JS, where '0' is truthy.
		if ( 'checkbox' === $type ) {
			$is_on = is_bool( $raw_value )
				? $raw_value
				: in_array( strtolower( (string) $raw_value ), array( '1', 'on', 'true', 'yes' ), true );
			return $is_on ? '1' : '';
		}

		// Multiselect — JS sends an array of checked option values; an
		// untouched field re-submits the seeded CSV string. Either way it
		// collapses back to a comma-separated string so the meta stays a
		// single scalar value (render_field splits it again on the way out).
		if ( 'multiselect' === $type ) {
			$items = array_filter(
				array_map(
					static fn ( $item ): string => sanitize_text_field( (string) $item ),
					self::split_choices( $raw_value )
				),
				static fn ( string $item ): bool => '' !== $item
			);
			return implode( ',', array_values( $items ) );
		}

		// Repeater-lite: one entry per line in a textarea, stored as a JSON
		// array so the value is a real multi-row list. An untouched field can
		// re-submit the JSON it was seeded with; decode that back to lines first.
		if ( 'repeater' === $type ) {
			$str   = is_scalar( $raw_value ) ? (string) $raw_value : '';
			$lines = '' !== $str && '[' === $str[0]
				? (array) ( json_decode( $str, true ) ?: array() )
				: preg_split( '/\r\n|\r|\n/', $str );
			$lines = array_values(
				array_filter(
					array_map(
						static fn ( $l ): string => Text::line_to_save( (string) $l ),
						(array) $lines
					),
					static fn ( string $l ): bool => '' !== $l
				)
			);
			return (string) wp_json_encode( $lines );
		}

		if ( is_bool( $raw_value ) ) {
			return $raw_value ? '1' : '0';
		}
		$str = is_scalar( $raw_value ) ? (string) $raw_value : '';
		if ( self::is_link_type( $type ) ) {
			return Text::web_url( $str );
		}

		return match ( $type ) {
			'textarea' => Text::lines_to_save( $str ),
			'email'    => is_email( trim( $str ) ) && sanitize_email( trim( $str ) ) === trim( $str ) ? trim( $str ) : '',
			'number'   => self::number( $str ),
			'date'     => preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', trim( $str ), $d ) && wp_checkdate( (int) $d[2], (int) $d[3], (int) $d[1], $str ) ? trim( $str ) : '',
			// A choice keeps the plain cleaning: it must stay equal to the field's own option.
			default    => in_array( $type, self::CHOICE_TYPES, true ) ? sanitize_text_field( $str ) : Text::line_to_save( $str ),
		};
	}

	/**
	 * A number as stored, or empty when it is not one. "1,5" is 1.5, as much of
	 * the world writes it; "1,500" could mean either, so it is not guessed.
	 *
	 * @param string $value Answer.
	 * @return string
	 */
	private static function number( string $value ): string {
		$value = (string) preg_replace( '/^(-?\d+),(\d{1,2})$/D', '$1.$2', trim( $value ) );
		return is_numeric( $value ) && is_finite( (float) $value ) ? (string) (float) $value : '';
	}

	/**
	 * Load saved values for the configured fields from the owning post's meta.
	 *
	 * Used by render.php files to seed the customFields entry in the
	 * Interactivity API initial-state. Reads each `key` from the group
	 * definitions and looks up the post meta with the same key.
	 *
	 * @since 1.1.1
	 *
	 * @since 1.7.1 Added $key_prefix — must match the prefix the values were
	 *              written with. The returned array is still keyed by the bare
	 *              field key, which is what the form state binds to.
	 *
	 * @param array<int, array<string, mixed>> $groups     Same shape as render_groups().
	 * @param int                              $owner_id   Post / user / row id whose meta to read.
	 * @param string                           $reader     'post_meta' | 'user_meta'. Default post_meta.
	 * @param string                           $key_prefix Prepended to the meta key being read.
	 * @return array<string, string> key => string-cast value.
	 */
	public static function load_values( array $groups, int $owner_id, string $reader = 'post_meta', string $key_prefix = '' ): array {
		$values = array();
		if ( $owner_id <= 0 ) {
			return $values;
		}

		foreach ( $groups as $group ) {
			if ( ! is_array( $group ) || empty( $group['fields'] ) ) {
				continue;
			}
			foreach ( $group['fields'] as $field ) {
				if ( ! is_array( $field ) ) {
					continue;
				}
				$normalised = self::normalise_field( $field );
				$key        = $normalised['key'];
				$type       = $normalised['type'];
				if ( '' === $key ) {
					continue;
				}

				$value = 'user_meta' === $reader
					? get_user_meta( $owner_id, $key_prefix . $key, true )
					: get_post_meta( $owner_id, $key_prefix . $key, true );

				if ( 'date_range' === $type || 'salary_range' === $type ) {
					// Split the stored JSON back into the two sub-keys the render
					// inputs bind to, so a saved range pre-fills on re-edit.
					$decoded                           = is_string( $value ) && '' !== $value ? json_decode( $value, true ) : array();
					$decoded                           = is_array( $decoded ) ? $decoded : array();
					$parts                             = 'date_range' === $type ? array( 'from', 'to' ) : array( 'min', 'max' );
					$values[ $key . '__' . $parts[0] ] = (string) ( $decoded[ $parts[0] ] ?? '' );
					$values[ $key . '__' . $parts[1] ] = (string) ( $decoded[ $parts[1] ] ?? '' );
				} elseif ( 'repeater' === $type ) {
					// Join the stored JSON array back to one-per-line for the textarea.
					$decoded        = is_string( $value ) && '' !== $value ? json_decode( $value, true ) : array();
					$values[ $key ] = is_array( $decoded ) ? implode( "\n", array_map( static fn( $line ): string => Text::title( (string) $line ), $decoded ) ) : ( is_scalar( $value ) ? (string) $value : '' );
				} else {
					$values[ $key ] = is_scalar( $value ) ? self::plain( $type, (string) $value ) : '';
				}
			}
		}

		return $values;
	}

	/**
	 * A stored answer as plain text. A choice stays as stored, so it still
	 * matches the field's options; a list keeps its JSON form.
	 *
	 * @since 1.8.7
	 *
	 * @param string $type   Normalised field type.
	 * @param string $stored Answer as stored.
	 * @return string
	 */
	public static function plain( string $type, string $stored ): string {
		if ( 'repeater' === $type ) {
			$lines = json_decode( $stored, true );
			return is_array( $lines ) ? (string) wp_json_encode( array_map( static fn( $line ): string => Text::title( (string) $line ), $lines ) ) : $stored;
		}
		return in_array( $type, self::CHOICE_TYPES, true ) ? $stored : Text::title( $stored );
	}

	/**
	 * Labelled answers for display surfaces (admin metabox, REST envelopes).
	 *
	 * Labels come from the live filter output, so a field removed from the
	 * filter simply stops being listed even though its meta row survives —
	 * intentional: a display surface has no label to show for it. Composite
	 * range values are recombined into one readable string; multiselect and
	 * repeater values arrive from load_values() already flattened.
	 *
	 * @since 1.7.1
	 * @since 1.8.2 Choice answers show their labels; multi-choice answers are listed one label per item.
	 * @since 1.8.4 A number answer carries its field's prefix and unit.
	 *
	 * @param array<int, array<string, mixed>> $groups     Same shape as render_groups().
	 * @param int                              $owner_id   Post / user / row id whose meta to read.
	 * @param string                           $reader     'post_meta' | 'user_meta'. Default post_meta.
	 * @param string                           $key_prefix Prepended to the meta key being read.
	 * @since 1.8.5 A ticked checkbox reads "Yes"; `url` carries a link answer's address.
	 * @return array<int, array{key:string,label:string,type:string,value:string,items:string[],url:string}> Answered fields only; items lists a choice field's labels.
	 */
	public static function labelled_values( array $groups, int $owner_id, string $reader = 'post_meta', string $key_prefix = '' ): array {
		$values = self::load_values( $groups, $owner_id, $reader, $key_prefix );
		$out    = array();

		foreach ( $groups as $group ) {
			if ( ! is_array( $group ) || empty( $group['fields'] ) ) {
				continue;
			}
			foreach ( $group['fields'] as $field ) {
				if ( ! is_array( $field ) ) {
					continue;
				}
				$normalised = self::normalise_field( $field );
				$key        = $normalised['key'];
				if ( '' === $key ) {
					continue;
				}

				if ( 'date_range' === $normalised['type'] || 'salary_range' === $normalised['type'] ) {
					$parts = 'date_range' === $normalised['type'] ? array( 'from', 'to' ) : array( 'min', 'max' );
					$from  = (string) ( $values[ $key . '__' . $parts[0] ] ?? '' );
					$to    = (string) ( $values[ $key . '__' . $parts[1] ] ?? '' );
					if ( '' !== $from && '' !== $to ) {
						/* translators: 1: start of a date or salary range, 2: end of that range. */
						$value = sprintf( __( '%1$s - %2$s', 'wp-career-board' ), $from, $to );
					} else {
						$value = '' !== $from ? $from : $to;
					}
				} else {
					$value = (string) ( $values[ $key ] ?? '' );
				}
				// A link answer saved before 1.8.4 may be a dead "http://my%20site".
				if ( self::is_link_type( $normalised['type'] ) ) {
					$value = Text::web_url( $value );
				}

				if ( '' === $value || ( 'checkbox' === $normalised['type'] && in_array( $value, array( '0', 'false', 'off' ), true ) ) ) {
					continue;
				}
				// A ticked yes/no box reads "Yes" on every surface, not the stored "1".
				$link = self::is_link_type( $normalised['type'] ) ? $value : '';
				if ( 'checkbox' === $normalised['type'] ) {
					$value = __( 'Yes', 'wp-career-board' );
				}

				if ( 'number' === $normalised['type'] && ( '' !== $normalised['prefix'] || '' !== $normalised['suffix'] ) ) {
					/* translators: 1: prefix such as "$", 2: the number, 3: unit such as "per year". */
					$value = trim( sprintf( __( '%1$s%2$s %3$s', 'wp-career-board' ), $normalised['prefix'], $value, $normalised['suffix'] ) );
				}

				// A choice shows its label; a multi-choice answer (stored
				// comma-joined) lists each label, so it reads "Laptop, Monitor".
				$items = array();
				if ( in_array( $normalised['type'], self::CHOICE_TYPES, true ) ) {
					$items = 'multiselect' === $normalised['type'] ? self::split_choices( $value, $normalised['options'] ) : array( $value );
					$items = array_values( array_map( static fn ( string $item ): string => (string) ( $normalised['options'][ $item ] ?? $item ), $items ) );
					$value = implode( wp_get_list_item_separator(), $items );
				}

				$out[] = array(
					'key'   => $key,
					'label' => '' !== $normalised['label'] ? $normalised['label'] : $key,
					'type'  => $normalised['type'],
					'value' => $value,
					'items' => $items,
					'url'   => $link,
				);
			}
		}

		return $out;
	}

	/**
	 * Print one labelled_values() row: a link answer as a link, a
	 * multi-choice answer as tags, a date in the site format, anything else as text.
	 *
	 * The one renderer for the job page, the resume page and the application detail.
	 *
	 * @since 1.8.5
	 *
	 * @param array{type:string,value:string,items:string[],url?:string} $row A labelled_values() row.
	 * @return void
	 */
	public static function render_answer( array $row ): void {
		if ( 'multiselect' === $row['type'] ) {
			echo '<span class="wcb-tag-row">';
			foreach ( $row['items'] as $item ) {
				echo '<span class="wcb-tag">' . esc_html( $item ) . '</span>';
			}
			echo '</span>';
		} elseif ( self::is_link_type( $row['type'] ) ) {
			printf( '<a href="%1$s" rel="nofollow noopener" target="_blank">%2$s</a>', esc_url( $row['value'] ), esc_html( $row['value'] ) );
		} elseif ( 'date' === $row['type'] ) {
			echo esc_html( Time::calendar_date_label( $row['value'], $row['value'] ) );
		} else {
			echo esc_html( $row['value'] );
		}
	}
}
