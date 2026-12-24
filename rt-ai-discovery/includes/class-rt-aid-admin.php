<?php
defined( 'ABSPATH' ) || exit;

/**
 * Settings page under Settings -> LLMs.txt (FR-18..FR-20, FR-22).
 * Tabs for domains, content and the wizard come later; v0.2 has General and Status.
 */
class RT_AID_Admin {

	const SLUG  = 'rt-ai-discovery';
	const NONCE = 'rt_llms_admin';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_rt_llms_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_rt_llms_regenerate', array( __CLASS__, 'handle_regenerate' ) );
		add_action( 'admin_post_rt_llms_fetch', array( __CLASS__, 'handle_fetch' ) );
		add_action( 'admin_post_rt_llms_diag', array( __CLASS__, 'handle_diag' ) );
	}

	public static function menu() {
		add_options_page( 'RT AI Discovery', 'AI Discovery', 'manage_options', self::SLUG, array( __CLASS__, 'render' ) );
	}

	public static function url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'options-general.php' ) );
	}

	public static function handle_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'rt-ai-discovery' ), 403 );
		}
		check_admin_referer( self::NONCE );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$in = isset( $_POST['rt_llms'] ) && is_array( $_POST['rt_llms'] ) ? wp_unslash( $_POST['rt_llms'] ) : array();
		// phpcs:enable
		RT_AID_Settings::save( $in );
		RT_AID_Scheduler::schedule_next();
		RT_AID_Cache::rebuild();

		wp_safe_redirect( self::url( array( 'saved' => 1 ) ) );
		exit;
	}

	public static function handle_regenerate() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'rt-ai-discovery' ), 403 );
		}
		check_admin_referer( self::NONCE );
		RT_AID_Cache::rebuild();
		wp_safe_redirect( self::url( array( 'regenerated' => 1 ) ) );
		exit;
	}

	public static function handle_fetch() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'rt-ai-discovery' ), 403 );
		}
		check_admin_referer( self::NONCE );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 90 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- may be disabled by the host.
		}
		$complete = RT_AID_Scheduler::run( 25, 120 ); // click = retry failed pages older than 2 minutes too.
		wp_safe_redirect( self::url( array( 'fetched' => 1, 'complete' => $complete ? 1 : 0 ) ) );
		exit;
	}

	public static function handle_diag() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'rt-ai-discovery' ), 403 );
		}
		check_admin_referer( self::NONCE );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		$url = isset( $_POST['diag_url'] ) ? esc_url_raw( wp_unslash( $_POST['diag_url'] ) ) : home_url( '/' );
		$skip = ! empty( $_POST['diag_noverify'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		set_transient( 'rt_aid_diag_' . get_current_user_id(), RT_AID_Fetcher::diagnose( '' !== $url ? $url : home_url( '/' ), $skip ), 600 );
		wp_safe_redirect( self::url( array( 'diag' => 1 ) ) );
		exit;
	}

	public static function tabs() {
		return array(
			'llms' => 'llms.txt',
			'bots' => 'AI bots (robots.txt)',
			'log'  => 'AI bot log',
		);
	}

	/** One settings page, three tabs. */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tabs = self::tabs();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'llms';
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'llms';
		}
		?>
		<div class="wrap">
			<h1>RT AI Discovery</h1>
			<?php $refused = get_option( 'rt_llms_refused' ); ?>
			<?php if ( is_array( $refused ) && isset( $refused['unread'], $refused['candidates'], $refused['time'] ) ) : ?>
				<div class="notice notice-warning"><p><strong>The files were not updated.</strong> At the last rebuild (<?php echo esc_html( wp_date( 'Y-m-d H:i', (int) $refused['time'] ) ); ?>) <?php echo (int) $refused['unread']; ?> of <?php echo (int) $refused['candidates']; ?> pages were not read yet (this happens after a change of read mode or an update), so the new files would have been nearly empty. The previous files are still served, including any page unpublished since then. Read the pages with "Read next pages now" (Status tab) or wait for the nightly job; the files update by themselves once most pages are read.</p></div>
			<?php endif; ?>
			<nav class="nav-tab-wrapper">
				<?php foreach ( $tabs as $key => $label ) : ?>
					<a href="<?php echo esc_url( self::url( array( 'tab' => $key ) ) ); ?>" class="nav-tab<?php echo $key === $tab ? ' nav-tab-active' : ''; ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
			<?php
			if ( 'bots' === $tab ) {
				RT_AID_Robots::render_tab();
			} elseif ( 'log' === $tab ) {
				RT_AID_Botlog::render_tab();
			} else {
				self::render_llms();
			}
			?>
		</div>
		<?php
	}

	private static function render_llms() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s = RT_AID_Settings::get();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display flags only.
		$saved       = isset( $_GET['saved'] );
		$regenerated = isset( $_GET['regenerated'] );
		$fetched     = isset( $_GET['fetched'] );
		$complete    = isset( $_GET['complete'] ) && '1' === $_GET['complete'];
		// phpcs:enable
		?>
		<div>
			<?php if ( $fetched ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo $complete ? 'All pages have been read and the files were rebuilt.' : 'Read the next batch of pages. More are waiting: click again, or leave it to the background job.'; ?></p></div>
			<?php endif; ?>
			<?php if ( $saved && ! get_option( 'rt_llms_refused' ) ) : ?>
				<div class="notice notice-success is-dismissible"><p>Settings saved and files rebuilt.</p></div>
			<?php elseif ( $regenerated && ! get_option( 'rt_llms_refused' ) ) : ?>
				<div class="notice notice-success is-dismissible"><p>Files rebuilt.</p></div>
			<?php endif; ?>

			<?php self::render_status(); ?>
			<?php self::render_form( $s ); ?>
			<?php self::render_preview( $s ); ?>
		</div>
		<?php
	}

	private static function render_status() {
		$last = (int) get_option( 'rt_llms_last_run', 0 );
		$log  = get_option( 'rt_llms_log', array() );
		$log  = is_array( $log ) ? array_reverse( $log ) : array();
		?>
		<h2>Status</h2>
		<table class="widefat striped" style="max-width:900px">
			<thead><tr><th>File</th><th>Live URL</th><th>Size</th><th>Last built</th></tr></thead>
			<tbody>
			<?php foreach ( array(
				'short' => '/llms.txt',
				'full'  => '/llms-full.txt',
			) as $key => $path ) :
				$row = RT_AID_Cache::get( $key );
				?>
				<tr>
					<td><?php echo esc_html( $path ); ?></td>
					<td><a href="<?php echo esc_url( home_url( $path ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( home_url( $path ) ); ?></a></td>
					<td><?php echo $row ? esc_html( size_format( strlen( $row['text'] ) ) ) : '&mdash;'; ?></td>
					<td><?php echo $row ? esc_html( wp_date( 'Y-m-d H:i', (int) $row['time'] ) ) : 'not built yet'; ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<p>
			Last nightly run: <strong><?php echo $last ? esc_html( wp_date( 'Y-m-d H:i', $last ) ) : 'never'; ?></strong>.
			<?php
			$next = wp_next_scheduled( RT_AID_Scheduler::HOOK );
			if ( $next ) {
				echo ' Next scheduled: <strong>' . esc_html( wp_date( 'Y-m-d H:i', $next ) ) . '</strong>.';
			}
			?>
		</p>
		<?php $prog = RT_AID_Scheduler::progress(); ?>
		<p>
			Pages read: <strong><?php echo (int) $prog['ok']; ?> of <?php echo (int) $prog['total']; ?></strong>
			<?php echo $prog['failed'] ? ' (' . (int) $prog['failed'] . ' failed, retried every 6 hours)' : ''; ?>.
			<br>Connect to IP in use: <strong dir="ltr"><?php echo '' !== (string) RT_AID_Settings::get()['fetch_ip'] ? esc_html( RT_AID_Settings::get()['fetch_ip'] ) : '(not set)'; ?></strong>
			<?php if ( $prog['ok'] < $prog['total'] ) : ?>
				<br><span class="description">Pages that have not been read yet are left out of the files, so the files stay short until the background job finishes. It reads 25 pages a minute or so while the site gets visitors.</span>
			<?php endif; ?>
		</p>
		<?php if ( $prog['failed'] && ! empty( $prog['errors'] ) ) : ?>
			<?php if ( preg_match( '/not-wordpress|SSL certificate problem|self-signed/i', (string) key( $prog['errors'] ) ) ) : ?>
				<div class="notice notice-warning inline"><p><strong>The server answers its own address with another site.</strong> Pages cannot be read from here until the plugin connects to this site's real address: enter the server IP under <em>Connect to IP</em> in Settings below and save, then retry. Try <code><?php echo esc_html( isset( $_SERVER['SERVER_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_ADDR'] ) ) : '' ); ?></code> (this server's address as seen now) or your site's public IP.</p></div>
			<?php endif; ?>
			<p><strong>Why pages failed:</strong></p>
			<ul style="list-style:disc;margin-inline-start:2em">
				<?php foreach ( array_slice( $prog['errors'], 0, 3, true ) as $msg => $n ) : ?>
					<li><code dir="ltr"><?php echo esc_html( $msg ); ?></code> &times; <?php echo (int) $n; ?></li>
				<?php endforeach; ?>
			</ul>
			<?php if ( ! empty( $prog['samples'] ) ) : ?>
				<details style="margin-bottom:1em"><summary>Show some of the failed pages</summary>
					<ul dir="ltr" style="list-style:disc;margin-inline-start:2em">
						<?php foreach ( $prog['samples'] as $line ) : ?>
							<li><code><?php echo esc_html( $line ); ?></code></li>
						<?php endforeach; ?>
					</ul>
				</details>
			<?php endif; ?>
		<?php endif; ?>
		<details style="margin:1em 0;max-width:1100px">
			<summary><strong>What was read from each page</strong> (why it is or is not in llms.txt)</summary>
			<table class="widefat striped" dir="ltr" style="margin-top:8px;font-size:12px">
				<thead><tr><th>Page</th><th>Read via</th><th>HTTP</th><th>robots meta</th><th>canonical</th><th>Listed?</th></tr></thead>
				<tbody>
				<?php foreach ( RT_AID_Scheduler::details() as $r ) : ?>
					<tr>
						<td><code><?php echo esc_html( $r['path'] ); ?></code> <span class="description">#<?php echo (int) $r['id']; ?></span></td>
						<td><?php echo esc_html( $r['via'] ); ?></td>
						<td><?php echo $r['code'] ? (int) $r['code'] : '&ndash;'; ?></td>
						<td><?php echo esc_html( mb_substr( $r['robots'], 0, 60 ) ); ?></td>
						<td><?php echo esc_html( mb_substr( $r['canonical'], 0, 60 ) ); ?></td>
						<td><?php echo '' === $r['reason'] ? '<strong>yes</strong>' : 'no: ' . esc_html( $r['reason'] ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</details>
		<details style="margin:1em 0;max-width:1100px" <?php echo isset( $_GET['diag'] ) ? 'open' : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>>
			<summary><strong>Test one page read</strong> (shows exactly what the plugin receives)</summary>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:8px 0">
				<input type="hidden" name="action" value="rt_llms_diag">
				<?php wp_nonce_field( self::NONCE ); ?>
				<input type="url" name="diag_url" dir="ltr" class="regular-text" value="<?php echo esc_attr( home_url( '/' ) ); ?>">
				<?php submit_button( 'Test', 'secondary', 'submit', false ); ?>
				<label style="margin-inline-start:12px"><input type="checkbox" name="diag_noverify" value="1"> ignore certificate errors for this test only (diagnosis; page reads always verify)</label>
			</form>
			<?php
			$diag = isset( $_GET['diag'] ) ? get_transient( 'rt_aid_diag_' . get_current_user_id() ) : false; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( is_array( $diag ) ) :
				?>
				<pre dir="ltr" style="white-space:pre-wrap;background:#fff;border:1px solid #c3c4c7;padding:10px;max-height:420px;overflow:auto"><?php
				echo esc_html( 'URL: ' . ( $diag['url'] ?? '' ) . "\n" );
				if ( ! empty( $diag['unverified'] ) ) {
					echo esc_html( "NOTE: certificate was NOT checked for this test.\n" );
				}
				echo esc_html( 'Connect to IP in use: ' . ( ! empty( $diag['pinned'] ) ? $diag['pinned'] : '(not set: using the name as the server resolves it)' ) . "\n" );
				if ( ! empty( $diag['error'] ) ) {
					echo esc_html( 'ERROR: ' . $diag['error'] . "\n" );
				}
				if ( isset( $diag['code'] ) ) {
					echo esc_html( 'Looks like this WordPress site: ' . ( ! empty( $diag['wp'] ) ? 'yes' : 'NO' ) . "\n" );
					echo esc_html( 'HTTP: ' . $diag['code'] . '   body bytes: ' . $diag['body_bytes'] . '   </head> at byte: ' . $diag['head_end'] . '   <meta> tags in head: ' . $diag['meta_tags'] . "\n" );
					foreach ( $diag['headers'] as $k => $v ) {
						echo esc_html( 'header ' . $k . ': ' . $v . "\n" );
					}
					echo esc_html( "robots:    " . $diag['robots'] . "\ncanonical: " . $diag['canonical'] . "\ndescription: " . $diag['desc'] . "\n\nstart of body:\n" . $diag['start'] );
				}
				?>
</pre>
			<?php endif; ?>
		</details>
		<?php if ( $prog['ok'] < $prog['total'] ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-inline-end:8px">
				<input type="hidden" name="action" value="rt_llms_fetch">
				<?php wp_nonce_field( self::NONCE ); ?>
				<?php submit_button( $prog['ok'] + $prog['failed'] < $prog['total'] ? 'Read next pages now' : 'Retry failed pages now', 'primary', 'submit', false ); ?>
			</form>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
			<input type="hidden" name="action" value="rt_llms_regenerate">
			<?php wp_nonce_field( self::NONCE ); ?>
			<?php submit_button( 'Regenerate now', 'secondary', 'submit', false ); ?>
		</form>

		<?php if ( $log ) : ?>
			<h3>Recent nightly runs</h3>
			<table class="widefat striped" style="max-width:900px">
				<thead><tr><th>When</th><th>Added</th><th>Removed</th><th>Changed</th><th>Pages fetched</th></tr></thead>
				<tbody>
				<?php foreach ( array_slice( $log, 0, 10 ) as $r ) : ?>
					<tr>
						<td><?php echo esc_html( wp_date( 'Y-m-d H:i', (int) $r['time'] ) ); ?></td>
						<td><?php echo (int) count( $r['added'] ); ?></td>
						<td><?php echo (int) count( $r['removed'] ); ?></td>
						<td><?php echo (int) count( $r['changed'] ); ?></td>
						<td><?php echo (int) $r['fetched']; ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<?php
	}

	private static function render_form( array $s ) {
		$facts   = array_values( (array) $s['facts'] );
		$blank = 3;
		for ( $i = 0; $i < $blank; $i++ ) {
			$facts[] = array( 'label' => '', 'value' => '' );
		}
		?>
		<h2>Settings</h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="rt_llms_save">
			<?php wp_nonce_field( self::NONCE ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="rt_llms_title">Title (H1)</label></th>
					<td><input type="text" class="regular-text" id="rt_llms_title" name="rt_llms[title]" value="<?php echo esc_attr( $s['title'] ); ?>"></td>
				</tr>
				<tr>
					<th scope="row"><label for="rt_llms_summary">Summary</label></th>
					<td>
						<textarea class="large-text" rows="4" id="rt_llms_summary" name="rt_llms[summary]"><?php echo esc_textarea( $s['summary'] ); ?></textarea>
						<p class="description">One short paragraph: who the site is and what it offers. Shown as the blockquote at the top of both files.</p>
					</td>
				</tr>
				<tr>
					<th scope="row">Key facts</th>
					<td>
						<?php foreach ( $facts as $i => $f ) : ?>
							<p>
								<input type="text" name="rt_llms[facts][<?php echo (int) $i; ?>][label]" value="<?php echo esc_attr( $f['label'] ); ?>" placeholder="Label (e.g. Phone)" style="width:200px">
								<input type="text" name="rt_llms[facts][<?php echo (int) $i; ?>][value]" value="<?php echo esc_attr( $f['value'] ); ?>" placeholder="Value" class="regular-text">
							</p>
						<?php endforeach; ?>
						<p class="description">Address, phone, email, recognition, voucher eligibility, formats, and so on. Only rows with both fields are published. Save to get more empty rows.</p>
					</td>
				</tr>
				<tr>
					<th scope="row">Post types to list</th>
					<td>
						<?php foreach ( RT_AID_Settings::discover_post_types() as $type ) :
							$obj = get_post_type_object( $type );
							if ( ! $obj ) {
								continue;
							}
							$count = wp_count_posts( $type );
							?>
							<label style="display:block">
								<input type="checkbox" name="rt_llms[post_types][]" value="<?php echo esc_attr( $type ); ?>" <?php checked( in_array( $type, $s['post_types'], true ) ); ?>>
								<?php echo esc_html( $obj->labels->name ); ?>
								<code><?php echo esc_html( $type ); ?></code>
								<span class="description">(<?php echo (int) $count->publish; ?> published)</span>
							</label>
						<?php endforeach; ?>
						<p class="description">Untick utility pages such as thank-you pages or templates. Entries are grouped by these types for now.</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="rt_llms_hour">Nightly run hour</label></th>
					<td>
						<input type="number" min="0" max="23" id="rt_llms_hour" name="rt_llms[run_hour]" value="<?php echo (int) $s['run_hour']; ?>" class="small-text">
						<span class="description">In the site timezone (<?php echo esc_html( wp_timezone_string() ); ?>).</span>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="rt_llms_age">Cache lifetime (seconds)</label></th>
					<td>
						<input type="number" min="60" max="86400" id="rt_llms_age" name="rt_llms[max_age]" value="<?php echo (int) $s['max_age']; ?>" class="small-text">
						<p class="description">Sent as Cache-Control max-age. A CDN in front of the site may keep its own copy; the plugin does not purge it.</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="rt_llms_mode">How pages are read</label></th>
					<td>
						<select id="rt_llms_mode" name="rt_llms[read_mode]">
							<option value="db" <?php selected( $s['read_mode'], 'db' ); ?>>From the database (recommended, no web requests)</option>
							<option value="db_http" <?php selected( $s['read_mode'], 'db_http' ); ?>>From the database, then confirmed on the rendered page (strictest)</option>
							<option value="http" <?php selected( $s['read_mode'], 'http' ); ?>>From the rendered page (web request to this site)</option>
						</select>
						<p class="description">Database mode evaluates WordPress's robots rules for each page and reads the SEO plugin's per-page noindex, canonical and description. The strictest option also opens each page as a visitor and reads the real robots and canonical tags, so noindex or canonical rules set in a theme or SEO plugin settings are caught too. It needs the server to be able to open its own address; if it cannot, pages stay out of the files and the status panel says why. Rendered-page-only mode skips the database check.</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="rt_llms_ip">Connect to IP (optional)</label></th>
					<td>
						<input type="text" dir="ltr" class="regular-text" id="rt_llms_ip" name="rt_llms[fetch_ip]" value="<?php echo esc_attr( $s['fetch_ip'] ); ?>" placeholder="<?php echo esc_attr( isset( $_SERVER['SERVER_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_ADDR'] ) ) : '203.0.113.10' ); ?>">
						<p class="description">Only for the rendered-page mode, and only if the status panel says the server answers its own address with another site. The plugin then reads your pages through this IP address while still using your site name and checking the certificate. Leave empty otherwise.</p>
					</td>
				</tr>
				<tr>
					<th scope="row">Description length (characters)</th>
					<td>
						<label>llms.txt <input type="number" min="40" max="1000" name="rt_llms[len_short]" value="<?php echo (int) $s['len_short']; ?>" class="small-text"></label>
						<label style="margin-left:1em">llms-full.txt <input type="number" min="40" max="1000" name="rt_llms[len_full]" value="<?php echo (int) $s['len_full']; ?>" class="small-text"></label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="rt_llms_cap">Entries per section in llms.txt</label></th>
					<td>
						<input type="number" min="5" max="500" id="rt_llms_cap" name="rt_llms[short_cap]" value="<?php echo (int) $s['short_cap']; ?>" class="small-text">
						<p class="description">A section with more entries than this lists its featured posts first, then the most recently changed, and points to llms-full.txt for the rest. llms-full.txt always lists everything.</p>
					</td>
				</tr>
			</table>
			<?php submit_button( 'Save and rebuild' ); ?>
		</form>
		<?php
	}

	/** FR-20: show what the files would contain with the saved settings. */
	private static function render_preview( array $s ) {
		$builder = new RT_AID_Builder( $s );
		?>
		<h2>Preview</h2>
		<p class="description">Built from the saved settings, not from the cache.</p>
		<?php foreach ( array(
			'short' => 'llms.txt',
			'full'  => 'llms-full.txt',
		) as $key => $name ) : ?>
			<details style="margin-bottom:1em">
				<summary><strong><?php echo esc_html( $name ); ?></strong></summary>
				<textarea readonly class="large-text code" rows="18" dir="auto"><?php echo esc_textarea( $builder->build( $key ) ); ?></textarea>
			</details>
		<?php endforeach; ?>
		<?php
	}
}
