<?php
/**
 * The demo board: companies, jobs and applications to look at before the real ones.
 *
 * @package WP_Career_Board
 * @since   1.8.7
 */

declare( strict_types=1 );

namespace WCB\Demo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Seeds and removes sample data. The setup wizard, the Settings button, WP-CLI
 * and the AI tools all use it. The words are in content/demo/, the logos in
 * assets/demo/; nothing is downloaded.
 *
 * @since 1.8.7
 */
final class SampleData {

	/**
	 * Posts made in one step, so a step ends well within a request.
	 */
	private const STEP = 20;

	/**
	 * Address of the demo's own members; `.invalid` can never be a real one.
	 */
	private const MAIL = '@wcb-demo.invalid';

	/**
	 * The canonical sample vocabulary, by taxonomy.
	 *
	 * Public because it is the ONE source for "what terms does a demo site have".
	 * The scale-benchmark harness (cli/class-scale-command.php) reads this rather
	 * than keeping a parallel list: it used to derive display names by ucwords-ing
	 * a slug, so 'full-time' became "Full Time" and claimed the `full-time` slug,
	 * and this seeder's "Full-time" then landed on `full-time-2`. A site that had
	 * run both showed candidates two near-identical Job Type checkboxes, one of
	 * them matching nothing.
	 *
	 * @since 1.7.2
	 *
	 * @return array<string, string[]> Taxonomy => display names.
	 */
	public static function terms(): array {
		return array(
			'wcb_category'   => array( 'Engineering', 'Design', 'Marketing', 'Product', 'Data', 'Customer Success' ),
			'wcb_job_type'   => array( 'Full-time', 'Part-time', 'Contract', 'Freelance', 'Internship' ),
			// No "Remote": it is a work mode, carried by the reserved `remote` term.
			'wcb_location'   => array( 'Berlin, DE', 'Lagos, NG', 'Kochi, IN' ),
			'wcb_experience' => array( 'Entry Level', 'Mid Level', 'Senior', 'Lead', 'Executive' ),
			'wcb_tag'        => array( 'Remote-first', 'SaaS', 'Fintech', 'E-commerce', 'Open Source' ),
		);
	}

	/**
	 * What can be seeded and how many are made when the caller gives no counts.
	 *
	 * @since 1.8.7
	 * @return array<string, array{label: string, default: int, max: int}>
	 */
	public static function kinds(): array {
		return array(
			'companies'    => array(
				'label'   => __( 'Companies', 'wp-career-board' ),
				'default' => 3,
				'max'     => count( self::content( 'companies' ) ),
			),
			'jobs'         => array(
				'label'   => __( 'Jobs', 'wp-career-board' ),
				'default' => 8,
				'max'     => count( self::content( 'jobs' ) ),
			),
			'applications' => array(
				'label'   => __( 'Applications', 'wp-career-board' ),
				'default' => 12,
				'max'     => 200,
			),
		);
	}

	/**
	 * Seed the demo in one go, for the setup wizard and the Settings button.
	 *
	 * @since 1.8.7
	 * @return void
	 */
	public static function seed_all(): void {
		$step = '';
		do {
			$result = self::seed( array( 'step' => $step ) );
			$step   = is_wp_error( $result ) ? null : $result['next_step'];
		} while ( null !== $step );
	}

