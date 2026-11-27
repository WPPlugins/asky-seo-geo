<?php
/**
 * The head fields beyond titles and descriptions (1.1.0): the canonical address, the indexing
 * directives (robots meta) and the Open Graph image of a post, and the site's robots.txt.
 *
 * CANONICAL, OPEN GRAPH IMAGE. One post meta key per SEO plugin, written like the text fields
 * (asky_connector_meta_keys). Values are absolute http(s) addresses; a canonical must be on this
 * site's own host or (1.4.2) the post's own language domain, so no request can point a page's
 * canonical at another site.
 *
 * INDEXING DIRECTIVES. Every SEO plugin stores them differently (Yoast: three keys with codes; Rank
 * Math: a list; SEOPress: yes-flags), so the field is one text value in robots-tag form ("noindex,
 * nofollow") that this file turns into each plugin's storage and back. Read back, it says only what
 * the plugin stores explicitly: an empty value means the plugin's default for the post type. Only
 * index, noindex, follow, nofollow, noarchive, nosnippet and noimageindex are accepted.
 *
 * WITHOUT AN SEO PLUGIN the values are this plugin's own meta (_asky_*), printed through WordPress's
 * own hooks: get_canonical_url (the canonical core prints on posts and pages), wp_robots (the robots
 * meta core prints) and wp_head (og:image). "index" never overrides the site-wide "Discourage search
 * engines" setting: that is the site owner's switch.
 *
 * ROBOTS.TXT (module robots_txt). WordPress serves a virtual robots.txt when the site has no file;
 * this module lets Asky replace its content (option asky_robots_txt), last in the robots_txt filter
 * so it wins over the SEO plugin's own lines. An empty value hands robots.txt back to WordPress and
 * the SEO plugin, which is how Asky undoes it. A robots.txt FILE in the site root is served by the
 * web server before WordPress runs: /status says so (robots_txt_file) and Asky leaves it by hand.
 * It is a site-wide setting, so it needs a user who can manage options (an Administrator).
 *
 * OPT-OUT. ASKY_DISABLE_ROBOTS_TXT for robots.txt; the post fields go with ASKY_DISABLE_SEO_FIELDS.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Marks the robots field in asky_connector_meta_keys: it is translated, not one meta key. */
const ASKY_CONNECTOR_ROBOTS_FIELD = '@robots';
const ASKY_CONNECTOR_ROBOTS_TXT   = 'asky_robots_txt';
const ASKY_CONNECTOR_ROBOTS_TOKENS = array( 'index', 'noindex', 'follow', 'nofollow', 'noarchive', 'nosnippet', 'noimageindex' );

/** The extra post fields per SEO plugin (merged into asky_connector_meta_keys). */
function asky_connector_head_keys( $plugin ) {
	$keys = array(
		'yoast'     => array( 'canonical' => '_yoast_wpseo_canonical', 'og_image' => '_yoast_wpseo_opengraph-image' ),
		'rank_math' => array( 'canonical' => 'rank_math_canonical_url', 'og_image' => 'rank_math_facebook_image' ),
		'seopress'  => array( 'canonical' => '_seopress_robots_canonical', 'og_image' => '_seopress_social_fb_img' ),
		'none'      => array( 'canonical' => '_asky_canonical', 'og_image' => '_asky_og_image' ),
	);
	if ( ! isset( $keys[ $plugin ] ) ) {
		return array();
	}
	return $keys[ $plugin ] + array( 'robots' => ASKY_CONNECTOR_ROBOTS_FIELD );
}

/** The image id keys the SEO plugins keep beside an Open Graph image address (cleared when Asky sets the address). */
function asky_connector_og_image_id_key( $plugin ) {
	$ids = array(
		'yoast'     => '_yoast_wpseo_opengraph-image-id',
		'rank_math' => 'rank_math_facebook_image_id',
	);
	return isset( $ids[ $plugin ] ) ? $ids[ $plugin ] : null;
}

