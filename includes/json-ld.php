<?php
/**
 * Structured data: prints the JSON-LD block Asky attaches to a post when it publishes. Lifted from
 * the Code Snippets snippet Asky installed before this module existed ("Asky JSON-LD Schema",
 * features/cms/lib/wordpress-org/json-ld-snippet.ts in the Asky repo). Two things happen:
 *
 *   1. register_post_meta( '', 'asky_json_ld', ... ) so the WordPress REST API accepts the field
 *      when Asky publishes; without this WordPress silently drops it. The EMPTY post type is load
 *      bearing: it registers the meta for every type, so publishing into a custom post type needs no
 *      change here.
 *   2. On a singular page, the meta is printed as <script type="application/ld+json"> in the head.
 *
 * YIELDING TO THE SNIPPET. A site that already runs the Code Snippets snippet would otherwise print
 * the block twice while both are active. While Code Snippets is active and that snippet is active in
 * its table, this module prints nothing; Asky deactivates the snippet once it sees this feature, and
 * within five minutes (the check is cached that long) the plugin takes over. Checked only when Code
 * Snippets is loaded, so a site without it pays nothing.
 *
 * OPT-OUT. define( 'ASKY_DISABLE_JSON_LD', true ), or remove 'json_ld' through the
 * asky_modules filter. The meta stays registered either way (a publish must not lose the
 * field); only the printing stops and the feature leaves /status.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const ASKY_CONNECTOR_JSON_LD_META    = 'asky_json_ld';
const ASKY_CONNECTOR_JSON_LD_SNIPPET = 'Asky JSON-LD Schema';
const ASKY_CONNECTOR_JSON_LD_YIELD   = 'asky_connector_json_ld_yield';

add_action(
	'init',
	function () {
		register_post_meta(
			'',
			ASKY_CONNECTOR_JSON_LD_META,
			array(
				'show_in_rest'  => true,
				'single'        => true,
				'type'          => 'string',
				'auth_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
			)
		);
	}
);

/** True while the Code Snippets snippet that prints the same block is active on this site. */
function asky_connector_json_ld_snippet_active() {
	if ( ! defined( 'CODE_SNIPPETS_VERSION' ) && ! defined( 'CODE_SNIPPETS_FILE' ) ) {
		return false;
	}
	$cached = get_transient( ASKY_CONNECTOR_JSON_LD_YIELD );
	if ( 'yes' === $cached || 'no' === $cached ) {
		return 'yes' === $cached;
	}
	global $wpdb;
	$active   = false;
	$suppress = $wpdb->suppress_errors();
	// Code Snippets keeps its own table (and a network one on multisite); there is no API to ask it.
	// The result is cached in the transient above, so this runs at most once every five minutes.
	foreach ( array( $wpdb->prefix . 'snippets', $wpdb->base_prefix . 'ms_snippets' ) as $table ) {
		$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE name = %s AND active = 1', $table, ASKY_CONNECTOR_JSON_LD_SNIPPET ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- another plugin's table, cached in a transient.
		if ( null !== $count && (int) $count > 0 ) {
			$active = true;
			break;
		}
	}
	$wpdb->suppress_errors( $suppress );
	set_transient( ASKY_CONNECTOR_JSON_LD_YIELD, $active ? 'yes' : 'no', 5 * MINUTE_IN_SECONDS );
	return $active;
}

/** The JSON-LD block for the current singular page, or '' when there is none to print. */
function asky_connector_json_ld_block() {
	if ( ! asky_connector_module_enabled( 'json_ld' ) || ! is_singular() ) {
		return '';
	}
	$raw = get_post_meta( get_queried_object_id(), ASKY_CONNECTOR_JSON_LD_META, true );
	if ( ! is_string( $raw ) || '' === $raw ) {
		return '';
	}
	$decoded = json_decode( $raw );
	if ( null === $decoded ) {
		return '';
	}
	if ( asky_connector_json_ld_snippet_active() ) {
		return '';
	}
	return "\n<script type=\"application/ld+json\" class=\"asky-schema\">" . wp_json_encode( $decoded ) . "</script>\n";
}

add_action(
	'wp_head',
	function () {
		echo asky_connector_json_ld_block(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_json_encode output inside a script tag, as the snippet printed it.
	},
	20
);
