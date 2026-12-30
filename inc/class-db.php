<?php
/**
 * Database query tracing for AWS X-Ray.
 */

namespace HM\Platform\XRay;

use wpdb;

/**
 * Record query timings while WordPress runs database queries.
 */
class DB extends wpdb {

	/**
	 * Total time spent running queries, in seconds.
	 *
	 * @var int|float
	 */
	public $time_spent = 0;

	/**
	 * Run a query and record its duration and any database error.
	 *
	 * @param string $query SQL query to execute.
	 * @return int|bool Number of rows selected or affected, true for schema changes, or false on error.
	 */
	public function query( $query ) {
		$start = microtime( true );
		$result = parent::query( $query );
		$end = microtime( true );
		if ( function_exists( __NAMESPACE__ . '\\trace_wpdb_query' ) ) {
			trace_wpdb_query( $query, $start, $end, $result === false ? $this->last_error : null );
		}
		$this->time_spent += $end - $start;
		return $result;
	}

	/**
	 * Identify the callers of the current query, excluding this database wrapper.
	 *
	 * @return string Comma-separated list of calls.
	 */
	public function get_caller() {
		return $this->wp_debug_backtrace_summary( __CLASS__ );
	}

	/**
	 * Summarise the call stack for a database query.
	 *
	 * @link https://core.trac.wordpress.org/ticket/19589
	 *
	 * @param string|null $ignore_class Class whose method calls to omit.
	 * @param int         $skip_frames  Number of additional stack frames to skip.
	 * @param bool        $pretty       Whether to format the calls as a comma-separated string.
	 * @return string|array Calls in chronological order as a string, or most recent first as an array.
	 */
	public function wp_debug_backtrace_summary( $ignore_class = null, $skip_frames = 0, $pretty = true ) {
		if ( version_compare( PHP_VERSION, '5.2.5', '>=' ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
			$trace = debug_backtrace( false );
		} else {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
			$trace = debug_backtrace();
		}

		$caller      = [];
		$check_class = ! is_null( $ignore_class );
		$skip_frames++; // Skip this method.

		foreach ( $trace as $call ) {
			if ( $skip_frames > 0 ) {
				$skip_frames--;
			} elseif ( isset( $call['class'] ) ) {
				if ( $check_class && $ignore_class === $call['class'] ) {
					continue;
				}

				$caller[] = "{$call['class']}{$call['type']}{$call['function']}";
			} else {
				if ( in_array( $call['function'], [ 'do_action', 'apply_filters' ], true ) ) {
					$caller[] = "{$call['function']}('{$call['args'][0]}')";
				} elseif ( in_array( $call['function'], [ 'include', 'include_once', 'require', 'require_once' ], true ) ) {
					$caller[] = $call['function'] . "('" . str_replace( [ WP_CONTENT_DIR, ABSPATH ], '', $call['args'][0] ) . "')";
				} else {
					$caller[] = $call['function'];
				}
			}
		}
		if ( $pretty ) {
			return join( ', ', array_reverse( $caller ) );
		} else {
			return $caller;
		}
	}
}
