<?php
/**
 * Demo content: the members who run the companies and apply when the caller passes nobody.
 *
 * Data only, read by WCB\Demo\SampleData. The first third run companies. `slug` names the
 * picture in assets/demo/people/.
 *
 * @package WP_Career_Board
 * @since   1.9.0
 */

defined( 'ABSPATH' ) || exit;

return array(
	array(
		'slug' => 'grace',
		'name' => 'Grace Okafor',
		'role' => 'wcb_employer',
	),
	array(
		'slug' => 'marcus',
		'name' => 'Marcus Hale',
		'role' => 'wcb_employer',
	),
	array(
		'slug' => 'chloe',
		'name' => 'Chloe Martin',
		'role' => 'wcb_candidate',
	),
	array(
		'slug' => 'diego',
		'name' => 'Diego Morales',
		'role' => 'wcb_candidate',
	),
	array(
		'slug' => 'yuki',
		'name' => 'Yuki Tanaka',
		'role' => 'wcb_candidate',
	),
	array(
		'slug' => 'ravi',
		'name' => 'Ravi Menon',
		'role' => 'wcb_candidate',
	),
);
