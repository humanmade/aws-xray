<?php
/**
 * X-Ray flamegraph panel for Query Monitor.
 */

namespace HM\Platform\XRay\Query_Monitor;

use QM_Collector;
use QM_Output_Html;

/**
 * Display sampled call stacks and timing totals.
 */
class Output_Flamegraph_Html extends QM_Output_Html {

	/**
	 * Connect the panel to its collector and register its menu item.
	 *
	 * @param QM_Collector $collector X-Ray segment collector.
	 */
	public function __construct( QM_Collector $collector ) {
		parent::__construct( $collector );
		add_filter( 'qm/output/panel_menus', [ $this, 'panel_menu' ], 40 );
	}

	/**
	 * Get the panel title.
	 *
	 * @return string Translated panel title.
	 */
	public function name() {
		return __( 'Flamegraph', 'aws-xray' );
	}

	/**
	 * Render the flamegraph panel when a sampled profile is available.
	 */
	public function output() {
		$xhprof = null;
		$end_trace = null;
		foreach ( $this->collector->traces as $trace ) {
			if ( $trace['name'] === 'xhprof' ) {
				$xhprof = $trace;
			} elseif ( empty( $trace['parent_id'] ) && empty( $trace['in_progress'] ) ) {
				$end_trace = $trace;
			}
		}

		if ( ! $xhprof ) {
			return;
		}
		?>
		<?php $this->before_non_tabular_output( 'qm-aws-xray-flamegraph' ); ?>
		<caption>
			<h2>
				<?php /* translators: %d = Number of milliseconds */ ?>
				<?php printf( esc_html__( 'Sampled Profile (%dms intervals)', 'aws-xray' ), 5 ) ?>
				<?php if ( isset( $end_trace['metadata']['stats']['object_cache']['time'] ) ) : ?>
					<?php esc_html_e( 'Object Cache Time', 'aws-xray' ); ?>: <?php echo esc_html( round( $end_trace['metadata']['stats']['object_cache']['time'] * 1000 ) ) ?>ms
				<?php endif ?>

				<?php if ( isset( $end_trace['metadata']['stats']['db']['time'] ) ) : ?>
					<?php esc_html_e( 'Database Time', 'aws-xray' ); ?>: <?php echo esc_html( round( $end_trace['metadata']['stats']['db']['time'] * 1000 ) ) ?>ms
				<?php endif ?>

				<?php if ( isset( $end_trace['metadata']['stats']['remote']['time'] ) ) : ?>
					<?php esc_html_e( 'Remote Requests Time', 'aws-xray' ); ?>: <?php echo esc_html( round( $end_trace['metadata']['stats']['remote']['time'] * 1000 ) ) ?>ms
				<?php endif ?>
			</h2>
		</caption>
		<style>
			.aws-xray-flamegraph {
				width: 100%;
			}

			.d3-flame-graph rect {
				stroke: #fff;
			}

			.d3-flame-graph foreignObject {
				cursor: pointer;
			}

			.d3-flame-graph foreignObject:hover {
				background-color: rgba( 255, 255, 255, 0.3 );
			}

			.d3-flame-graph foreignObject div {
				margin: 0 3px;
				color: #000;
				font-size: 10px;
				overflow: hidden;
			}
		</style>
		<div class="aws-xray-flamegraph"><?php echo wp_json_encode( $xhprof ) ?></div>
		<?php

		$this->after_non_tabular_output();
	}

	/**
	 * Add the flamegraph to the X-Ray submenu.
	 *
	 * @param array $menu Query Monitor panel menu.
	 * @return array Menu including the flamegraph panel.
	 */
	public function panel_menu( array $menu ) : array {
		$menu['aws-xray']['children'][] = [
			'title' => __( 'Flamegraph', 'aws-xray' ),
			'id'    => 'query-monitor-aws-xray-flamegraph',
			'href'  => '#qm-aws-xray-flamegraph',
		];
		return $menu;
	}
}
