<?php
/**
 * Plugin Name:       Asky SEO & GEO
 * Plugin URI:        https://askylabs.com
 * Description:       Lets Asky apply the technical SEO fixes you approve (page titles, meta descriptions, Open Graph text and images, canonical addresses, indexing settings, robots.txt, a missing viewport tag, site-wide defaults for pages without a canonical, share image or structured data, and image alt text, on every post type, with the page cache cleared after each change), print the structured data Asky publishes, and read your host's daily server logs for AI crawler visits.
 * Version:           1.4.2
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Asky Labs
 * License:           GPL-2.0-or-later
 * Text Domain:       asky-seo-geo
 *
 * WHAT THIS IS. A small REST API under /wp-json/asky/v1 that Asky calls with the site's existing
 * Application Password (the one the WordPress connection already uses). It exists because the routes
 * Asky would otherwise use are not dependable:
 *
 *   - Yoast exposes its meta fields over the core REST API on posts only, so pages and custom types
 *     cannot be written that way, and its Open Graph fields not at all.
 *   - Rank Math writes through its own route, rankmath/v1/updateMeta, which Wordfence's firewall
 *     blocks (verified on the Elementor rig, 2026-10-09). This plugin's route is not blocked (same
 *     rig, same day).
 *
 * The SEO plugin's own fields are written server side, after the capability check WordPress applies
 * in the editor (edit_post on that post). Nothing is public but /install (a random id): every other
 * route needs a signed-in user who can edit posts, and every read or write of a post needs edit rights on that exact post.
 *
 * WITHOUT AN SEO PLUGIN WordPress prints no meta description and no Open Graph tags. Then this plugin
 * keeps the values in its own post meta (_asky_*) and prints them itself. It never prints them while
 * an SEO plugin is active, so a page never gets two descriptions.
 *
 * ROUTES
 *   GET  /asky/v1/status               version, the SEO plugin in charge, the fields it can write, the caches found;
 *                                      1.4.2: language_sites (each language's home when it has its own domain) and install_id
 *   GET  /asky/v1/install              1.4.2: only the install id, public, so each language domain can show it is this site
 *   GET  /asky/v1/resolve?url=...      the post behind a URL on this site (url_to_postid; 1.4.2: in the language of its domain)
 *   GET  /asky/v1/posts/<id>/seo       the post's fields as stored (null where nothing is set)
 *   POST /asky/v1/posts/<id>/seo       { "fields": { "meta_description": "..." } } writes them; an empty
 *                                      string clears a field (how Asky undoes a change). Every field is
 *                                      validated before anything is written. Answers with the stored
 *                                      values read back and the caches purged.
 *                                      1.1.0: canonical, og_image and robots too (includes/head-fields.php).
 *   GET  /asky/v1/robots-txt                 the robots.txt content Asky manages, and whether a file shadows it
 *   PUT  /asky/v1/robots-txt                 { "content": "..." } replaces it; "" hands it back to WordPress
 *   GET|POST|DELETE /asky/v1/redirects       permanent redirects from dead addresses (includes/redirects.php)
 *   GET|PUT /asky/v1/viewport                1.2.0: the viewport tag printed when the theme prints none (includes/viewport.php)
 *   GET|PUT /asky/v1/site-defaults           1.3.0: a canonical, share image and structured data on pages that print none (includes/site-defaults.php)
 *   POST /asky/v1/posts/<id>/images/locate   { "srcs": [...] } where each image gets its alt, and what it is now
 *   POST /asky/v1/posts/<id>/images/alt      change image alt text where it is stored (includes/images.php)
 *   POST /asky/v1/content-edit               1.4.0: heading levels, link addresses and words, new H2s, on the raw content (includes/content-edit.php)
 *   GET  /asky/v1/logs/manifest              the host's daily access-log archives (includes/logs.php)
 *   PUT  /asky/v1/logs/sources/<id>          enable log reading for an Asky source; DELETE disables it
 *   GET  /asky/v1/logs/sources/<id>/page     one bounded page of parsed log lines
 *
 * MODULES. Everything the plugin does is a module that /status lists under `features`, and Asky
 * calls only what is listed: seo_fields (titles, descriptions, Open Graph, canonical and indexing, this
 * file and includes/head-fields.php), robots_txt (includes/head-fields.php), redirects
 * (includes/redirects.php), viewport (includes/viewport.php), site_defaults (includes/site-defaults.php), image_alt
 * and image_alt_patterns (includes/images.php), json_ld (includes/json-ld.php, prints the structured
 * data Asky publishes) and logs (includes/logs.php, server logs). A module is dormant until Asky uses it: a route nobody calls does nothing, and the
 * head hooks exit after one cached lookup on pages with nothing to print. To switch one off for a
 * site, define ASKY_DISABLE_<MODULE> (for example ASKY_DISABLE_LOGS) as true in
 * wp-config.php, or filter `asky_modules`; Asky then falls back to its previous path or
 * says the fix is by hand.
 *
 * Source of truth: wordpress/asky-seo-geo/ in the Asky repo. Build the zip with
 * scripts/wordpress-plugin/build-zip.mjs. The app's side is features/cms/lib/wordpress-org/connector.ts.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ASKY_CONNECTOR_VERSION', '1.4.2' );

/** Longest value accepted for any field. Titles and descriptions are far shorter; this only stops abuse. */
const ASKY_CONNECTOR_MAX_FIELD = 1000;

