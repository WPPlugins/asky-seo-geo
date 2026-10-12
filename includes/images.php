<?php
/**
 * Image alt text: find where a post's images get their alt text, and change it there.
 *
 * WHERE AN IMAGE'S ALT COMES FROM, per what stores the image:
 *
 *   post_content   Block editor and classic editor. The <img> and its alt are literal HTML in the post
 *                  (the image block sources its alt from that attribute, so the block stays valid).
 *   thrive         Thrive Architect renders tve_updated_post, its own HTML copy, not post_content.
 *   elementor      Elementor's image widgets store an attachment id; the rendered alt is the media
 *                  item's alt (_wp_attachment_image_alt). Changing it changes the alt wherever the
 *                  image is used, which is how Elementor works.
 *   featured       The featured image: printed by the theme from the media item.
 *   synced_pattern A synced pattern (wp:block, a wp_block post) the post shows: its <img> and alt are
 *                  literal HTML in the pattern. One write changes every page using the pattern, which
 *                  is the point (a footer badge set once), so it is written only when the request asks
 *                  for it by name ("patterns"), never as a side effect of a page's literal change.
 *                  Since 0.4.0 (feature image_alt_patterns).
 *
 * Found but NOT written (the reason is reported, the person changes it by hand):
 *
 *   synced_pattern     a synced pattern this user cannot edit.
 *   thrive_wp_content  inside Thrive's "WordPress Content" element, whose article is stored as escaped
 *                      text (lib/content-source/html/thrive-wp-content.ts); not edited here.
 *   placeholder        Elementor's placeholder: the widget has no image chosen.
 *   external           an Elementor image given by URL, with no media item to carry an alt.
 *   not_in_post        printed by the theme, a widget or a template, not by this post.
 *
 * MATCHING. The crawler saw the rendered address, which differs from the stored one: a size variant
 * (photo-300x200.jpg), "-scaled", a .webp copy (photo.jpg.webp), a CDN host (i0.wp.com/site/...),
 * lazy-load attributes (data-src). asky_connector_image_key() reduces each to the upload path; an
 * <img> also matches through its wp-image-<id> class when the address maps to that media item. The
 * app's live-page check uses the same rules (lib/technical-fixes/image-match.ts).
 *
 * WRITES are conditional per image: a literal alt changes only where it still equals `from` (null
 * means "no alt attribute"), the media item's alt only where it still equals its `from`. So a value
 * someone changed since the suggestion stays, and an undo only reverts what is still Asky's.
 * post_content is written straight to the database, not through wp_update_post: the content filters
 * (kses) would otherwise rewrite unrelated markup for users without unfiltered_html. A revision is
 * saved after, so the change shows in the post's history and can be restored from WordPress too.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** The upload path an image address reduces to, for matching; '' when it is not an http(s) address. */
function asky_connector_image_key( $src ) {
	$src = html_entity_decode( trim( (string) $src ), ENT_QUOTES | ENT_HTML5 );
	if ( '' === $src || 0 === strpos( $src, 'data:' ) ) {
		return '';
	}
	if ( 0 === strpos( $src, '//' ) ) {
		$src = 'https:' . $src;
	} elseif ( 0 === strpos( $src, '/' ) ) {
		$src = home_url( $src );
	}
	$parts = wp_parse_url( $src );
	if ( empty( $parts['host'] ) || empty( $parts['path'] ) ) {
		return '';
	}
	$path = rawurldecode( $parts['path'] );
	// Jetpack's image CDN: i0.wp.com/example.com/wp-content/... carries the original host in the path.
	if ( preg_match( '/^i\d\.wp\.com$/i', $parts['host'] ) ) {
		$path = preg_replace( '#^/[^/]+#', '', $path );
	}
	$path = strtolower( $path );
	// photo.jpg.webp, photo.png.avif: an optimiser's copy of the original.
	$path = preg_replace( '/\.(jpe?g|png|gif)\.(webp|avif)$/', '.$1', $path );
	// photo-300x200.jpg, photo-scaled.jpg, photo-scaled-300x200.jpg: sizes of one upload.
	$path = preg_replace( '/-\d+x\d+(\.[a-z0-9]+)$/', '$1', $path );
	$path = preg_replace( '/-scaled(\.[a-z0-9]+)$/', '$1', $path );
	return $path;
}

