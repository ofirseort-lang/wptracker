<?php
defined( 'ABSPATH' ) || exit;

/**
 * Plugin settings. Nothing site-specific is hard-coded: the defaults are
 * discovered from the site, and the wizard (not built yet) lets the installer
 * change them.
 */
class RT_AID_Settings {

	const OPTION = 'rt_llms_settings';

	public static function defaults() {
		return array(
			'post_types'  => self::discover_post_types(),
			'run_hour'    => 23,
			'max_age'     => 3600,
			'len_program' => 170,
			'len_short'   => 120,
			'len_full'    => 300,
			'short_cap'   => 30,
			'title'       => get_bloginfo( 'name' ),
			'summary'     => get_bloginfo( 'description' ),
			'facts'       => array(),
			'fetch_ip'    => '',
			'read_mode'   => 'db',
		);
	}

	public static function get() {
		$saved = get_option( self::OPTION, array() );
		$out   = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
		// Template/utility types are never published, even if an older save included them.
		$out['post_types'] = array_values( array_diff( (array) $out['post_types'], self::excluded_post_types() ) );
		return $out;
	}

	/** Post types that are public but are page-builder templates or other plumbing, not content. */
	public static function excluded_post_types() {
		return (array) apply_filters(
			'rt_aid_excluded_post_types',
			array( 'attachment', 'elementor_library', 'e-floating-buttons', 'elementor_font', 'elementor_icons', 'elementor_snippet', 'rank_math_schema', 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_global_styles' )
		);
	}

	/** Validate and store the settings form (FR-22). Unknown keys are ignored. */
	public static function save( array $in ) {
		$old = self::get();
		$new = $old;

		foreach ( array( 'title', 'summary' ) as $k ) {
			if ( isset( $in[ $k ] ) ) {
				$new[ $k ] = sanitize_textarea_field( (string) $in[ $k ] );
			}
		}

		$allowed           = self::discover_post_types();
		$new['post_types'] = isset( $in['post_types'] ) && is_array( $in['post_types'] )
			? array_values( array_intersect( array_map( 'sanitize_key', $in['post_types'] ), $allowed ) )
			: array();

		$new['run_hour']    = self::int_in( $in, 'run_hour', 0, 23, $old['run_hour'] );
		$new['max_age']     = self::int_in( $in, 'max_age', 60, 86400, $old['max_age'] );
		$new['len_short']   = self::int_in( $in, 'len_short', 40, 1000, $old['len_short'] );
		$new['len_full']    = self::int_in( $in, 'len_full', 40, 1000, $old['len_full'] );
		$new['short_cap']   = self::int_in( $in, 'short_cap', 5, 500, $old['short_cap'] );

		if ( isset( $in['read_mode'] ) && in_array( $in['read_mode'], array( 'db', 'db_http', 'http' ), true ) ) {
			$new['read_mode'] = $in['read_mode'];
		}

		if ( isset( $in['fetch_ip'] ) ) {
			$ip = trim( sanitize_text_field( (string) $in['fetch_ip'] ) );
			// Private and loopback ranges are legitimate (a server reaching itself); link-local (cloud metadata
			// 169.254.x.x, fe80::) and unspecified addresses are not.
			if ( '' === $ip || self::is_usable_ip( $ip ) ) {
				$new['fetch_ip'] = $ip;
			}
		}

		$facts = array();
		if ( isset( $in['facts'] ) && is_array( $in['facts'] ) ) {
			foreach ( array_slice( $in['facts'], 0, 40 ) as $row ) {
				$label = isset( $row['label'] ) ? sanitize_text_field( (string) $row['label'] ) : '';
				$value = isset( $row['value'] ) ? sanitize_text_field( (string) $row['value'] ) : '';
				if ( '' !== $label && '' !== $value ) {
					$facts[] = array( 'label' => $label, 'value' => $value );
				}
			}
		}
		$new['facts'] = $facts;

		update_option( self::OPTION, $new, true );
		return $new;
	}

	/**
	 * An address the page reader may be pinned to. Private and loopback addresses are
	 * fine (a server reaching itself). Refused: unspecified (0.x.x.x, ::), link-local
	 * (169.254.0.0/16 including cloud metadata, fe80::/10) and the IPv4-mapped forms of those.
	 */
	public static function is_usable_ip( $ip ) {
		$ip = (string) $ip;
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		$bin = @inet_pton( $ip );
		if ( false === $bin ) {
			return false;
		}
		if ( 16 === strlen( $bin ) && "\0\0\0\0\0\0\0\0\0\0\xff\xff" === substr( $bin, 0, 12 ) ) {
			$bin = substr( $bin, 12 ); // IPv4-mapped IPv6: judge the IPv4 address inside.
		}
		if ( 16 === strlen( $bin ) ) {
			if ( "\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\x01" === $bin ) {
				return true; // ::1
			}
			if ( "\0\0\0\0\0\0\0\0\0\0\0\0" === substr( $bin, 0, 12 ) ) {
				return false; // :: and IPv4-compatible ::a.b.c.d
			}
			if ( "\0\x64\xff\x9b\0\0\0\0\0\0\0\0" === substr( $bin, 0, 12 ) ) {
				$bin = substr( $bin, 12 ); // NAT64: judge the IPv4 address inside.
			} elseif ( "\0\x64\xff\x9b\0\x01" === substr( $bin, 0, 6 ) ) {
				return false; // 64:ff9b:1::/48, local-use NAT64.
			} elseif ( "\0\0\0\0\0\0\0\0\xff\xff\0\0" === substr( $bin, 0, 12 ) ) {
				return self::is_usable_ip( inet_ntop( substr( $bin, 12 ) ) ); // SIIT ::ffff:0:a.b.c.d.
			} elseif ( "\x20\x02" === substr( $bin, 0, 2 ) ) {
				return self::is_usable_ip( inet_ntop( substr( $bin, 2, 4 ) ) ); // 6to4: the IPv4 address is in bytes 2-5.
			} elseif ( "\x20\x01\0\0" === substr( $bin, 0, 4 ) ) {
				return self::is_usable_ip( inet_ntop( ~substr( $bin, 12, 4 ) ) ); // Teredo: client IPv4 is the last 4 bytes, inverted.
			} else {
				$w = ( ord( $bin[0] ) << 8 ) | ord( $bin[1] );
				if ( ( $w & 0xffc0 ) === 0xfe80 || ( $w & 0xffc0 ) === 0xfec0 ) {
					return false; // link-local fe80::/10 and the old site-local fec0::/10.
				}
				return "\xfd\x00\x0e\xc2" !== substr( $bin, 0, 4 ); // fd00:ec2::/32, AWS IPv6 metadata.
			}
		}
		$a = ord( $bin[0] );
		$b = ord( $bin[1] );
		$c = ord( $bin[2] );
		$d = ord( $bin[3] );
		if ( 0 === $a || ( 169 === $a && 254 === $b ) || ( 192 === $a && 0 === $b && 0 === $c ) ) {
			return false; // 0.0.0.0/8, link-local (cloud metadata), 192.0.0.0/24 (Oracle metadata).
		}
		return ! ( 100 === $a && 100 === $b && 100 === $c && 200 === $d ); // Alibaba metadata.
	}

	private static function int_in( array $in, $key, $min, $max, $fallback ) {
		if ( ! isset( $in[ $key ] ) || ! is_numeric( $in[ $key ] ) ) {
			return (int) $fallback;
		}
		return max( $min, min( $max, (int) $in[ $key ] ) );
	}

	/** All public, viewable post types except attachments (FR-7). */
	public static function discover_post_types() {
		$types = get_post_types( array( 'public' => true, 'publicly_queryable' => true ), 'names' );
		foreach ( self::excluded_post_types() as $skip ) {
			unset( $types[ $skip ] );
		}
		// Pages are public but not "publicly_queryable" on some setups.
		if ( post_type_exists( 'page' ) ) {
			$types['page'] = 'page';
		}
		return array_values( $types );
	}
}