/** Every module this version ships, in the order /status lists them. seo_fields is the title, description and Open Graph writes. */
const ASKY_CONNECTOR_MODULES = array( 'seo_fields', 'image_alt', 'image_alt_patterns', 'json_ld', 'logs', 'robots_txt', 'redirects', 'viewport', 'site_defaults', 'content_edit' );

/**
 * The modules switched on for this site: all of them unless wp-config.php defines
 * ASKY_DISABLE_<MODULE> or the `asky_modules` filter removes one.
 *
 * @return string[]
 */
function asky_connector_modules() {
	$enabled = array();
	foreach ( ASKY_CONNECTOR_MODULES as $module ) {
		$constant = 'ASKY_DISABLE_' . strtoupper( $module );
		if ( defined( $constant ) && constant( $constant ) ) {
			continue;
		}
		$enabled[] = $module;
	}
	$filtered = apply_filters( 'asky_modules', $enabled );
	return array_values( array_intersect( ASKY_CONNECTOR_MODULES, is_array( $filtered ) ? $filtered : $enabled ) );
}

function asky_connector_module_enabled( $module ) {
	return in_array( $module, asky_connector_modules(), true );
}

require_once __DIR__ . '/includes/images.php';
require_once __DIR__ . '/includes/json-ld.php';
require_once __DIR__ . '/includes/logs.php';
require_once __DIR__ . '/includes/head-fields.php';
require_once __DIR__ . '/includes/redirects.php';
require_once __DIR__ . '/includes/viewport.php';
require_once __DIR__ . '/includes/site-defaults.php';
require_once __DIR__ . '/includes/content-edit.php';

/**
 * The SEO plugin in charge of this site's titles and descriptions, by what is loaded. When several
 * are active the first match wins, in this order. 'aioseo' and 'the_seo_framework' are detected so
 * the plugin knows to stay quiet, but their fields are not written yet (AIOSEO keeps them in its own
 * table, not post meta).
 *
 * @return string 'yoast' | 'rank_math' | 'seopress' | 'aioseo' | 'the_seo_framework' | 'none'
 */
