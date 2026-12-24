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
	const SCHEMA = 8;

	public static function init() {
		// The fallback request is /?page_id=ID, which WordPress would redirect to
		// the pretty permalink. Not for our own fetcher.
		add_filter( 'redirect_canonical', array( __CLASS__, 'no_redirect_for_fetcher' ) );
		add_action( 'http_api_curl', array( __CLASS__, 'pin_ip' ), 10, 3 );
	}

	/**
	 * A stored read counts only if it was made by this schema AND in the read mode
	 * that is selected now, so switching the mode re-reads every page.
	 *
	 * @param mixed $meta Stored read.
	 */
	public static function is_current( $meta ) {
		return is_array( $meta ) && isset( $meta['v'] ) && (string) $meta['v'] === self::SCHEMA . '-' . RT_AID_Settings::get()['read_mode'];
	}

	/** @return array{desc:string,robots:string,canonical:string,ok:bool,modified:string} */
	public static function get( $post ) {
		$post   = get_post( $post );
		$stored = get_post_meta( $post->ID, self::META, true );
		if ( is_array( $stored ) && isset( $stored['modified'] ) && $stored['modified'] === $post->post_modified_gmt && self::is_current( $stored ) ) {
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
			'v'         => self::SCHEMA . '-' . RT_AID_Settings::get()['read_mode'],
			'via'       => 'pretty',
			'code'      => 0,
			'error'     => '',
			'modified'  => $post->post_modified_gmt,
		);

		$mode = RT_AID_Settings::get()['read_mode'];
		if ( 'db' === $mode ) {
			return self::refresh_db( $post, $out );
		}
		if ( 'db_http' === $mode ) {
			return self::refresh_db_http( $post, $out );
		}

		$out = self::read_rendered( $post, $out );
		update_post_meta( $post->ID, self::META, $out );
		return $out;
	}

	/**
	 * Both checks, strictest wins. The database check runs first (cheap, and it
	 * catches rules that only exist in code). A page that passes it is then
	 * confirmed on its rendered page: whatever the visitor's <head> says about
	 * robots and canonical decides, together with the database result.
	 * If the rendered page cannot be read, the page stays unread (fail closed).
	 */
	private static function refresh_db_http( $post, array $out ) {
		$db = self::refresh_db( $post, $out, false );
		if ( empty( $db['ok'] ) || 0 === strpos( (string) $db['robots'], 'noindex' ) ) {
			update_post_meta( $post->ID, self::META, $db );
			return $db;
		}

		$out['via'] = 'db+http';
		$web        = self::read_rendered( $post, $out );
		if ( empty( $web['ok'] ) ) {
			$web['error'] = 'rendered check failed: ' . $web['error'];
			update_post_meta( $post->ID, self::META, $web );
			return $web;
		}
		$web['via'] = 'db+http';
		if ( '' === $web['desc'] ) {
			$web['desc'] = $db['desc'];
		}
		if ( '' === $web['canonical'] ) {
			$web['canonical'] = $db['canonical'];
		}
		update_post_meta( $post->ID, self::META, $web );
		return $web;
	}

	/** One read of the rendered page (own host). Does not save. */
	private static function read_rendered( $post, array $out ) {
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

		return $out;
	}

	/**
	 * Database mode: no HTTP. Decides from WordPress itself, in this process.
	 *  1. WordPress's own `wp_robots` filter, evaluated as if this page were
	 *     being viewed (core settings, mu-plugins and any plugin using it).
	 *  2. Optionally, SEO plugin post meta (Rank Math, Yoast). These can only
	 *     ADD exclusions (noindex, canonical elsewhere); filter
	 *     `rt_aid_use_seo_plugin_meta` turns them off.
	 * If step 1 cannot be evaluated the page stays unread (fail closed).
	 */
	private static function refresh_db( $post, array $out, $save = true ) {
		$out['via'] = 'db';

		$robots = self::wp_robots_for( $post );
		if ( null === $robots ) {
			$out['error'] = 'could not evaluate the robots rules for this page';
			if ( $save ) {
				update_post_meta( $post->ID, self::META, $out );
			}
			return $out;
		}

		$noindex   = array();
		$canonical = '';
		$desc      = '';
		if ( ! empty( $robots['noindex'] ) || ! empty( $robots['none'] ) || ( array_key_exists( 'index', $robots ) && empty( $robots['index'] ) ) ) {
			$noindex[] = 'wp_robots';
		}
		if ( apply_filters( 'rt_aid_use_seo_plugin_meta', true ) ) {
			$m = self::seo_meta( $post );
			if ( $m['noindex'] ) {
				$noindex[] = $m['noindex'];
			}
			$canonical = $m['canonical'];
			$desc      = $m['desc'];
		}

		$out['robots']    = $noindex ? 'noindex [' . implode( ', ', $noindex ) . ']' : 'index';
		$out['canonical'] = $canonical;
		$out['desc']      = $desc;
		$out['ok']        = true;
		if ( $save ) {
			update_post_meta( $post->ID, self::META, $out );
		}
		return $out;
	}

	/**
	 * Run WordPress's `wp_robots` filter for one page inside a simulated front-end
	 * query, so conditional tags such as is_page( $ids ) behave as on a real view.
	 *
	 * @return array|null The robots directives, or null if they could not be evaluated.
	 */
	private static function wp_robots_for( $post ) {
		$keep = array();
		foreach ( array( 'wp_query', 'wp_the_query', 'post' ) as $g ) {
			$keep[ $g ] = isset( $GLOBALS[ $g ] ) ? $GLOBALS[ $g ] : null;
		}
		$robots = null;
		try {
			$args = 'page' === $post->post_type ? array( 'page_id' => $post->ID ) : array( 'p' => $post->ID, 'post_type' => $post->post_type );
			$q    = new WP_Query( $args );
			if ( $q->have_posts() ) {
				$GLOBALS['wp_query']     = $q;
				$GLOBALS['wp_the_query'] = $q;
				$GLOBALS['post']         = $post;
				$result                  = apply_filters( 'wp_robots', array() );
				$robots                  = is_array( $result ) ? $result : null;
			}
		} catch ( \Throwable $e ) {
			$robots = null;
		}
		foreach ( $keep as $g => $v ) {
			$GLOBALS[ $g ] = $v;
		}
		return $robots;
	}

	/** @return array{noindex:string,canonical:string,desc:string} from SEO plugin post meta, if any. */
	private static function seo_meta( $post ) {
		$id  = $post->ID;
		$out = array( 'noindex' => '', 'canonical' => '', 'desc' => '' );

		// Rank Math: per-post robots array wins; otherwise the post type default.
		$rm = get_post_meta( $id, 'rank_math_robots', true );
		if ( is_array( $rm ) && $rm ) {
			if ( in_array( 'noindex', $rm, true ) ) {
				$out['noindex'] = 'rank-math post';
			}
		} else {
			$titles = get_option( 'rank_math_titles', array() );
			$t      = 'pt_' . $post->post_type;
			if ( is_array( $titles ) && isset( $titles[ $t . '_custom_robots' ] ) && 'on' === $titles[ $t . '_custom_robots' ]
				&& isset( $titles[ $t . '_robots' ] ) && is_array( $titles[ $t . '_robots' ] ) && in_array( 'noindex', $titles[ $t . '_robots' ], true ) ) {
				$out['noindex'] = 'rank-math type default';
			}
		}
		// Yoast: '1' = noindex, '2' = index, '0' = type default (not read).
		if ( '' === $out['noindex'] && '1' === (string) get_post_meta( $id, '_yoast_wpseo_meta-robots-noindex', true ) ) {
			$out['noindex'] = 'yoast post';
		}

		foreach ( array( 'rank_math_canonical_url', '_yoast_wpseo_canonical' ) as $k ) {
			$c = trim( (string) get_post_meta( $id, $k, true ) );
			if ( '' !== $c ) {
				$out['canonical'] = $c;
				break;
			}
		}
		// Descriptions that still contain template variables are not usable as they are.
		foreach ( array( 'rank_math_description', '_yoast_wpseo_metadesc' ) as $k ) {
			$d = trim( (string) get_post_meta( $id, $k, true ) );
			if ( '' !== $d && false === strpos( $d, '%' ) ) {
				$out['desc'] = $d;
				break;
			}
		}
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

		// Redirects are followed here, one hop at a time, so every target is checked
		// against the own-host rule BEFORE it is requested (the HTTP API would follow
		// an off-host redirect first and only tell us afterwards).
		$args    = array(
			'timeout'             => 10,
			'redirection'         => 0,
			'user-agent'          => self::UA,
			'sslverify'           => $verify && (bool) apply_filters( 'rt_aid_fetch_sslverify', true ),
			'limit_response_size' => self::MAX_BYTES,
		);
		$current = $url;
		$hops    = 0;
		while ( true ) {
			$res = wp_remote_get( $current, $args );
			if ( is_wp_error( $res ) ) {
				$out['error'] = mb_substr( $res->get_error_code() . ': ' . $res->get_error_message(), 0, 200 );
				return $out;
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
			$loc  = wp_remote_retrieve_header( $res, 'location' );
			$loc  = is_array( $loc ) ? reset( $loc ) : $loc;
			if ( $code >= 300 && $code < 400 && is_string( $loc ) && '' !== $loc && $hops < (int) $redirects ) {
				$next = WP_Http::make_absolute_url( $loc, $current );
				if ( ! self::is_own_host( $next ) ) {
					$out['code']       = $code;
					$out['final_host'] = (string) wp_parse_url( $next, PHP_URL_HOST );
					$out['error']      = 'redirected to another host: ' . mb_substr( $out['final_host'], 0, 60 );
					return $out;
				}
				$current = $next;
				++$hops;
				continue;
			}
			break;
		}

		$out['code'] = (int) wp_remote_retrieve_response_code( $res );
		$out['body'] = (string) wp_remote_retrieve_body( $res );
		foreach ( array( 'server', 'content-type', 'content-encoding', 'content-length', 'cache-control', 'x-robots-tag', 'x-cache', 'x-powered-by', 'link' ) as $h ) {
			$v = wp_remote_retrieve_header( $res, $h );
			if ( ! empty( $v ) ) {
				$out['headers'][ $h ] = mb_substr( is_array( $v ) ? implode( ' | ', $v ) : (string) $v, 0, 200 );
			}
		}
		$out['final_host'] = (string) wp_parse_url( $current, PHP_URL_HOST );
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
