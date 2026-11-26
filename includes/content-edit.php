<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const ASKY_CONTENT_EDIT_FIELDS        = array( 'post_content', 'tve_updated_post' );
const ASKY_CONTENT_EDIT_MAX_EDITS     = 50;
const ASKY_CONTENT_EDIT_MAX_EXPECTED  = 100000;
const ASKY_CONTENT_EDIT_MAX_TEXT      = 300;
const ASKY_CONTENT_EDIT_RECEIPTS      = 20;
const ASKY_CONTENT_EDIT_RECEIPTS_META = '_asky_content_edit_receipts';
const ASKY_CONTENT_EDIT_ATTRS         = '((?:[^>"\']|"[^"]*"|\'[^\']*\')*)';

function asky_content_edit_error( $code, $message, $status = 400 ) {
	return new WP_Error( $code, $message, array( 'status' => $status ) );
}

function asky_content_edit_read( $post_id, $field ) {
	if ( 'post_content' === $field ) {
		$post = get_post( $post_id );
		return $post ? (string) $post->post_content : null;
	}
	$value = get_post_meta( $post_id, 'tve_updated_post', true );
	return is_string( $value ) && '' !== $value ? $value : null;
}

function asky_content_edit_text( $text ) {
	if ( ! is_string( $text ) ) {
		return false;
	}
	$collapsed = preg_replace( '/\s+/u', ' ', $text );
	if ( null === $collapsed ) {
		return false;
	}
	$text = trim( $collapsed );
	if ( '' === $text || strlen( $text ) > ASKY_CONTENT_EDIT_MAX_TEXT * 4 || ( function_exists( 'mb_strlen' ) && mb_strlen( $text ) > ASKY_CONTENT_EDIT_MAX_TEXT ) ) {
		return false;
	}
	return esc_html( $text );
}

function asky_content_edit_attr( $value ) {
	return strtr(
		$value,
		array(
			'&' => '&amp;',
			'<' => '&lt;',
			'>' => '&gt;',
			'"' => '&quot;',
			"'" => '&#39;',
		)
	);
}

function asky_content_edit_tag_spans( $content ) {
	if ( false === preg_match_all( '/<!--.*?(?:-->|\z)|<[a-zA-Z\/!?](?:[^>"\']|"[^"]*"|\'[^\']*\')*>/s', $content, $found, PREG_OFFSET_CAPTURE ) ) {
		return null;
	}
	$spans = array();
	foreach ( $found[0] as $hit ) {
		$spans[] = array( $hit[1], $hit[1] + strlen( $hit[0] ) );
	}
	return $spans;
}

function asky_content_edit_inside_tag( array $spans, $pos ) {
	foreach ( $spans as $span ) {
		if ( $span[0] >= $pos ) {
			return false;
		}
		if ( $pos < $span[1] ) {
			return true;
		}
	}
	return false;
}