function asky_connector_seo_plugin() {
	if ( defined( 'WPSEO_VERSION' ) ) {
		return 'yoast';
	}
	if ( ( defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath' ) ) && ! asky_connector_rank_math_dormant() ) {
		return 'rank_math';
	}
	if ( defined( 'SEOPRESS_VERSION' ) ) {
		return 'seopress';
	}
	if ( defined( 'AIOSEO_VERSION' ) ) {
		return 'aioseo';
	}
	if ( defined( 'THE_SEO_FRAMEWORK_VERSION' ) ) {
		return 'the_seo_framework';
	}
	return 'none';
}

/**
 * Whether Rank Math is installed but never set up: its account neither connected nor the setup skipped. Rank Math then
 * loads no frontend and no REST routes (RankMath\Helper::is_invalid_registration() gates both), so it prints none of
 * the fields this plugin would write into its keys, and this plugin prints its own instead. Found with WordPress
 * Playground, 2026-11-18. Any doubt (the method missing in some Rank Math version, or throwing) answers false, which
 * keeps the behaviour before 1.3.1, so no Rank Math version can break a page. Not cached: the helper reads cached
 * options, and a static would be wrong after switch_to_blog() on a network.
 *
 * @return bool
 */
function asky_connector_rank_math_dormant() {
	try {
		if ( ! is_callable( array( '\RankMath\Helper', 'is_invalid_registration' ) ) ) {
			return false;
		}
		return true === \RankMath\Helper::is_invalid_registration();
	} catch ( \Throwable $e ) {
		return false;
	}
}

/** Post meta keys per SEO plugin, per Asky field. A plugin missing here, or the seo_fields module switched off, has no writable fields. */
function asky_connector_meta_keys( $plugin ) {
	if ( ! asky_connector_module_enabled( 'seo_fields' ) ) {
		return array();
	}
	$keys = array(
		'yoast'     => array(
			'meta_title'       => '_yoast_wpseo_title',
			'meta_description' => '_yoast_wpseo_metadesc',
			'og_title'         => '_yoast_wpseo_opengraph-title',
			'og_description'   => '_yoast_wpseo_opengraph-description',
		),
		'rank_math' => array(
			'meta_title'       => 'rank_math_title',
			'meta_description' => 'rank_math_description',
			'og_title'         => 'rank_math_facebook_title',
			'og_description'   => 'rank_math_facebook_description',
		),
		'seopress'  => array(
			'meta_title'       => '_seopress_titles_title',
			'meta_description' => '_seopress_titles_desc',
			'og_title'         => '_seopress_social_fb_title',
			'og_description'   => '_seopress_social_fb_desc',
		),
		// No SEO plugin: this plugin's own fields, printed by asky_connector_print_head().
		'none'      => array(
			'meta_title'       => '_asky_meta_title',
			'meta_description' => '_asky_meta_description',
			'og_title'         => '_asky_og_title',
			'og_description'   => '_asky_og_description',
		),
	);
	return isset( $keys[ $plugin ] ) ? $keys[ $plugin ] + asky_connector_head_keys( $plugin ) : array();
}

/** Page caches this site has, so Asky can say whether a change will show at once. */
function asky_connector_caches() {
	$found = array();
	if ( defined( 'LSCWP_V' ) ) {
		$found[] = 'litespeed';
	}
	if ( function_exists( 'rocket_clean_post' ) ) {
		$found[] = 'wp_rocket';
	}
	if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
		$found[] = 'siteground';
	}
	if ( function_exists( 'w3tc_flush_post' ) ) {
		$found[] = 'w3_total_cache';
	}
	if ( function_exists( 'wpsc_delete_post_cache' ) ) {
		$found[] = 'wp_super_cache';
	}
	return $found;
}

/**
 * After a write: refresh what the SEO plugin caches about the post, then clear the post from every
 * page cache found. Returns the caches it asked to purge.
 */
function asky_connector_after_write( $post_id, $plugin ) {
	clean_post_cache( $post_id );
	// Yoast reads titles and descriptions from its indexables table, built on save_post. A meta write
	// alone does not rebuild it, so the page would keep printing the old text. Rebuild this post's
	// indexable through Yoast's own watcher; if its internals ever move, the write still stands and
	// Asky's live-page check reports that the page does not show it yet.
	if ( 'yoast' === $plugin && function_exists( 'YoastSEO' ) ) {
		$watcher = 'Yoast\\WP\\SEO\\Integrations\\Watchers\\Indexable_Post_Watcher';
		try {
			if ( class_exists( $watcher ) ) {
				$instance = YoastSEO()->classes->get( $watcher );
				if ( $instance && method_exists( $instance, 'build_indexable' ) ) {
					$instance->build_indexable( $post_id );
				}
			}
		} catch ( \Throwable $e ) {
			// Reported by the live-page check, not here.
		}
	}
	$purged = array();
	if ( defined( 'LSCWP_V' ) ) {
		do_action( 'litespeed_purge_post', $post_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's documented purge API is this hook.
		$purged[] = 'litespeed';
	}
	if ( function_exists( 'rocket_clean_post' ) ) {
		rocket_clean_post( $post_id );
		$purged[] = 'wp_rocket';
	}
	if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
		sg_cachepress_purge_cache( get_permalink( $post_id ) );
		$purged[] = 'siteground';
	}
	if ( function_exists( 'w3tc_flush_post' ) ) {
		w3tc_flush_post( $post_id );
		$purged[] = 'w3_total_cache';
	}
	if ( function_exists( 'wpsc_delete_post_cache' ) ) {
		wpsc_delete_post_cache( $post_id );
		$purged[] = 'wp_super_cache';
	}
	return $purged;
}

