<?php
defined( 'ABSPATH' ) || exit;

/**
 * Counts visits from claimed AI crawlers.
 *
 * Design limits, on purpose:
 *  - Off by default. When off, a request costs one autoloaded option read.
 *  - One counter row per (day, bot, endpoint); no per-visit rows, so the table
 *    stays tiny and a write is a single INSERT ... ON DUPLICATE KEY UPDATE.
 *  - Only the matched bot name is stored, never the raw User-Agent (it is
 *    attacker-controlled).
 *  - User-Agents are spoofable, so these are "claimed" bots.
 *  - Page-cached HTML never reaches PHP (Cloudflare, WP Rocket), so "page"
 *    counts are a lower bound. "llms" and "robots" are served by PHP and are
 *    reliable, unless Cloudflare caches them at the edge.
 */
class RT_AID_Botlog {

	const OPTION    = 'rt_aid_botlog';
	const DB_OPTION = 'rt_aid_botlog_db';
	const DB_VER    = '1';
	const CRON      = 'rt_aid_botlog_prune';
	const KEEP_DAYS = 90;

	/** Spoofed User-Agents cannot make the table write without limit: stop counting a bot/endpoint for the day past this. */
	const DAILY_CAP = 50000;

	/** Case-insensitive UA fragment => display name. Order matters: first match wins. */
	public static function bots() {
		return array(
			'OAI-SearchBot'      => 'OpenAI search',
			'ChatGPT-User'       => 'ChatGPT (user fetch)',
			'GPTBot'             => 'OpenAI training',
			'Claude-SearchBot'   => 'Claude search',
			'Claude-User'        => 'Claude (user fetch)',
			'ClaudeBot'          => 'Claude training',
			'anthropic-ai'       => 'Anthropic (legacy)',
			'Perplexity-User'    => 'Perplexity (user fetch)',
			'PerplexityBot'      => 'Perplexity search',
			'Applebot'           => 'Apple',
			'Amazonbot'          => 'Amazon',
			'meta-externalagent' => 'Meta AI',
			'Bytespider'         => 'ByteDance',
			'CCBot'              => 'Common Crawl',
			'DuckAssistBot'      => 'DuckDuckGo AI',
			'MistralAI-User'     => 'Mistral',
			'cohere-ai'          => 'Cohere',
			'Diffbot'            => 'Diffbot',
			'YouBot'             => 'You.com',
		);
	}

