<?php
/**
 * CSV export of applications (admin screen and employer dashboard).
 *
 * @package WP_Career_Board
 * @since   1.8.0
 */

declare( strict_types=1 );

namespace WCB\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Streams applications as a formula-safe CSV.
 *
 * @since 1.8.0
 */
final class ApplicationsCsv {

	/**
	 * Stream a CSV of the applications a query selects.
	 *
	 * Walks the query 500 IDs at a time so "export all" on a large board never
	 * loads every row at once. Every cell is guarded against spreadsheet
	 * formula injection (a cover letter starting with "=" opens as text).
	 *
	 * Columns: ID, Job ID, Job Title, Applicant Name, Applicant Email,
	 * Status, Submitted, Cover Letter, Resume URL, Screening Answers (one
	 * "Question: answer" pair per line, since each job asks its own).
	 *
	 * @since 1.1.0
	 * @since 1.8.0 Takes query args; batched; formula-safe; status label.
	 *
	 * @param array<string,mixed> $query_args WP_Query args selecting the rows.
	 * @param callable|null       $can_export Per-row check; default edit_post (admin screen).
	 * @return void Exits after streaming.
	 */
	public static function stream( array $query_args, ?callable $can_export = null ): void {
		$filename = 'wcb-applications-' . Time::date_label( time(), '', 'Y-m-d-His' ) . '.csv';
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );

		$out = fopen( 'php://output', 'w' );
		// UTF-8 BOM so Excel respects the encoding.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- streaming to php://output, not a real file.
		fwrite( $out, "\xEF\xBB\xBF" );
		self::write( $out, $query_args, $can_export );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streaming to php://output, not a real file.
		fclose( $out );
		exit;
	}

	/**
	 * The same rows as text, a page at a time, without the resume addresses:
	 * a file uploaded before private files is a plain public link.
	 *
	 * @since 1.9.0
	 *
	 * @param array<string,mixed> $query_args WP_Query args selecting the rows.
	 * @param int                 $page       Page of 500 rows, from 1.
	 * @return array{csv: string, page: int, has_more: bool}
	 */
	public static function text( array $query_args, int $page ): array {
		$out  = fopen( 'php://temp', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- memory.
		$rows = self::write( $out, $query_args, null, $page, false );
		$csv  = (string) stream_get_contents( $out, -1, 0 );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- memory.
		return array(
			'csv'      => $csv,
			'page'     => $page,
			'has_more' => 500 === $rows,
		);
	}

	/**
	 * Write the heading and the rows.
	 *
	 * @param resource            $out        Output stream.
	 * @param array<string,mixed> $query_args WP_Query args selecting the rows.
	 * @param callable|null       $can_export Per-row check; null checks as the admin screen does.
	 * @param int                 $only_page  One page of 500, or 0 for every row.
	 * @param bool                $links      Include the resume address.
	 * @return int Rows found on the last page read.
	 */
	private static function write( $out, array $query_args, ?callable $can_export, int $only_page = 0, bool $links = true ): int {
		$can_export = $can_export ?? static fn ( int $app_id ): bool => current_user_can( 'edit_post', $app_id ); // phpcs:ignore WordPress.WP.Capabilities -- admin screen default, as before.
		self::csv_row(
			$out,
			array(
				__( 'ID', 'wp-career-board' ),
				__( 'Job ID', 'wp-career-board' ),
				__( 'Job title', 'wp-career-board' ),
				__( 'Applicant name', 'wp-career-board' ),
				__( 'Applicant Email', 'wp-career-board' ),
				__( 'Status', 'wp-career-board' ),
				/* translators: %s: timezone the times are shown in, e.g. Asia/Kolkata */
				sprintf( __( 'Submitted (%s)', 'wp-career-board' ), Time::display_timezone()->getName() ),
				__( 'Cover letter', 'wp-career-board' ),
				__( 'Resume URL', 'wp-career-board' ),
				__( 'Screening Answers', 'wp-career-board' ),
			)
		);

		// The job's questions, looked up once per job rather than once per row.
		$question_groups = array();

		$page = max( 1, $only_page );
		do {
			$batch_args = array_merge(
				$query_args,
				array(
					'fields'         => 'ids',
					// phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- bounded batch.
					'posts_per_page' => 500,
					'paged'          => $page,
					'no_found_rows'  => true,
				)
			);
			$ids        = wp_parse_id_list( get_posts( $batch_args ) );
			if ( $ids ) {
				update_postmeta_cache( $ids );
				cache_users( array_filter( array_map( static fn( $id ) => (int) get_post_meta( $id, '_wcb_candidate_id', true ), $ids ) ) );
			}

			foreach ( $ids as $app_id ) {
				if ( ! $can_export( (int) $app_id ) ) {
					continue;
				}
				$job_id        = (int) get_post_meta( $app_id, '_wcb_job_id', true );
				$candidate_id  = (int) get_post_meta( $app_id, '_wcb_candidate_id', true );
				$user          = $candidate_id > 0 ? get_userdata( $candidate_id ) : false;
				$attachment_id = (int) get_post_meta( $app_id, '_wcb_resume_attachment_id', true );
				$status        = (string) get_post_meta( $app_id, '_wcb_status', true );
				// A withdrawn candidate's email, letter, CV and answers stay off the employer's file.
				$shows = \WCB\Modules\Candidates\CandidatesModule::shows_candidate_data( $status );

				self::csv_row(
					$out,
					array(
						(string) $app_id,
						(string) $job_id,
						$job_id > 0 ? Text::title( (string) get_post_field( 'post_title', $job_id ) ) : '',
						$user instanceof \WP_User ? \WCB\Modules\Candidates\CandidatesModule::public_name( $user->ID ) : (string) get_post_meta( $app_id, '_wcb_guest_name', true ),
						$shows ? ( $user instanceof \WP_User ? $user->user_email : (string) get_post_meta( $app_id, '_wcb_guest_email', true ) ) : '',
						\WCB\Modules\Applications\ApplicationStatus::label( $status, \WCB\Modules\Applications\ApplicationStatus::AUDIENCE_ADMIN ),
						Time::date_label( Time::post_date_utc( get_post( $app_id ) ), '', 'Y-m-d H:i:s' ),
						$shows ? Text::title( (string) get_post_meta( $app_id, '_wcb_cover_letter', true ) ) : '',
						$links && $shows && $attachment_id > 0 ? \WCB\Core\PrivateFiles::url( $attachment_id ) : '',
						$shows ? implode(
							"\n",
							array_map(
								static fn ( array $answer ): string => $answer['label'] . ': ' . $answer['value'],
								\WCB\Core\FormCustomFields::labelled_values(
									$question_groups[ $job_id ] ??= (array) apply_filters( 'wcb_application_form_fields_groups', array(), $job_id ),
									(int) $app_id,
									'post_meta',
									\WCB\Api\Endpoints\ApplicationsEndpoint::FIELD_META_PREFIX
								)
							)
						) : '',
					)
				);
			}

			$wcb_batch = count( $ids );
			++$page;
		} while ( 500 === $wcb_batch && 0 === $only_page );

		return $wcb_batch;
	}

	/**
	 * Write one CSV row with every cell safe to open in a spreadsheet.
	 *
	 * A cell starting with = + - @ tab or CR is run as a formula by Excel,
	 * LibreOffice and Sheets; a leading apostrophe makes it plain text.
	 *
	 * @since 1.8.0
	 *
	 * @param resource           $out   Output stream.
	 * @param array<int, string> $cells Row cells.
	 * @return void
	 */
	private static function csv_row( $out, array $cells ): void {
		fputcsv( $out, array_map( array( self::class, 'cell' ), $cells ), ',', '"', '' );
	}

	/**
	 * One text cell made safe to open in a spreadsheet. Shared with Pro's
	 * credit ledger export; pass numbers straight through, or "-5" gains an
	 * apostrophe.
	 *
	 * @since 1.8.2
	 *
	 * @param string $cell Cell text.
	 * @return string
	 */
	public static function cell( string $cell ): string {
		return '' !== $cell && str_contains( "=+-@\t\r", $cell[0] ) ? "'" . $cell : $cell;
	}
}