/** The post's fields as stored, null where nothing is set. */
function asky_connector_read_fields( $post_id, $plugin ) {
	$out = array();
	foreach ( asky_connector_meta_keys( $plugin ) as $field => $key ) {
		$value         = ASKY_CONNECTOR_ROBOTS_FIELD === $key ? asky_connector_robots_read( $post_id, $plugin ) : get_post_meta( $post_id, $key, true );
		$out[ $field ] = ( is_string( $value ) && '' !== $value ) ? $value : null;
	}
	return $out;
}

/** A post this user may edit, or a WP_Error that says why not. */
function asky_connector_editable_post( $id ) {
	$post = get_post( (int) $id );
	if ( ! $post ) {
		return new WP_Error( 'asky_not_found', 'No post with this ID.', array( 'status' => 404 ) );
	}
	if ( ! current_user_can( 'edit_post', $post->ID ) ) {
		return new WP_Error( 'asky_forbidden', 'This user cannot edit this post.', array( 'status' => 403 ) );
	}
	return $post;
}

function asky_connector_status() {
	$plugin = asky_connector_seo_plugin();
	return array(
		'version'    => ASKY_CONNECTOR_VERSION,
		'seo_plugin' => $plugin,
		'fields'     => array_keys( asky_connector_meta_keys( $plugin ) ),
		// What the plugin can do beyond SEO fields; the app gates each kind of fix on these.
		'features'   => asky_connector_modules(),
		'caches'     => asky_connector_caches(),
		// 1.1.0: robots.txt is a site-wide setting: whether this user may change it, and whether a
		// file in the site root shadows what WordPress serves.
		'manage_options'  => current_user_can( 'manage_options' ),
		'robots_txt_file' => asky_connector_robots_txt_file(),
		// Whether this host keeps a readable log directory at all, so Asky never offers server logs
		// where there is nothing to read. The manifest route is the real compatibility check.
		'logs_directory' => asky_connector_module_enabled( 'logs' ) && false !== asky_connector_log_directory(),
		'unfiltered_html' => current_user_can( 'unfiltered_html' ),
		// 1.4.2: each language's home when languages live on their own domains, and this install's id.
		'language_sites'  => asky_connector_language_sites(),
		'install_id'      => asky_connector_install_id(),
	);
}

/** This install's random id, made once (option asky_install_id, not autoloaded). GET /asky/v1/install shows it on every domain. */
function asky_connector_install_id() {
	$id = get_option( 'asky_install_id', '' );
	if ( is_string( $id ) && preg_match( '/^[0-9a-f]{32}$/', $id ) ) {
		return $id;
	}
	$id = bin2hex( random_bytes( 16 ) );
	if ( add_option( 'asky_install_id', $id, '', false ) ) {
		return $id;
	}
	wp_cache_delete( 'asky_install_id', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
	$stored = get_option( 'asky_install_id', '' );
	if ( is_string( $stored ) && preg_match( '/^[0-9a-f]{32}$/', $stored ) ) {
		return $stored;
	}
	update_option( 'asky_install_id', $id, false );
	return $id;
}

function asky_connector_install() {
	return array( 'install_id' => asky_connector_install_id() );
}

/**
 * 1.4.2: [{ lang, home }] for each language when each is on its own domain (WPML "a different domain per language",
 * Polylang "the language is set from different domains"), else an empty list. At most 30, http(s) only.
 *
 * @return array<int, array{lang: string, home: string}>
 */
function asky_connector_language_sites() {
	$homes = array();
	if ( defined( 'ICL_SITEPRESS_VERSION' ) && 2 === (int) apply_filters( 'wpml_setting', 0, 'language_negotiation_type' ) ) {
		$languages = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );
		foreach ( is_array( $languages ) ? array_keys( $languages ) : array() as $code ) {
			$homes[ (string) $code ] = apply_filters( 'wpml_permalink', home_url( '/' ), $code );
		}
	} elseif ( function_exists( 'pll_languages_list' ) && function_exists( 'pll_home_url' ) ) {
		$options = get_option( 'polylang' );
		if ( is_array( $options ) && isset( $options['force_lang'] ) && 3 === (int) $options['force_lang'] ) {
			foreach ( (array) pll_languages_list( array( 'fields' => 'slug' ) ) as $slug ) {
				$homes[ (string) $slug ] = pll_home_url( $slug );
			}
		}
	}
	$sites = array();
	foreach ( $homes as $lang => $home ) {
		$home = is_string( $home ) ? esc_url_raw( $home, array( 'http', 'https' ) ) : '';
		$host = '' === $home ? '' : (string) wp_parse_url( $home, PHP_URL_HOST );
		if ( '' === $host || ! preg_match( '/^[a-z0-9_-]{1,20}$/i', (string) $lang ) || count( $sites ) >= 30 ) {
			continue;
		}
		$sites[] = array( 'lang' => (string) $lang, 'home' => $home );
	}
	return $sites;
}