function asky_content_edit_bytes( $content, array $edit ) {
	$type     = isset( $edit['type'] ) ? $edit['type'] : '';
	$expected = $edit['expected'];
	$offset   = $edit['offset'];
	$length   = $edit['length'];
	if ( 'heading_level' === $type ) {
		$from = isset( $edit['from_level'] ) ? (int) $edit['from_level'] : 0;
		$to   = isset( $edit['to_level'] ) ? (int) $edit['to_level'] : 0;
		if ( $from < 1 || $from > 6 || $to < 1 || $to > 6 || $from === $to ) {
			return asky_content_edit_error( 'asky_bad_edit', 'A heading level is a number from 1 to 6, and the two levels differ.' );
		}
		$re = '/^(\s*<!--\s*wp:heading)((?:\s+\{.*?\})?)(\s*-->\s*)<h' . $from . '(?=[\s>\/])' . ASKY_CONTENT_EDIT_ATTRS . '>(.*)<\/h' . $from . '(\s*>)(\s*<!--\s*\/wp:heading\s*-->\s*)?$/is';
		if ( ! preg_match( '/^\s*<!--/', $expected ) ) {
			$re = '/^()()()<h' . $from . '(?=[\s>\/])' . ASKY_CONTENT_EDIT_ATTRS . '>(.*)<\/h' . $from . '(\s*>)()$/is';
		}
		if ( ! preg_match( $re, $expected, $m ) || preg_match( '/<h[1-6][\s>\/]/i', $m[5] ) ) {
			return asky_content_edit_error( 'asky_bad_edit', 'The bytes of a heading_level edit are not one heading at the level named.' );
		}
		$comment = '' === $m[1] ? '' : $m[1] . asky_content_edit_level_json( $m[2], $to ) . $m[3];
		return $comment . '<h' . $to . $m[4] . '>' . $m[5] . '</h' . $to . $m[6] . ( isset( $m[7] ) ? $m[7] : '' );
	}
	if ( 'link_href' === $type ) {
		$href = isset( $edit['href'] ) && is_string( $edit['href'] ) ? $edit['href'] : '';
		if ( ! preg_match( '#^https?://#i', $href ) || esc_url_raw( $href, array( 'http', 'https' ) ) !== $href ) {
			return asky_content_edit_error( 'asky_bad_edit', 'A link address must be a plain http or https address.' );
		}
		if ( ! preg_match( '/^<a\b' . ASKY_CONTENT_EDIT_ATTRS . '>$/i', $expected, $m ) ) {
			return asky_content_edit_error( 'asky_bad_edit', 'The bytes of a link_href edit are not one opening link tag.' );
		}
		$attrs = $m[1];
		$len   = strlen( $attrs );
		$pos   = 0;
		$out   = '';
		$count = 0;
		while ( $pos < $len && preg_match( '/\G(\s+)([^\s=\/>"\']+)(?:(\s*=\s*)("[^"]*"|\'[^\']*\'|[^\s"\'>]+))?/', $attrs, $a, 0, $pos ) ) {
			$token = $a[0];
			if ( 0 === $count && 'href' === strtolower( $a[2] ) && isset( $a[4] ) && '' !== $a[4] ) {
				$token = $a[1] . $a[2] . $a[3] . '"' . asky_content_edit_attr( $href ) . '"';
				$count = 1;
			}
			$out .= $token;
			$pos += strlen( $a[0] );
		}
		if ( $pos < $len && ! preg_match( '/\G\s*\/?\s*$/', $attrs, $rest, 0, $pos ) ) {
			return asky_content_edit_error( 'asky_bad_edit', 'The link tag could not be read.' );
		}
		if ( 1 !== $count ) {
			return asky_content_edit_error( 'asky_bad_edit', 'The link has no href to change.' );
		}
		return '<a' . $out . substr( $attrs, $pos ) . '>';
	}
	if ( 'link_unwrap' === $type ) {
		if ( ! preg_match( '/^<a\b' . ASKY_CONTENT_EDIT_ATTRS . '>(.*)<\/a\s*>$/is', $expected, $m ) || preg_match( '/<a\b/i', $m[2] ) ) {
			return asky_content_edit_error( 'asky_bad_edit', 'The bytes of a link_unwrap edit are not one link.' );
		}
		return $m[2];
	}
	if ( 'link_text' === $type ) {
		$text   = asky_content_edit_text( isset( $edit['text'] ) ? $edit['text'] : null );
		$before = substr( $content, max( 0, $offset - 4000 ), min( 4000, $offset ) );
		$after  = substr( $content, $offset + $length, 12 );
		if ( false === $text ) {
			return asky_content_edit_error( 'asky_bad_edit', sprintf( 'Link text is plain text of 1 to %d characters.', ASKY_CONTENT_EDIT_MAX_TEXT ) );
		}
		if ( preg_match( '/<a\b/i', $expected ) || ! preg_match( '/<a\b' . ASKY_CONTENT_EDIT_ATTRS . '>$/i', $before ) || ! preg_match( '/^<\/a\s*>/i', $after ) ) {
			return asky_content_edit_error( 'asky_bad_edit', 'The bytes of a link_text edit are not the words of one link.' );
		}
		return $text;
	}
	if ( 'h2_insert' === $type ) {
		$text = asky_content_edit_text( isset( $edit['text'] ) ? $edit['text'] : null );
		if ( false === $text ) {
			return asky_content_edit_error( 'asky_bad_edit', sprintf( 'A heading is plain text of 1 to %d characters.', ASKY_CONTENT_EDIT_MAX_TEXT ) );
		}
		$at_boundary = 0 === $offset || $offset >= strlen( $content ) || '<' === $content[ $offset ] || preg_match( '/\n[ \t\r]*\n[ \t\r]*$/', substr( $content, max( 0, $offset - 16 ), min( 16, $offset ) ) );
		if ( 0 !== $length || ! $at_boundary ) {
			return asky_content_edit_error( 'asky_bad_edit', 'A heading is inserted before a tag or a block, never inside text.' );
		}
		if ( ! empty( $edit['gutenberg'] ) ) {
			return "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">" . $text . "</h2>\n<!-- /wp:heading -->\n\n";
		}
		return '<h2>' . $text . "</h2>\n";
	}
	return asky_content_edit_error( 'asky_bad_edit', 'Unknown edit type.' );
}

