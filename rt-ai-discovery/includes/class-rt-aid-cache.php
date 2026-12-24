<?php
defined( 'ABSPATH' ) || exit;

/**
 * Stores each generated file (FR-23). Options, not transients: the files are
 * large and must survive object-cache flushes. autoload is off.
 */
class RT_AID_Cache {

	const KEYS = array( 'short', 'full' );

	public static function get( $key ) {
		$row = get_option( 'rt_llms_cache_' . $key, null );
		return ( is_array( $row ) && isset( $row['text'], $row['hash'], $row['time'] ) ) ? $row : null;
	}

	public static function put( $key, $text ) {
		$row = array(
			'text' => $text,
			'hash' => md5( $text ),
			'time' => time(),
		);
		if ( ! update_option( 'rt_llms_cache_' . $key, $row, false ) ) {
			// Too big for the database packet, out of memory, ...: stop anonymous requests from retrying the build for 5 minutes.
			set_transient( 'rt_llms_build_failed', 1, 5 * MINUTE_IN_SECONDS );
		}
		return $row;
	}

	/**
	 * Rebuild both files from current data. Returns false when another
	 * process holds the lock (FR-25); callers keep serving the previous copy.
	 */
	public static function rebuild() {
		if ( ! self::lock() ) {
			return false;
		}
		try {
			$builder = new RT_AID_Builder( RT_AID_Settings::get() );
			$texts   = array();
			foreach ( self::KEYS as $key ) {
				$texts[ $key ] = $builder->build( $key );
			}
			// Refuse only the one situation this guard is for: most pages are "not read yet" (page reads
			// are stale after a read-mode change or an update), which would publish a near-empty file.
			// Removals (unpublish, exclude, a post type switched off) are never refused. The old files
			// stay until the nightly pass or "Read next pages now" has read the pages again.
			$stats = $builder->stats();
			if ( self::get( 'full' ) && $stats['candidates'] >= 20 && $stats['unread'] * 2 > $stats['candidates'] && ! apply_filters( 'rt_aid_allow_stale_build', false, $stats ) ) {
				update_option( 'rt_llms_refused', array( 'time' => time(), 'unread' => $stats['unread'], 'candidates' => $stats['candidates'] ), false );
				set_transient( 'rt_llms_build_failed', 1, 5 * MINUTE_IN_SECONDS );
				return true;
			}
			delete_option( 'rt_llms_refused' );
			foreach ( self::KEYS as $key ) {
				$old = self::get( $key );
				// Keep the old timestamp when nothing changed, so ETag and
				// Last-Modified stay stable (FR-17).
				if ( $old && $old['hash'] === md5( $texts[ $key ] ) ) {
					continue;
				}
				self::put( $key, $texts[ $key ] );
			}
		} finally {
			self::unlock();
		}
		return true;
	}

	private static function lock() {
		// add_option is atomic: it fails if the row already exists.
		if ( add_option( 'rt_llms_lock', time(), '', false ) ) {
			return true;
		}
		// Stale lock (a fatal in the middle of a build): take it over after 2 min.
		if ( (int) get_option( 'rt_llms_lock', 0 ) < time() - 120 ) {
			update_option( 'rt_llms_lock', time(), false );
			return true;
		}
		return false;
	}

	private static function unlock() {
		delete_option( 'rt_llms_lock' );
	}
}
