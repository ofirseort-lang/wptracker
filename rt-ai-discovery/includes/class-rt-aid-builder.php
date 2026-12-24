<?php
defined( 'ABSPATH' ) || exit;

/**
 * Builds the text of llms.txt ('short') and llms-full.txt ('full').
 *
 * Reads only stored data: it never makes HTTP requests, so a rebuild is fast
 * (NFR-1). Meta tags are fetched by the nightly job (RT_AID_Fetcher).
 *
 * Entries are grouped by post type label, sorted by title. llms-full.txt lists
 * everything. llms.txt is curated (FR-16): a post type with more entries than the
 * cap shows its featured posts first, then the most recently modified, up to the
 * cap, and points to llms-full.txt for the rest. Topic domains and per-program
 * facts (FR-12..FR-15, FR-33) are not built yet.
 */
class RT_AID_Builder {

	/** @var array */
	private $settings;

	public function __construct( array $settings ) {
		$this->settings = $settings;
	}

	/** @var int Published, not excluded pages seen by the last build, and how many of them are still unread. */
	private $candidates = 0;
	private $unread     = 0;

	/** @return array{candidates:int,unread:int} */
	public function stats() {
		return array( 'candidates' => $this->candidates, 'unread' => $this->unread );
	}

	public function build( $which ) {
		$full             = ( 'full' === $which );
		$this->candidates = 0;
		$this->unread     = 0;
		$out  = array();

		$out[] = '# ' . $this->clean_line( $this->settings['title'] ) . ( $full ? ' (full)' : '' );
		$out[] = '';
		if ( '' !== trim( (string) $this->settings['summary'] ) ) {
			$out[] = '> ' . $this->clean_line( $this->settings['summary'] );
			$out[] = '';
		}
		$facts = $this->facts_block();
		if ( $facts ) {
			$out[] = $facts;
		}
		$out[] = $full
			? '- Focused version: [llms.txt](' . home_url( '/llms.txt' ) . ')'
			: '- Complete version: [llms-full.txt](' . home_url( '/llms-full.txt' ) . ')';
		$out[] = '';

		foreach ( $this->groups( $full ) as $label => $set ) {
			$out[] = '## ' . $this->clean_line( $label );
			foreach ( $set['posts'] as $post ) {
				$out[] = $this->entry( $post, $full );
			}
			if ( $set['omitted'] > 0 ) {
				$out[] = sprintf( 'Selection of %1$d out of %2$d. The complete list: [llms-full.txt](%3$s)', count( $set['posts'] ), count( $set['posts'] ) + $set['omitted'], home_url( '/llms-full.txt' ) );
			}
			$out[] = '';
		}

		return rtrim( implode( "\n", $out ) ) . "\n";
	}

	private function facts_block() {
		$lines = array();
		foreach ( (array) $this->settings['facts'] as $fact ) {
			if ( ! empty( $fact['label'] ) && ! empty( $fact['value'] ) ) {
				$lines[] = '- ' . $this->clean_line( $fact['label'] ) . ': ' . $this->clean_line( $fact['value'] );
			}
		}
		return $lines ? implode( "\n", $lines ) : '';
	}

	/** @return array<string,array{posts:WP_Post[],omitted:int}> post type label => listed posts and how many were left out */
	private function groups( $full ) {
		$groups = array();
		foreach ( (array) $this->settings['post_types'] as $type ) {
			$obj = get_post_type_object( $type );
			if ( ! $obj ) {
				continue;
			}
			$posts = get_posts(
				array(
					'post_type'              => $type,
					'post_status'            => 'publish',
					'has_password'           => false,
					'posts_per_page'         => -1,
					'orderby'                => 'title',
					'order'                  => 'ASC',
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
				)
			);
			$listed = array();
			foreach ( $posts as $post ) {
				$reason = $this->reason( $post );
				if ( 'excluded in the page meta box' !== $reason ) {
					++$this->candidates;
					if ( 'not read yet' === $reason ) {
						++$this->unread;
					}
				}
				if ( '' === $reason ) {
					$listed[] = $post;
				}
			}
			$posts = $listed;
			if ( $posts ) {
				$groups[ $obj->labels->name ] = $full ? array( 'posts' => $posts, 'omitted' => 0 ) : $this->curate( $posts );
			}
		}
		return $groups;
	}