function asky_content_edit_level_json( $json, $to ) {
	$trimmed = trim( $json );
	if ( '' === $trimmed ) {
		return 2 === $to ? $json : ' {"level":' . $to . '}';
	}
	if ( preg_match( '/"level"\s*:\s*\d/', $trimmed ) ) {
		return preg_replace( '/("level"\s*:\s*)\d/', '${1}' . $to, $json, 1 );
	}
	if ( 2 === $to ) {
		return $json;
	}
	return preg_replace( '/\{\s*/', '{"level":' . $to . ( preg_match( '/^\{\s*\}$/', $trimmed ) ? '' : ',' ), $json, 1 );
}

function asky_content_edit_store( $post_id, $field, $value ) {
	global $wpdb;
	if ( 'post_content' === $field ) {
		$updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- wp_update_post() would pass the HTML through kses and fire save_post; see images.php.
			$wpdb->posts,
			array(
				'post_content'      => $value,
				'post_modified'     => current_time( 'mysql' ),
				'post_modified_gmt' => current_time( 'mysql', true ),
			),
			array( 'ID' => $post_id )
		);
		if ( false === $updated ) {
			return false;
		}
		clean_post_cache( $post_id );
		wp_save_post_revision( $post_id );
		return true;
	}
	update_post_meta( $post_id, 'tve_updated_post', wp_slash( $value ) );
	return true;
}

function asky_content_edit_receipts( $post_id ) {
	$receipts = get_post_meta( $post_id, ASKY_CONTENT_EDIT_RECEIPTS_META, true );
	return is_array( $receipts ) ? $receipts : array();
}

function asky_content_edit_apply( $content, array $edits ) {
	usort(
		$edits,
		function ( $a, $b ) {
			return $b['offset'] - $a['offset'];
		}
	);
	$ranges = array();
	$floor  = strlen( $content ) + 1;
	$spans  = asky_content_edit_tag_spans( $content );
	if ( null === $spans ) {
		return asky_content_edit_error( 'asky_bad_edit', 'The page could not be read.' );
	}
	foreach ( $edits as $edit ) {
		$end = $edit['offset'] + $edit['length'];
		if ( $end > $floor || ( $end === $floor && 0 === $edit['length'] ) ) {
			return asky_content_edit_error( 'asky_bad_edit', 'Two edits overlap.' );
		}
		if ( asky_content_edit_inside_tag( $spans, $edit['offset'] ) || asky_content_edit_inside_tag( $spans, $end ) ) {
			return asky_content_edit_error( 'asky_bad_edit', 'An edit starts or ends inside a tag.' );
		}
		$bytes = asky_content_edit_bytes( $content, $edit );
		if ( is_wp_error( $bytes ) ) {
			return $bytes;
		}
		$content  = substr( $content, 0, $edit['offset'] ) . $bytes . substr( $content, $end );
		$ranges[] = array(
			'offset' => $edit['offset'],
			'before' => $edit['expected'],
			'after'  => $bytes,
		);
		$floor    = $edit['offset'];
	}
	return array( $content, array_reverse( $ranges ) );
}

function asky_content_edit_reverse( $content, array $ranges ) {
	$shift   = 0;
	$located = array();
	foreach ( $ranges as $range ) {
		$located[] = array(
			'offset' => $range['offset'] + $shift,
			'before' => $range['after'],
			'after'  => $range['before'],
		);
		$shift    += strlen( $range['after'] ) - strlen( $range['before'] );
	}
	foreach ( array_reverse( $located ) as $range ) {
		if ( substr( $content, $range['offset'], strlen( $range['before'] ) ) !== $range['before'] ) {
			return asky_content_edit_error( 'asky_changed', 'The page changed since the edit, so it was not undone.', 409 );
		}
		$content = substr( $content, 0, $range['offset'] ) . $range['after'] . substr( $content, $range['offset'] + strlen( $range['before'] ) );
	}
	return array( $content, $located );
}

