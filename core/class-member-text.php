<?php
/**
 * Job, company and resume text written by members stays text.
 *
 * @package WP_Career_Board
 * @since   1.8.7
 */

declare( strict_types=1 );

namespace WCB\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WordPress runs the shortcodes and blocks it finds in a post. In text from
 * someone without unfiltered HTML it finds none: a "[" is a character and a
 * block comment is removed. An administrator's text works as in any post.
 *
 * Shown text is cleaned as WordPress reads it, so text stored earlier is
 * covered. Saved text is cleaned where a trusted author's name would later
 * vouch for a member's words.
 *
 * @since 1.8.7
 */
final class MemberText {

	private const TYPES = array( 'wcb_job', 'wcb_company', 'wcb_resume' );

	/**
	 * Hook the filters.
	 *
	 * @since 1.8.7
	 * @return void
	 */
	public static function boot(): void {
		add_filter( 'content_pagination', array( self::class, 'pages' ), PHP_INT_MAX, 2 );
		add_filter( 'the_content', array( self::class, 'content' ), PHP_INT_MIN );
		add_filter( 'wp_insert_post_data', array( self::class, 'on_save' ), 10, 3 );
		add_action( 'delete_user', array( self::class, 'on_author_deleted' ), 10, 2 );
		add_action(
			'remove_user_from_blog',
			static function ( $user_id, $blog_id, $reassign = 0 ): void {
				self::on_author_deleted( (int) $user_id, $reassign );
			},
			10,
			3
		);
	}

	/**
	 * Text with no shortcode or block left to run.
	 *
	 * @param string $html Stored text.
	 * @return string
	 */
	private static function plain( string $html ): string {
		return Text::literal_brackets( Text::without_block_comments( $html ) );
	}

	/**
	 * Whether a post holds a member's text.
	 *
	 * @param mixed $post Post.
	 * @return bool
	 */
	private static function is_members( $post ): bool {
		return $post instanceof \WP_Post && in_array( $post->post_type, self::TYPES, true ) && ! self::trusted( (int) $post->post_author );
	}

	/**
	 * Whether a person's text may hold shortcodes and blocks.
	 *
	 * @param int $user_id Author.
	 * @return bool
	 */
	private static function trusted( int $user_id ): bool {
		return user_can( $user_id, 'unfiltered_html' ); // phpcs:ignore WordPress.WP.Capabilities -- a property of the author, not a permission gate.
	}

	/**
	 * `content_pagination`: the text get_the_content() reads (pages, feeds,
	 * excerpts, the post content block).
	 *
	 * @since 1.8.7
	 *
	 * @param mixed $pages Pages of the post's text.
	 * @param mixed $post  Post.
	 * @return mixed
	 */
	public static function pages( $pages, $post = null ) {
		return is_array( $pages ) && self::is_members( $post ) ? array_map( static fn( $page ): string => self::plain( (string) $page ), $pages ) : $pages;
	}

	/**
	 * `the_content`: the stored text handed over directly, as core's REST route does.
	 *
	 * @since 1.8.7
	 *
	 * @param mixed $content Content about to be filtered.
	 * @return mixed
	 */
	public static function content( $content ) {
		$post = is_string( $content ) ? get_post() : null;
		return $post && $content === $post->post_content && self::is_members( $post ) ? self::plain( $content ) : $content;
	}

	/**
	 * `wp_insert_post_data`: clean the text a member writes.
	 *
	 * A job keeps "[" as a character unless both its author and the person
	 * changing the text are trusted. For a company or resume that is needed only
	 * when the author is trusted, or becomes so; a member's own is cleaned when shown.
	 *
	 * A save that leaves the text alone (a status change by cron) keeps it. That
	 * is read from the unsanitized data, because kses may rewrite the text.
	 *
	 * @since 1.8.7
	 *
	 * @param array<string, mixed> $data    Slashed post data about to be saved.
	 * @param array<string, mixed> $postarr Sanitized data passed to wp_insert_post().
	 * @param array<string, mixed> $raw     The same data before sanitizing.
	 * @return array<string, mixed>
	 */
	public static function on_save( array $data, array $postarr, array $raw = array() ): array {
		if ( ! in_array( $data['post_type'] ?? '', self::TYPES, true ) ) {
			return $data;
		}
		$old         = get_post( (int) ( $postarr['ID'] ?? 0 ) ? (int) $postarr['ID'] : -1 );
		$same        = $old && wp_unslash( (string) ( $raw['post_content'] ?? '' ) ) === $old->post_content;
		$was_trusted = ! $old || self::trusted( (int) $old->post_author );
		$typed       = ! $same && ! current_user_can( 'unfiltered_html' ); // phpcs:ignore WordPress.WP.Capabilities -- the core capability that decides who may save raw HTML.
		$vouched     = self::trusted( (int) ( $data['post_author'] ?? 0 ) );

		if ( $vouched && ( $typed || ! $was_trusted ) ) {
			$data['post_content'] = wp_slash( self::plain( wp_unslash( (string) $data['post_content'] ) ) );
		} elseif ( 'wcb_job' === $data['post_type'] && ( $typed || ! $was_trusted ) ) {
			$data['post_content'] = Text::literal_brackets( (string) $data['post_content'] );
		}
		return $data;
	}

	/**
	 * Before WordPress gives a deleted member's posts to another user, clean
	 * their text. WordPress moves them in one query, so no post filter runs.
	 *
	 * @since 1.8.7
	 *
	 * @param int      $user_id  User being deleted.
	 * @param int|null $reassign User receiving the content, or null.
	 * @return void
	 */
	public static function on_author_deleted( int $user_id, $reassign ): void {
		if ( ! $reassign || self::trusted( $user_id ) ) {
			return;
		}
		global $wpdb;
		$last = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- every status, in batches; the author index covers it.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_content FROM {$wpdb->posts} WHERE post_author = %d AND post_type IN ( 'wcb_job', 'wcb_company', 'wcb_resume' ) AND ID > %d AND ( post_content LIKE %s OR post_content LIKE %s ) ORDER BY ID LIMIT 200", $user_id, $last, '%[%', '%<!--%' ) );
			foreach ( $rows as $row ) {
				$last = (int) $row->ID;
				$text = self::plain( $row->post_content );
				if ( $text !== $row->post_content ) {
					$wpdb->update( $wpdb->posts, array( 'post_content' => $text ), array( 'ID' => $last ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- wp_update_post() would mail and re-date every job.
					clean_post_cache( $last );
				}
			}
		} while ( $rows );
	}
}
