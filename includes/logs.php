<?php
/**
 * Server logs: the daily access-log archives a host keeps beside the WordPress install, paged to
 * Asky over authenticated REST so AI crawler visits show up in Crawler Logs. Lifted from the Code
 * Snippets snippet Asky installed before this module existed (features/cms/lib/wordpress-org/crawler-logs/snippet.ts
 * in the Asky repo); the manifest and page responses are identical, so Asky's importer does not care
 * which of the two answers.
 *
 * WHAT IT READS. `<WordPress root>/../logs/<host>-YYYY-MM-DD.gz`, the layout SiteGround writes, one
 * gzip per day. A host that keeps no such directory reports `supported: false` and nothing else
 * happens. Reading is bounded: at most 30 archives listed, 50 MB per archive, 500 lines or 512 KB per
 * page, 10 seconds per request, and a symlink anywhere in the path is refused.
 *
 * WHO MAY CALL. Every route needs a signed-in administrator (manage_options): listing archives,
 * enabling, disabling and reading. Reading additionally needs the source to be ENABLED on this site:
 * Asky enables it after the compatibility check, by source id, and the plugin stores the id with the
 * host it was enabled for. Disconnecting WordPress in Asky disables it again. So the compatibility
 * check never grants lasting access, and an administrator can see what is enabled in the
 * `asky_connector_log_sources` option. No visitor hook and no WordPress cron: the module does nothing
 * until Asky calls it.
 *
 * ROUTES (all under /asky/v1, administrators only)
 *   GET    /logs/manifest                 whether this host keeps readable archives, and which
 *   PUT    /logs/sources/<id>             { "host": "example.com" } enable reading for this source
 *   DELETE /logs/sources/<id>             disable it
 *   GET    /logs/sources/<id>/page        ?file=&version=&offset=  one bounded page of parsed lines
 *
 * OPT-OUT. define( 'ASKY_DISABLE_LOGS', true ) in wp-config.php, or remove 'logs' through
 * the asky_modules filter: the routes are not registered and the feature leaves /status.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const ASKY_CONNECTOR_LOG_SOURCES_OPTION = 'asky_connector_log_sources';
const ASKY_CONNECTOR_LOG_MAX_ARCHIVE    = 52428800;  // 50 MB per archive
const ASKY_CONNECTOR_LOG_MAX_OFFSET     = 268435456; // 256 MB decompressed per archive
const ASKY_CONNECTOR_LOG_PAGE_LINES     = 500;
const ASKY_CONNECTOR_LOG_PAGE_BYTES     = 524288;

/** The log directory beside the WordPress root, or false when there is none this user may read. */
function asky_connector_log_directory() {
	$dir = dirname( rtrim( ABSPATH, '/' ) ) . '/logs';
	return ! is_link( $dir ) && is_dir( $dir ) && is_readable( $dir ) ? $dir : false;
}

/** This site's host, the way archives are named: lower case, without the www prefix stripped. */
function asky_connector_log_host() {
	$host = wp_parse_url( home_url(), PHP_URL_HOST );
	return is_string( $host ) ? strtolower( $host ) : '';
}

/** The archive file name pattern for a host. */
function asky_connector_log_valid_name( $name, $host ) {
	return is_string( $name ) && '' !== $host && preg_match( '~^' . preg_quote( $host, '~' ) . '-[0-9]{4}-[0-9]{2}-[0-9]{2}\.gz$~D', $name );
}

/** A regex fragment matching the host with or without its www alias (the archive also holds the alias' redirects). */
function asky_connector_log_host_pattern( $host ) {
	return '(?:www\\.)?' . preg_quote( preg_replace( '~^www\\.~i', '', $host ), '~' );
}

function asky_connector_log_version( $path ) {
	clearstatcache( true, $path );
	return filesize( $path ) . ':' . filemtime( $path );
}

function asky_connector_log_reply( $data ) {
	$r = new WP_REST_Response( $data );
	$r->header( 'Cache-Control', 'no-store, private' );
	return $r;
}

/** Sources enabled on this site: id => array( host, enabled_at ). */
function asky_connector_log_sources() {
	$stored = get_option( ASKY_CONNECTOR_LOG_SOURCES_OPTION, array() );
	return is_array( $stored ) ? $stored : array();
}

function asky_connector_log_source_id_valid( $id ) {
	return is_string( $id ) && preg_match( '~^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$~D', $id );
}

