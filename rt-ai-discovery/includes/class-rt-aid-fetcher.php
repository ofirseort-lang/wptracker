<?php
defined( 'ABSPATH' ) || exit;

/**
 * Reads the meta description, robots and canonical tags from the page as it is
 * actually rendered (FR-10), so no SEO plugin's stored fields are needed.
 * Results are stored per post and refreshed only when the post changed.
 *
 * Safety rules for the requests it makes:
 *  - Only this site's own host, on the default ports; redirects that leave the
 *    host are rejected.
 *  - TLS is always verified. If the server's own name resolves to the wrong
 *    place, the admin sets "Connect to IP" (Settings) instead of turning
 *    verification off; the name and certificate checks stay intact.
 *  - The answer must look like this WordPress site. A login page or a default
 *    web-server page that answers with HTTP 200 is an error, not a read.
 *  - At most 1 MB of the response is kept.
 */
class RT_AID_Fetcher {

	const META      = '_rt_llms_meta';
	const UA        = 'RT-LLMS-Fetcher/1';
	const MAX_BYTES = 1048576;

	/** Bump when what is stored per page changes meaning, so older results count as unread. */
	const SCHEMA = 5;

	public static function init() {
		// The fallback request is /?page_id=ID, which WordPress would redirect to
		// the pretty permalink. Not for our own fetcher.
		add_filter( 'redirect_canonical', array( __CLASS__, 'no_redirect_for_fetcher' ) );
		add_action( 'http_api_curl', array( __CLASS__, 'pin_ip' ), 10, 3 );
	}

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

		$url = get_permalink( $post );
		$r   = self::request( $url );

		// Some servers route the site's own requests to a web-server block
		// without the WordPress rewrite rules: "/" works but "/pretty/" is a 404.
		// Ask for the same post through index.php with query arguments instead.
		// Pages need page_id: with ?p=ID WordPress does not set is_page(), and
		// rules such as "noindex these page IDs" would not fire.
		if ( 404 === $r['code'] && self::is_own_host( $url ) ) {
			$alt_args = 'page' === $post->post_type ? array( 'page_id' => $post->ID ) : array( 'post_type' => $post->post_type, 'p' => $post->ID );
			$r2       = self::request( add_query_arg( $alt_args, home_url( '/' ) ) );
			if ( $r2['ok'] ) {
				$r          = $r2;
				$out['via'] = 'fallback';
			} elseif ( false === $r2['wp'] ) {
				$r['error'] = $r2['error']; // more telling than "HTTP 404".
			}
		}

		$out['code']  = $r['code'];
		$out['error'] = $r['error'];
		if ( $r['ok'] ) {
			$html = $r['body'];
			$end  = stripos( $html, '</head>' ); // only the head is needed.
			if ( false !== $end ) {
				$html = substr( $html, 0, $end );
			}
			$out['desc']      = self::meta_content( $html, 'name', 'description' );
			$out['robots']    = self::meta_content_all( $html, 'name', 'robots' );
			$out['canonical'] = self::link_href( $html, 'canonical' );
			if ( ! empty( $r['headers']['x-robots-tag'] ) ) {
				$out['robots'] .= ( '' !== $out['robots'] ? ' | ' : '' ) . $r['headers']['x-robots-tag'];
			}
			$out['ok'] = true;
		}