function asky_content_edit( WP_REST_Request $request ) {
	$post = asky_connector_editable_post( $request->get_param( 'post_id' ) );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	$field    = $request->get_param( 'field' );
	$expected = $request->get_param( 'expected_hash' );
	if ( ! in_array( $field, ASKY_CONTENT_EDIT_FIELDS, true ) || ! is_string( $expected ) || ! preg_match( '/^[0-9a-f]{64}$/', $expected ) ) {
		return asky_content_edit_error( 'asky_bad_request', 'Send field (post_content or tve_updated_post) and expected_hash (sha256 of the stored value).' );
	}
	$content = asky_content_edit_read( $post->ID, $field );
	if ( null === $content ) {
		return asky_content_edit_error( 'asky_not_found', 'This post has nothing stored in that field.', 404 );
	}
	$before_hash = hash( 'sha256', $content );
	if ( ! hash_equals( $before_hash, $expected ) ) {
		return asky_content_edit_error( 'asky_changed', 'The page changed since Asky read it, so nothing was written.', 409 );
	}
	$receipts = asky_content_edit_receipts( $post->ID );
	if ( true === $request->get_param( 'undo' ) ) {
		$receipt = isset( $receipts[ $expected ] ) ? $receipts[ $expected ] : null;
		if ( ! is_array( $receipt ) || ! isset( $receipt['field'], $receipt['ranges'] ) || $receipt['field'] !== $field ) {
			return asky_content_edit_error( 'asky_no_receipt', 'This plugin recorded no edit that left the page this way.', 404 );
		}
		$done = asky_content_edit_reverse( $content, $receipt['ranges'] );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		unset( $receipts[ $expected ] );
	} else {
		$edits = $request->get_param( 'edits' );
		if ( ! is_array( $edits ) || ! $edits || count( $edits ) > ASKY_CONTENT_EDIT_MAX_EDITS ) {
			return asky_content_edit_error( 'asky_bad_request', sprintf( 'Send edits as a list of 1 to %d edits.', ASKY_CONTENT_EDIT_MAX_EDITS ) );
		}
		$clean = array();
		foreach ( $edits as $edit ) {
			if ( ! is_array( $edit ) || ! isset( $edit['offset'], $edit['length'], $edit['expected'] ) || ! is_int( $edit['offset'] ) || ! is_int( $edit['length'] ) || ! is_string( $edit['expected'] ) ) {
				return asky_content_edit_error( 'asky_bad_edit', 'Every edit needs offset and length (bytes) and expected (the bytes there now).' );
			}
			if ( $edit['offset'] < 0 || $edit['length'] < 0 || $edit['length'] > ASKY_CONTENT_EDIT_MAX_EXPECTED || $edit['offset'] + $edit['length'] > strlen( $content ) || strlen( $edit['expected'] ) !== $edit['length'] || substr( $content, $edit['offset'], $edit['length'] ) !== $edit['expected'] ) {
				return asky_content_edit_error( 'asky_changed', 'An edit does not match the bytes stored at its offset, so nothing was written.', 409 );
			}
			$clean[] = $edit;
		}
		$done = asky_content_edit_apply( $content, $clean );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
	}
	list( $next, $ranges ) = $done;
	if ( ! asky_content_edit_store( $post->ID, $field, $next ) ) {
		return asky_content_edit_error( 'asky_write_failed', 'WordPress did not save the change.', 500 );
	}
	$stored     = asky_content_edit_read( $post->ID, $field );
	$after_hash = hash( 'sha256', (string) $stored );
	if ( true !== $request->get_param( 'undo' ) ) {
		$receipts[ $after_hash ] = array(
			'field'  => $field,
			'ranges' => $ranges,
		);
		$receipts                = array_slice( $receipts, -ASKY_CONTENT_EDIT_RECEIPTS, null, true );
	}
	update_post_meta( $post->ID, ASKY_CONTENT_EDIT_RECEIPTS_META, wp_slash( $receipts ) );
	$purged = asky_connector_after_write( $post->ID, asky_connector_seo_plugin() );
	$now    = get_post( $post->ID );
	return array(
		'id'           => $post->ID,
		'before_hash'  => $before_hash,
		'after_hash'   => $after_hash,
		'ranges'       => $ranges,
		'modified_gmt' => $now ? (string) $now->post_modified_gmt : null,
		'purged'       => $purged,
	);
}

add_action(
	'rest_api_init',
	function () {
		if ( ! asky_connector_module_enabled( 'content_edit' ) ) {
			return;
		}
		register_rest_route(
			'asky/v1',
			'/content-edit',
			array(
				'methods'             => 'POST',
				'callback'            => 'asky_content_edit',
				'permission_callback' => function ( WP_REST_Request $request ) {
					$post_id = (int) $request->get_param( 'post_id' );
					return $post_id > 0 && current_user_can( 'edit_post', $post_id );
				},
				'args'                => array(
					'post_id' => array(
						'required'          => true,
						'validate_callback' => function ( $v ) {
							return is_numeric( $v ) && (int) $v > 0;
						},
					),
				),
			)
		);
	}
);
