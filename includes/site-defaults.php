<?php
/**
 * SITE DEFAULTS (module site_defaults, 1.3.0). One setting that fixes every page lacking the same
 * thing, instead of a fix per page: production had 14,439 pages without structured data, 8,108 without
 * a canonical and thousands without a share image, nearly all of them the theme or SEO plugin printing
 * nothing on a whole kind of page (archives, custom post types, landing pages).
 *
 *   canonical  a self-referencing <link rel="canonical"> on pages that print none
 *   og_image   a default <meta property="og:image"> on pages that print none
 *   json_ld    the site's own structured data (Organization and WebSite) on pages that print none
 *
 * ADDS ONLY WHAT IS MISSING. The finished page is read before it is sent (an output buffer, front end
 * only) and each default goes in before </head> only when the page has no tag of its own, so Yoast,
 * Rank Math, the theme or a page's own value always wins and nothing is ever printed twice. Never on
 * a 404, a search result, a feed, the admin, REST or AJAX.
 *
 * A site-wide setting: reading and writing need manage_options.
 *
 *   GET /asky/v1/site-defaults   { "canonical": bool, "og_image": url|null, "json_ld": string|null }
 *   PUT /asky/v1/site-defaults   any of { "canonical": "1"|"0", "og_image": url|"", "json_ld": json|"" }
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const ASKY_CONNECTOR_SITE_DEFAULTS = 'asky_site_defaults';
/** Longest structured data accepted: an Organization and a WebSite node are far smaller. */
const ASKY_CONNECTOR_SITE_JSON_LD_MAX = 20000;

/** The stored defaults, normalised. */
function asky_connector_site_defaults() {
	$raw = get_option( ASKY_CONNECTOR_SITE_DEFAULTS, array() );
	$raw = is_array( $raw ) ? $raw : array();
	return array(
		'canonical' => ! empty( $raw['canonical'] ),
		'og_image'  => isset( $raw['og_image'] ) && is_string( $raw['og_image'] ) && '' !== $raw['og_image'] ? $raw['og_image'] : null,
		'json_ld'   => isset( $raw['json_ld'] ) && is_string( $raw['json_ld'] ) && '' !== $raw['json_ld'] ? $raw['json_ld'] : null,
	);
}

/**
 * The page with the defaults it lacks, before </head>. Pure: the settings and the page's own address
 * come in, nothing is read from WordPress.
 *
 * @param string      $html     The finished page.
 * @param array       $settings asky_connector_site_defaults().
 * @param string|null $self     The page's canonical address, or null where no canonical belongs.
 */
function asky_connector_site_defaults_inject( $html, $settings, $self ) {
	if ( ! is_string( $html ) || '' === $html ) {
		return $html;
	}
	$end = stripos( $html, '</head>' );
	if ( false === $end ) {
		return $html;
	}
	$head = substr( $html, 0, $end );
	$add  = '';
	if ( $settings['canonical'] && $self && ! preg_match( '/<link\b[^>]*\brel\s*=\s*["\']?canonical\b/i', $head ) ) {
		$add .= '<link rel="canonical" href="' . esc_attr( $self ) . '" />' . "\n";
	}
	if ( $settings['og_image'] && ! preg_match( '/<meta\b[^>]*\bproperty\s*=\s*["\']og:image["\']/i', $head ) ) {
		$add .= '<meta property="og:image" content="' . esc_attr( $settings['og_image'] ) . '" />' . "\n";
	}
	// Structured data may sit anywhere in the page: any block of its own counts.
	if ( $settings['json_ld'] && false === stripos( $html, 'application/ld+json' ) ) {
		$add .= '<script type="application/ld+json">' . $settings['json_ld'] . '</script>' . "\n";
	}
	if ( '' === $add ) {
		return $html;
	}
	return substr( $html, 0, $end ) . "<!-- Asky site defaults -->\n" . $add . substr( $html, $end );
}

