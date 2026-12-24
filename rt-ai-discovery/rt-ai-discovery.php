<?php
/**
 * Plugin Name: RT AI Discovery
 * Plugin URI:  https://realtimecollege.co.il
 * Description: Helps AI bots and agents discover the site: /llms.txt and /llms-full.txt, AI-bot rules in robots.txt, AI-bot visit counters. See docs/rt-llms-txt/SRS.md.
 * Version:     0.7.3
 * Author:      Real Time College
 * License:     GPL-2.0-or-later
 * Text Domain: rt-ai-discovery
 * Requires PHP: 7.4
 * Requires at least: 6.0
 *
 * Changelog:
 *   0.7.3 - Review round 3: titles get the same cleaning as descriptions (links, control and invisible characters, backslash, 200-character cap); a rebuild is refused, and the old files stay, only when more than half of the pages are still "not read yet" (admin notice; removals are never refused; filter rt_aid_allow_stale_build); a failed cache write pauses on-demand builds for 5 minutes; on-demand build waits for wp_loaded so late-registered post types are included; no-store on 405/503; //host/llms.txt not served; featuring/exclusion use the post type's own capability; works without mbstring for invalid UTF-8 and the word cut; emoji joiners kept; more metadata and link-local address ranges refused for Connect-to-IP.
 *   0.7.2 - Review round 2: Connect-to-IP check parses the address (blocks all of fe80::/10, IPv4-mapped link-local, 0.x) and also guards the pin itself; descriptions keep "09:00//17:00" and a closing ")", drop invisible characters, survive invalid UTF-8; bot log and server share one path rule (subdirectory installs, prefix check); an author cannot undo an exclusion.
 *   0.7.1 - Review fixes. Page reader follows redirects by hand and checks every target is this site before requesting it; descriptions no longer fall back to raw post content and have links and Markdown characters removed; featuring a post rebuilds llms.txt and needs edit_others_posts; bot log counts only /llms.txt and /llms-full.txt and installs only for admins; Connect-to-IP rejects link-local and reserved addresses; the "Selection of N" line is plain text.
 *   0.7.0 - llms.txt is curated again: a section with more entries than the cap (setting, default 30) lists featured posts first, then the most recently modified, and links to llms-full.txt for the rest. Before this, llms.txt held every page, as large as llms-full.txt. Run "Save and rebuild" after updating.
 *   0.6.3 - Changing the read mode makes all stored page reads stale (they are redone).
 *   0.6.2 - Read-only admin status endpoint /wp-json/rt-ai/v1/status.
 *   0.6.1 - New read mode: database check, then confirmed on the rendered page (catches
 *           noindex/canonical rules that only exist in SEO plugin settings). Page reads redone.
 *   0.6.0 - Database read mode (default): no web requests. Robots decided by WordPress's wp_robots filter under a simulated page view, plus SEO plugin meta (Rank Math, Yoast) as extra exclusions only; canonical and description from the same meta. Rendered-page mode remains as an option. Stored reads are redone.
 *   0.5.1 - Status panel and test tool show which "Connect to IP" is in use; the set-the-IP hint also appears for certificate errors.
 *   0.5.0 - Security review fixes. Page reader rejects responses that are not this WordPress site (a default or login page answering with 200 used to count as a read); no TLS downgrade, new "Connect to IP" setting instead; 1 MB response cap; same-host/default-port only, redirects off-host rejected; a page with no robots tag found stays out of the files. Bot log has a daily write cap. Plugin version no longer sent in the llms response header.
 *   0.4.7 - Status panel: "Test one page read" shows the raw response the plugin gets for a URL of this site. X-Robots-Tag header counts as a robots signal.
 *   0.4.6 - Status panel: table of what was read from each page and why it is or is not listed. Robots meta: all robots tags on a page are read, not only the first. Stored reads are redone once.
 *   0.4.5 - Fallback request uses ?page_id=ID for pages so is_page() rules (noindex thank-you pages) apply; stored page reads from earlier versions count as unread and are re-read.
 *   0.4.4 - Elementor templates and other builder/utility post types are never listed. Page reading: on a 404 for the site's own host, retry through /?post_type=..&p=ID; failed pages show their URLs and the answering server.
 *   0.4.3 - Page reading: on a certificate error for the site's own host, retry once without verification (fixes self-signed loopback certificate).
 *   0.4.2 - Record why a page read failed and show it in the status panel; the button also retries failed pages.
 *   0.4.1 - One settings page (Settings -> AI Discovery) with tabs; progress counter and "Read next pages now" button for the page-reading pass.
 *   0.4.0 - AI bot log (Settings -> AI bot log, off by default): daily counters per claimed bot for llms.txt, robots.txt and HTML pages. uninstall.php removes data on delete.
 *   0.3.1 - Fail closed: unfetched or failed pages stay out of llms.txt; no on-demand build before the first full pass; fetch batch 25 with a 40 s budget; TLS verification on.
 *   0.3.0 - Renamed from RT LLMs.txt; AI-bot rules in robots.txt (Settings -> AI bots).
 *   0.2.0 - Settings page (Settings -> LLMs.txt: title, summary, facts, post
 *           types, run hour, cache lifetime, description lengths, status, run
 *           log, preview, regenerate) and per-post meta box (exclude, featured).
 *   0.2.0 - Skeleton: serving (FR-1..FR-6), builder, cache, nightly job and
 *           immediate removal (FR-23, FR-24, FR-24a), meta-tag fetcher (FR-10).
 *           Not yet built: setup wizard, settings page, domain taxonomy,
 *           facts (FR-33), conflict detection, tests.
 */

defined( 'ABSPATH' ) || exit;

define( 'RT_AID_VERSION', '0.7.3' );
define( 'RT_AID_DIR', plugin_dir_path( __FILE__ ) );

require_once RT_AID_DIR . 'includes/class-rt-aid-settings.php';
require_once RT_AID_DIR . 'includes/class-rt-aid-fetcher.php';
require_once RT_AID_DIR . 'includes/class-rt-aid-builder.php';
require_once RT_AID_DIR . 'includes/class-rt-aid-cache.php';
require_once RT_AID_DIR . 'includes/class-rt-aid-server.php';
require_once RT_AID_DIR . 'includes/class-rt-aid-scheduler.php';
require_once RT_AID_DIR . 'includes/class-rt-aid-admin.php';
require_once RT_AID_DIR . 'includes/class-rt-aid-metabox.php';
require_once RT_AID_DIR . 'includes/class-rt-aid-robots.php';
require_once RT_AID_DIR . 'includes/class-rt-aid-botlog.php';
require_once RT_AID_DIR . 'includes/class-rt-aid-status.php';

RT_AID_Fetcher::init();
RT_AID_Server::init();
RT_AID_Scheduler::init();
RT_AID_Robots::init();
RT_AID_Botlog::init();
RT_AID_Status::init();

if ( is_admin() ) {
	RT_AID_Admin::init();
	RT_AID_Metabox::init();
}

register_activation_hook( __FILE__, array( 'RT_AID_Scheduler', 'activate' ) );
register_activation_hook( __FILE__, array( 'RT_AID_Botlog', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'RT_AID_Scheduler', 'deactivate' ) );
register_deactivation_hook( __FILE__, array( 'RT_AID_Botlog', 'deactivate' ) );