	/**
	 * Seed one step of the demo. Repeat with the same options and `step` set to
	 * the returned `next_step` until that is null.
	 *
	 * No email goes out and no member is notified: the posts are published as they
	 * are created, which no notice listens to, and job alerts skip sample jobs.
	 *
	 * @since 1.8.7
	 *
	 * @param array{kinds?: array<string, int>, profile?: array<string, string>, people?: int[], start_date?: string, dry_run?: bool, step?: string} $options Options.
	 * @return array{created: array<string, int[]>, counts: array<string, int>, next_step: string|null, notes: string[]}|\WP_Error
	 */
	public static function seed( array $options = array() ): array|\WP_Error {
		$dry_run = ! empty( $options['dry_run'] );
		$step    = (string) ( $options['step'] ?? '' );
		$start   = empty( $options['start_date'] ) ? time() : (int) strtotime( $options['start_date'] . ' 12:00:00 UTC' );
		$people  = array_values( array_unique( array_map( 'intval', (array) ( $options['people'] ?? array() ) ) ) );
		if ( ! empty( $options['start_date'] ) && gmdate( 'Y-m-d', $start ) !== $options['start_date'] ) {
			return new \WP_Error( 'wcb_demo_date', __( 'The start date is not a real day. Send it as YYYY-MM-DD.', 'wp-career-board' ), array( 'status' => 400 ) );
		}
		foreach ( $people as $user_id ) {
			if ( ! get_userdata( $user_id ) ) {
				/* translators: %d: user ID. */
				return new \WP_Error( 'wcb_demo_people', sprintf( __( 'There is no user with the id %d.', 'wp-career-board' ), $user_id ), array( 'status' => 400 ) );
			}
		}

		if ( get_option( 'wcb_sample_data_installed' ) ) {
			return array(
				'created'   => array(),
				'counts'    => array(),
				'next_step' => null,
				'notes'     => array( __( 'Already seeded. Remove the demo first to make a new one.', 'wp-career-board' ) ),
			);
		}

		$notes = array();
		$plan  = self::plan( (array) ( $options['kinds'] ?? array() ), array_map( 'strval', (array) ( $options['profile'] ?? array() ) ), $people ? count( $people ) : count( self::content( 'people' ) ), $notes );
		// Nothing to create (applications without jobs): do not mark the demo as installed.
		if ( $dry_run || ! $plan ) {
			return array(
				'created'   => array(),
				'counts'    => array_count_values( array_column( $plan, 0 ) ),
				'next_step' => null,
				'notes'     => $notes,
			);
		}

		$from    = max( 0, (int) $step );
		$created = array();
		$ids     = array_merge( array_fill_keys( array( 'companies', 'jobs', 'applications', 'terms', 'images', 'linked', 'people' ), array() ), (array) get_option( 'wcb_sample_data_ids', array() ) );
		// A later step continues a running seed: its number is one we return, and the step before it made something.
		$made = count( $ids['companies'] ) + count( $ids['jobs'] ) + count( $ids['applications'] );
		if ( $from && ( $from % self::STEP || $from >= count( $plan ) || $made <= $from - self::STEP ) ) {
			return new \WP_Error( 'wcb_demo_step', __( 'That step does not belong to a running seed. Start without a step, then send the next_step you get back.', 'wp-career-board' ), array( 'status' => 400 ) );
		}

		add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
		// Every term made on the way, a company's office too, so it can be removed.
		$record = static function ( $term_id, $tt_id, $taxonomy ) use ( &$ids ): void {
			if ( str_starts_with( (string) $taxonomy, 'wcb_' ) ) {
				$ids['terms'][] = array(
					'term_id'  => (int) $term_id,
					'taxonomy' => (string) $taxonomy,
				);
			}
		};
		add_action( 'created_term', $record, 10, 3 );
		$people = $people ? $people : self::members( $start, $ids );
		foreach ( array_slice( $plan, $from, self::STEP ) as list( $kind, $item ) ) {
			$post_id = match ( $kind ) {
				'companies' => self::add_company( $item, $start, $people, $ids ),
				'jobs'      => self::add_job( $item, $start ),
				default     => self::add_application( $item, $start, $people, $ids ),
			};
			if ( $post_id ) {
				$created[ $kind ][] = $post_id;
				$ids[ $kind ]       = array_values( array_unique( array_merge( $ids[ $kind ], array( $post_id ) ) ) );
			}
		}
		remove_action( 'created_term', $record, 10 );
		remove_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );

		update_option( 'wcb_sample_data_ids', $ids );
		$next = $from + self::STEP;
		if ( $next >= count( $plan ) ) {
			update_option( 'wcb_sample_data_installed', true );

			/**
			 * Fires after sample/demo data is installed.
			 *
			 * @since 1.3.1
			 * @since 1.8.7 `applications`, `images` and `linked` (user IDs) in `$ids`.
			 * @since 1.9.0 `people` (user IDs the demo made) in `$ids`.
			 *
			 * @param array{companies: int[], jobs: int[], applications: int[], terms: list<array{term_id: int, taxonomy: string}>, images: int[], linked: int[], people: int[]} $ids Created IDs.
			 */
			do_action( 'wcb_sample_data_installed', $ids );
		}