/** Robots tokens in one fixed order, so a value reads back the same way it was written. */
function asky_connector_robots_canonical( array $tokens ) {
	$set = array_flip( $tokens );
	$out = array();
	if ( isset( $set['noindex'] ) ) {
		$out[] = 'noindex';
	} elseif ( isset( $set['index'] ) ) {
		$out[] = 'index';
	}
	if ( isset( $set['nofollow'] ) ) {
		$out[] = 'nofollow';
	} elseif ( isset( $set['follow'] ) ) {
		$out[] = 'follow';
	}
	foreach ( array( 'noarchive', 'nosnippet', 'noimageindex' ) as $extra ) {
		if ( isset( $set[ $extra ] ) ) {
			$out[] = $extra;
		}
	}
	return implode( ', ', $out );
}

/** The tokens of a robots value, or a WP_Error naming the first one this plugin does not write. */
function asky_connector_robots_parse( $value ) {
	$tokens = array();
	foreach ( preg_split( '/[\s,]+/', strtolower( (string) $value ), -1, PREG_SPLIT_NO_EMPTY ) as $token ) {
		if ( 'none' === $token ) {
			$tokens[] = 'noindex';
			$tokens[] = 'nofollow';
			continue;
		}
		if ( ! in_array( $token, ASKY_CONNECTOR_ROBOTS_TOKENS, true ) ) {
			return new WP_Error( 'asky_bad_value', sprintf( 'robots: %s is not a directive Asky writes.', $token ), array( 'status' => 400 ) );
		}
		$tokens[] = $token;
	}
	return $tokens;
}

/** The post's indexing directives as the SEO plugin stores them, in robots-tag form ('' = the type's default). */
function asky_connector_robots_read( $post_id, $plugin ) {
	$tokens = array();
	if ( 'yoast' === $plugin ) {
		$noindex = (string) get_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', true );
		if ( '1' === $noindex ) {
			$tokens[] = 'noindex';
		} elseif ( '2' === $noindex ) {
			$tokens[] = 'index';
		}
		if ( '1' === (string) get_post_meta( $post_id, '_yoast_wpseo_meta-robots-nofollow', true ) ) {
			$tokens[] = 'nofollow';
		}
		$adv = (string) get_post_meta( $post_id, '_yoast_wpseo_meta-robots-adv', true );
		foreach ( explode( ',', $adv ) as $token ) {
			$token = trim( $token );
			if ( in_array( $token, array( 'noarchive', 'nosnippet', 'noimageindex' ), true ) ) {
				$tokens[] = $token;
			}
		}
	} elseif ( 'rank_math' === $plugin ) {
		$stored = get_post_meta( $post_id, 'rank_math_robots', true );
		foreach ( is_array( $stored ) ? $stored : array() as $token ) {
			if ( in_array( $token, ASKY_CONNECTOR_ROBOTS_TOKENS, true ) ) {
				$tokens[] = $token;
			}
		}
	} elseif ( 'seopress' === $plugin ) {
		$flags = array(
			'_seopress_robots_index'      => 'noindex',
			'_seopress_robots_follow'     => 'nofollow',
			'_seopress_robots_archive'    => 'noarchive',
			'_seopress_robots_snippet'    => 'nosnippet',
			'_seopress_robots_imageindex' => 'noimageindex',
		);
		foreach ( $flags as $key => $token ) {
			if ( 'yes' === get_post_meta( $post_id, $key, true ) ) {
				$tokens[] = $token;
			}
		}
	} elseif ( 'none' === $plugin ) {
		$parsed = asky_connector_robots_parse( (string) get_post_meta( $post_id, '_asky_robots', true ) );
		$tokens = is_wp_error( $parsed ) ? array() : $parsed;
	}
	return asky_connector_robots_canonical( $tokens );
}