		update_post_meta( $post->ID, self::META, $out );
		return $out;
	}

	/**
	 * One request to the site's own host. Always returns the raw facts (code,
	 * body, headers); `ok` is true only for HTTP 200 that looks like this site.
	 *
	 * @return array{ok:bool,code:int,body:string,headers:array,final_host:string,wp:?bool,error:string}
	 */
	private static function request( $url, $redirects = 3, $verify = true ) {
		$out = array(
			'ok'         => false,
			'code'       => 0,
			'body'       => '',
			'headers'    => array(),
			'final_host' => '',
			'wp'         => null,
			'error'      => '',
		);
		if ( ! self::is_own_host( $url ) ) {
			$out['error'] = "not this site's own address";
			return $out;
		}

		$res = wp_remote_get(
			$url,
			array(
				'timeout'             => 10,
				'redirection'         => $redirects,
				'user-agent'          => self::UA,
				'sslverify'           => $verify && (bool) apply_filters( 'rt_aid_fetch_sslverify', true ),
				'limit_response_size' => self::MAX_BYTES,
			)
		);
		if ( is_wp_error( $res ) ) {
			$out['error'] = mb_substr( $res->get_error_code() . ': ' . $res->get_error_message(), 0, 200 );
			return $out;
		}

		$out['code'] = (int) wp_remote_retrieve_response_code( $res );
		$out['body'] = (string) wp_remote_retrieve_body( $res );
		foreach ( array( 'server', 'content-type', 'content-encoding', 'content-length', 'cache-control', 'x-robots-tag', 'x-cache', 'x-powered-by', 'link' ) as $h ) {
			$v = wp_remote_retrieve_header( $res, $h );
			if ( ! empty( $v ) ) {
				$out['headers'][ $h ] = mb_substr( is_array( $v ) ? implode( ' | ', $v ) : (string) $v, 0, 200 );
			}
		}
		$obj = ( isset( $res['http_response'] ) && is_object( $res['http_response'] ) && method_exists( $res['http_response'], 'get_response_object' ) ) ? $res['http_response']->get_response_object() : null;
		if ( $obj && ! empty( $obj->url ) ) {
			$out['final_host'] = (string) wp_parse_url( $obj->url, PHP_URL_HOST );
		}
		$out['wp'] = self::looks_like_wordpress( $out['body'] );

		if ( '' !== $out['final_host'] && ! self::same_host( $out['final_host'] ) ) {
			$out['error'] = 'redirected to another host: ' . mb_substr( $out['final_host'], 0, 60 );
		} elseif ( 200 !== $out['code'] ) {
			$server       = isset( $out['headers']['server'] ) ? mb_substr( $out['headers']['server'], 0, 40 ) : '';
			$out['error'] = 'HTTP ' . $out['code'] . ( '' !== $server ? ' (' . $server . ')' : '' );
		} elseif ( ! $out['wp'] ) {
			$out['error'] = 'not-wordpress: the answer is not this WordPress site (the server sends its own address to another site; set "Connect to IP" in Settings)';
		} else {
			$out['ok'] = true;
		}
		return $out;
	}

	/**
	 * Admin tool: fetch one of the site's own URLs exactly as the page reader
	 * does (redirects are not followed) and report what came back, so a wrong
	 * or empty read can be seen, not guessed.
	 */
	public static function diagnose( $url, $skip_cert_check = false ) {
		$url = esc_url_raw( (string) $url );
		if ( '' === $url || ! self::is_own_host( $url ) ) {
			return array( 'url' => $url, 'pinned' => (string) RT_AID_Settings::get()['fetch_ip'], 'error' => "Only this site's own URLs (default ports) can be tested." );
		}
		$r = self::request( $url, 0, ! $skip_cert_check ); // unverified mode is for this test screen only; page reads always verify.
		$pinned = (string) RT_AID_Settings::get()['fetch_ip'];
		if ( 0 === $r['code'] ) {
			return array( 'url' => $url, 'pinned' => $pinned, 'error' => $r['error'] );
		}
		$end  = stripos( $r['body'], '</head>' );
		$head = false === $end ? $r['body'] : substr( $r['body'], 0, $end );
		return array(
			'url'        => $url,
			'pinned'     => $pinned,
			'unverified' => (bool) $skip_cert_check,
			'error'      => $r['error'],
			'code'       => $r['code'],
			'wp'         => (bool) $r['wp'],
			'headers'    => $r['headers'],
			'body_bytes' => strlen( $r['body'] ),
			'head_end'   => false === $end ? -1 : $end,
			'meta_tags'  => (int) preg_match_all( '/<meta\b/i', $head ),
			'robots'     => self::meta_content_all( $head, 'name', 'robots' ),
			'canonical'  => self::link_href( $head, 'canonical' ),
			'desc'       => self::meta_content( $head, 'name', 'description' ),
			'start'      => mb_substr( trim( preg_replace( '/\s+/', ' ', $r['body'] ) ), 0, 600 ),
		);
	}

	public static function no_redirect_for_fetcher( $redirect ) {
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared only.
		return 0 === strpos( $ua, 'RT-LLMS-Fetcher/' ) ? false : $redirect;
	}

	/**
	 * "Connect to IP" (Settings): send the fetcher's requests to this address
	 * while keeping the real host name, so the web server picks the right site
	 * and the certificate is still checked against the real name.
	 */
	public static function pin_ip( $handle, $r, $url ) {
		if ( empty( $r['user-agent'] ) || 0 !== strpos( (string) $r['user-agent'], 'RT-LLMS-Fetcher/' ) || ! self::is_own_host( $url ) ) {
			return;
		}
		$ip = (string) RT_AID_Settings::get()['fetch_ip'];
		if ( '' === $ip || ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return;
		}
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$addr = false !== strpos( $ip, ':' ) ? '[' . $ip . ']' : $ip;
		curl_setopt( $handle, CURLOPT_RESOLVE, array( $host . ':443:' . $addr, $host . ':80:' . $addr ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
	}

	private static function same_host( $host ) {
		$home = wp_parse_url( home_url(), PHP_URL_HOST );
		return is_string( $home ) && strtolower( (string) $host ) === strtolower( $home );
	}

	/** This site's host, http or https, default ports only. */
	private static function is_own_host( $url ) {
		$p = wp_parse_url( $url );
		if ( empty( $p['host'] ) || empty( $p['scheme'] ) || ! in_array( strtolower( $p['scheme'] ), array( 'http', 'https' ), true ) ) {
			return false;
		}
		if ( ! empty( $p['port'] ) && ! in_array( (int) $p['port'], array( 80, 443 ), true ) ) {
			return false;
		}
		return self::same_host( $p['host'] );
	}

	/** A WordPress front end always references wp-content, wp-includes or the REST root. */
	private static function looks_like_wordpress( $body ) {
		return false !== stripos( $body, 'wp-content' ) || false !== stripos( $body, 'wp-includes' ) || false !== stripos( $body, 'wp-json' ) || false !== stripos( $body, 'api.w.org' );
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
