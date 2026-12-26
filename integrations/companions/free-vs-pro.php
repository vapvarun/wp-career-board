<?php
/**
 * What WP Career Board Pro adds: use cases, then every feature with its benefit. Pro has every row.
 *
 * Keep each line true to the docs in docs/website/.
 *
 * @package WP_Career_Board
 */

defined( 'ABSPATH' ) || exit;

return array(
	'pro'    => 'WP Career Board Pro',
	'intro'  => __( 'You have WP Career Board Free, a complete job board. Pro adds paid job posts, hiring stages, resumes and job alerts.', 'wp-career-board' ),
	'docs'   => 'https://docs.wbcomdesigns.com/products/wp-career-board/',
	'uses'   => array(
		array( 'money', __( 'Charge for job posts', 'wp-career-board' ), __( 'Employers buy credits and spend them on jobs. You decide what a job costs on each board.', 'wp-career-board' ) ),
		array( 'users', __( 'Hire in clear steps', 'wp-career-board' ), __( 'Move applicants through your own stages, from first look to hired, by drag and drop.', 'wp-career-board' ) ),
		array( 'folder', __( 'Build a resume library', 'wp-career-board' ), __( 'Candidates fill in a full resume, and employers can search for the right person.', 'wp-career-board' ) ),
		array( 'bell', __( 'Bring candidates back', 'wp-career-board' ), __( 'Candidates get an email when a new job matches what they want.', 'wp-career-board' ) ),
		array( 'sparkles', __( 'Save time with AI', 'wp-career-board' ), __( 'Draft job descriptions and cover letters, and rank applicants, with your own AI key.', 'wp-career-board' ) ),
		array( 'map', __( 'Reach more people', 'wp-career-board' ), __( 'Show jobs on a map, run several boards, and send your jobs to sites like Indeed.', 'wp-career-board' ) ),
	),
	'groups' => array(
		array(
			__( 'Jobs', 'wp-career-board' ),
			array(
				array( __( 'Job posts and company profiles', 'wp-career-board' ), __( 'Employers post jobs from the front of your site.', 'wp-career-board' ), true ),
				array( __( 'Search and filters', 'wp-career-board' ), __( 'Results update without reloading the page.', 'wp-career-board' ), true ),
				array( __( 'Several job boards', 'wp-career-board' ), __( 'For example tech jobs and marketing jobs, each with its own rules.', 'wp-career-board' ), false ),
				array( __( 'Custom fields', 'wp-career-board' ), __( 'Ask for exactly what you need.', 'wp-career-board' ), false ),
				array( __( 'Job map', 'wp-career-board' ), __( 'Candidates look for work near them.', 'wp-career-board' ), false ),
				array( __( 'Job feed', 'wp-career-board' ), __( 'Send your jobs to Indeed and similar sites.', 'wp-career-board' ), false ),
				array( __( 'CSV import', 'wp-career-board' ), __( 'Add many jobs at once.', 'wp-career-board' ), false ),
			),
		),
		array(
			__( 'Hiring', 'wp-career-board' ),
			array(
				array( __( 'Applications and status updates', 'wp-career-board' ), __( 'Employers review, and candidates know where they stand.', 'wp-career-board' ), true ),
				array( __( 'Employer and candidate dashboards', 'wp-career-board' ), __( 'Everyone sees their own jobs and applications.', 'wp-career-board' ), true ),
				array( __( 'Hiring stages', 'wp-career-board' ), __( 'Drag applicants from one step to the next.', 'wp-career-board' ), false ),
				array( __( 'Resume builder and search', 'wp-career-board' ), __( 'Full resumes that employers can search.', 'wp-career-board' ), false ),
				array( __( 'Job alerts', 'wp-career-board' ), __( 'New matching jobs by email.', 'wp-career-board' ), false ),
				array( __( 'AI writing and ranking', 'wp-career-board' ), __( 'Descriptions, cover letters and applicant order.', 'wp-career-board' ), false ),
			),
		),
		array(
			__( 'Payments', 'wp-career-board' ),
			array(
				array( __( 'Job credits', 'wp-career-board' ), __( 'Held when a job is sent, spent when it goes live.', 'wp-career-board' ), false ),
				array( __( 'Stripe and PayPal checkout', 'wp-career-board' ), __( 'Employers pay from their dashboard.', 'wp-career-board' ), false ),
				array( __( 'WooCommerce, PMPro and MemberPress', 'wp-career-board' ), __( 'Sell credits with a product you already have.', 'wp-career-board' ), false ),
			),
		),
		array(
			__( 'Running the site', 'wp-career-board' ),
			array(
				array( __( 'Spam protection and moderation', 'wp-career-board' ), __( 'Check jobs before they go live.', 'wp-career-board' ), true ),
				array( __( 'Privacy tools', 'wp-career-board' ), __( 'Export or erase personal data on request.', 'wp-career-board' ), true ),
				array( __( 'Analytics', 'wp-career-board' ), __( 'Board activity and credits at a glance.', 'wp-career-board' ), false ),
				array( __( 'Installable app', 'wp-career-board' ), __( 'Visitors add your job board to their phone.', 'wp-career-board' ), false ),
			),
		),
	),
);