/** Store directives the SEO plugin's way; an empty list clears them (the type's default again). */
function asky_connector_robots_write( $post_id, $plugin, array $tokens ) {
	$set = array_flip( $tokens );
	if ( 'yoast' === $plugin ) {
		if ( isset( $set['noindex'] ) ) {
			update_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', '1' );
		} elseif ( isset( $set['index'] ) ) {
			update_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', '2' );
		} else {
			delete_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex' );
		}
		if ( isset( $set['nofollow'] ) ) {
			update_post_meta( $post_id, '_yoast_wpseo_meta-robots-nofollow', '1' );
		} else {
			delete_post_meta( $post_id, '_yoast_wpseo_meta-robots-nofollow' );
		}
		$adv = array_values( array_intersect( array( 'noarchive', 'nosnippet', 'noimageindex' ), $tokens ) );
		if ( $adv ) {
			update_post_meta( $post_id, '_yoast_wpseo_meta-robots-adv', implode( ',', $adv ) );
		} else {
			delete_post_meta( $post_id, '_yoast_wpseo_meta-robots-adv' );
		}
	} elseif ( 'rank_math' === $plugin ) {
		if ( $tokens ) {
			$list = explode( ', ', asky_connector_robots_canonical( $tokens ) );
			// Rank Math always stores an index choice; "follow" is the absence of nofollow.
			if ( ! isset( $set['noindex'] ) && ! isset( $set['index'] ) ) {
				array_unshift( $list, 'index' );
			}
			update_post_meta( $post_id, 'rank_math_robots', array_values( array_diff( $list, array( 'follow' ) ) ) );
		} else {
			delete_post_meta( $post_id, 'rank_math_robots' );
		}
	} elseif ( 'seopress' === $plugin ) {
		$flags = array(
			'_seopress_robots_index'      => 'noindex',
			'_seopress_robots_follow'     => 'nofollow',
			'_seopress_robots_archive'    => 'noarchive',
			'_seopress_robots_snippet'    => 'nosnippet',
			'_seopress_robots_imageindex' => 'noimageindex',
		);
		foreach ( $flags as $key => $token ) {
			if ( isset( $set[ $token ] ) ) {
				update_post_meta( $post_id, $key, 'yes' );
			} else {
				delete_post_meta( $post_id, $key );
			}
		}
	} elseif ( 'none' === $plugin ) {
		if ( $tokens ) {
			update_post_meta( $post_id, '_asky_robots', asky_connector_robots_canonical( $tokens ) );
		} else {
			delete_post_meta( $post_id, '_asky_robots' );
		}
	}
}

/**
 * A head field's value checked and cleaned, or a WP_Error. Addresses must be absolute http(s); a
 * canonical must stay on this site's host, or (1.4.2) on the host of that post's own address when that
 * host is one of the site's language domains. Never another language's domain.
 */
function asky_connector_head_clean( $field, $value, $post_id = 0 ) {
	if ( '' === $value ) {
		return '';
	}
	if ( 'robots' === $field ) {
		$tokens = asky_connector_robots_parse( $value );
		return is_wp_error( $tokens ) ? $tokens : asky_connector_robots_canonical( $tokens );
	}
	$url = esc_url_raw( trim( $value ), array( 'http', 'https' ) );
	if ( '' === $url || ! wp_http_validate_url( $url ) ) {
		return new WP_Error( 'asky_bad_value', sprintf( '%s must be a full http(s) address.', $field ), array( 'status' => 400 ) );
	}
	if ( 'canonical' === $field ) {
		$host    = asky_connector_host_key( $url );
		$allowed = array( asky_connector_home_host() );
		if ( $post_id ) {
			$own            = asky_connector_host_key( (string) get_permalink( $post_id ) );
			$language_hosts = array_map(
				function ( $site ) {
					return asky_connector_host_key( $site['home'] );
				},
				asky_connector_language_sites()
			);
			if ( in_array( $own, $language_hosts, true ) ) {
				$allowed[] = $own;
			}
		}
		if ( '' === $host || ! in_array( $host, $allowed, true ) ) {
			return new WP_Error( 'asky_bad_value', 'canonical must be an address on this site.', array( 'status' => 400 ) );
		}
	}
	return $url;
}

/* ── Output when no SEO plugin is active ─────────────────────────────────────────────────────── */

add_filter(
	'get_canonical_url',
	function ( $url, $post ) {
		if ( 'none' !== asky_connector_seo_plugin() || ! asky_connector_module_enabled( 'seo_fields' ) || ! $post ) {
			return $url;
		}
		$own = get_post_meta( $post->ID, '_asky_canonical', true );
		return is_string( $own ) && '' !== $own ? $own : $url;
	},
	20,
	2
);