/** The host of an address, lower case, without www. */
function asky_connector_host_key( $url ) {
	return preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) ) );
}

/** The main site's host: the default language's home when languages have their own domains (home_url() then follows the request's domain), else home_url()'s. */
function asky_connector_home_host() {
	$default = null;
	if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
		$default = apply_filters( 'wpml_default_language', null );
	} elseif ( function_exists( 'pll_default_language' ) ) {
		$default = pll_default_language();
	}
	foreach ( $default ? asky_connector_language_sites() : array() as $site ) {
		if ( $site['lang'] === $default ) {
			return asky_connector_host_key( $site['home'] );
		}
	}
	return asky_connector_host_key( home_url() );
}

/** The language site whose home is on this address's host, or null. */
function asky_connector_language_site_for( $url ) {
	$host = asky_connector_host_key( $url );
	foreach ( '' === $host ? array() : asky_connector_language_sites() as $site ) {
		if ( asky_connector_host_key( $site['home'] ) === $host ) {
			return $site;
		}
	}
	return null;
}

/** Runs $fn with WPML's or Polylang's current language set to $lang, then puts the previous one back. */
function asky_connector_in_language( $lang, callable $fn ) {
	if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
		$previous = apply_filters( 'wpml_current_language', null );
		do_action( 'wpml_switch_language', $lang ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's documented language switch is this hook.
		try {
			return $fn();
		} finally {
			do_action( 'wpml_switch_language', $previous ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's documented language switch is this hook.
		}
	}
	$pll = function_exists( 'PLL' ) ? PLL() : null;
	if ( is_object( $pll ) && isset( $pll->model ) && is_object( $pll->model ) && method_exists( $pll->model, 'get_language' ) && property_exists( $pll, 'curlang' ) ) {
		$previous     = $pll->curlang;
		$pll->curlang = $pll->model->get_language( $lang );
		try {
			return $fn();
		} finally {
			$pll->curlang = $previous;
		}
	}
	return $fn();
}

/** The front page shown in a language, or 0. */
function asky_connector_front_page_in( $lang ) {
	$front = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
	if ( ! $front ) {
		return 0;
	}
	if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
		return (int) apply_filters( 'wpml_object_id', $front, 'page', false, $lang );
	}
	return function_exists( 'pll_get_post' ) ? (int) pll_get_post( $front, $lang ) : 0;
}

function asky_connector_address_key( $url ) {
	$parts = wp_parse_url( $url );
	if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
		return '';
	}
	$host = preg_replace( '/^www\./', '', strtolower( $parts['host'] ) );
	$path = strtolower( rawurldecode( untrailingslashit( isset( $parts['path'] ) ? $parts['path'] : '' ) ) );
	return $host . ( '' === $path ? '/' : $path );
}