/** The media item behind an address, 0 when none. */
function asky_connector_attachment_for( $src ) {
	$key = asky_connector_image_key( $src );
	if ( '' === $key ) {
		return 0;
	}
	$uploads = wp_get_upload_dir();
	$base    = wp_parse_url( $uploads['baseurl'] );
	$prefix  = strtolower( isset( $base['path'] ) ? $base['path'] : '' );
	if ( '' === $prefix || 0 !== strpos( $key, $prefix . '/' ) ) {
		return 0;
	}
	$id = attachment_url_to_postid( $uploads['baseurl'] . substr( $key, strlen( $prefix ) ) );
	if ( ! $id ) {
		// Uploads stored as "-scaled": the attached file keeps the suffix the key dropped.
		$id = attachment_url_to_postid( $uploads['baseurl'] . preg_replace( '/(\.[a-z0-9]+)$/', '-scaled$1', substr( $key, strlen( $prefix ) ) ) );
	}
	return (int) $id;
}

/**
 * The media item an image of this post uses: from its address, else from an Elementor widget that
 * shows that address (Elementor keeps the id even when the address does not map back, e.g. a CDN).
 */
function asky_connector_resolve_attachment( $post_id, $src ) {
	$id = asky_connector_attachment_for( $src );
	if ( $id ) {
		return $id;
	}
	$key = asky_connector_image_key( $src );
	foreach ( '' === $key ? array() : asky_connector_elementor_refs( $post_id, $key, 0 ) as $ref ) {
		if ( $ref['id'] > 0 && 'attachment' === get_post_type( $ref['id'] ) ) {
			return $ref['id'];
		}
	}
	return 0;
}

/** Whether an <img> (at the processor's position) is the requested image. */
function asky_connector_img_matches( WP_HTML_Tag_Processor $p, $key, $attachment_id ) {
	foreach ( array( 'src', 'data-src', 'data-lazy-src', 'data-orig-file' ) as $attr ) {
		$v = $p->get_attribute( $attr );
		if ( is_string( $v ) && '' !== $v && asky_connector_image_key( $v ) === $key ) {
			return true;
		}
	}
	$srcset = $p->get_attribute( 'srcset' );
	if ( is_string( $srcset ) ) {
		foreach ( explode( ',', $srcset ) as $candidate ) {
			$url = strtok( trim( $candidate ), ' ' );
			if ( $url && asky_connector_image_key( $url ) === $key ) {
				return true;
			}
		}
	}
	if ( $attachment_id ) {
		$class = $p->get_attribute( 'class' );
		if ( is_string( $class ) && preg_match( '/(?:^|\s)wp-image-(\d+)(?:\s|$)/', $class, $m ) && (int) $m[1] === $attachment_id ) {
			return true;
		}
	}
	return false;
}

/**
 * Walk the <img> tags of an HTML string that match; optionally change their alt.
 *
 * @param string     $html
 * @param string     $key
 * @param int        $attachment_id
 * @param array|null $change        array( 'from' => string|null, 'to' => string|null ) or null to only read
 * @return array array( 'alts' => list of current alts (null = no attribute), 'changed' => int, 'skipped' => int, 'html' => string )
 */
