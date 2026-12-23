<?php
/**
 * Demo content: applications, given to the people the caller passes.
 *
 * Data only, read by WCB\Demo\SampleData. {job} and {company} are
 * replaced; `posted` is days before the start date.
 *
 * @package WP_Career_Board
 * @since   1.8.7
 */

defined( 'ABSPATH' ) || exit;

return array(
	array(
		'status' => 'submitted',
		'posted' => 1,
		'cover'  => 'Hi, I am applying for the {job} role. I have done this work for four years, most recently on a small team where everyone answers customers, and I would enjoy doing it at {company}.',
	),
	array(
		'status' => 'reviewing',
		'posted' => 3,
		'cover'  => 'Your listing for {job} describes the job I already like doing. I have attached the two projects closest to it and can start in a month.',
	),
	array(
		'status' => 'shortlisted',
		'posted' => 6,
		'cover'  => 'I have followed {company} for a while. In my current role I rebuilt how we plan and hand over work, and the same problems show up in your {job} description. Happy to walk you through what we changed.',
	),
	array(
		'status' => 'submitted',
		'posted' => 2,
		'cover'  => 'I am moving on after three good years and {job} is the first listing I have replied to. I write clearly, I finish things, and I ask early when something is unclear.',
	),
	array(
		'status' => 'rejected',
		'posted' => 14,
		'cover'  => 'I would like to be considered for {job}. My background is slightly different from what you ask for, but I learn quickly and have done a paid course this year to close the gap.',
	),
	array(
		'status' => 'hired',
		'posted' => 21,
		'cover'  => 'Two former colleagues told me {company} is a good place to work. I have five years in similar work and can share references for the {job} role.',
	),
	array(
		'status' => 'reviewing',
		'posted' => 5,
		'cover'  => 'What drew me to {job} is that you say what the first six months look like. I have done two of those three things before and would like to do the third with you.',
	),
);