function asky_connector_resolve( WP_REST_Request $request ) {
	$url  = esc_url_raw( (string) $request->get_param( 'url' ) );
	$site = $url ? asky_connector_language_site_for( $url ) : null;
	if ( $site ) {
		// 1.4.2: an address on a language's own domain is looked up in that language, where home_url() is that domain.
		$id = asky_connector_in_language(
			$site['lang'],
			function () use ( $url ) {
				return url_to_postid( $url );
			}
		);
		if ( ! $id && asky_connector_address_key( $url ) === asky_connector_address_key( $site['home'] ) ) {
			$id = asky_connector_front_page_in( $site['lang'] );
		}
	} else {
		$id = $url ? url_to_postid( $url ) : 0;
		// The front page has no path for url_to_postid to match.
		if ( ! $id && $url && untrailingslashit( $url ) === untrailingslashit( home_url() ) ) {
			$id = (int) get_option( 'page_on_front' );
		}
	}
	if ( ! $id || asky_connector_address_key( (string) get_permalink( $id ) ) !== asky_connector_address_key( $url ) ) {
		return new WP_Error( 'asky_not_found', 'No post found for this URL.', array( 'status' => 404 ) );
	}
	$post = asky_connector_editable_post( $id );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	return array(
		'id'     => $post->ID,
		'type'   => $post->post_type,
		'status' => $post->post_status,
		'link'   => get_permalink( $post->ID ),
	);
}

function asky_connector_get_seo( WP_REST_Request $request ) {
	$post = asky_connector_editable_post( $request['id'] );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	$plugin = asky_connector_seo_plugin();
	return array(
		'id'         => $post->ID,
		'seo_plugin' => $plugin,
		'fields'     => asky_connector_read_fields( $post->ID, $plugin ),
	);
}

function asky_connector_update_seo( WP_REST_Request $request ) {
	$post = asky_connector_editable_post( $request['id'] );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	$plugin = asky_connector_seo_plugin();
	if ( ! asky_connector_module_enabled( 'seo_fields' ) ) {
		return new WP_Error( 'asky_module_disabled', 'SEO field writes are switched off on this site (ASKY_DISABLE_SEO_FIELDS).', array( 'status' => 409 ) );
	}
	$keys = asky_connector_meta_keys( $plugin );
	if ( ! $keys ) {
		return new WP_Error( 'asky_unsupported_seo_plugin', 'This SEO plugin is not supported yet.', array( 'status' => 409 ) );
	}
	$fields = $request->get_param( 'fields' );
	if ( ! is_array( $fields ) || ! $fields ) {
		return new WP_Error( 'asky_bad_request', 'Send fields as an object, for example {"meta_description": "..."}.', array( 'status' => 400 ) );
	}
	// Validate everything before writing anything, so a bad request changes nothing.
	$clean = array();
	foreach ( $fields as $field => $value ) {
		if ( ! isset( $keys[ $field ] ) ) {
			return new WP_Error( 'asky_bad_field', sprintf( 'Unknown field: %s.', $field ), array( 'status' => 400 ) );
		}
		if ( ! is_string( $value ) || strlen( $value ) > ASKY_CONNECTOR_MAX_FIELD ) {
			return new WP_Error( 'asky_bad_value', sprintf( '%s must be text of at most %d characters.', $field, ASKY_CONNECTOR_MAX_FIELD ), array( 'status' => 400 ) );
		}
		if ( in_array( $field, array( 'canonical', 'og_image', 'robots' ), true ) ) {
			$checked = asky_connector_head_clean( $field, trim( $value ), $post->ID );
			if ( is_wp_error( $checked ) ) {
				return $checked;
			}
			$clean[ $field ] = $checked;
			continue;
		}
		$clean[ $field ] = sanitize_text_field( $value );
	}
	foreach ( $clean as $field => $value ) {
		if ( ASKY_CONNECTOR_ROBOTS_FIELD === $keys[ $field ] ) {
			$tokens = '' === $value ? array() : asky_connector_robots_parse( $value );
			asky_connector_robots_write( $post->ID, $plugin, is_wp_error( $tokens ) ? array() : $tokens );
			continue;
		}
		// An Open Graph image set by address: the image id the SEO plugin keeps beside it must name the
		// same image. Rank Math prints the image from that id, so a media-library image gets its id; any
		// other address clears it (the id would point at the old image).
		if ( 'og_image' === $field && asky_connector_og_image_id_key( $plugin ) ) {
			$attachment = '' === $value ? 0 : (int) attachment_url_to_postid( $value );
			if ( $attachment ) {
				update_post_meta( $post->ID, asky_connector_og_image_id_key( $plugin ), $attachment );
			} else {
				delete_post_meta( $post->ID, asky_connector_og_image_id_key( $plugin ) );
			}
		}
		if ( '' === $value ) {
			delete_post_meta( $post->ID, $keys[ $field ] );
		} else {
			update_post_meta( $post->ID, $keys[ $field ], wp_slash( $value ) );
		}
	}
	$purged = asky_connector_after_write( $post->ID, $plugin );
	return array(
		'id'         => $post->ID,
		'seo_plugin' => $plugin,
		'fields'     => asky_connector_read_fields( $post->ID, $plugin ),
		'purged'     => $purged,
	);
}

