<?php
defined( 'ABSPATH' ) || exit;

/**
 * Reads the meta description, robots and canonical tags from the page as it is
 * actually rendered (FR-10), so no SEO plugin's stored fields are needed.
 * Results are stored per post and refreshed only when the post changed.
 */
class RT_AID_Fetcher {

	const META = '_rt_llms_meta';

	/** Bump when what is stored per page changes meaning, so older results count as unread. */
	const SCHEMA = 4;

	/** @return array{desc:string,robots:string,canonical:string,ok:bool,modified:string} */
	public static function get( $post ) {
		$post   = get_post( $post );
		$stored = get_post_meta( $post->ID, self::META, true );
		if ( is_array( $stored ) && isset( $stored['modified'] ) && $stored['modified'] === $post->post_modified_gmt && ( isset( $stored['v'] ) ? (int) $stored['v'] : 0 ) === self::SCHEMA ) {
			return $stored;
		}
		return self::refresh( $post );
	}

	public static function refresh( $post ) {
		$post = get_post( $post );
		$out  = array(
			'desc'      => '',
			'robots'    => '',
			'canonical' => '',
			'ok'        => false,
			'tried'     => time(),
			'v'         => self::SCHEMA,
			'via'       => 'pretty',
			'code'      => 0,
			'error'     => '',
			'modified'  => $post->post_modified_gmt,
		);

		$url  = get_permalink( $post );
		$args = array(
			'timeout'    => 10,
			'user-agent' => 'RT-LLMS-Fetcher/' . RT_AID_VERSION,
			'sslverify'  => apply_filters( 'https_local_ssl_verify', true ),
		);
		$response = wp_remote_get( $url, $args );
		// A server often presents a self-signed default certificate to itself
		// while visitors get the real one. Retry once without verification, for
		// the site's own host only; the page is public and only its meta tags
		// are read.
		if ( is_wp_error( $response ) && $args['sslverify'] && false !== stripos( $response->get_error_message(), 'SSL' ) && self::is_own_host( $url ) ) {
			$args['sslverify'] = false;
			$response          = wp_remote_get( $url, $args );
		}
		// Some servers send the site's own requests to a vhost without the
		// WordPress rewrite rules: "/" works but "/pretty-permalink/" is a 404.
		// Ask for the same post through index.php with query arguments instead.
		if ( ! is_wp_error( $response ) && 404 === (int) wp_remote_retrieve_response_code( $response ) && self::is_own_host( $url ) ) {
			// Pages need page_id: with ?p=ID WordPress does not set is_page(), and
			// rules such as "noindex these page IDs" would not fire.
			$alt_args = 'page' === $post->post_type ? array( 'page_id' => $post->ID ) : array( 'post_type' => $post->post_type, 'p' => $post->ID );
			$alt      = add_query_arg( $alt_args, home_url( '/' ) );
			$retry = wp_remote_get( $alt, $args );
			if ( ! is_wp_error( $retry ) && 200 === (int) wp_remote_retrieve_response_code( $retry ) ) {
				$response   = $retry;
				$out['via'] = 'fallback';
			}
		}
		if ( ! is_wp_error( $response ) ) {
			$out['code'] = (int) wp_remote_retrieve_response_code( $response );
		}
		if ( is_wp_error( $response ) ) {
			$out['error'] = mb_substr( $response->get_error_code() . ': ' . $response->get_error_message(), 0, 200 );
		} elseif ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			$server       = (string) wp_remote_retrieve_header( $response, 'server' );
			$out['error'] = 'HTTP ' . (int) wp_remote_retrieve_response_code( $response ) . ( '' !== $server ? ' (' . mb_substr( $server, 0, 40 ) . ')' : '' );
		}
		if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
			$html = wp_remote_retrieve_body( $response );
			// Only the head is needed.
			$end = stripos( $html, '</head>' );
			if ( false !== $end ) {
				$html = substr( $html, 0, $end );
			}
			$out['desc']      = self::meta_content( $html, 'name', 'description' );
			$out['robots']    = self::meta_content_all( $html, 'name', 'robots' );
			$xrt              = wp_remote_retrieve_header( $response, 'x-robots-tag' );
			if ( ! empty( $xrt ) ) {
				$out['robots'] .= ( '' !== $out['robots'] ? ' | ' : '' ) . ( is_array( $xrt ) ? implode( ' | ', $xrt ) : $xrt );
			}
			$out['canonical'] = self::link_href( $html, 'canonical' );
			$out['ok']        = true;
		}

		update_post_meta( $post->ID, self::META, $out );
		return $out;
	}

	/**
	 * Admin tool: fetch one of the site's own URLs exactly as the page reader does
	 * and report what came back, so a wrong or empty read can be seen, not guessed.
	 */
	public static function diagnose( $url ) {
		$url = esc_url_raw( (string) $url );
		if ( '' === $url || ! self::is_own_host( $url ) ) {
			return array( 'url' => $url, 'error' => "Only this site's own URLs can be tested." );
		}
		$args = array(
			'timeout'    => 15,
			'user-agent' => 'RT-LLMS-Fetcher/' . RT_AID_VERSION,
			'sslverify'  => apply_filters( 'https_local_ssl_verify', true ),
		);
		$r = wp_remote_get( $url, $args );
		if ( is_wp_error( $r ) && $args['sslverify'] && false !== stripos( $r->get_error_message(), 'SSL' ) ) {
			$args['sslverify'] = false;
			$r                 = wp_remote_get( $url, $args );
		}
		if ( is_wp_error( $r ) ) {
			return array( 'url' => $url, 'error' => $r->get_error_code() . ': ' . $r->get_error_message() );
		}
		$body = (string) wp_remote_retrieve_body( $r );
		$end  = stripos( $body, '</head>' );
		$head = false === $end ? $body : substr( $body, 0, $end );
		$hdrs = array();
		foreach ( array( 'server', 'content-type', 'content-encoding', 'content-length', 'cache-control', 'x-robots-tag', 'x-cache', 'x-powered-by', 'link' ) as $h ) {
			$v = wp_remote_retrieve_header( $r, $h );
			if ( ! empty( $v ) ) {
				$hdrs[ $h ] = mb_substr( is_array( $v ) ? implode( ' | ', $v ) : (string) $v, 0, 200 );
			}
		}
		return array(
			'url'        => $url,
			'code'       => (int) wp_remote_retrieve_response_code( $r ),
			'headers'    => $hdrs,
			'body_bytes' => strlen( $body ),
			'head_end'   => false === $end ? -1 : $end,
			'meta_tags'  => (int) preg_match_all( '/<meta\b/i', $head ),
			'robots'     => self::meta_content_all( $head, 'name', 'robots' ),
			'canonical'  => self::link_href( $head, 'canonical' ),
			'desc'       => self::meta_content( $head, 'name', 'description' ),
			'start'      => mb_substr( trim( preg_replace( '/\s+/', ' ', $body ) ), 0, 600 ),
		);
	}

	public static function init() {
		// The fallback request above is /?p=ID, which WordPress would redirect
		// to the pretty permalink (a 404 on such servers). Not for our own fetcher.
		add_filter( 'redirect_canonical', array( __CLASS__, 'no_redirect_for_fetcher' ) );
	}

	public static function no_redirect_for_fetcher( $redirect ) {
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared only.
		return 0 === strpos( $ua, 'RT-LLMS-Fetcher/' ) ? false : $redirect;
	}

	private static function is_own_host( $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		$home = wp_parse_url( home_url(), PHP_URL_HOST );
		return is_string( $host ) && is_string( $home ) && strtolower( $host ) === strtolower( $home );
	}

	/** Every matching meta tag, joined: a page can carry two robots tags and either may say noindex. */
	private static function meta_content_all( $html, $attr, $value ) {
		if ( ! preg_match_all( '/<meta\b[^>]*>/i', $html, $tags ) ) {
			return '';
		}
		$found = array();
		foreach ( $tags[0] as $tag ) {
			if ( preg_match( '/\b' . $attr . '\s*=\s*["\']' . preg_quote( $value, '/' ) . '["\']/i', $tag )
				&& preg_match( '/\bcontent\s*=\s*(["\'])(.*?)\1/is', $tag, $m ) ) {
				$found[] = trim( html_entity_decode( $m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			}
		}
		return implode( ' | ', $found );
	}

	private static function meta_content( $html, $attr, $value ) {
		if ( ! preg_match_all( '/<meta\b[^>]*>/i', $html, $tags ) ) {
			return '';
		}
		foreach ( $tags[0] as $tag ) {
			if ( preg_match( '/\b' . $attr . '\s*=\s*["\']' . preg_quote( $value, '/' ) . '["\']/i', $tag )
				&& preg_match( '/\bcontent\s*=\s*(["\'])(.*?)\1/is', $tag, $m ) ) {
				return trim( html_entity_decode( $m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			}
		}
		return '';
	}

	private static function link_href( $html, $rel ) {
		if ( ! preg_match_all( '/<link\b[^>]*>/i', $html, $tags ) ) {
			return '';
		}
		foreach ( $tags[0] as $tag ) {
			if ( preg_match( '/\brel\s*=\s*["\']' . preg_quote( $rel, '/' ) . '["\']/i', $tag )
				&& preg_match( '/\bhref\s*=\s*(["\'])(.*?)\1/is', $tag, $m ) ) {
				return trim( html_entity_decode( $m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			}
		}
		return '';
	}
}