		return array(
			'created'   => $created,
			'counts'    => array_map( 'count', $created ),
			'next_step' => $next < count( $plan ) ? (string) $next : null,
			'notes'     => $notes,
		);
	}

	/**
	 * Whether the demo is there, how much of it, and which build it is.
	 *
	 * @since 1.8.7
	 * @return array{present: bool, complete: bool, counts: array<string, int>, build_id: string}
	 */
	public static function state(): array {
		$ids    = (array) get_option( 'wcb_sample_data_ids', array() );
		$counts = array();
		foreach ( array_keys( self::kinds() ) as $kind ) {
			$counts[ $kind ] = count( array_filter( array_map( 'intval', (array) ( $ids[ $kind ] ?? array() ) ), static fn( int $id ): bool => null !== get_post( $id ) ) );
		}
		$present = self::present();
		return array(
			'present'  => $present,
			'complete' => $present && (bool) get_option( 'wcb_sample_data_installed', false ),
			'counts'   => $counts,
			'build_id' => $present ? substr( md5( (string) wp_json_encode( $ids ) ), 0, 12 ) : '',
		);
	}

	/**
	 * Demo content of a kind, from content/demo/.
	 *
	 * @param string $kind companies, jobs, applications or people.
	 * @return array<int, array<string, mixed>>
	 */
	private static function content( string $kind ): array {
		return require WCB_DIR . "content/demo/{$kind}.php";
	}

	/**
	 * The demo's own members, for a caller who passes nobody. Made once and recorded in `$ids`.
	 *
	 * @since 1.9.0
	 *
	 * @param int                                     $start Start of the demo, a timestamp.
	 * @param array<string, array<int|string, mixed>> $ids   Created IDs.
	 * @return int[] User IDs, the ones who run companies first.
	 */
	private static function members( int $start, array &$ids ): array {
		$people = array();
		foreach ( self::content( 'people' ) as $person ) {
			$user = get_user_by( 'email', $person['slug'] . self::MAIL );
			$id   = $user ? $user->ID : wp_insert_user(
				array(
					'user_login'      => 'wcb-demo-' . $person['slug'],
					'user_email'      => $person['slug'] . self::MAIL,
					'user_pass'       => wp_generate_password( 32 ),
					'display_name'    => $person['name'],
					'nickname'        => $person['name'],
					'first_name'      => strtok( $person['name'], ' ' ),
					'last_name'       => strtok( '' ),
					'role'            => $person['role'],
					'user_registered' => gmdate( 'Y-m-d H:i:s', $start - 121 * DAY_IN_SECONDS ),
				)
			);
			if ( ! is_wp_error( $id ) ) {
				$people[] = (int) $id;
			}
		}
		$ids['people'] = $people;
		return $people;
	}

	/**
	 * The bundled portrait of one of the demo's own members.
	 *
	 * Hooked to `pre_get_avatar_data`; a picture somebody already gave stays.
	 *
	 * @since 1.9.0
	 *
	 * @param array<string, mixed> $args        Avatar arguments.
	 * @param mixed                $id_or_email User id, address, WP_User, WP_Post or WP_Comment.
	 * @return array<string, mixed>
	 */
	public static function picture( $args, $id_or_email ) {
		if ( ! empty( $args['url'] ) ) {
			return $args;
		}
		if ( $id_or_email instanceof \WP_Comment ) {
			$id_or_email = $id_or_email->user_id ? $id_or_email->user_id : $id_or_email->comment_author_email;
		} elseif ( $id_or_email instanceof \WP_Post ) {
			$id_or_email = $id_or_email->post_author;
		}
		if ( is_numeric( $id_or_email ) ) {
			$id_or_email = get_userdata( (int) $id_or_email );
		}
		$url = self::portrait( $id_or_email instanceof \WP_User ? $id_or_email->user_email : ( is_string( $id_or_email ) ? $id_or_email : '' ) );
		if ( '' !== $url ) {
			$args['url']          = $url;
			$args['found_avatar'] = true;
		}
		return $args;
	}

	/**
	 * Address of the bundled portrait, or '' for anybody who is not one of the demo's own members.
	 *
	 * @since 1.9.0
	 *
	 * @param string $email Member's email address.
	 * @return string
	 */
	public static function portrait( string $email ): string {
		return preg_match( '/^([a-z]+)' . preg_quote( self::MAIL, '/' ) . '$/D', $email, $m ) && is_readable( WCB_DIR . "assets/demo/people/{$m[1]}.webp" ) ? WCB_URL . "assets/demo/people/{$m[1]}.webp" : '';
	}

	/**
	 * Everything to create, in order: companies, their jobs, then applications.
	 *
	 * @param array<string, mixed>  $kinds   Kind => count; empty for the defaults.
	 * @param array<string, string> $profile What the site is about.
	 * @param int                   $people  How many people take part.
	 * @param string[]              $notes   Notes for the caller.
	 * @return array<int, array{0: string, 1: array<string, mixed>}>
	 */
	private static function plan( array $kinds, array $profile, int $people, array &$notes ): array {
		$counts = array();
		foreach ( self::kinds() as $kind => $about ) {
			$counts[ $kind ] = min( $about['max'], max( 0, (int) ( $kinds ? ( $kinds[ $kind ] ?? 0 ) : $about['default'] ) ) );
		}
		$companies = self::content( 'companies' );
		$jobs      = self::content( 'jobs' );
		$words     = array_filter( (array) preg_split( '/\W+/u', strtolower( implode( ' ', array( $profile['business'] ?? '', $profile['audience'] ?? '' ) ) ) ), static fn( $word ): bool => strlen( (string) $word ) > 3 );
		if ( $words ) {
			// Companies closest to the site's business come first.
			$score = array();
			foreach ( $companies as $i => $company ) {
				$text        = strtolower( implode( ' ', array( $company['industry'], $company['tagline'], $company['about'] ?? '' ) ) );
				$score[ $i ] = count( array_filter( $words, static fn( $word ): bool => str_contains( $text, $word ) ) );
			}
			uksort( $companies, static fn( $a, $b ): int => array( $score[ $b ], $a ) <=> array( $score[ $a ], $b ) );
		}

		// Jobs belong to the chosen companies; more companies join when the jobs need them.
		$left      = $counts['jobs'];
		$chosen    = array();
		$companies = array_values( $companies );
		foreach ( $companies as $i => $company ) {
			if ( $i >= $counts['companies'] && $left <= 0 ) {
				break;
			}
			$chosen[] = $company['slug'];
			$left    -= count( array_filter( $jobs, static fn( array $job ): bool => $job['company'] === $company['slug'] ) );
		}
		$items = array(
			'companies' => array_slice( $companies, 0, count( $chosen ) ),
			'jobs'      => array_slice( array_filter( $jobs, static fn( array $job ): bool => in_array( $job['company'], $chosen, true ) ), 0, $counts['jobs'] ),
		);
		if ( count( $chosen ) > $counts['companies'] ) {
			/* translators: %d: number of companies. */
			$notes[] = sprintf( __( 'The jobs belong to %d companies, so those are made too.', 'wp-career-board' ), count( $chosen ) );
		}

		$letters = self::content( 'applications' );
		$total   = min( $counts['applications'], count( $items['jobs'] ) * $people );
		for ( $n = 0; $n < $total; $n++ ) {
			$items['applications'][] = array( 'number' => $n ) + $letters[ $n % count( $letters ) ];
		}

		$plan = array();
		foreach ( $items as $kind => $list ) {
			/**
			 * Filter demo content before it is created, for example to reword it.
			 *
			 * @since 1.8.7
			 *
			 * @param array<int, array<string, mixed>> $list    Items, see content/demo/.
			 * @param string                           $kind    companies, jobs or applications.
			 * @param array<string, string>            $profile business, audience, tone, language.
			 */
			foreach ( (array) apply_filters( 'wcb_demo_content', $list, $kind, $profile ) as $item ) {
				$plan[] = array( $kind, (array) $item );
			}
		}
		return $plan;
	}

	/**
	 * Create a company with its logo.
	 *
	 * @param array<string, mixed>                  $item   Content.
	 * @param int                                   $start  Start of the demo, a timestamp.
	 * @param int[]                                 $people People who take part.
	 * @param array<string, array<int|string, mixed>> $ids  Created IDs.
	 * @return int Post ID, or 0.
	 */
	private static function add_company( array $item, int $start, array $people, array &$ids ): int {
		$existing = self::find( $item['slug'], 'wcb_company' );
		if ( $existing ) {
			return (int) $existing->ID;
		}
		// A third of the people run companies, the others apply. One person alone applies.
		$owners = array_slice( $people, 0, count( $people ) > 1 ? (int) ceil( count( $people ) / 3 ) : 0 );
		$admin  = get_current_user_id() ? get_current_user_id() : 1;
		$owner  = $owners ? $owners[ count( $ids['companies'] ) % count( $owners ) ] : $admin;
		$id     = self::insert(
			array(
				'post_type'    => 'wcb_company',
				'post_title'   => $item['name'],
				'post_name'    => self::free_slug( $item['slug'], 'wcb_company' ),
				'post_content' => self::to_html( (string) ( $item['about'] ?? '' ) ),
				'post_author'  => $owner,
				'meta_input'   => array(
					'_wcb_tagline'      => $item['tagline'],
					'_wcb_website'      => $item['website'],
					'_wcb_industry'     => $item['industry'],
					'_wcb_company_size' => $item['size'],
					'_wcb_hq_location'  => $item['hq'],
					'_wcb_founded'      => (string) ( $item['founded'] ?? '' ),
				),
			),
			// Companies joined before their jobs were posted.
			$start - wp_rand( 91, 120 ) * DAY_IN_SECONDS
		);
		if ( ! $id ) {
			return 0;
		}
		\WCB\Core\Locations::sync_company_hq( $id, (string) $item['hq'] );
		if ( ! get_user_meta( $owner, '_wcb_company_id', true ) ) {
			update_user_meta( $owner, '_wcb_company_id', $id );
			$ids['linked'][] = $owner;
		}

		$logo = WCB_DIR . "assets/demo/{$item['slug']}.webp";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file of this plugin.
		$file = is_readable( $logo ) ? wp_upload_bits( basename( $logo ), null, (string) file_get_contents( $logo ) ) : array( 'error' => true );
		if ( empty( $file['error'] ) ) {
			$image = wp_insert_attachment(
				array(
					'post_mime_type' => 'image/webp',
					'post_title'     => $item['name'],
					'post_status'    => 'inherit',
					'post_author'    => $owner,
				),
				$file['file'],
				$id
			);
			if ( $image ) {
				require_once ABSPATH . 'wp-admin/includes/image.php';
				wp_update_attachment_metadata( $image, wp_generate_attachment_metadata( $image, $file['file'] ) );
				update_post_meta( $image, '_wp_attachment_image_alt', $item['name'] );
				set_post_thumbnail( $id, $image );
				$ids['images'][] = $image;
			}
		}
		return $id;
	}

	/**
	 * Create a job.
	 *
	 * @param array<string, mixed> $item  Content.
	 * @param int                  $start Start of the demo, a timestamp.
	 * @return int Post ID, or 0.
	 */
	private static function add_job( array $item, int $start ): int {
		$slug     = 'wcb-sample-' . sanitize_title( $item['title'] );
		$company  = self::find( $item['company'], 'wcb_company' );
		$existing = self::find( $slug, 'wcb_job' );
		// Two companies can look for the same person.
		if ( $existing && $company && (int) get_post_meta( $existing->ID, '_wcb_company_id', true ) !== (int) $company->ID ) {
			$slug    .= '-' . $item['company'];
			$existing = self::find( $slug, 'wcb_job' );
		}
		if ( $existing ) {
			return (int) $existing->ID;
		}

		$text = $item['text'];
		foreach ( array(
			'do'       => __( 'What you will do', 'wp-career-board' ),
			'need'     => __( 'What we are looking for', 'wp-career-board' ),
			'benefits' => __( 'Benefits', 'wp-career-board' ),
		) as $part => $heading ) {
			if ( ! empty( $item[ $part ] ) ) {
				$text .= "\n\n**{$heading}**\n- " . implode( "\n- ", $item[ $part ] );
			}
		}
		$id = self::insert(
			array(
				'post_type'    => 'wcb_job',
				'post_title'   => $item['title'],
				'post_name'    => $slug,
				'post_content' => self::to_html( $text ),
				'post_author'  => $company ? (int) $company->post_author : get_current_user_id(),
				'meta_input'   => array(
					'_wcb_company_id'      => $company ? $company->ID : 0,
					'_wcb_company_name'    => $company ? $company->post_title : '',
					'_wcb_salary_min'      => (string) $item['salary_min'],
					'_wcb_salary_max'      => (string) $item['salary_max'],
					// Each job's own currency and pay period, so Kochi pay reads in rupees
					// and a contract rate reads per hour, whatever the site currency.
					'_wcb_salary_currency' => $item['currency'],
					'_wcb_salary_type'     => $item['salary_type'],
					'_wcb_remote'          => $item['remote'] ? '1' : '0',
					'_wcb_deadline'        => gmdate( 'Y-m-d', max( time() + DAY_IN_SECONDS, $start + $item['deadline'] * DAY_IN_SECONDS ) ),
					'_wcb_featured'        => $item['featured'] ? '1' : '0',
				),
			),
			$start - $item['posted'] * DAY_IN_SECONDS - wp_rand( 0, 8 ) * HOUR_IN_SECONDS
		);
		if ( ! $id ) {
			return 0;
		}
		$places = array( $item['location'] );
		if ( $item['remote'] ) {
			$places[] = 'Remote';
		}
		foreach ( array(
			'wcb_category'   => array( $item['category'] ),
			'wcb_job_type'   => array( $item['type'] ),
			'wcb_location'   => array_unique( $places ),
			'wcb_experience' => array( $item['experience'] ),
			'wcb_tag'        => $item['tags'] ?? array(),
		) as $taxonomy => $names ) {
			$terms = array();
			foreach ( $names as $name ) {
				$terms[] = self::term( $name, $taxonomy );
			}
			wp_set_post_terms( $id, array_filter( $terms ), $taxonomy );
		}
		return $id;
	}

	/**
	 * Create an application from one of the people.
	 *
	 * @param array<string, mixed>                    $item   Content.
	 * @param int                                     $start  Start of the demo, a timestamp.
	 * @param int[]                                   $people People who take part.
	 * @param array<string, array<int|string, mixed>> $ids    Created IDs.
	 * @return int Post ID, or 0.
	 */
	private static function add_application( array $item, int $start, array $people, array $ids ): int {
		$slug     = 'wcb-sample-application-' . $item['number'];
		$existing = self::find( $slug, 'wcb_application' );
		if ( $existing ) {
			return (int) $existing->ID;
		}
		$owners     = array_map( static fn( $id ): int => (int) get_post_field( 'post_author', (int) $id ), $ids['companies'] );
		$applicants = array_values( array_diff( $people, $owners ) );
		$jobs       = array_values( $ids['jobs'] );
		if ( ! $jobs || $item['number'] >= count( $applicants ) * count( $jobs ) ) {
			return 0;
		}
		// Everyone applies once per round, each round one job further, so nobody applies twice.
		$turn = $item['number'] % count( $applicants );
		$who  = $applicants[ $turn ];
		$job  = get_post( (int) $jobs[ ( $turn + intdiv( $item['number'], count( $applicants ) ) ) % count( $jobs ) ] );
		if ( ! $job ) {
			return 0;
		}
		$company = (string) get_post_meta( $job->ID, '_wcb_company_name', true );
		return self::insert(
			array(
				'post_type'   => 'wcb_application',
				'post_title'  => \WCB\Modules\Applications\ApplicationsMeta::post_title( (string) get_the_author_meta( 'display_name', $who ), $job->post_title ),
				'post_name'   => $slug,
				'post_author' => $who,
				'meta_input'  => array(
					'_wcb_job_id'                => $job->ID,
					'_wcb_candidate_id'          => $who,
					'_wcb_status'                => $item['status'],
					'_wcb_cover_letter'          => strtr(
						$item['cover'],
						array(
							'{job}'     => $job->post_title,
							'{company}' => $company,
						)
					),
					'_wcb_job_title_snapshot'    => $job->post_title,
					'_wcb_company_name_snapshot' => $company,
				),
			),
			max( (int) get_post_time( 'U', true, $job ) + HOUR_IN_SECONDS, $start - $item['posted'] * DAY_IN_SECONDS )
		);
	}

	/**
	 * Insert a published post marked as sample data.
	 *
	 * @param array<string, mixed> $post Post fields, unslashed.
	 * @param int                  $when Timestamp; a moment to come is moved to an hour ago.
	 * @return int Post ID, or 0.
	 */
	private static function insert( array $post, int $when ): int {
		$post['post_status']               = 'publish';
		$post['post_date_gmt']             = gmdate( 'Y-m-d H:i:s', min( $when, time() - HOUR_IN_SECONDS ) );
		$post['meta_input']['_wcb_sample'] = 1;
		$id                                = wp_insert_post( wp_slash( $post ) );
		return is_wp_error( $id ) ? 0 : $id;
	}

	/**
	 * Term id by name; the term is made when it does not exist.
	 *
	 * @param string $name     Term name.
	 * @param string $taxonomy Taxonomy.
	 * @return int
	 */
	private static function term( string $name, string $taxonomy ): int {
		// Remote is the reserved term the location filter uses, not a second place.
		$term = 'Remote' === $name ? get_term_by( 'slug', 'remote', $taxonomy ) : get_term_by( 'name', $name, $taxonomy );
		if ( $term instanceof \WP_Term ) {
			return $term->term_id;
		}
		$made = wp_insert_term( $name, $taxonomy );
		return is_wp_error( $made ) ? 0 : (int) $made['term_id'];
	}

	/**
	 * Convert the lightweight markdown used in sample job content (blank-line
	 * paragraphs, `**Heading:**` lines, `- ` bullets) into clean HTML, so the
	 * demo jobs render as structured content - headings, paragraphs, and lists -
	 * on the frontend and in the editor, instead of raw markdown.
	 *
	 * @since 1.3.1
	 *
	 * @param  string $content Markdown-ish sample content.
	 * @return string HTML.
	 */
	private static function to_html( string $content ): string {
		$html = '';
		$list = array();

		foreach ( explode( "\n", trim( $content ) ) as $raw ) {
			$line = trim( $raw );
			if ( '' === $line ) {
				continue;
			}

			if ( preg_match( '/^[-*]\s+(.+)/', $line, $m ) ) {
				$list[] = $m[1];
				continue;
			}

			if ( $list ) {
				$html .= '<ul><li>' . implode( '</li><li>', array_map( 'esc_html', $list ) ) . '</li></ul>';
				$list  = array();
			}

			if ( preg_match( '/^\*\*(.+?):?\*\*$/', $line, $m ) ) {
				$html .= '<h3>' . esc_html( $m[1] ) . '</h3>';
			} else {
				$html .= '<p>' . esc_html( $line ) . '</p>';
			}
		}

		if ( $list ) {
			$html .= '<ul><li>' . implode( '</li><li>', array_map( 'esc_html', $list ) ) . '</li></ul>';
		}

		return $html;
	}

	/**
	 * SQL condition for a job post (alias `p`) that is the owner's own, not wizard
	 * sample data: no `_wcb_sample` marker, not a tracked sample id, and not one
	 * of the `wcb-sample-` slugs older installs created without the marker.
	 *
	 * The one definition behind the Getting started checklist and the Employers
	 * count, so sample jobs never make their author an employer.
	 *
	 * @since 1.8.4
	 * @return string SQL starting with AND.
	 */
	public static function own_job_sql(): string {
		global $wpdb;
		$sql = $wpdb->prepare(
			" AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} sm WHERE sm.post_id = p.ID AND sm.meta_key = %s AND sm.meta_value = %s ) AND p.post_name NOT LIKE %s",
			'_wcb_sample',
			'1',
			'wcb-sample-%'
		);
		$ids = array_map( 'absint', (array) ( ( (array) get_option( 'wcb_sample_data_ids', array() ) )['jobs'] ?? array() ) );
		return $ids ? $sql . ' AND p.ID NOT IN ( ' . implode( ',', $ids ) . ' )' : $sql;
	}

	/**
	 * Whether a post is wizard sample data: marked, tracked, or one of the old
	 * `wcb-sample-` slugs. The same rule as own_job_sql(), for a single post.
	 *
	 * @since 1.8.4
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_sample( int $post_id ): bool {
		if ( '1' === (string) get_post_meta( $post_id, '_wcb_sample', true ) || str_starts_with( (string) get_post_field( 'post_name', $post_id ), 'wcb-sample-' ) ) {
			return true;
		}
		$tracked = (array) get_option( 'wcb_sample_data_ids', array() );
		foreach ( array( 'jobs', 'companies', 'candidates', 'applications' ) as $bucket ) {
			if ( in_array( $post_id, array_map( 'intval', (array) ( $tracked[ $bucket ] ?? array() ) ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * How many published jobs are the owner's own (see own_job_sql()).
	 *
	 * @since 1.8.4
	 * @return int
	 */
	public static function count_own_published_jobs(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- the fragment is prepared in own_job_sql().
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM ( SELECT 1 FROM {$wpdb->posts} p WHERE p.post_type = 'wcb_job' AND p.post_status = 'publish'" . self::own_job_sql() . ' LIMIT 1 ) t' );
	}

	/**
	 * How many applications from real people are on sample jobs. They stay when
	 * the samples go, without their job.
	 *
	 * @since 1.9.4
	 * @return int
	 */
	public static function count_real_applications(): int {
		global $wpdb;
		$tracked = (array) get_option( 'wcb_sample_data_ids', array() );
		$jobs    = implode( ',', array_map( 'intval', array_merge( array( 0 ), (array) ( $tracked['jobs'] ?? array() ) ) ) );
		$apps    = implode( ',', array_map( 'intval', array_merge( array( 0 ), (array) ( $tracked['applications'] ?? array() ) ) ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- both lists are integers.
		return (int) $wpdb->get_var(
			"SELECT COUNT( DISTINCT a.ID ) FROM {$wpdb->posts} j
			 INNER JOIN {$wpdb->postmeta} m ON m.meta_key = '_wcb_job_id' AND m.meta_value = CAST( j.ID AS CHAR )
			 INNER JOIN {$wpdb->posts} a ON a.ID = m.post_id AND a.post_type = 'wcb_application' AND a.post_status <> 'trash'
			 WHERE j.post_type = 'wcb_job'
			 AND ( j.ID IN ( {$jobs} ) OR j.post_name LIKE 'wcb-sample-%' OR EXISTS ( SELECT 1 FROM {$wpdb->postmeta} s WHERE s.post_id = j.ID AND s.meta_key = '_wcb_sample' AND s.meta_value = '1' ) )
			 AND a.ID NOT IN ( {$apps} )
			 AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} s WHERE s.post_id = a.ID AND s.meta_key = '_wcb_sample' AND s.meta_value = '1' )"
		);
		// phpcs:enable
	}

	/**
	 * Detect whether wizard sample data still exists on the site.
	 *
	 * Considers four signals so the cleanup button never silently
	 * disappears while demo content is still around:
	 * 1. The legacy `wcb_sample_data_installed` flag.
	 * 2. The tracked id map in `wcb_sample_data_ids`.
	 * 3. The `_wcb_sample = 1` post meta marker stamped at install time
	 *    (covers wcb_job, wcb_company, wcb_candidate).
	 * 4. wcb_job slugs prefixed with `wcb-sample-`, from before the marker.
	 *
	 * @since 1.1.1
	 *
	 * @return bool
	 */
	public static function present(): bool {
		if ( (bool) get_option( 'wcb_sample_data_installed', false ) ) {
			return true;
		}
		$ids = (array) get_option( 'wcb_sample_data_ids', array() );
		if ( ! empty( $ids ) ) {
			return true;
		}

		global $wpdb;

		// Meta marker — any CPT explicitly tagged at install time, including
		// posts an admin added manually then marked with `_wcb_sample = 1`.
		$tagged = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(p.ID)
				 FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s AND pm.meta_value = %s
				 WHERE p.post_type IN ( 'wcb_job', 'wcb_company', 'wcb_candidate' )",
				'_wcb_sample',
				'1'
			)
		);
		if ( $tagged > 0 ) {
			return true;
		}

		$jobs = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_name LIKE %s",
				'wcb_job',
				'wcb-sample-%'
			)
		);
		return $jobs > 0;
	}

	/**
	 * Remove what was seeded: tracked ids, anything marked `_wcb_sample = 1` and
	 * the `wcb-sample-` jobs of old versions. Running it again returns zeros.
	 *
	 * @since 1.0.0
	 *
	 * @return array{jobs: int, companies: int, candidates: int, applications: int, resumes: int, terms: int, notice?: string} Counts of removed items, plus a notice when real jobs were detached from a sample company.
	 */
	public static function remove(): array {
		$kept    = array();
		$ids     = (array) get_option( 'wcb_sample_data_ids', array() );
		$removed = array(
			'jobs'         => 0,
			'companies'    => 0,
			'candidates'   => 0,
			'applications' => 0,
			'resumes'      => 0,
			'terms'        => 0,
		);
		$deleted = array(
			'wcb_job'         => array(),
			'wcb_company'     => array(),
			'wcb_candidate'   => array(),
			'wcb_application' => array(),
			'wcb_resume'      => array(),
		);

		add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );

		// Applications before their jobs, so no applicant is told a job is gone.
		foreach ( (array) ( $ids['applications'] ?? array() ) as $app_id ) {
			if ( 'wcb_application' === get_post_type( (int) $app_id ) && wp_delete_post( (int) $app_id, true ) ) {
				++$removed['applications'];
			}
		}
		foreach ( (array) ( $ids['images'] ?? array() ) as $image_id ) {
			wp_delete_attachment( (int) $image_id, true );
		}

		// Jobs — tracked ids.
		foreach ( $ids['jobs'] ?? array() as $jid ) {
			$jid = (int) $jid;
			if ( $jid && get_post( $jid ) ) {
				wp_delete_post( $jid, true );
				$deleted['wcb_job'][ $jid ] = true;
				++$removed['jobs'];
			}
		}

		// Companies — tracked ids.
		foreach ( $ids['companies'] ?? array() as $cid ) {
			$cid = (int) $cid;
			if ( $cid && get_post( $cid ) ) {
				$kept                           = array_merge( $kept, self::delete_company( $cid ) );
				$deleted['wcb_company'][ $cid ] = true;
				++$removed['companies'];
			}
		}

		// Terms (only delete if still created by wizard — skip if user added jobs to them).
		foreach ( $ids['terms'] ?? array() as $entry ) {
			$term = get_term( (int) $entry['term_id'], $entry['taxonomy'] );
			if ( $term instanceof \WP_Term && 0 === $term->count ) {
				wp_delete_term( $term->term_id, $entry['taxonomy'] );
				++$removed['terms'];
			}
		}

		global $wpdb;

		// Meta marker sweep — every CPT post explicitly tagged `_wcb_sample = 1`
		// (install-time auto-tag plus anything an admin/import script marked
		// manually). Covers wcb_job, wcb_company, wcb_candidate so candidates
		// added during a demo are cleaned up alongside jobs and companies, and
		// Pro's sample resumes, also when Pro is switched off by then.
		$tagged = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_type
				 FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s AND pm.meta_value = %s
				 WHERE p.post_type IN ( 'wcb_job', 'wcb_company', 'wcb_candidate', 'wcb_application', 'wcb_resume' )
				 LIMIT 1000",
				'_wcb_sample',
				'1'
			)
		);
		foreach ( $tagged as $row ) {
			$post_id   = (int) $row->ID;
			$post_type = (string) $row->post_type;
			if ( isset( $deleted[ $post_type ][ $post_id ] ) ) {
				continue;
			}
			if ( ! get_post( $post_id ) ) {
				continue;
			}
			if ( 'wcb_company' === $post_type ) {
				$kept = array_merge( $kept, self::delete_company( $post_id ) );
			} else {
				wp_delete_post( $post_id, true );
			}
			$deleted[ $post_type ][ $post_id ] = true;
			$bucket                            = array(
				'wcb_job'         => 'jobs',
				'wcb_company'     => 'companies',
				'wcb_application' => 'applications',
				'wcb_resume'      => 'resumes',
			)[ $post_type ] ?? 'candidates';
			++$removed[ $bucket ];
		}

		// Orphan sweep — sites whose `wcb_sample_data_ids` got out of sync (manual
		// db edits, partial restores, an older wizard run that didn't track ids)
		// otherwise leave demo content stranded on the site forever. Match on
		// the wizard-emitted slug prefix, which is
		// unique to the seeder.
		$wcb_orphan_jobs = array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_name LIKE %s LIMIT 200",
					'wcb_job',
					'wcb-sample-%'
				)
			)
		);
		foreach ( $wcb_orphan_jobs as $wcb_orphan_job_id ) {
			if ( isset( $deleted['wcb_job'][ $wcb_orphan_job_id ] ) ) {
				continue;
			}
			if ( get_post( (int) $wcb_orphan_job_id ) ) {
				wp_delete_post( (int) $wcb_orphan_job_id, true );
				$deleted['wcb_job'][ $wcb_orphan_job_id ] = true;
				++$removed['jobs'];
			}
		}

		// Members linked to a sample company, and whoever ran the setup.
		foreach ( array_unique( array_merge( array( get_current_user_id() ), array_map( 'intval', (array) ( $ids['linked'] ?? array() ) ) ) ) as $user_id ) {
			$company = (int) get_user_meta( $user_id, '_wcb_company_id', true );
			if ( $company && ! get_post( $company ) ) {
				delete_user_meta( $user_id, '_wcb_company_id' );
			}
		}

		// The demo's own members, never somebody the caller passed. What an owner wrote as one of them stays.
		require_once ABSPATH . 'wp-admin/includes/user.php';
		foreach ( array_map( 'intval', (array) ( $ids['people'] ?? array() ) ) as $user_id ) {
			$user = get_userdata( $user_id );
			if ( $user && str_ends_with( $user->user_email, self::MAIL ) && get_current_user_id() !== $user_id ) {
				wp_delete_user( $user_id, get_current_user_id() ? get_current_user_id() : 1 );
				++$removed['candidates'];
			}
		}

		remove_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
		delete_option( 'wcb_sample_data_ids' );
		delete_option( 'wcb_sample_data_installed' );

		/**
		 * Fires after sample/demo data is removed. Pro hooks this to delete the
		 * demo resumes (and candidate users) it seeded.
		 *
		 * @since 1.3.1
		 */
		do_action( 'wcb_sample_data_removed' );

		$kept = array_unique( $kept );
		if ( $kept ) {
			// The notice is plain text: the stored title, not get_the_title(), which encodes & and curls quotes.
			$titles = array_map( static fn( $id ) => \WCB\Core\Text::title( (string) get_post_field( 'post_title', $id ) ), array_slice( $kept, 0, 3 ) );
			if ( count( $kept ) > 3 ) {
				/* translators: %d: number of jobs not named in the list */
				$titles[] = sprintf( __( 'and %d more', 'wp-career-board' ), count( $kept ) - 3 );
			}
			/* translators: 1: number of jobs, 2: their titles */
			$removed['notice'] = sprintf( _n( '%1$d of your own jobs was linked to a sample company. It stays published without a company: %2$s. Choose a company for it in the job editor.', '%1$d of your own jobs were linked to a sample company. They stay published without a company: %2$s. Choose a company for each in the job editor.', count( $kept ), 'wp-career-board' ), count( $kept ), implode( ', ', $titles ) );
		}

		return $removed;
	}

	/**
	 * Delete one sample company without closing the owner's real jobs.
	 *
	 * The job editor pre-selects the only company on a fresh site, which is a
	 * sample one, so a real job can point at it. Deleting the company closes
	 * every job attached to it; real ones are detached first and stay live.
	 *
	 * @since 1.8.4
	 *
	 * @param int $company_id Sample company post ID.
	 * @return int[] The real jobs that were detached and kept live.
	 */
	private static function delete_company( int $company_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- the own-job fragment is prepared in own_job_sql().
		$real = (array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} cm ON cm.post_id = p.ID AND cm.meta_key = %s AND cm.meta_value = %s WHERE p.post_type = %s",
				'_wcb_company_id',
				(string) $company_id,
				'wcb_job'
			) . self::own_job_sql()
		);
		$real = wp_parse_id_list( $real );
		foreach ( $real as $job_id ) {
			delete_post_meta( $job_id, '_wcb_company_id' );
			delete_post_meta( $job_id, '_wcb_company_name' );
		}
		wp_delete_post( $company_id, true );
		return $real;
	}

	/**
	 * The sample post for a slug, or null. A post that merely shares the slug
	 * (the owner's own "roastworks") is never adopted, so Remove Sample Data
	 * cannot delete it. A sample whose slug was taken lives under `wcb-sample-{slug}`.
	 *
	 * @since 1.8.4
	 *
	 * @param string $slug      Sample slug.
	 * @param string $post_type Post type.
	 * @return \WP_Post|null
	 */
	private static function find( string $slug, string $post_type ): ?\WP_Post {
		foreach ( array( $slug, 'wcb-sample-' . $slug ) as $candidate ) {
			$post = get_page_by_path( $candidate, OBJECT, $post_type );
			if ( $post && self::is_sample( (int) $post->ID ) ) {
				return $post;
			}
		}
		return null;
	}

	/**
	 * The slug a new sample post is saved under: the plain slug, or the
	 * `wcb-sample-` form when the owner already uses the plain one.
	 *
	 * @since 1.8.4
	 *
	 * @param string $slug      Sample slug.
	 * @param string $post_type Post type.
	 * @return string
	 */
	private static function free_slug( string $slug, string $post_type ): string {
		return get_page_by_path( $slug, OBJECT, $post_type ) ? 'wcb-sample-' . $slug : $slug;
	}
}