function asky_connector_literal_imgs( $html, $key, $attachment_id, $change = null ) {
	$out = array(
		'alts'    => array(),
		'changed' => 0,
		'skipped' => 0,
		'html'    => $html,
	);
	if ( ! is_string( $html ) || '' === $html || false === stripos( $html, '<img' ) ) {
		return $out;
	}
	$p = new WP_HTML_Tag_Processor( $html );
	while ( $p->next_tag( 'IMG' ) ) {
		if ( ! asky_connector_img_matches( $p, $key, $attachment_id ) ) {
			continue;
		}
		$alt           = $p->get_attribute( 'alt' );
		$current       = is_string( $alt ) ? $alt : ( true === $alt ? '' : null );
		$out['alts'][] = $current;
		if ( null === $change ) {
			continue;
		}
		if ( $current !== $change['from'] ) {
			++$out['skipped'];
			continue;
		}
		if ( null === $change['to'] ) {
			$p->remove_attribute( 'alt' );
		} else {
			$p->set_attribute( 'alt', $change['to'] );
		}
		++$out['changed'];
	}
	$out['html'] = $p->get_updated_html();
	return $out;
}

/** Elementor image references in a post's widget tree that point at the image: list of array( id, url ). */
function asky_connector_elementor_refs( $post_id, $key, $attachment_id ) {
	if ( 'builder' !== get_post_meta( $post_id, '_elementor_edit_mode', true ) ) {
		return array();
	}
	$raw  = get_post_meta( $post_id, '_elementor_data', true );
	$tree = is_string( $raw ) ? json_decode( $raw, true ) : ( is_array( $raw ) ? $raw : null );
	if ( ! is_array( $tree ) ) {
		return array();
	}
	$refs = array();
	$walk = function ( $node ) use ( &$walk, &$refs, $key, $attachment_id ) {
		if ( ! is_array( $node ) ) {
			return;
		}
		if ( isset( $node['url'] ) && is_string( $node['url'] ) && array_key_exists( 'id', $node ) ) {
			$id = (int) $node['id'];
			if ( ( $attachment_id && $id === $attachment_id ) || asky_connector_image_key( $node['url'] ) === $key ) {
				$refs[] = array(
					'id'  => $id,
					'url' => $node['url'],
				);
			}
		}
		foreach ( $node as $child ) {
			$walk( $child );
		}
	};
	$walk( $tree );
	return $refs;
}

/** The synced patterns (wp_block posts) a post's content shows: list of WP_Post. */
function asky_connector_patterns_of( $content ) {
	if ( ! is_string( $content ) || ! preg_match_all( '/<!--\s*wp:block\s+\{"ref":(\d+)/', $content, $m ) ) {
		return array();
	}
	$out = array();
	foreach ( array_unique( $m[1] ) as $ref ) {
		$pattern = get_post( (int) $ref );
		if ( $pattern && 'wp_block' === $pattern->post_type ) {
			$out[] = $pattern;
		}
	}
	return $out;
}

/**
 * The image in the post's synced patterns: the alts found in patterns this user may edit, the ids of
 * those patterns, and whether one holds it that this user may not edit.
 */
function asky_connector_pattern_hits( $content, $key, $attachment_id ) {
	$hits = array(
		'alts'      => array(),
		'ids'       => array(),
		'forbidden' => false,
	);
	foreach ( asky_connector_patterns_of( $content ) as $pattern ) {
		$found = asky_connector_literal_imgs( $pattern->post_content, $key, $attachment_id );
		if ( ! $found['alts'] ) {
			continue;
		}
		if ( ! current_user_can( 'edit_post', $pattern->ID ) ) {
			$hits['forbidden'] = true;
			continue;
		}
		$hits['alts'] = array_merge( $hits['alts'], $found['alts'] );
		$hits['ids'][] = $pattern->ID;
	}
	return $hits;
}

