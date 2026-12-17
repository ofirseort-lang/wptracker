<?php
/**
 * Read-only status endpoint for administrators: GET /wp-json/rt-ai/v1/status
 *
 * Shows what the plugin currently knows: version, read mode, how many pages were
 * read, why pages failed, which pages are listed and why the others are not.
 * Requires the manage_options capability (logged-in admin or an application
 * password). It exposes no settings values other than the read mode and post
 * types, and it changes nothing.
 *
 * @package RT_AI_Discovery
 */

defined( 'ABSPATH' ) || exit;

final class RT_AID_Status {

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register' ) );
	}

	public static function register() {
		register_rest_route(
			'rt-ai/v1',
			'/status',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
				'args'                => array(
					'rows' => array(
						'description'       => 'excluded (default), listed or all',
						'type'              => 'string',
						'default'           => 'excluded',
						'sanitize_callback' => 'sanitize_key',
					),
				),
			)
		);
	}

	public static function handle( $request ) {
		$s    = RT_AID_Settings::get();
		$mode = (string) $request->get_param( 'rows' );
		$rows = RT_AID_Scheduler::details();

		$listed = 0;
		$out    = array();
		foreach ( $rows as $r ) {
			if ( '' === $r['reason'] ) {
				++$listed;
			}
			if ( 'all' === $mode || ( 'listed' === $mode && '' === $r['reason'] ) || ( 'excluded' === $mode && '' !== $r['reason'] ) ) {
				$out[] = $r;
			}
		}

		return rest_ensure_response(
			array(
				'version'     => RT_AID_VERSION,
				'read_mode'   => $s['read_mode'],
				'post_types'  => $s['post_types'],
				'last_run'    => (int) get_option( 'rt_llms_last_run', 0 ),
				'progress'    => RT_AID_Scheduler::progress(),
				'pages_total' => count( $rows ),
				'pages_listed' => $listed,
				'rows_shown'  => $mode,
				'rows'        => $out,
			)
		);
	}
}