/** The address of the page being served, without its query string: what a self-referencing canonical names. */
function asky_connector_site_defaults_self() {
	$path = isset( $_SERVER['REQUEST_URI'] ) ? wp_parse_url( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '/';
	$home = wp_parse_url( home_url( '/' ) );
	if ( ! is_string( $path ) || empty( $home['host'] ) ) {
		return null;
	}
	return ( $home['scheme'] ?? 'https' ) . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . $path;
}

add_action(
	'template_redirect',
	function () {
		if ( ! asky_connector_module_enabled( 'site_defaults' ) || is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}
		if ( is_404() || is_feed() || is_robots() || is_trackback() ) {
			return;
		}
		$settings = asky_connector_site_defaults();
		if ( ! $settings['canonical'] && ! $settings['og_image'] && ! $settings['json_ld'] ) {
			return;
		}
		// A search result is not a page to send search engines to: no canonical there.
		$self = is_search() || is_preview() ? null : asky_connector_site_defaults_self();
		ob_start(
			function ( $html ) use ( $settings, $self ) {
				return asky_connector_site_defaults_inject( $html, $settings, $self );
			}
		);
	},
	PHP_INT_MAX
);

function asky_connector_get_site_defaults() {
	return asky_connector_site_defaults();
}

function asky_connector_put_site_defaults( WP_REST_Request $request ) {
	if ( ! asky_connector_module_enabled( 'site_defaults' ) ) {
		return new WP_Error( 'asky_module_disabled', 'Site defaults are switched off on this site (ASKY_DISABLE_SITE_DEFAULTS).', array( 'status' => 409 ) );
	}
	$now  = asky_connector_site_defaults();
	$next = $now;

	$canonical = $request->get_param( 'canonical' );
	if ( null !== $canonical ) {
		if ( ! in_array( $canonical, array( '1', '0', 1, 0, true, false ), true ) ) {
			return new WP_Error( 'asky_bad_value', 'canonical must be "1" or "0".', array( 'status' => 400 ) );
		}
		$next['canonical'] = in_array( $canonical, array( '1', 1, true ), true );
	}

	$image = $request->get_param( 'og_image' );
	if ( null !== $image ) {
		$image = is_string( $image ) ? trim( $image ) : '';
		if ( '' === $image ) {
			$next['og_image'] = null;
		} elseif ( ! preg_match( '#^https://#i', $image ) || '' === esc_url_raw( $image, array( 'https' ) ) || strlen( $image ) > 2048 ) {
			return new WP_Error( 'asky_bad_value', 'og_image must be an https address.', array( 'status' => 400 ) );
		} else {
			$next['og_image'] = esc_url_raw( $image, array( 'https' ) );
		}
	}

	$json = $request->get_param( 'json_ld' );
	if ( null !== $json ) {
		$json = is_string( $json ) ? trim( $json ) : '';
		if ( '' === $json ) {
			$next['json_ld'] = null;
		} else {
			$decoded = strlen( $json ) <= ASKY_CONNECTOR_SITE_JSON_LD_MAX ? json_decode( $json, true ) : null;
			if ( ! is_array( $decoded ) ) {
				return new WP_Error( 'asky_bad_value', 'json_ld must be a JSON object or array.', array( 'status' => 400 ) );
			}
			// Re-encoded with tags escaped: nothing in it can close the <script> it is printed in.
			$next['json_ld'] = wp_json_encode( $decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP );
		}
	}

	if ( ! $next['canonical'] && ! $next['og_image'] && ! $next['json_ld'] ) {
		delete_option( ASKY_CONNECTOR_SITE_DEFAULTS );
	} else {
		update_option( ASKY_CONNECTOR_SITE_DEFAULTS, $next, true );
	}
	// Every page may print them: clear the whole page cache where a known cache plugin offers that.
	if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
		sg_cachepress_purge_cache();
	}
	if ( defined( 'LSCWP_V' ) ) {
		do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's documented purge API is this hook.
	}
	if ( function_exists( 'rocket_clean_domain' ) ) {
		rocket_clean_domain();
	}
	return asky_connector_site_defaults();
}

add_action(
	'rest_api_init',
	function () {
		$can_manage = function () {
			return current_user_can( 'manage_options' );
		};
		register_rest_route(
			'asky/v1',
			'/site-defaults',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => 'asky_connector_get_site_defaults',
					'permission_callback' => $can_manage,
				),
				array(
					'methods'             => 'PUT',
					'callback'            => 'asky_connector_put_site_defaults',
					'permission_callback' => $can_manage,
				),
			)
		);
	}
);
