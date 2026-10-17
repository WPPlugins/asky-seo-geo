<?php
/**
 * Redirects (module redirects, 1.1.0): a permanent redirect from an address that no longer exists to
 * the page that replaced it, the fix Asky suggests for a dead page with a clear successor.
 *
 * SAFE BY CONSTRUCTION. A redirect answers only when WordPress itself would answer 404 for that
 * address, so it can never take over a live page (a page restored at the old address wins again at
 * once). Both addresses must be on this site's own host. Stored in one option (asky_redirects), keyed
 * by path; an empty list costs one autoloaded option read on 404s only.
 *
 * A site-wide setting, so it needs a user who can manage options (an Administrator).
 *
 * OPT-OUT. ASKY_DISABLE_REDIRECTS, or remove 'redirects' through the asky_modules filter: the stored
 * redirects stop answering and the routes refuse.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const ASKY_CONNECTOR_REDIRECTS = 'asky_redirects';
const ASKY_CONNECTOR_MAX_REDIRECTS = 2000;

/** The path a redirect is keyed by: lowercase, no query, no trailing slash ("/" for the front page). */
function asky_connector_redirect_key( $url ) {
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	$path = '/' . trim( strtolower( rawurldecode( $path ) ), '/' );
	return $path;
}

/** Whether an absolute address is on this site's own host. */
function asky_connector_same_site( $url ) {
	$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	$home = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	return '' !== $host && preg_replace( '/^www\./', '', $host ) === preg_replace( '/^www\./', '', $home );
}

/** @return array<string, array{to: string, created: string}> */
function asky_connector_redirects() {
	$all = get_option( ASKY_CONNECTOR_REDIRECTS, array() );
	return is_array( $all ) ? $all : array();
}

add_action(
	'template_redirect',
	function () {
		if ( ! is_404() || ! asky_connector_module_enabled( 'redirects' ) ) {
			return;
		}
		$all = asky_connector_redirects();
		if ( ! $all ) {
			return;
		}
		$request = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$key     = asky_connector_redirect_key( $request );
		if ( isset( $all[ $key ]['to'] ) ) {
			wp_safe_redirect( $all[ $key ]['to'], 301, 'Asky' );
			exit;
		}
	},
	1
);

function asky_connector_get_redirects() {
	$out = array();
	foreach ( asky_connector_redirects() as $from => $r ) {
		$out[] = array( 'from' => $from, 'to' => $r['to'], 'created' => $r['created'] );
	}
	return array( 'redirects' => $out );
}

function asky_connector_put_redirect( WP_REST_Request $request ) {
	if ( ! asky_connector_module_enabled( 'redirects' ) ) {
		return new WP_Error( 'asky_module_disabled', 'Redirects are switched off on this site (ASKY_DISABLE_REDIRECTS).', array( 'status' => 409 ) );
	}
	$from = esc_url_raw( (string) $request->get_param( 'from' ), array( 'http', 'https' ) );
	$to   = esc_url_raw( (string) $request->get_param( 'to' ), array( 'http', 'https' ) );
	if ( ! $from || ! $to || ! asky_connector_same_site( $from ) || ! asky_connector_same_site( $to ) ) {
		return new WP_Error( 'asky_bad_value', 'from and to must be full addresses on this site.', array( 'status' => 400 ) );
	}
	$key = asky_connector_redirect_key( $from );
	if ( '/' === $key || asky_connector_redirect_key( $to ) === $key ) {
		return new WP_Error( 'asky_bad_value', 'A redirect needs two different addresses, and never the front page.', array( 'status' => 400 ) );
	}
	// Only an address WordPress does not serve: a page that exists keeps answering itself.
	if ( url_to_postid( $from ) ) {
		return new WP_Error( 'asky_page_exists', 'This address is a page on the site, so it is not redirected.', array( 'status' => 409 ) );
	}
	$all = asky_connector_redirects();
	if ( count( $all ) >= ASKY_CONNECTOR_MAX_REDIRECTS && ! isset( $all[ $key ] ) ) {
		return new WP_Error( 'asky_too_many', 'The redirect list is full.', array( 'status' => 409 ) );
	}
	// A redirect to an address that itself redirects here would loop.
	$target_key = asky_connector_redirect_key( $to );
	if ( isset( $all[ $target_key ] ) ) {
		return new WP_Error( 'asky_bad_value', 'The target is itself redirected.', array( 'status' => 400 ) );
	}
	$all[ $key ] = array( 'to' => $to, 'created' => gmdate( 'c' ) );
	update_option( ASKY_CONNECTOR_REDIRECTS, $all, true );
	if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
		sg_cachepress_purge_cache( $from );
	}
	return asky_connector_get_redirects();
}

function asky_connector_delete_redirect( WP_REST_Request $request ) {
	$key = asky_connector_redirect_key( (string) $request->get_param( 'from' ) );
	$all = asky_connector_redirects();
	if ( isset( $all[ $key ] ) ) {
		unset( $all[ $key ] );
		update_option( ASKY_CONNECTOR_REDIRECTS, $all, true );
	}
	if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
		sg_cachepress_purge_cache( home_url( $key ) );
	}
	return asky_connector_get_redirects();
}

add_action(
	'rest_api_init',
	function () {
		$can_manage = function () {
			return current_user_can( 'manage_options' );
		};
		register_rest_route(
			'asky/v1',
			'/redirects',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => 'asky_connector_get_redirects',
					'permission_callback' => $can_manage,
				),
				array(
					'methods'             => 'POST',
					'callback'            => 'asky_connector_put_redirect',
					'permission_callback' => $can_manage,
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => 'asky_connector_delete_redirect',
					'permission_callback' => $can_manage,
				),
			)
		);
	}
);
