<?php
defined( 'ABSPATH' ) || exit;

/**
 * AI-bot rules for robots.txt.
 *
 * Emits NOTHING for allowed bots. A bare "User-agent: GPTBot / Allow: /" group
 * would make that bot ignore every Disallow in the "*" group, so the plugin
 * only ever adds a group for a bot the admin chose to BLOCK ("Disallow: /").
 * Googlebot and Bingbot are not in the list and are never touched.
 *
 * Limits: a physical robots.txt in the web root bypasses WordPress and this
 * filter, and Cloudflare (managed robots.txt / AI Crawl Control) can block at
 * the edge regardless of what robots.txt says.
 */
class RT_AID_Robots {

	const OPTION = 'rt_aid_robots';

	/** token => array( label, group ). Group: search (shows answers/links) or training. */
	public static function bots() {
		return array(
			'OAI-SearchBot'       => array( 'OpenAI search (ChatGPT search)', 'search' ),
			'ChatGPT-User'        => array( 'ChatGPT, user-initiated fetch', 'search' ),
			'PerplexityBot'       => array( 'Perplexity search', 'search' ),
			'GPTBot'              => array( 'OpenAI training', 'training' ),
			'ClaudeBot'           => array( 'Anthropic training', 'training' ),
			'Google-Extended'     => array( 'Google Gemini training/grounding', 'training' ),
			'Applebot-Extended'   => array( 'Apple AI training', 'training' ),
			'CCBot'               => array( 'Common Crawl', 'training' ),
		);
	}

	public static function init() {
		add_filter( 'robots_txt', array( __CLASS__, 'filter' ), 99, 2 );
		if ( is_admin() ) {
			add_action( 'admin_post_rt_aid_robots_save', array( __CLASS__, 'handle_save' ) );
		}
	}

	/** @return string[] tokens currently blocked. */
	public static function blocked() {
		$saved = get_option( self::OPTION, array() );
		$list  = isset( $saved['blocked'] ) && is_array( $saved['blocked'] ) ? $saved['blocked'] : array();
		return array_values( array_intersect( $list, array_keys( self::bots() ) ) );
	}

	public static function filter( $output, $public ) {
		$blocked = self::blocked();
		if ( ! $blocked || ! $public ) {
			return $output;
		}
		$out = rtrim( (string) $output ) . "\n";
		foreach ( $blocked as $token ) {
			// Skip if the existing file already has a group for this bot.
			if ( preg_match( '/^user-agent:\s*' . preg_quote( $token, '/' ) . '\s*$/im', $output ) ) {
				continue;
			}
			$out .= "\nUser-agent: " . $token . "\nDisallow: /\n";
		}
		return $out;
	}

	public static function handle_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'rt-ai-discovery' ), 403 );
		}
		check_admin_referer( 'rt_aid_robots' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$in = isset( $_POST['blocked'] ) && is_array( $_POST['blocked'] ) ? wp_unslash( $_POST['blocked'] ) : array();
		// phpcs:enable
		$clean = array_values( array_intersect( array_map( 'sanitize_text_field', $in ), array_keys( self::bots() ) ) );
		update_option( self::OPTION, array( 'blocked' => $clean ), false );
		wp_safe_redirect( RT_AID_Admin::url( array( 'tab' => 'bots', 'saved' => 1 ) ) );
		exit;
	}

	public static function render_tab() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$blocked = self::blocked();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display flag only.
		$saved = isset( $_GET['saved'] );
		?>
		<div>
			<h2>AI bots in robots.txt</h2>
			<?php if ( $saved ) : ?>
				<div class="notice notice-success is-dismissible"><p>Saved. Purge Cloudflare and WP Rocket cache for /robots.txt.</p></div>
			<?php endif; ?>
			<p>Ticked bots are <strong>blocked</strong>. Unticked bots get no rule (default: allowed). Googlebot and Bingbot are never changed. A physical robots.txt file or Cloudflare edge rules can override this.</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="rt_aid_robots_save">
				<?php wp_nonce_field( 'rt_aid_robots' ); ?>
				<?php foreach ( array( 'search' => 'Search / answer bots', 'training' => 'Training bots' ) as $grp => $title ) : ?>
					<h3><?php echo esc_html( $title ); ?></h3>
					<?php foreach ( self::bots() as $token => $meta ) : ?>
						<?php if ( $meta[1] !== $grp ) { continue; } ?>
						<p><label>
							<input type="checkbox" name="blocked[]" value="<?php echo esc_attr( $token ); ?>" <?php checked( in_array( $token, $blocked, true ) ); ?>>
							<code><?php echo esc_html( $token ); ?></code> &ndash; <?php echo esc_html( $meta[0] ); ?>
						</label></p>
					<?php endforeach; ?>
				<?php endforeach; ?>
				<?php submit_button( 'Save' ); ?>
			</form>
			<p><a href="<?php echo esc_url( home_url( '/robots.txt' ) ); ?>" target="_blank" rel="noopener">View live robots.txt</a></p>
		</div>
		<?php
	}
}