/** Where one image of one post gets its alt, and what it is now. */
function asky_connector_locate_image( $post, $src ) {
	$key           = asky_connector_image_key( $src );
	$attachment_id = asky_connector_resolve_attachment( $post->ID, $src );
	$result        = array(
		'src'        => $src,
		'attachment' => $attachment_id ? array(
			'id'  => $attachment_id,
			'alt' => (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
		) : null,
		'locations'  => array(),
		'unwritable' => array(),
	);
	if ( '' === $key ) {
		$result['unwritable'][] = 'not_an_address';
		return $result;
	}
	if ( false !== strpos( $key, '/elementor/assets/images/placeholder' ) ) {
		$result['unwritable'][] = 'placeholder';
		return $result;
	}

	$content = asky_connector_literal_imgs( $post->post_content, $key, $attachment_id );
	if ( $content['alts'] ) {
		$result['locations'][] = array(
			'where' => 'post_content',
			'alts'  => $content['alts'],
		);
	}
	$thrive_html = get_post_meta( $post->ID, 'tve_updated_post', true );
	if ( is_string( $thrive_html ) && '' !== $thrive_html ) {
		$thrive = asky_connector_literal_imgs( $thrive_html, $key, $attachment_id );
		if ( $thrive['alts'] ) {
			$result['locations'][] = array(
				'where' => 'thrive',
				'alts'  => $thrive['alts'],
			);
		}
		// The WordPress Content element: the article as escaped text, invisible to the tag processor.
		if ( false !== strpos( $thrive_html, '___TVE_SHORTCODE_RAW__' ) && false !== stripos( html_entity_decode( $thrive_html ), basename( $key ) ) ) {
			$result['unwritable'][] = 'thrive_wp_content';
		}
	}
	$elementor = asky_connector_elementor_refs( $post->ID, $key, $attachment_id );
	foreach ( $elementor as $ref ) {
		if ( $ref['id'] > 0 && $ref['id'] === $attachment_id ) {
			$result['locations'][] = array(
				'where' => 'elementor',
				'alts'  => array( $result['attachment']['alt'] ),
			);
			break;
		}
	}
	foreach ( $elementor as $ref ) {
		if ( $ref['id'] <= 0 ) {
			$result['unwritable'][] = 'external';
		}
	}
	if ( $attachment_id && (int) get_post_thumbnail_id( $post->ID ) === $attachment_id ) {
		$result['locations'][] = array(
			'where' => 'featured',
			'alts'  => array( $result['attachment']['alt'] ),
		);
	}
	$patterns = asky_connector_pattern_hits( $post->post_content, $key, $attachment_id );
	if ( $patterns['alts'] ) {
		$result['locations'][] = array(
			'where'    => 'synced_pattern',
			'alts'     => $patterns['alts'],
			'patterns' => $patterns['ids'],
		);
	}
	if ( $patterns['forbidden'] ) {
		$result['unwritable'][] = 'synced_pattern';
	}
	if ( ! $result['locations'] && ! $result['unwritable'] ) {
		$result['unwritable'][] = 'not_in_post';
	}
	$result['unwritable'] = array_values( array_unique( $result['unwritable'] ) );
	return $result;
}

/** Accept a string alt (sanitised) or null; false when the value is not acceptable. */
function asky_connector_clean_alt( $v ) {
	if ( null === $v ) {
		return null;
	}
	if ( ! is_string( $v ) || strlen( $v ) > ASKY_CONNECTOR_MAX_FIELD ) {
		return false;
	}
	return sanitize_text_field( $v );
}

/**
 * Change the alt of the requested images. Each image:
 *   { "src": "...", "literal": { "from": ""|null, "to": "..."|null }, "attachment": { "from": "", "to": "..." },
 *     "patterns": { "from": ""|null, "to": "..."|null } }
 * `literal` applies to post_content and Thrive; `attachment` to the media item (Elementor, featured,
 * and later uses); `patterns` to the synced patterns the post shows, which changes every page using
 * them. Each may be omitted. Everything is validated before anything is written.
 */
function asky_connector_update_images( WP_REST_Request $request ) {
	$post = asky_connector_editable_post( $request['id'] );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	$images = $request->get_param( 'images' );
	if ( ! is_array( $images ) || ! $images || count( $images ) > 50 ) {
		return new WP_Error( 'asky_bad_request', 'Send images as a list of 1 to 50 entries.', array( 'status' => 400 ) );
	}
	$plan = array();
	foreach ( $images as $i => $image ) {
		if ( ! is_array( $image ) || empty( $image['src'] ) || ! is_string( $image['src'] ) ) {
			return new WP_Error( 'asky_bad_request', sprintf( 'Image %d has no src.', $i + 1 ), array( 'status' => 400 ) );
		}
		$entry = array( 'src' => $image['src'] );
		foreach ( array( 'literal', 'attachment', 'patterns' ) as $part ) {
			if ( ! isset( $image[ $part ] ) ) {
				continue;
			}
			if ( ! is_array( $image[ $part ] ) || ! array_key_exists( 'from', $image[ $part ] ) || ! array_key_exists( 'to', $image[ $part ] ) ) {
				return new WP_Error( 'asky_bad_request', sprintf( 'Image %d: %s needs from and to.', $i + 1, $part ), array( 'status' => 400 ) );
			}
			$from = asky_connector_clean_alt( $image[ $part ]['from'] );
			$to   = asky_connector_clean_alt( $image[ $part ]['to'] );
			if ( false === $from || false === $to || ( 'attachment' === $part && null === $to ) ) {
				return new WP_Error( 'asky_bad_value', sprintf( 'Image %d: %s values must be text of at most %d characters.', $i + 1, $part, ASKY_CONNECTOR_MAX_FIELD ), array( 'status' => 400 ) );
			}
			// The image's own rendered alt (data the crawler read) arrives unsanitised; compare raw.
			$entry[ $part ] = array(
				'from' => is_string( $image[ $part ]['from'] ) ? $image[ $part ]['from'] : null,
				'to'   => $to,
			);
		}
		$plan[] = $entry;
	}

	$content       = $post->post_content;
	// The synced patterns this post shows, and their content as it is changed: id => html.
	$pattern_html = array();
	foreach ( asky_connector_patterns_of( $content ) as $pattern ) {
		if ( current_user_can( 'edit_post', $pattern->ID ) ) {
			$pattern_html[ $pattern->ID ] = $pattern->post_content;
		}
	}
	$thrive_html   = get_post_meta( $post->ID, 'tve_updated_post', true );
	$thrive_html   = is_string( $thrive_html ) ? $thrive_html : '';
	$results       = array();
	$attachment_ok = false;
	foreach ( $plan as $entry ) {
		$key           = asky_connector_image_key( $entry['src'] );
		$attachment_id = asky_connector_resolve_attachment( $post->ID, $entry['src'] );
		$r             = array(
			'src'        => $entry['src'],
			'literal'    => array(
				'changed' => 0,
				'skipped' => 0,
			),
			'attachment' => null,
			'patterns'   => array(
				'changed' => 0,
				'skipped' => 0,
			),
		);
		if ( '' !== $key && isset( $entry['patterns'] ) ) {
			foreach ( $pattern_html as $pattern_id => $html ) {
				$c                          = asky_connector_literal_imgs( $html, $key, $attachment_id, $entry['patterns'] );
				$pattern_html[ $pattern_id ] = $c['html'];
				$r['patterns']['changed']  += $c['changed'];
				$r['patterns']['skipped']  += $c['skipped'];
			}
		}
		if ( '' !== $key && isset( $entry['literal'] ) ) {
			$c                         = asky_connector_literal_imgs( $content, $key, $attachment_id, $entry['literal'] );
			$content                   = $c['html'];
			$t                         = asky_connector_literal_imgs( $thrive_html, $key, $attachment_id, $entry['literal'] );
			$thrive_html               = $t['html'];
			$r['literal']['changed']  += $c['changed'] + $t['changed'];
			$r['literal']['skipped']  += $c['skipped'] + $t['skipped'];
		}
		if ( $attachment_id && isset( $entry['attachment'] ) ) {
			if ( ! current_user_can( 'edit_post', $attachment_id ) ) {
				$r['attachment'] = 'forbidden';
			} else {
				$now = (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );
				if ( $now === (string) $entry['attachment']['from'] ) {
					if ( '' === $entry['attachment']['to'] ) {
						delete_post_meta( $attachment_id, '_wp_attachment_image_alt' );
					} else {
						update_post_meta( $attachment_id, '_wp_attachment_image_alt', wp_slash( $entry['attachment']['to'] ) );
					}
					$r['attachment'] = 'changed';
					$attachment_ok   = true;
				} else {
					$r['attachment'] = 'skipped';
				}
			}
		}
		$results[] = $r;
	}

	global $wpdb;
	// Written straight to the posts table on purpose: wp_update_post() would pass the HTML through
	// kses (which rewrites it for users without unfiltered_html) and fire save_post, on which Thrive
	// and Elementor regenerate their own copies of the page. Only one attribute changes here; the
	// cache is cleared and a revision saved by hand right after.
	if ( $content !== $post->post_content ) {
		$wpdb->update( $wpdb->posts, array( 'post_content' => $content ), array( 'ID' => $post->ID ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- see above.
		clean_post_cache( $post->ID );
		wp_save_post_revision( $post->ID );
	}
	// A synced pattern is its own post: written like post_content, with a revision of its own.
	foreach ( $pattern_html as $pattern_id => $html ) {
		$stored = get_post( $pattern_id );
		if ( $stored && $html !== $stored->post_content ) {
			$wpdb->update( $wpdb->posts, array( 'post_content' => $html ), array( 'ID' => $pattern_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- same reason as the post content write above.
			clean_post_cache( $pattern_id );
			wp_save_post_revision( $pattern_id );
		}
	}
	$stored_thrive = get_post_meta( $post->ID, 'tve_updated_post', true );
	if ( is_string( $stored_thrive ) && $thrive_html !== $stored_thrive ) {
		update_post_meta( $post->ID, 'tve_updated_post', wp_slash( $thrive_html ) );
	}
	// Elementor caches rendered widgets; a media item's alt shows only once that cache is gone.
	if ( $attachment_ok || 'builder' === get_post_meta( $post->ID, '_elementor_edit_mode', true ) ) {
		delete_post_meta( $post->ID, '_elementor_element_cache' );
		if ( $attachment_ok && class_exists( '\\Elementor\\Plugin' ) ) {
			try {
				\Elementor\Plugin::$instance->files_manager->clear_cache();
			} catch ( \Throwable $e ) {
				// Reported by the live-page check.
			}
		}
	}
	$purged = asky_connector_after_write( $post->ID, asky_connector_seo_plugin() );

	// Read back: where each image stands now.
	$post_now = get_post( $post->ID );
	foreach ( $results as $i => $r ) {
		$results[ $i ]['now'] = asky_connector_locate_image( $post_now, $r['src'] );
	}
	return array(
		'id'     => $post->ID,
		'images' => $results,
		'purged' => $purged,
	);
}

function asky_connector_locate_images( WP_REST_Request $request ) {
	$post = asky_connector_editable_post( $request['id'] );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	$srcs = $request->get_param( 'srcs' );
	if ( ! is_array( $srcs ) || ! $srcs || count( $srcs ) > 50 ) {
		return new WP_Error( 'asky_bad_request', 'Send srcs as a list of 1 to 50 image addresses.', array( 'status' => 400 ) );
	}
	$out = array();
	foreach ( $srcs as $src ) {
		if ( is_string( $src ) && '' !== $src ) {
			$out[] = asky_connector_locate_image( $post, $src );
		}
	}
	return array(
		'id'     => $post->ID,
		'images' => $out,
	);
}