	/**
	 * FR-16: keep a short file short. At or under the cap everything is listed.
	 * Over it: featured posts first, then the most recently modified, up to the
	 * cap. The chosen posts keep the title order they came in with, and ties
	 * break on ID, so the same content always gives the same file (FR-17).
	 *
	 * @param WP_Post[] $posts Already filtered and title-sorted.
	 * @return array{posts:WP_Post[],omitted:int}
	 */
	private function curate( array $posts ) {
		$cap = max( 1, (int) $this->settings['short_cap'] );
		if ( count( $posts ) <= $cap ) {
			return array( 'posts' => $posts, 'omitted' => 0 );
		}
		$ranked = $posts;
		usort(
			$ranked,
			function ( $a, $b ) {
				$fa = get_post_meta( $a->ID, RT_AID_Metabox::FEATURED, true ) ? 1 : 0;
				$fb = get_post_meta( $b->ID, RT_AID_Metabox::FEATURED, true ) ? 1 : 0;
				if ( $fa !== $fb ) {
					return $fb - $fa;
				}
				if ( $a->post_modified_gmt !== $b->post_modified_gmt ) {
					return strcmp( $b->post_modified_gmt, $a->post_modified_gmt );
				}
				return $a->ID - $b->ID;
			}
		);
		$keep = array();
		foreach ( array_slice( $ranked, 0, $cap ) as $post ) {
			$keep[ $post->ID ] = true;
		}
		$chosen = array_values(
			array_filter(
				$posts,
				function ( $post ) use ( $keep ) {
					return isset( $keep[ $post->ID ] );
				}
			)
		);
		return array( 'posts' => $chosen, 'omitted' => count( $posts ) - count( $chosen ) );
	}

	/** FR-8 */
	private function included( $post ) {
		return '' === $this->reason( $post );
	}

	/**
	 * Why a post is left out of the files, or '' when it is listed.
	 * Without a successful read of the rendered page we cannot tell whether it is
	 * noindex or canonicalised elsewhere, so it stays out (fail closed, not open).
	 */
	public function reason( $post ) {
		if ( get_post_meta( $post->ID, '_rt_llms_exclude', true ) ) {
			return 'excluded in the page meta box';
		}
		$meta = get_post_meta( $post->ID, RT_AID_Fetcher::META, true );
		if ( ! is_array( $meta ) || ! RT_AID_Fetcher::is_current( $meta ) ) {
			return 'not read yet';
		}
		if ( empty( $meta['ok'] ) ) {
			return 'read failed';
		}
		// A real front-end page always carries a robots tag (WordPress core adds one,
		// as do SEO plugins). None found means we did not see the real page head, so
		// we cannot say the page is indexable.
		if ( '' === trim( (string) $meta['robots'] ) && apply_filters( 'rt_aid_require_robots_tag', true ) ) {
			return 'no robots tag in the page head (cannot verify it is indexable)';
		}
		if ( false !== stripos( $meta['robots'], 'noindex' ) || preg_match( '/(^|[\s,|])none($|[\s,|])/i', $meta['robots'] ) ) {
			return 'noindex';
		}
		if ( '' !== $meta['canonical'] && $this->norm( $meta['canonical'] ) !== $this->norm( get_permalink( $post ) ) ) {
			return 'canonical points elsewhere';
		}
		return '';
	}

	private function entry( $post, $full ) {
		$title = $this->clean_line( get_the_title( $post ) );
		$title = str_replace( array( '[', ']' ), array( '(', ')' ), $title );
		$title = $this->plain( $title, 200 );
		if ( '' === $title ) { // nothing usable left after cleaning: fall back to the slug.
			$title = $this->plain( rawurldecode( (string) $post->post_name ), 100 );
		}
		if ( '' === $title ) {
			$title = (string) $post->ID;
		}
		$line  = '- [' . $title . '](' . $this->url( get_permalink( $post ) ) . ')';
		$desc  = $this->description( $post, $full ? (int) $this->settings['len_full'] : (int) $this->settings['len_short'] );
		return '' === $desc ? $line : $line . ': ' . $desc;
	}