add_action(
	'rest_api_init',
	function () {
		$signed_in = function () {
			return current_user_can( 'edit_posts' );
		};
		$id_arg    = array(
			'id' => array(
				'validate_callback' => function ( $v ) {
					return is_numeric( $v ) && (int) $v > 0;
				},
			),
		);
		register_rest_route(
			'asky/v1',
			'/status',
			array(
				'methods'             => 'GET',
				'callback'            => 'asky_connector_status',
				'permission_callback' => $signed_in,
			)
		);
		// 1.4.2: public on purpose and only the random install id, so Asky can tell that a language domain is this
		// same WordPress without sending credentials to it.
		register_rest_route(
			'asky/v1',
			'/install',
			array(
				'methods'             => 'GET',
				'callback'            => 'asky_connector_install',
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			'asky/v1',
			'/resolve',
			array(
				'methods'             => 'GET',
				'callback'            => 'asky_connector_resolve',
				'permission_callback' => $signed_in,
				'args'                => array( 'url' => array( 'required' => true ) ),
			)
		);
		register_rest_route(
			'asky/v1',
			'/posts/(?P<id>\d+)/images/locate',
			array(
				'methods'             => 'POST',
				'callback'            => 'asky_connector_locate_images',
				'permission_callback' => $signed_in,
				'args'                => $id_arg,
			)
		);
		register_rest_route(
			'asky/v1',
			'/posts/(?P<id>\d+)/images/alt',
			array(
				'methods'             => 'POST',
				'callback'            => 'asky_connector_update_images',
				'permission_callback' => $signed_in,
				'args'                => $id_arg,
			)
		);
		register_rest_route(
			'asky/v1',
			'/posts/(?P<id>\d+)/seo',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => 'asky_connector_get_seo',
					'permission_callback' => $signed_in,
					'args'                => $id_arg,
				),
				array(
					'methods'             => 'POST',
					'callback'            => 'asky_connector_update_seo',
					'permission_callback' => $signed_in,
					'args'                => $id_arg,
				),
			)
		);
	}
);

/* ── Output when no SEO plugin is active ─────────────────────────────────────────────────────── */

/** The current singular post's own field, when no SEO plugin is in charge. */
function asky_connector_own_field( $field ) {
	if ( 'none' !== asky_connector_seo_plugin() || ! is_singular() ) {
		return '';
	}
	$keys = asky_connector_meta_keys( 'none' );
	if ( ! isset( $keys[ $field ] ) ) {
		return '';
	}
	$key   = ASKY_CONNECTOR_ROBOTS_FIELD === $keys[ $field ] ? '_asky_robots' : $keys[ $field ];
	$value = get_post_meta( get_queried_object_id(), $key, true );
	return is_string( $value ) ? $value : '';
}

add_filter(
	'pre_get_document_title',
	function ( $title ) {
		$own = asky_connector_own_field( 'meta_title' );
		return '' !== $own ? $own : $title;
	},
	20
);

add_action(
	'wp_head',
	function () {
		$description = asky_connector_own_field( 'meta_description' );
		$og_title    = asky_connector_own_field( 'og_title' );
		$og_desc     = asky_connector_own_field( 'og_description' );
		if ( '' !== $description ) {
			printf( "<meta name=\"description\" content=\"%s\" />\n", esc_attr( $description ) );
		}
		if ( '' !== $og_title ) {
			printf( "<meta property=\"og:title\" content=\"%s\" />\n", esc_attr( $og_title ) );
		}
		if ( '' !== $og_desc ) {
			printf( "<meta property=\"og:description\" content=\"%s\" />\n", esc_attr( $og_desc ) );
		}
	},
	1
);
