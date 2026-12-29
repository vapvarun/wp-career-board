<?php
/**
 * Text helpers for turning authored HTML into plain-text summaries.
 *
 * @package WP_Career_Board
 * @since   1.7.1
 */

declare( strict_types=1 );

namespace WCB\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plain-text derivations of user-authored HTML, and the typed web-address rule.
 *
 * @since 1.7.1
 */
final class Text {

	/** Post types whose title is text a member typed. */
	private const TITLE_TYPES = array( 'wcb_job', 'wcb_company', 'wcb_resume', 'wcb_application' );

	/**
	 * Trim authored HTML to a word-count summary, without fusing blocks.
	 *
	 * `wp_trim_words()` strips tags with `strip_tags()`, which removes the
	 * markup and joins whatever sat either side of it with no separator. Two
	 * paragraphs — `<p>…the Nordics.</p><p>Our teams…</p>` — come out as
	 * "the Nordics.Our teams". The same applies to `</li><li>`, `<br>` and
	 * every other block boundary, so any excerpt of a real job description ran
	 * words together at every paragraph and bullet.
	 *
	 * Seeding a space before every `<` guarantees a word break at each tag;
	 * `wp_trim_words()` then collapses the resulting whitespace run.
	 *
	 * This existed inline at four call sites — the job card excerpt, the
	 * single-job company blurb, the og:description meta and the REST excerpt
	 * the mobile app reads — three of which were missing the guard entirely.
	 *
	 * @since 1.7.1
	 *
	 * @param string $html  Authored HTML.
	 * @param int    $words Maximum words to keep.
	 * @param string $more  Trailing string when truncated.
	 * @return string Plain text, safe to escape at the point of output.
	 */
	public static function excerpt( string $html, int $words, string $more = '&hellip;' ): string {
		// Decode after trimming: authored text keeps entities (&#039;) that would
		// otherwise show literally once the caller escapes it for output.
		return html_entity_decode( wp_trim_words( str_replace( '<', ' <', strip_shortcodes( $html ) ), $words, $more ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ); // decode-ok: tags are stripped first and callers escape the text.
	}

	/**
	 * A stored title, name or typed text field as plain text: "&lt;3" is "<3".
	 *
	 * A typed "<" is stored encoded (WordPress does it for titles, line_to_save() and
	 * lines_to_save() for other fields), so no markup can hide in it. Use this where
	 * the text is data (REST, block state, email subjects, CSV). It only
	 * decodes: escape the result when you print it as HTML, never strip tags from it.
	 *
	 * @since 1.8.7
	 *
	 * @param string $stored Title as stored.
	 * @return string Plain text, not safe as HTML.
	 */
	public static function title( string $stored ): string {
		return html_entity_decode( $stored, ENT_QUOTES | ENT_HTML5, 'UTF-8' ); // decode-ok: returned as text; every caller escapes or writes it as text.
	}

	/**
	 * The title to save from an edit form: the stored one when it was not changed.
	 *
	 * The form shows title(), so an unchanged title comes back decoded.
	 *
	 * @since 1.8.7
	 *
	 * @param string $typed  Title from the request.
	 * @param string $stored Title as stored.
	 * @return string
	 */
	public static function title_to_save( string $typed, string $stored ): string {
		return self::title( $stored ) === $typed ? $stored : self::line_to_save( $typed );
	}

	/**
	 * Keep a typed "<" encoded in job, company, resume and application titles, whoever saves them.
	 *
	 * WordPress lets an administrator store "<b>" in a title as a real tag, and
	 * removes "<b>" when the user has no unfiltered_html (multisite). So a title
	 * with "<" is encoded as it was sent, and then cleaned the way WordPress does.
	 *
	 * @since 1.8.7
	 * @since 1.9.0 Reads the title as sent.
	 *
	 * @param array<string, mixed> $data    Slashed post data (wp_insert_post_data).
	 * @param array<string, mixed> $postarr Sanitized data passed to wp_insert_post().
	 * @param array<string, mixed> $raw     The same data before sanitizing.
	 * @return array<string, mixed>
	 */
	public static function encode_post_title( array $data, array $postarr = array(), array $raw = array() ): array {
		if ( ! in_array( $data['post_type'] ?? '', self::TITLE_TYPES, true ) ) {
			return $data;
		}
		$sent               = (string) ( $raw['post_title'] ?? '' );
		$data['post_title'] = str_contains( $sent, '<' )
			? sanitize_post_field( 'post_title', str_replace( '<', '&lt;', $sent ), (int) ( $postarr['ID'] ?? 0 ), 'db' )
			: str_replace( '<', '&lt;', (string) ( $data['post_title'] ?? '' ) );
		return $data;
	}

	/**
	 * The wp-admin title box shows a job, company, resume or application title as typed.
	 *
	 * @since 1.8.7
	 *
	 * @param string $title   Stored title (edit_post_title); WordPress escapes the result.
	 * @param int    $post_id Post ID.
	 * @return string
	 */
	public static function edit_box_title( $title, $post_id ): string {
		return in_array( get_post_type( (int) $post_id ), self::TITLE_TYPES, true ) ? self::title( (string) $title ) : (string) $title;
	}

	/**
	 * The Quick Edit title box shows the title as typed too. Core has no filter for it.
	 *
	 * @since 1.9.0
	 *
	 * @param string $hook Admin page.
	 * @return void
	 */
	public static function quick_edit_title( string $hook ): void {
		if ( 'edit.php' !== $hook || ! in_array( get_current_screen()->post_type ?? '', self::TITLE_TYPES, true ) ) {
			return;
		}
		wp_add_inline_script(
			'inline-edit-post',
			"jQuery( function ( $ ) {
	var edit = window.inlineEditPost.edit;
	window.inlineEditPost.edit = function () {
		var result = edit.apply( this, arguments ), box = $( '.inline-edit-row:visible input[name=\"post_title\"]' ), text = document.createElement( 'textarea' );
		text.innerHTML = box.val() || '';
		box.val( text.value );
		return result;
	};
} );"
		);
	}

	/**
	 * One typed line, ready to store: nothing typed is lost and no tag can hide in it.
	 *
	 * sanitize_text_field() alone removes everything between "<" and ">". Read it
	 * back with title(). The caller passes plain text, never stored text.
	 *
	 * @since 1.8.7
	 *
	 * @param string $typed Plain text from a request.
	 * @param int    $max   Longest text kept, in typed characters; 0 for no limit.
	 * @return string
	 */
	public static function line_to_save( string $typed, int $max = 0 ): string {
		return sanitize_text_field( self::encode( $typed, $max ) );
	}

	/**
	 * Typed text with its line breaks, ready to store. See line_to_save().
	 *
	 * @since 1.8.7
	 *
	 * @param string $typed Plain text from a request.
	 * @param int    $max   Longest text kept, in typed characters; 0 for no limit.
	 * @return string
	 */
	public static function lines_to_save( string $typed, int $max = 0 ): string {
		return sanitize_textarea_field( self::encode( $typed, $max ) );
	}

	/**
	 * Encode "<", and "&" only where title() would read it as a code ("&lt;").
	 *
	 * @param string $typed Plain text.
	 * @param int    $max   Longest text kept; 0 for no limit.
	 * @return string
	 */
	private static function encode( string $typed, int $max ): string {
		$typed = $max > 0 ? mb_substr( trim( $typed ), 0, $max ) : $typed;
		return str_replace( '<', '&lt;', (string) preg_replace( '/&(?=#?[a-z0-9]+;)/i', '&amp;', $typed ) );
	}

	/**
	 * A cover letter or bio from a request as plain text.
	 *
	 * The website's editor sends its blocks as HTML; every other client sends text,
	 * where "<p>" is something the person typed. Only a value that is blocks from
	 * start to end is read as HTML.
	 *
	 * @since 1.8.7
	 *
	 * @param string $sent Value from the request.
	 * @return string Plain text; store it with lines_to_save().
	 */
	public static function from_request( string $sent ): string {
		return preg_match( '#^\s*<(p|h[1-6]|ul|ol|blockquote)\b[^>]*>.*</(p|h[1-6]|ul|ol|blockquote)>\s*$#is', $sent ) ? self::from_editor( $sent ) : $sent;
	}

	/**
	 * HTML in which a typed "[" is a character, never the start of a shortcode.
	 *
	 * Block comments (<!-- wp:... -->) stay as they are: "[" is data in a block's
	 * settings, and job_description() removes them. Saving the result again
	 * changes nothing, also after kses, which writes &#91; as &#091;.
	 *
	 * @since 1.8.7
	 *
	 * @param string $html HTML to store.
	 * @return string
	 */
	public static function literal_brackets( string $html ): string {
		$parts = preg_split( '/(<!--\s*\/?wp:.*?-->)/s', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		foreach ( false === $parts ? array( $html ) : $parts as $i => $part ) {
			$parts[ $i ] = 1 === $i % 2 ? $part : str_replace( array( '[', '&#091;' ), '&#91;', $part );
		}
		return implode( '', $parts );
	}

	/**
	 * HTML without block comments (<!-- wp:... -->), so WordPress finds no block to run.
	 *
	 * Repeated, because removing one can join the halves of another; whatever is
	 * then left of one becomes text.
	 *
	 * @since 1.8.7
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public static function without_block_comments( string $html ): string {
		do {
			$before = $html;
			$html   = preg_replace( '/<!--\s*\/?wp:.*?-->\s*/s', '', $before ) ?? $before;
		} while ( $html !== $before );
		return (string) preg_replace( '/<!--(?=\s*\/?wp:)/', '&lt;!--', $html );
	}

	/**
	 * Show dash lists typed in the rich editor as bullet lists.
	 *
	 * The job and company editors start a new paragraph on every Enter, so a
	 * list typed as "- item" lines is stored as <p>- item</p><p>- item</p>, and
	 * imported text often arrives as one paragraph: "You bring: - a - b - c".
	 * Both rendered as dash-strewn prose. Display only: stored content is not
	 * rewritten, and prose with a single dash is left alone.
	 *
	 * @since 1.8.1
	 *
	 * @param string $html Authored HTML.
	 * @return string HTML with those runs as <ul> lists.
	 */
	public static function dash_lists( string $html ): string {
		$item = '/^\s*[-*\x{2022}]\s+/u';
		// 1. Consecutive "<p>- item</p>" paragraphs become one list.
		$html = (string) preg_replace_callback(
			'#(?:<p>\s*[-*\x{2022}]\s+.*?</p>\s*)+#su',
			static function ( array $m ) use ( $item ): string {
				preg_match_all( '#<p>(.*?)</p>#s', $m[0], $paras );
				return '<ul><li>' . implode( '</li><li>', array_map( static fn ( $p ) => trim( (string) preg_replace( $item, '', $p ) ), $paras[1] ) ) . '</li></ul>';
			},
			$html
		);
		// 2. "Intro: - a - b" in one paragraph becomes the intro plus a list
		// (two or more items, after a colon, so ordinary dashes stay prose).
		return (string) preg_replace_callback(
			'#<p>((?:(?!</p>).)*?:\s*(?:</(?:b|strong|em)>)?)\s+-\s+((?:(?!</p>).)+?\s-\s(?:(?!</p>).)+?)</p>#su',
			static fn ( array $m ): string => '<p>' . trim( $m[1] ) . '</p><ul><li>' . implode( '</li><li>', array_map( 'trim', preg_split( '/\s+-\s+/', $m[2] ) ) ) . '</li></ul>',
			$html
		);
	}

	/**
	 * A job's description as the job page shows it: safe HTML with its
	 * paragraphs, headings and lists. '' when the job has none.
	 *
	 * The job page and GET /jobs/{id} both use it, so they never disagree.
	 *
	 * @since 1.8.7
	 *
	 * @param \WP_Post $job Job post.
	 * @return string
	 */
	public static function job_description( \WP_Post $job ): string {
		if ( '' === trim( wp_strip_all_tags( $job->post_content ) ) ) {
			return '';
		}

		// Convert common markdown patterns (bold, italic, headings, lists) that users
		// naturally type in the frontend textarea to HTML.
		// Block-editor descriptions carry <!-- wp:* --> comments; wpautop turns each into an empty paragraph.
		$html    = self::dash_lists( self::without_block_comments( $job->post_content ) );
		$html    = (string) preg_replace( '/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $html );
		$html    = (string) preg_replace( '/(?<!\*)\*(?![\*\s])(.+?)(?<!\s)\*(?!\*)/m', '<em>$1</em>', $html );
		$html    = (string) preg_replace( '/^## (.+)$/m', '<h4>$1</h4>', $html );
		$html    = (string) preg_replace( '/^# (.+)$/m', '<h3>$1</h3>', $html );
		$out     = array();
		$in_list = false;
		foreach ( explode( "\n", $html ) as $line ) {
			$is_item = 1 === preg_match( '/^[*-] (.+)$/', $line, $item );
			if ( $is_item !== $in_list ) {
				$out[]   = $is_item ? '<ul>' : '</ul>';
				$in_list = $is_item;
			}
			$out[] = $is_item ? '<li>' . $item[1] . '</li>' : $line;
		}
		if ( $in_list ) {
			$out[] = '</ul>';
		}
		$html = implode( "\n", $out );

		// Not the_content: the job page itself can be printed by that filter, and
		// running it again here recursed until PHP ran out of memory.
		//
		// Shortcodes only for authors trusted with unfiltered HTML
		// (admins/editors), never once per nested render: an employer's
		// [wcb_job_single] used to recurse the same way.
		static $rendering = false;
		if ( ! $rendering && user_can( (int) $job->post_author, 'unfiltered_html' ) ) { // phpcs:ignore WordPress.WP.Capabilities -- a property of the author, not a permission gate for the viewer.
			$rendering = true;
			try {
				$html = do_shortcode( $html );
			} finally {
				$rendering = false;
			}
		} else {
			$html = strip_shortcodes( $html );
		}
		return wp_kses_post( wpautop( $html ) );
	}

	/**
	 * A company's description as the company page shows it: safe HTML with its
	 * paragraphs and lists. '' when the company has none.
	 *
	 * The company page and GET /employers/{id} both use it, so they never disagree.
	 *
	 * @since 1.8.7
	 *
	 * @param \WP_Post $company Company post.
	 * @return string
	 */
	public static function company_description( \WP_Post $company ): string {
		// Block-editor text carries <!-- wp:* --> comments; wpautop turns each into an empty paragraph.
		$html = self::without_block_comments( $company->post_content );
		if ( '' === trim( wp_strip_all_tags( $html ) ) && ! preg_match( '/<(?:img|video|audio)\b/i', $html ) ) {
			return '';
		}
		return trim( wp_kses_post( self::dash_lists( wpautop( $html ) ) ) );
	}

	/**
	 * Editor output for a plain-text field, with its paragraphs and lists kept.
	 *
	 * The cover letter and the candidate bio are plain text: the bio is the
	 * WordPress user description, which core runs through wp_filter_kses on
	 * save, and every reader (employer dashboard, CSV, resume page, theme
	 * author boxes) shows text. Their editors still send HTML, and stripping
	 * the tags joined every paragraph and list item into one line. Block
	 * boundaries become blank lines, list items "- " lines, the same shape the
	 * editor reads back into paragraphs and lists. Text with no block tags
	 * (older clients, imports) passes through unchanged.
	 *
	 * @since 1.8.2
	 *
	 * @param string $html Editor output, HTML or plain text.
	 * @return string Plain text; the caller still sanitizes it.
	 */
	public static function from_editor( string $html ): string {
		if ( ! preg_match( '#<(?:p|h[1-6]|ul|ol|li|br|blockquote|div)\b#i', $html ) ) {
			return $html;
		}
		// A multipart form sends the editor's newlines as CRLF.
		$html = str_replace( array( "\r\n", "\r" ), "\n", $html );
		$html = (string) preg_replace( '#<li\b[^>]*>#i', "\n- ", $html );
		$html = (string) preg_replace( '#<br\s*/?>#i', "\n", $html );
		$html = (string) preg_replace( '#</(?:p|h[1-6]|ul|ol|blockquote|div)>#i', "\n\n", $html );
		$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ); // decode-ok: callers store it with lines_to_save().
		$text = (string) preg_replace( '/[ \t]+\n/', "\n", $text );
		return trim( (string) preg_replace( "/\n{3,}/", "\n\n", $text ) );
	}

	/**
	 * A web address someone typed, as a usable http(s) URL, or '' when it is not one.
	 *
	 * A bare domain gets https (core would add http); plain words ("my site")
	 * and other schemes give ''. Every save path and every display uses it, so
	 * a value stored before 1.8.4 shows no dead link without a data rewrite.
	 *
	 * @since 1.8.4
	 *
	 * @param string $raw Typed value.
	 * @return string
	 */
	public static function web_url( string $raw ): string {
		$raw = trim( $raw );
		$url = esc_url_raw( $raw, array( 'http', 'https' ) );
		// esc_url_raw() added http:// to a bare domain; nearly every site serves https.
		if ( str_starts_with( $url, 'http://' ) && 0 !== stripos( $raw, 'http://' ) ) {
			$url = 'https://' . substr( $url, 7 );
		}
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		// An email typed into a web-address field parses as user@host and would pass the host check below.
		if ( null !== wp_parse_url( $url, PHP_URL_USER ) ) {
			return '';
		}
		// A host is dot-separated labels; esc_url_raw() turns a space into %20, which no host has.
		return preg_match( '/^[a-z0-9\x80-\xff](?:[a-z0-9\x80-\xff-]*[a-z0-9\x80-\xff])?(?:\.[a-z0-9\x80-\xff](?:[a-z0-9\x80-\xff-]*[a-z0-9\x80-\xff])?)+$/i', $host ) ? $url : '';
	}

	/**
	 * Whether a typed value is something web_url() would drop: not empty, but not a web address.
	 *
	 * Callers that store a value use this to tell the person instead of clearing the field silently.
	 *
	 * @since 1.8.4
	 *
	 * @param string $raw Typed value.
	 * @return bool
	 */
	public static function is_refused_url( string $raw ): bool {
		return '' !== trim( $raw ) && '' === self::web_url( $raw );
	}

	/**
	 * The one sentence shown when a web address is refused.
	 *
	 * @since 1.8.4
	 *
	 * @param bool $apply True for the Apply URL field, which also points to Apply Email.
	 * @return string
	 */
	public static function web_url_error( bool $apply = false ): string {
		return $apply
			? __( 'Enter a web address, like https://example.com/apply. For an email address, use Apply Email.', 'wp-career-board' )
			: __( 'Enter a full web address, like https://example.com', 'wp-career-board' );
	}

	/**
	 * An email address someone typed, or '' when it is not one as typed.
	 *
	 * Core's sanitize_email() drops spaces and stray characters first, so "me@example.com
	 * I have" became another, valid-looking address. Cleaning may not change it here.
	 *
	 * @since 1.9.0
	 *
	 * @param mixed $typed Typed value.
	 * @return string
	 */
	public static function email( $typed ): string {
		$typed = is_string( $typed ) ? trim( $typed ) : '';
		return is_email( $typed ) && sanitize_email( $typed ) === $typed ? $typed : '';
	}
}