	/** FR-10: rendered meta description, then excerpt, then content. */
	private function description( $post, $max ) {
		$meta = get_post_meta( $post->ID, RT_AID_Fetcher::META, true );
		$text = ( is_array( $meta ) && ! empty( $meta['ok'] ) && RT_AID_Fetcher::is_current( $meta ) ) ? $meta['desc'] : '';
		if ( '' === $text ) {
			// Only the explicit excerpt: raw post_content can hold text that the page itself
			// hides or gates (membership plugins, display:none), and it bypasses the_content filters.
			$text = strip_shortcodes( (string) $post->post_excerpt );
		}
		$text = $this->clean_line( wp_strip_all_tags( $text ) );
		// A description is plain text. Links and Markdown/HTML characters are removed so a
		// page author cannot put their own links or link syntax into a file that AI agents trust.
		$text = $this->plain( $text, 0 );
		if ( mb_strlen( $text ) > $max ) {
			$cut = mb_substr( $text, 0, $max );
			if ( preg_match( '/^(.*)\s/us', $cut, $m ) ) { // cut at the last space, without needing mb_strrpos.
				$cut = $m[1];
			}
			$text = rtrim( $cut, ",;:- \t" ) . '…';
		}
		return $text;
	}

	/**
	 * Plain text for a single line of the file. Used for descriptions and titles, which authors
	 * control: removes links, Markdown/HTML characters, backslashes and invisible or control
	 * characters. Zero-width joiners between letters or link characters are removed too (so they
	 * cannot be used to split "https://"); a joiner next to anything else stays, which keeps emoji
	 * sequences intact. (Persian text loses its ZWNJ: this site is Hebrew.)
	 *
	 * @param string $text Already passed through clean_line().
	 * @param int    $cap  Maximum length in characters, 0 for none.
	 */
	private function plain( $text, $cap ) {
		// Control and invisible format characters go first, except ZWJ/ZWNJ (emoji, Persian).
		$text = preg_replace( '/(?![\x{200C}\x{200D}])[\p{Cc}\p{Cf}]/u', '', (string) $text );
		// ZWJ/ZWNJ inside a link are dropped too, so they cannot be used to split "https://".
		$text = preg_replace( '~(?<=[:/.\w])[\x{200C}\x{200D}]+(?=[:/.\w])~u', '', $text );
		// "//" counts as a link only at the start of a word, so "09:00//17:00" and "a//b" survive; a closing ")" stays.
		$text = preg_replace( array( '~(?<![\w/])(?:https?:)?//[^\s)]+~iu', '~(?<![\w.])www\.[^\s)]+~iu', '~[\[\]<>`\\\\]~u' ), ' ', $text );
		$text = trim( preg_replace( '/\s+/u', ' ', $text ) );
		return ( $cap > 0 && mb_strlen( $text ) > $cap ) ? rtrim( mb_substr( $text, 0, $cap ) ) . '…' : $text;
	}

	/** Collapse whitespace so a value can never break the Markdown structure (FR-11). */
	private function clean_line( $s ) {
		$s = (string) $s;
		if ( ! preg_match( '//u', $s ) ) {
			// Invalid UTF-8 must not empty the value, and must not need mbstring or iconv: PHP itself swaps the
			// bad bytes for U+FFFD, and the decode undoes only the escaping done here.
			$s = htmlspecialchars_decode( htmlspecialchars( $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ), ENT_QUOTES );
		}
		return trim( preg_replace( '/\s+/u', ' ', html_entity_decode( (string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	}

	/** FR-9: percent-encode each path segment exactly once. */
	private function url( $url ) {
		$p = wp_parse_url( $url );
		if ( empty( $p['host'] ) ) {
			return $url;
		}
		$path = isset( $p['path'] ) ? implode( '/', array_map( 'rawurlencode', array_map( 'rawurldecode', explode( '/', $p['path'] ) ) ) ) : '';
		return $p['scheme'] . '://' . $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' ) . $path . ( isset( $p['query'] ) ? '?' . $p['query'] : '' );
	}

	private function norm( $url ) {
		return strtolower( untrailingslashit( rawurldecode( $url ) ) );
	}
}
