<?php
/**
 * VIEWPORT (module viewport, 1.2.0). A page with no <meta name="viewport"> renders as a desktop page
 * shrunk onto a phone. Block themes get the tag from WordPress core and most classic themes print it in
 * header.php, so a missing one means a custom header. This module prints the tag Asky writes (option
 * asky_viewport, the tag's content attribute) early in wp_head, and nothing while the option is empty,
 * which is how Asky undoes it.
 *
 * Asky writes it only after reading the live page and finding no viewport tag. A theme that prints one
 * later would make two identical-purpose tags; the module also stays silent when WordPress core prints
 * its own (block themes), so that case never doubles.
 *
 * A site-wide setting: reading and writing need manage_options.
 *
 *   GET /asky/v1/viewport   { "managed": "width=device-width, initial-scale=1" | null }
 *   PUT /asky/v1/viewport   { "content": "..." } sets it; "" removes it
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const ASKY_CONNECTOR_VIEWPORT = 'asky_viewport';

/** Only the viewport properties browsers read, with plain values: nothing that could close the tag. */
function asky_connector_viewport_valid( $content ) {
	return is_string( $content ) && strlen( $content ) <= 200 && preg_match( '/^[a-z-]+=[a-z0-9.-]+(\s*,\s*[a-z-]+=[a-z0-9.-]+)*$/i', $content );
}

add_action(
	'wp_head',
	function () {
		if ( ! asky_connector_module_enabled( 'viewport' ) ) {
			return;
		}
		$own = get_option( ASKY_CONNECTOR_VIEWPORT, '' );
		if ( ! is_string( $own ) || '' === $own || ! asky_connector_viewport_valid( $own ) ) {
			return;
		}
		// Block themes: WordPress core prints the viewport itself. has_action answers with the priority,
		// and core hooks it at 0, so only false means "not there".
		if ( false !== has_action( 'wp_head', '_block_template_viewport_meta_tag' ) ) {
			return;
		}
		echo '<meta name="viewport" content="' . esc_attr( $own ) . '" />' . "\n";
	},
	1
);

function asky_connector_get_viewport() {
	$own = get_option( ASKY_CONNECTOR_VIEWPORT, '' );
	return array( 'managed' => is_string( $own ) && '' !== $own ? $own : null );
}

function asky_connector_put_viewport( WP_REST_Request $request ) {
	if ( ! asky_connector_module_enabled( 'viewport' ) ) {
		return new WP_Error( 'asky_module_disabled', 'Viewport writes are switched off on this site (ASKY_DISABLE_VIEWPORT).', array( 'status' => 409 ) );
	}
	$content = $request->get_param( 'content' );
	if ( ! is_string( $content ) ) {
		return new WP_Error( 'asky_bad_value', 'content must be text.', array( 'status' => 400 ) );
	}
	$content = trim( $content );
	if ( '' === $content ) {
		delete_option( ASKY_CONNECTOR_VIEWPORT );
	} elseif ( ! asky_connector_viewport_valid( $content ) ) {
		return new WP_Error( 'asky_bad_value', 'content must be viewport properties, for example "width=device-width, initial-scale=1".', array( 'status' => 400 ) );
	} else {
		update_option( ASKY_CONNECTOR_VIEWPORT, $content, true );
	}
	// Every page prints it: clear the whole page cache where a known cache plugin offers that.
	if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
		sg_cachepress_purge_cache();
	}
	if ( defined( 'LSCWP_V' ) ) {
		do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's documented purge API is this hook.
	}
	if ( function_exists( 'rocket_clean_domain' ) ) {
		rocket_clean_domain();
	}
	return asky_connector_get_viewport();
}

add_action(
	'rest_api_init',
	function () {
		$can_manage = function () {
			return current_user_can( 'manage_options' );
		};
		register_rest_route(
			'asky/v1',
			'/viewport',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => 'asky_connector_get_viewport',
					'permission_callback' => $can_manage,
				),
				array(
					'methods'             => 'PUT',
					'callback'            => 'asky_connector_put_viewport',
					'permission_callback' => $can_manage,
				),
			)
		);
	}
);
