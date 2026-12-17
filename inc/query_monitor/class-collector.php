<?php
/**
 * X-Ray data collection for Query Monitor.
 */

namespace HM\Platform\XRay\Query_Monitor;

use HM\Platform\XRay;
use QM_Collector;

/**
 * Collect the segment documents sent to X-Ray during this request.
 */
class Collector extends QM_Collector {

	/**
	 * Query Monitor collector ID.
	 *
	 * @var string
	 */
	public $id = 'aws-xray';

	/**
	 * Segment documents in the order they were sent.
	 *
	 * @var array[]
	 */
	public $traces;

	/**
	 * Capture the initial segment and listen for subsequent documents.
	 */
	public function __construct() {
		add_action( 'aws_xray.send_trace_to_daemon', [ $this, 'trace_sent_to_daemon' ] );

		// X-Ray sent the initial segment before Query Monitor registered this collector.
		$this->trace_sent_to_daemon( XRay\get_in_progress_trace() );
	}

	/**
	 * Keep a copy of a segment for the Query Monitor panels.
	 *
	 * @param array $trace Segment document sent to the X-Ray daemon.
	 */
	public function trace_sent_to_daemon( array $trace ) {
		$this->traces[] = $trace;
	}
}
