<?php
defined( 'ABSPATH' ) || exit;

/**
 * Serves /llms.txt and /llms-full.txt (FR-1..FR-6).
 *
 * Hooked early on init and matched on the request path, so it needs no rewrite
 * rules to flush. If the web server finds a physical file with the same name
 * it answers before WordPress runs; that case is a conflict the wizard reports
 * (FR-27, FR-31).
 */
class RT_AID_Server {

	const FILES = array(
		'/llms.txt'      => 'short',
		'/llms-full.txt' => 'full',
	);

	public static function init() {
		add_action( 'init', array( __CLASS__, 'maybe_serve' ), 1 );
	}

	public static function maybe_serve() {
		$key = self::requested();
		if ( null === $key ) {
			return;
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			status_header( 405 );
			header( 'Cache-Control: no-store' );
			header( 'Allow: GET, HEAD' );
			exit;
		}

		$row = RT_AID_Cache::get( $key );
		// Before the first complete nightly pass most pages are unfetched and
		// excluded, so an on-demand build would publish a near-empty file.
		if ( ! $row && (int) get_option( 'rt_llms_last_run', 0 ) && ! get_transient( 'rt_llms_build_failed' ) ) {
			// Other plugins and the theme register their post types later on init: build after wp_loaded.
			if ( ! did_action( 'wp_loaded' ) ) {
				add_action( 'wp_loaded', array( __CLASS__, 'maybe_serve' ), 0 );
				return;
			}
			RT_AID_Cache::rebuild();
			$row = RT_AID_Cache::get( $key );
		}
		if ( ! $row ) {
			// Build failed or another process is still building: ask crawlers to retry.
			status_header( 503 );
			header( 'Cache-Control: no-store' );
			header( 'Retry-After: 60' );
			exit;
		}

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // keep page-cache plugins out of the way.
		}

		$etag     = '"' . $row['hash'] . '"';
		$modified = gmdate( 'D, d M Y H:i:s', (int) $row['time'] ) . ' GMT';
		$max_age  = (int) RT_AID_Settings::get()['max_age'];

		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Cache-Control: public, max-age=' . $max_age );
		header( 'ETag: ' . $etag );
		header( 'Last-Modified: ' . $modified );
		header( 'X-Content-Type-Options: nosniff' );

		$inm = isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) ? trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_NONE_MATCH'] ) ) ) : '';
		$ims = isset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) ? strtotime( sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) ) ) : false;
		if ( ( '' !== $inm && $inm === $etag ) || ( '' === $inm && $ims && $ims >= (int) $row['time'] ) ) {
			status_header( 304 );
			exit;
		}

		status_header( 200 );
		header( 'Content-Length: ' . strlen( $row['text'] ) );
		if ( 'HEAD' !== $method ) {
			echo $row['text']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text file, not HTML.
		}
		exit;
	}

	/** @return string|null 'short', 'full' or null when the request is something else. */
	public static function requested() {
		if ( empty( $_SERVER['REQUEST_URI'] ) ) {
			return null;
		}
		$uri = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) );
		if ( 0 === strpos( $uri, '//' ) ) {
			return null; // "//host/llms.txt" is read as a host by parse_url: not our file, and one more CDN cache key.
		}
		$path = wp_parse_url( $uri, PHP_URL_PATH );
		$base = (string) wp_parse_url( home_url(), PHP_URL_PATH );
		if ( ! is_string( $path ) ) {
			return null;
		}
		$base = rtrim( $base, '/' );
		if ( '' !== $base ) {
			if ( 0 !== strpos( $path, $base . '/' ) ) {
				return null; // not under this site's path: do not serve (or count) by length alone.
			}
			$path = substr( $path, strlen( $base ) );
		}
		$path = '/' . ltrim( $path, '/' );
		return self::FILES[ $path ] ?? null;
	}
}
