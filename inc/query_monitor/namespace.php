<?php
/**
 * Query Monitor integration for AWS X-Ray.
 */

namespace HM\Platform\XRay\Query_Monitor;

use QM_Collectors;
use QM_Dispatchers;

/**
 * Register the hooks for the X-Ray collector and panels.
 */
function bootstrap() {
	add_filter( 'qm/outputter/html', __NAMESPACE__ . '\\register_qm_output_html' );
	add_filter( 'qm/collectors', __NAMESPACE__ . '\\register_qm_collector' );
}

/**
 * Register the X-Ray collector and prepare its panels for display.
 *
 * @param array $collectors Registered Query Monitor collectors.
 * @return array Collectors including X-Ray.
 */
function register_qm_collector( array $collectors ) : array {
	add_action( 'wp_enqueue_scripts', __NAMESPACE__ . '\\maybe_enqueue_assets' );
	add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\\maybe_enqueue_assets' );
	add_action( 'login_enqueue_scripts', __NAMESPACE__ . '\\maybe_enqueue_assets' );
	add_action( 'enqueue_embed_scripts', __NAMESPACE__ . '\\maybe_enqueue_assets' );

	// Keep the response open until Query Monitor has rendered the panels.
	add_filter( 'aws_xray.use_fastcgi_finish_request', '__return_false' );

	// Finish the trace before Query Monitor renders it.
	remove_filter( 'shutdown', 'HM\\Platform\\XRay\\on_shutdown_action' );
	add_filter( 'shutdown', 'HM\\Platform\\XRay\\on_shutdown_action', -1 );

	require_once __DIR__ . '/class-collector.php';
	$collectors['aws-xray'] = new Collector();

	return $collectors;
}

/**
 * Register the X-Ray segment and flamegraph panels.
 *
 * @param array $output Registered Query Monitor HTML output handlers.
 * @return array Output handlers including both X-Ray panels.
 */
function register_qm_output_html( array $output ) : array {
	require_once __DIR__ . '/class-output-html.php';
	require_once __DIR__ . '/class-output-flamegraph-html.php';

	$output['aws-xray'] = new Output_Html( QM_Collectors::get( 'aws-xray' ) );
	$output['aws-xray-flamegraph'] = new Output_Flamegraph_Html( QM_Collectors::get( 'aws-xray' ) );

	return $output;
}

/**
 * Enqueue the assets for the Query Monitor custom panel.
 */
function maybe_enqueue_assets() {
	$html_dispatcher = QM_Dispatchers::get( 'html' );
	if ( ! $html_dispatcher || ! $html_dispatcher->user_can_view() ) {
		return;
	}

	wp_enqueue_script( 'aws-xray-flamegraph', plugin_dir_url( dirname( __FILE__, 2 ) ) . 'assets/flamegraph.js', [], '2022-10-10' );
}