add_filter(
	'wp_robots',
	function ( $robots ) {
		$own = asky_connector_own_field( 'robots' );
		if ( '' === $own ) {
			return $robots;
		}
		$tokens = asky_connector_robots_parse( $own );
		if ( is_wp_error( $tokens ) ) {
			return $robots;
		}
		foreach ( $tokens as $token ) {
			if ( 'index' === $token ) {
				// The site's "Discourage search engines" switch stays the owner's.
				if ( get_option( 'blog_public' ) ) {
					unset( $robots['noindex'] );
				}
			} elseif ( 'follow' === $token ) {
				unset( $robots['nofollow'] );
			} else {
				$robots[ $token ] = true;
			}
		}
		if ( ! empty( $robots['noimageindex'] ) ) {
			unset( $robots['max-image-preview'] );
		}
		return $robots;
	},
	20
);

add_action(
	'wp_head',
	function () {
		$image = asky_connector_own_field( 'og_image' );
		if ( '' !== $image ) {
			printf( "<meta property=\"og:image\" content=\"%s\" />\n", esc_url( $image ) );
		}
	},
	1
);

/* ── robots.txt ──────────────────────────────────────────────────────────────────────────────── */

/** Whether a robots.txt file in the site root shadows the one WordPress serves. */
function asky_connector_robots_txt_file() {
	return file_exists( ABSPATH . 'robots.txt' );
}

add_filter(
	'robots_txt',
	function ( $output ) {
		if ( ! asky_connector_module_enabled( 'robots_txt' ) ) {
			return $output;
		}
		$own = get_option( ASKY_CONNECTOR_ROBOTS_TXT, '' );
		return is_string( $own ) && '' !== $own ? $own : $output;
	},
	PHP_INT_MAX
);

function asky_connector_get_robots_txt() {
	$own = get_option( ASKY_CONNECTOR_ROBOTS_TXT, '' );
	return array(
		'managed' => is_string( $own ) && '' !== $own ? $own : null,
		'file'    => asky_connector_robots_txt_file(),
	);
}

function asky_connector_put_robots_txt( WP_REST_Request $request ) {
	if ( ! asky_connector_module_enabled( 'robots_txt' ) ) {
		return new WP_Error( 'asky_module_disabled', 'robots.txt writes are switched off on this site (ASKY_DISABLE_ROBOTS_TXT).', array( 'status' => 409 ) );
	}
	if ( asky_connector_robots_txt_file() ) {
		return new WP_Error( 'asky_robots_txt_file', 'This site has a robots.txt file, which the web server serves before WordPress. Change that file.', array( 'status' => 409 ) );
	}
	$content = $request->get_param( 'content' );
	if ( ! is_string( $content ) || strlen( $content ) > 65536 ) {
		return new WP_Error( 'asky_bad_value', 'content must be text of at most 64 KB.', array( 'status' => 400 ) );
	}
	// Plain text: no markup, normalised line ends, one trailing newline.
	$content = trim( str_replace( array( "\r\n", "\r" ), "\n", wp_strip_all_tags( $content ) ) );
	if ( '' === $content ) {
		delete_option( ASKY_CONNECTOR_ROBOTS_TXT );
	} else {
		update_option( ASKY_CONNECTOR_ROBOTS_TXT, $content . "\n", false );
	}
	if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
		sg_cachepress_purge_cache( home_url( '/robots.txt' ) );
	}
	if ( defined( 'LSCWP_V' ) ) {
		do_action( 'litespeed_purge_url', home_url( '/robots.txt' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's documented purge API is this hook.
	}
	return asky_connector_get_robots_txt();
}

add_action(
	'rest_api_init',
	function () {
		$can_manage = function () {
			return current_user_can( 'manage_options' );
		};
		register_rest_route(
			'asky/v1',
			'/robots-txt',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => 'asky_connector_get_robots_txt',
					'permission_callback' => $can_manage,
				),
				array(
					'methods'             => 'PUT',
					'callback'            => 'asky_connector_put_robots_txt',
					'permission_callback' => $can_manage,
				),
			)
		);
	}
);
