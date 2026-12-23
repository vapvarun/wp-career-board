<?php
/**
 * Job form "Skills / Tags" field, shared by the job-form and job-form-simple blocks.
 *
 * A comma-separated text box that offers the site's own tags while the employer
 * types. The typed text lives in the host form's own state (`tags`), so its
 * preview, draft and submit read it directly.
 *
 * Expects:
 *   $wcb_tagfield_form (string) Host form store namespace, e.g. 'wcb-job-form'.
 *   $wcb_tagfield_id   (string) Id of the text box.
 *   $wcb_tagfield_hint (string) Help line under the box.
 *
 * @package WP_Career_Board
 * @since   1.8.7
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

wp_interactivity_state(
	'wcb-job-tag-field',
	array(
		// WordPress's own route: change what is offered with core's `rest_wcb_tag_query` filter.
		'url'         => rest_url( 'wp/v2/wcb_tag' ),
		'nonce'       => wp_create_nonce( 'wp_rest' ),
		/* translators: %s: comma-separated tag names. */
		'foundFormat' => __( 'Suggested tags: %s', 'wp-career-board' ),
	)
);
wp_enqueue_script_module( '@wcb/job-tag-field' );

$wcb_tagfield_context = (string) wp_json_encode(
	array(
		'form' => $wcb_tagfield_form,
		'tags' => array(),
	)
);
?>
<div class="wcb-form-field" data-wp-interactive="wcb-job-tag-field" data-wp-context="<?php echo esc_attr( $wcb_tagfield_context ); ?>">
	<label class="wcb-form-label" for="<?php echo esc_attr( $wcb_tagfield_id ); ?>"><?php esc_html_e( 'Skills / Tags', 'wp-career-board' ); ?></label>
	<input
		id="<?php echo esc_attr( $wcb_tagfield_id ); ?>"
		type="text"
		class="wcb-field"
		placeholder="<?php esc_attr_e( 'e.g. React, TypeScript, Node.js', 'wp-career-board' ); ?>"
		autocomplete="off"
		aria-describedby="<?php echo esc_attr( $wcb_tagfield_id . '-hint' ); ?>"
		data-wcb-field="tags"
		data-wp-bind--value="state.typed"
		data-wp-on--input="actions.type"
	/>
	<div class="wcb-tag-suggestions" role="group" aria-label="<?php esc_attr_e( 'Suggested tags', 'wp-career-board' ); ?>" hidden data-wp-bind--hidden="!state.hasTags">
		<template data-wp-each--tag="context.tags" data-wp-each-key="context.tag">
			<button type="button" class="wcb-tag-suggestions__tag" data-wp-on--click="actions.pick" data-wp-text="context.tag"></button>
		</template>
	</div>
	<span class="wcb-sr-only" role="status" data-wp-text="state.found"></span>
	<span class="wcb-form-hint" id="<?php echo esc_attr( $wcb_tagfield_id . '-hint' ); ?>"><?php echo esc_html( $wcb_tagfield_hint ); ?></span>
</div>