/**
 * GET /logs/manifest. Lists the newest archives for this host and samples the newest one to prove
 * the format Asky parses. `waiting` says the host looks like SiteGround but has not rotated a first
 * archive yet (a new site gets its first one at the first rotation, a day or two after creation).
 */
function asky_connector_log_manifest() {
	$host      = asky_connector_log_host();
	$dir       = asky_connector_log_directory();
	$archives  = array();
	$supported = false;
	if ( $dir && '' !== $host ) {
		$names   = array();
		$dh      = opendir( $dir );
		$scanned = 0;
		if ( $dh ) {
			while ( ( $name = readdir( $dh ) ) !== false ) {
				if ( ++$scanned > 10000 ) {
					closedir( $dh );
					return new WP_Error( 'log_limit', 'Log directory too large', array( 'status' => 413 ) );
				}
				if ( asky_connector_log_valid_name( $name, $host ) ) {
					$names[] = $name;
				}
			}
			closedir( $dh );
		}
		rsort( $names );
		foreach ( array_slice( $names, 0, 30 ) as $name ) {
			$path = $dir . '/' . $name;
			if ( is_link( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
				return new WP_Error( 'log_unreadable', 'Log unavailable', array( 'status' => 409 ) );
			}
			if ( filesize( $path ) > ASKY_CONNECTOR_LOG_MAX_ARCHIVE ) {
				return new WP_Error( 'log_limit', 'Archive too large', array( 'status' => 413 ) );
			}
			$archives[] = array(
				'filename' => $name,
				'version'  => asky_connector_log_version( $path ),
			);
		}
		if ( count( $archives ) ) {
			$fh = @gzopen( $dir . '/' . $archives[0]['filename'], 'rb' );
			if ( $fh ) {
				$sample = gzgets( $fh, 65536 );
				gzclose( $fh );
				$supported = is_string( $sample ) && preg_match( '~^\S+\s+' . asky_connector_log_host_pattern( $host ) . '\s+\S+\s+\[~', $sample ) === 1;
			}
		}
	}
	// A plugin is only a hint when no archive exists. A readable SiteGround-format archive is the
	// compatibility proof; other hosts remain unsupported for now.
	$sg_hint = defined( 'SG_CACHEPRESS_VERSION' ) || defined( 'SG_SECURITY_VERSION' ) || defined( 'SG_WP_MIGRATOR_VERSION' )
		|| ( defined( 'WP_PLUGIN_DIR' ) && is_file( WP_PLUGIN_DIR . '/sg-cachepress/sg-cachepress.php' ) );
	$waiting = $dir && ! count( $archives ) && $sg_hint;
	return asky_connector_log_reply(
		array(
			'supported' => (bool) $supported,
			'waiting'   => (bool) $waiting,
			'archives'  => $archives,
		)
	);
}

/** PUT /logs/sources/<id>: enable reading for this source, bound to the host it was enabled for. */
function asky_connector_log_enable( WP_REST_Request $request ) {
	$id   = $request['id'];
	$host = $request->get_param( 'host' );
	if ( ! asky_connector_log_source_id_valid( $id ) ) {
		return new WP_Error( 'log_input', 'Invalid source id', array( 'status' => 400 ) );
	}
	if ( ! is_string( $host ) || strlen( $host ) > 253 || ! preg_match( '~^[a-z0-9.-]+$~D', $host ) ) {
		return new WP_Error( 'log_input', 'Invalid host', array( 'status' => 400 ) );
	}
	if ( $host !== asky_connector_log_host() ) {
		return new WP_Error( 'log_host', 'This site is not that host', array( 'status' => 409 ) );
	}
	$sources        = asky_connector_log_sources();
	$sources[ $id ] = array(
		'host'       => $host,
		'enabled_at' => time(),
	);
	update_option( ASKY_CONNECTOR_LOG_SOURCES_OPTION, $sources, false );
	return asky_connector_log_reply(
		array(
			'id'      => $id,
			'host'    => $host,
			'enabled' => true,
		)
	);
}

/** DELETE /logs/sources/<id>: disable reading. Disabling an unknown source is a success. */
function asky_connector_log_disable( WP_REST_Request $request ) {
	$id = $request['id'];
	if ( ! asky_connector_log_source_id_valid( $id ) ) {
		return new WP_Error( 'log_input', 'Invalid source id', array( 'status' => 400 ) );
	}
	$sources = asky_connector_log_sources();
	unset( $sources[ $id ] );
	if ( $sources ) {
		update_option( ASKY_CONNECTOR_LOG_SOURCES_OPTION, $sources, false );
	} else {
		delete_option( ASKY_CONNECTOR_LOG_SOURCES_OPTION );
	}
	return asky_connector_log_reply(
		array(
			'id'      => $id,
			'enabled' => false,
		)
	);
}

/** GET /logs/sources/<id>/page: one bounded page of parsed lines from one archive, resumed at a byte offset. */
function asky_connector_log_page( WP_REST_Request $request ) {
	$id = $request['id'];
	if ( ! asky_connector_log_source_id_valid( $id ) ) {
		return new WP_Error( 'log_input', 'Invalid source id', array( 'status' => 400 ) );
	}
	$sources = asky_connector_log_sources();
	$host    = asky_connector_log_host();
	if ( ! isset( $sources[ $id ] ) || ! is_array( $sources[ $id ] ) || ( $sources[ $id ]['host'] ?? null ) !== $host ) {
		return new WP_Error( 'log_disabled', 'Log reading is not enabled for this source', array( 'status' => 403 ) );
	}
	$name   = $request->get_param( 'file' );
	$offset = $request->get_param( 'offset' );
	if ( ! asky_connector_log_valid_name( $name, $host ) || ! is_string( $offset ) || ! ctype_digit( $offset ) || (float) $offset > ASKY_CONNECTOR_LOG_MAX_OFFSET ) {
		return new WP_Error( 'log_input', 'Invalid log cursor', array( 'status' => 400 ) );
	}
	$dir  = asky_connector_log_directory();
	$path = $dir ? $dir . '/' . $name : '';
	if ( ! $dir || is_link( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
		return new WP_Error( 'log_unreadable', 'Log unavailable', array( 'status' => 404 ) );
	}
	if ( filesize( $path ) > ASKY_CONNECTOR_LOG_MAX_ARCHIVE ) {
		return new WP_Error( 'log_limit', 'Archive too large', array( 'status' => 413 ) );
	}
	$v = asky_connector_log_version( $path );
	if ( $request->get_param( 'version' ) !== $v ) {
		return new WP_Error( 'log_changed', 'Archive changed', array( 'status' => 409 ) );
	}
	$fh = @gzopen( $path, 'rb' );
	if ( ! $fh ) {
		return new WP_Error( 'log_unreadable', 'Log unavailable', array( 'status' => 409 ) );
	}
	// Bounded seek rather than gzseek: enforce a deadline during decompression too.
	$start = microtime( true );
	$seek  = 0;
	while ( $seek < (int) $offset && ! gzeof( $fh ) ) {
		$part = gzread( $fh, min( 65536, (int) $offset - $seek ) );
		if ( false === $part || '' === $part || microtime( true ) - $start > 8 ) {
			gzclose( $fh );
			return new WP_Error( 'log_limit', 'Cannot resume archive', array( 'status' => 413 ) );
		}
		$seek += strlen( $part );
	}
	if ( $seek !== (int) $offset ) {
		gzclose( $fh );
		return new WP_Error( 'log_input', 'Invalid log cursor', array( 'status' => 400 ) );
	}
	$log_host = asky_connector_log_host_pattern( $host );
	$rows     = array();
	$parsed   = 0;
	$skipped  = 0;
	$ignored  = 0;
	$pos      = $seek;
	$count    = 0;
	while ( ! gzeof( $fh ) && $count < ASKY_CONNECTOR_LOG_PAGE_LINES && $pos - $seek < ASKY_CONNECTOR_LOG_PAGE_BYTES && microtime( true ) - $start < 10 ) {
		$line = gzgets( $fh, 65537 );
		if ( false === $line ) {
			if ( ! gzeof( $fh ) ) {
				gzclose( $fh );
				return new WP_Error( 'log_corrupt', 'Archive read failed', array( 'status' => 409 ) );
			}
			break;
		}
		if ( strlen( $line ) >= 65536 || $pos + strlen( $line ) > ASKY_CONNECTOR_LOG_MAX_OFFSET ) {
			gzclose( $fh );
			return new WP_Error( 'log_limit', 'Log limit exceeded', array( 'status' => 413 ) );
		}
		$at   = $pos;
		$pos += strlen( $line );
		$count++;
		// Accept escaped quoted fields, HTTP/1.x, HTTP/2 and HTTP/3. Requests such as "-" (TLS
		// errors and probes) have no URL and are counted, never fabricated.
		if ( ! preg_match( '~^(\S+)\s+(' . $log_host . ')\s+\S+\s+\[([^\]]+)\]\s+"((?:[^"\\\\]|\\\\.)*)"\s+([0-9]{3})\s+\S+\s+"((?:[^"\\\\]|\\\\.)*)"\s+"((?:[^"\\\\]|\\\\.)*)"(.*)$~', $line, $m ) ) {
			$skipped++;
			continue;
		}
		if ( '-' === $m[4] ) {
			$ignored++;
			continue;
		}
		$dt = DateTimeImmutable::createFromFormat( 'd/M/Y:H:i:s O', $m[3] );
		if ( ! $dt || ! preg_match( '~^(\S+)\s+(/\S*)\s+HTTP/[0-9.]+$~', $m[4], $req ) ) {
			$skipped++;
			continue;
		}
		$target   = explode( '?', $req[2], 2 );
		$url      = $target[0];
		$query    = isset( $target[1] ) && '' !== $target[1] ? '?' . $target[1] : null;
		$ua       = $m[7];
		$referrer = '-' === $m[6] ? null : $m[6];
		$ip       = filter_var( $m[1], FILTER_VALIDATE_IP ) ? $m[1] : null;
		$cache    = null;
		if ( preg_match( '~\b(HIT|MISS|BYPASS|EXPIRED|STALE|REVALIDATED|UPDATING)\b~', $m[8], $cm ) ) {
			$cache = $cm[1];
		}
		$status = (int) $m[5];
		if ( strlen( $url ) > 16384 || strlen( $ua ) > 8192 || strlen( $query ?? '' ) > 16384 || strlen( $referrer ?? '' ) > 16384 || strlen( $req[1] ) > 32 || $status < 100 || $status > 599 || ! preg_match( '//u', $ua . $url . $query . $referrer ) ) {
			$skipped++;
			continue;
		}
		$parsed++;
		$rows[] = array(
			'offset'       => $at,
			'timestamp'    => $dt->format( 'c' ),
			'path'         => $url,
			'user_agent'   => $ua,
			'ip'           => $ip,
			'query'        => $query,
			'referrer'     => $referrer,
			'host'         => strtolower( $m[2] ),
			'method'       => $req[1],
			'http_status'  => $status,
			'cache_status' => $cache,
		);
	}
	$complete = gzeof( $fh );
	gzclose( $fh );
	if ( asky_connector_log_version( $path ) !== $v ) {
		return new WP_Error( 'log_changed', 'Archive changed', array( 'status' => 409 ) );
	}
	if ( ! $complete && $pos === $seek ) {
		return new WP_Error( 'log_limit', 'Archive made no progress', array( 'status' => 413 ) );
	}
	return asky_connector_log_reply(
		array(
			'filename'    => $name,
			'version'     => $v,
			'next_offset' => $pos,
			'complete'    => $complete,
			'parsed'      => $parsed,
			'skipped'     => $skipped,
			'ignored'     => $ignored,
			'rows'        => $rows,
		)
	);
}

function asky_connector_log_register_routes() {
	if ( ! asky_connector_module_enabled( 'logs' ) ) {
		return;
	}
	$admin  = function () {
		return current_user_can( 'manage_options' );
	};
	$id_arg = array(
		'id' => array(
			'validate_callback' => 'asky_connector_log_source_id_valid',
		),
	);
	register_rest_route(
		'asky/v1',
		'/logs/manifest',
		array(
			'methods'             => 'GET',
			'callback'            => 'asky_connector_log_manifest',
			'permission_callback' => $admin,
		)
	);
	register_rest_route(
		'asky/v1',
		'/logs/sources/(?P<id>[0-9a-f-]{36})',
		array(
			array(
				'methods'             => 'PUT',
				'callback'            => 'asky_connector_log_enable',
				'permission_callback' => $admin,
				'args'                => $id_arg,
			),
			array(
				'methods'             => 'DELETE',
				'callback'            => 'asky_connector_log_disable',
				'permission_callback' => $admin,
				'args'                => $id_arg,
			),
		)
	);
	register_rest_route(
		'asky/v1',
		'/logs/sources/(?P<id>[0-9a-f-]{36})/page',
		array(
			'methods'             => 'GET',
			'callback'            => 'asky_connector_log_page',
			'permission_callback' => $admin,
			'args'                => $id_arg,
		)
	);
}
add_action( 'rest_api_init', 'asky_connector_log_register_routes' );