	public static function endpoints() {
		return array(
			'llms'   => 'llms.txt',
			'robots' => 'robots.txt',
			'page'   => 'HTML pages (lower bound)',
		);
	}

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'rt_aid_botlog';
	}

	public static function enabled() {
		$o = get_option( self::OPTION, array() );
		return ! empty( $o['enabled'] );
	}

	public static function init() {
		add_action( 'init', array( __CLASS__, 'on_init' ), 0 ); // before RT_AID_Server answers at priority 1.
		add_action( 'do_robotstxt', array( __CLASS__, 'on_robots' ), 0 );
		add_action( 'template_redirect', array( __CLASS__, 'on_page' ), 0 );
		add_action( self::CRON, array( __CLASS__, 'prune' ) );
		if ( is_admin() ) {
			add_action( 'admin_init', array( __CLASS__, 'maybe_install' ) );
			add_action( 'admin_post_rt_aid_botlog_save', array( __CLASS__, 'handle_save' ) );
			add_action( 'admin_post_rt_aid_botlog_purge', array( __CLASS__, 'handle_purge' ) );
		}
	}

	/* ---------- lifecycle ---------- */

	public static function activate() {
		self::install();
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON );
	}

	public static function maybe_install() {
		// is_admin() is also true for anonymous admin-ajax.php calls: only an admin sets this up.
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( get_option( self::DB_OPTION ) !== self::DB_VER ) {
			self::install();
		}
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	private static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
  day date NOT NULL,
  bot varchar(40) NOT NULL,
  endpoint varchar(12) NOT NULL,
  hits int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (day,bot,endpoint),
  KEY day (day)
) {$charset};"
		);
		update_option( self::DB_OPTION, self::DB_VER, true );
	}

	public static function prune() {
		global $wpdb;
		$table = self::table();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE day < %s", gmdate( 'Y-m-d', time() - self::KEEP_DAYS * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/* ---------- recording ---------- */

	public static function on_init() {
		if ( ! self::enabled() || empty( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}
		$path = wp_parse_url( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH );
		if ( is_string( $path ) && in_array( $path, array( '/llms.txt', '/llms-full.txt' ), true ) ) {
			self::record( 'llms' );
		}
	}

	public static function on_robots() {
		if ( self::enabled() ) {
			self::record( 'robots' );
		}
	}

	public static function on_page() {
		if ( self::enabled() && is_singular() ) {
			self::record( 'page' );
		}
	}

	private static function bot_name() {
		if ( empty( $_SERVER['HTTP_USER_AGENT'] ) ) {
			return null;
		}
		$ua = substr( (string) wp_unslash( $_SERVER['HTTP_USER_AGENT'] ), 0, 300 ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only matched, never stored or printed.
		foreach ( self::bots() as $token => $label ) {
			if ( false !== stripos( $ua, $token ) ) {
				return $token;
			}
		}
		return null;
	}

	private static function record( $endpoint ) {
		static $done = array();
		if ( isset( $done[ $endpoint ] ) ) {
			return; // once per request per endpoint.
		}
		$bot = self::bot_name();
		if ( null === $bot ) {
			return;
		}
		$done[ $endpoint ] = true;
		global $wpdb;
		$table = self::table();
		$day   = gmdate( 'Y-m-d' );
		$cap   = 'rt_aid_botcap_' . md5( $day . '|' . $bot . '|' . $endpoint );
		if ( get_transient( $cap ) ) {
			return; // today's cap for this bot and endpoint was reached.
		}
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (day, bot, endpoint, hits) VALUES (%s, %s, %s, 1) ON DUPLICATE KEY UPDATE hits = hits + 1", $day, $bot, $endpoint ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// Look at the total on about 1 in 100 writes and raise the flag when it is reached.
		if ( 1 === wp_rand( 1, 100 ) ) {
			$hits = (int) $wpdb->get_var( $wpdb->prepare( "SELECT hits FROM {$table} WHERE day = %s AND bot = %s AND endpoint = %s", $day, $bot, $endpoint ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $hits >= self::DAILY_CAP ) {
				set_transient( $cap, 1, DAY_IN_SECONDS );
			}
		}
	}

	/* ---------- admin ---------- */

	private static function url( $args = array() ) {
		return RT_AID_Admin::url( array_merge( array( 'tab' => 'log' ), $args ) );
	}

	public static function handle_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'rt-ai-discovery' ), 403 );
		}
		check_admin_referer( 'rt_aid_botlog' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		update_option( self::OPTION, array( 'enabled' => empty( $_POST['enabled'] ) ? 0 : 1 ), true );
		wp_safe_redirect( self::url( array( 'saved' => 1 ) ) );
		exit;
	}

	public static function handle_purge() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'rt-ai-discovery' ), 403 );
		}
		check_admin_referer( 'rt_aid_botlog' );
		global $wpdb;
		$table = self::table();
		$wpdb->query( "TRUNCATE TABLE {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		wp_safe_redirect( self::url( array( 'purged' => 1 ) ) );
		exit;
	}

	public static function render_tab() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		global $wpdb;
		$table = self::table();
		$from  = gmdate( 'Y-m-d', time() - 29 * DAY_IN_SECONDS );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT bot, endpoint, SUM(hits) AS hits FROM {$table} WHERE day >= %s GROUP BY bot, endpoint", $from ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$days  = $wpdb->get_results( $wpdb->prepare( "SELECT day, SUM(hits) AS hits FROM {$table} WHERE day >= %s GROUP BY day ORDER BY day DESC LIMIT 14", $from ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows  = is_array( $rows ) ? $rows : array();
		$days  = is_array( $days ) ? $days : array();

		$by = array();
		foreach ( $rows as $r ) {
			$by[ $r['bot'] ][ $r['endpoint'] ] = (int) $r['hits'];
		}
		$labels = self::bots();
		$eps    = self::endpoints();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display flags only.
		$saved  = isset( $_GET['saved'] );
		$purged = isset( $_GET['purged'] );
		// phpcs:enable
		?>
		<div>
			<h2>AI bot log</h2>
			<?php if ( $saved ) : ?>
				<div class="notice notice-success is-dismissible"><p>Saved.</p></div>
			<?php elseif ( $purged ) : ?>
				<div class="notice notice-success is-dismissible"><p>Log cleared.</p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="rt_aid_botlog_save">
				<?php wp_nonce_field( 'rt_aid_botlog' ); ?>
				<p><label><input type="checkbox" name="enabled" value="1" <?php checked( self::enabled() ); ?>> Count visits from AI crawlers (off by default)</label></p>
				<?php submit_button( 'Save', 'primary', 'submit', false ); ?>
			</form>

			<p class="description">Bots are identified by User-Agent, which can be faked. HTML page counts only include requests that reached PHP, so Cloudflare or WP Rocket cache hits are not counted: treat them as a minimum. llms.txt and robots.txt counts are reliable unless Cloudflare serves them from its edge cache. Only daily counters are kept, for <?php echo (int) self::KEEP_DAYS; ?> days.</p>

			<h3>Last 30 days by bot</h3>
			<table class="widefat striped" style="max-width:820px">
				<thead><tr><th>Bot</th>
					<?php foreach ( $eps as $label ) : ?><th><?php echo esc_html( $label ); ?></th><?php endforeach; ?>
				</tr></thead>
				<tbody>
				<?php if ( ! $by ) : ?>
					<tr><td colspan="<?php echo (int) ( count( $eps ) + 1 ); ?>">No AI-bot visits recorded yet.</td></tr>
				<?php endif; ?>
				<?php foreach ( $by as $token => $counts ) : ?>
					<tr>
						<td><code><?php echo esc_html( $token ); ?></code> <?php echo isset( $labels[ $token ] ) ? '&ndash; ' . esc_html( $labels[ $token ] ) : ''; ?></td>
						<?php foreach ( $eps as $key => $label ) : ?>
							<td><?php echo (int) ( $counts[ $key ] ?? 0 ); ?></td>
						<?php endforeach; ?>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<h3>Daily total (last 14 days with data)</h3>
			<table class="widefat striped" style="max-width:320px">
				<thead><tr><th>Day (UTC)</th><th>Visits</th></tr></thead>
				<tbody>
				<?php if ( ! $days ) : ?>
					<tr><td colspan="2">&ndash;</td></tr>
				<?php endif; ?>
				<?php foreach ( $days as $d ) : ?>
					<tr><td><?php echo esc_html( $d['day'] ); ?></td><td><?php echo (int) $d['hits']; ?></td></tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:1.5em" onsubmit="return confirm('Delete all log data?');">
				<input type="hidden" name="action" value="rt_aid_botlog_purge">
				<?php wp_nonce_field( 'rt_aid_botlog' ); ?>
				<?php submit_button( 'Clear log', 'secondary', 'submit', false ); ?>
			</form>
		</div>
		<?php
	}
}
