<?php
/**
 * An answer that fits every required question of a form, for tests that apply.
 *
 * @package WP_Career_Board
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'wcb_test_answers' ) ) {
	/**
	 * Fitting answers, by question key.
	 *
	 * @param array<int, array<string, mixed>> $groups Field groups.
	 * @return array<string, mixed>
	 */
	function wcb_test_answers( array $groups ): array {
		$answers = array();
		foreach ( $groups as $group ) {
			foreach ( (array) ( $group['fields'] ?? array() ) as $raw ) {
				$field = \WCB\Core\FormCustomFields::normalise_field( (array) $raw );
				if ( ! $field['required'] ) {
					continue;
				}
				$key = $field['key'] . ( array( 'date_range' => '__from', 'salary_range' => '__min' )[ $field['type'] ] ?? '' );

				$answers[ $key ] = $field['options'] ? (string) array_key_first( $field['options'] ) : match ( $field['type'] ) {
					'number', 'salary_range'   => '3',
					'date', 'date_range'       => '2027-03-31',
					'email'                    => 'answer@example.com',
					'url', 'video_url', 'file' => 'https://example.com/answer',
					'checkbox'                 => '1',
					default                    => 'Test answer',
				};
			}
		}
		return $answers;
	}
}
