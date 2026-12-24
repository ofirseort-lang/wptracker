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
			foreach ( self::KEYS as $key ) {
				$text = $builder->build( $key );
				$old  = self::get( $key );
				// Keep the old timestamp when nothing changed, so ETag and
				// Last-Modified stay stable (FR-17).
				if ( $old && $old['hash'] === md5( $text ) ) {
					continue;
				}
				if ( $old && ! self::plausible( $old['text'], $text ) ) {
					// Most pages dropped out at once (page reads are stale after a read-mode change or an
					// update): keep serving the old file until the nightly pass has read the pages again.
					update_option( 'rt_llms_refused', array( 'time' => time(), 'file' => $key, 'old' => self::entries( $old['text'] ), 'new' => self::entries( $text ) ), false );
					continue;
				}
				delete_option( 'rt_llms_refused' );
				self::put( $key, $text );
			}
		} finally {
			self::unlock();
		}
		return true;
	}

	private static function entries( $text ) {
		return (int) preg_match_all( '/^- \[/m', (string) $text );
	}

	/** A new file that lost more than half of the entries of a real one is not trusted. */
	private static function plausible( $old_text, $new_text ) {
		$old = self::entries( $old_text );
		$new = self::entries( $new_text );
		if ( $old < 20 || $new * 2 >= $old ) {
			return true;
		}
		return (bool) apply_filters( 'rt_aid_allow_shrink', false, $old, $new );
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
