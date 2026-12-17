<?php
/**
 * AWS XRay main functionality.
 *
 * phpcs:disable Squiz.Commenting.FunctionComment.MissingParamComment, HM.Security.ValidatedSanitizedInput, HM.Security.NonceVerification
 */

namespace HM\Platform\XRay;

use ExcimerProfiler;
use GuzzleHttp\TransferStats;
use WP_Object_Cache;

const SAMPLE_INTERVAL = 0.005; // seconds.

/**
 * Set initial values and register handlers
 */
function bootstrap() {
	$GLOBALS['hm_platform_xray_errors'] = [];

	global $hm_platform_xray_start_time, $hm_platform_xray_start_rusage;
	if ( ! $hm_platform_xray_start_time ) {
		$hm_platform_xray_start_time = microtime( true );
		$hm_platform_xray_start_rusage = getrusage();
	}

	if ( ! defined( 'AWS_XRAY_DAEMON_IP_ADDRESS' ) ) {
		define( 'AWS_XRAY_DAEMON_IP_ADDRESS', '127.0.0.1' );
	}

	if ( use_excimer() ) {
		$excimer = get_excimer_profiler();
		$excimer->setEventType( EXCIMER_REAL );
		$excimer->setPeriod( SAMPLE_INTERVAL );
		$excimer->start();
	} elseif ( function_exists( 'xhprof_sample_enable' ) ) {
		ini_set( 'xhprof.sampling_interval', SAMPLE_INTERVAL * 1000000 ); // @codingStandardsIgnoreLine
		xhprof_sample_enable(); // @codingStandardsIgnoreLine
	}

	if ( function_exists( 'add_action' ) ) {
		// Hook X-Ray into the 'shutdown' action if possible. This allows plugins to control the
		// load order of shutdown functions as they can use the action's priority argument.
		add_action( 'shutdown', __NAMESPACE__ . '\\on_shutdown_action' );
	}

	// As well as using the shutdown action, we register as "direct" shutdown function in the event
	// that the 'shutdown' action is never registered (such as requests that hit advanced-cache.php),
	// of is the add_action API is not yet available.
	register_shutdown_function( __NAMESPACE__ . '\\on_shutdown' );

	$current_error_handler = set_error_handler( function () use ( &$current_error_handler ) { // @codingStandardsIgnoreLine
		call_user_func_array( __NAMESPACE__ . '\\error_handler', func_get_args() );
		if ( $current_error_handler ) {
			return call_user_func_array( $current_error_handler, func_get_args() );
		}
		// Return false from this function, so the normal PHP error handling is still performed.
		return false;
	});

	send_trace_to_daemon( get_in_progress_trace() );
}

/**
 * Shutdown callback to process the trace once everything has finished.
 *
 * This is called by the 'shutdown' WordPress action.
 */
function on_shutdown_action() {
	$use_fastcgi_finish_request = function_exists( 'fastcgi_finish_request' );
	if ( function_exists( 'apply_filters' ) ) {
		$use_fastcgi_finish_request = apply_filters( 'aws_xray.use_fastcgi_finish_request', $use_fastcgi_finish_request );
	}

	if ( $use_fastcgi_finish_request ) {
		fastcgi_finish_request();
	}

	// Check if we were shut down by an error.
	$last_error = error_get_last();
	if ( $last_error ) {
		call_user_func_array( __NAMESPACE__ . '\\error_handler', array_values( $last_error ) );
	}

	$profile = get_xray_profile();
	if ( $profile ) {
		send_trace_to_daemon( $profile );
	}

	send_trace_to_daemon( get_end_trace() );
	$object_cache_trace = get_object_cache_trace();
	if ( $object_cache_trace ) {
		send_trace_to_daemon( $object_cache_trace );
	}
}

/**
 * Shutdown callback that is triggered via register_shutdown_function.
 *
 * In some cases the on_shutdown_action() function will not be called, so we have
 * this failsafe shutdown function to catch any cases where on_shutdown_action() is not called.
 */
function on_shutdown() {
	// If we shutdown before the plugin API has loaded, return early.
	if ( ! function_exists( 'has_action' ) ) {
		on_shutdown_action();
		return;
	}
	// If the "shutdown_action_hook" function has not been registered
	// to the shutdown action, call it now.
	if ( has_action( 'shutdown', __NAMESPACE__ . '\\on_shutdown_action' ) === false ) {
		on_shutdown_action();
		return;
	}

	// It's possible the script is shutting down before register_shutdown_function( 'shutdown_action_hook' )
	// has been called by WordPress. There's no way to check if this callback has been registered, so we use a heuristic that
	// get_locale() has been defined, which happens just after WordPress calls register_shutdown_function.
	if ( ! function_exists( 'get_locale' ) ) {
		on_shutdown_action();
		return;
	}
}

/**
 * Error handler
 *
 * @param integer $errno
 * @param string $errstr
 * @param string|null $errfile
 * @param int|null $errline
 * @return boolean
 */
function error_handler( int $errno, string $errstr, ?string $errfile = null, ?int $errline = null ) : bool {
	global $hm_platform_xray_errors;

	$hm_platform_xray_errors[] = compact( 'errno', 'errstr', 'errfile', 'errline' );
	// Allow other error reporting too.
	return false;
}

/**
 * Filter all queries via wpdb to add the filter.
 *
 * @param string $query
 * @return string
 */
function filter_mysql_query( $query ) {
	// Don't add Trace ID to SELECT queries as they will MISS in the MysQL query cache.
	if ( stripos( ltrim( $query, ' \t\n\r\0\x0B(' ), 'SELECT' ) === 0 ) {
		return $query;
	}
	$query .= ' # Trace ID: ' . get_root_trace_id();
	return $query;
}

/**
 * Trace an HTTP request.
 *
 * @param string $url
 * @param array $headers
 * @param mixed $data
 * @param string $method
 * @param array $options
 *
 * @return string
 */
function trace_requests_request( $url, $headers, $data, $method, $options ) {
	$domain = parse_url( $url, PHP_URL_HOST ); // @codingStandardsIgnoreLine
	$trace = [
		'name'       => $domain,
		'id'         => bin2hex( random_bytes( 8 ) ),
		'trace_id'   => get_root_trace_id(),
		'parent_id'  => get_main_trace_id(),
		'type'       => 'subsegment',
		'start_time' => microtime( true ),
		'namespace'  => 'remote',
		'http'       => [
			'request'    => [
				'method'          => $method,
				'url'             => $url,
				'user_agent'      => $options['useragent'],
			],
		],
		'in_progress' => true,
	];
	send_trace_to_daemon( $trace );
	$on_complete = function ( $response ) use ( &$trace, &$on_complete ) {
		global $xray_time_spent_in_remote_requests;
		remove_action( 'http_api_debug', $on_complete );
		$trace['in_progress'] = false;
		$trace['end_time'] = microtime( true );

		$xray_time_spent_in_remote_requests += $trace['end_time'] - $trace['end_time'];

		if ( is_wp_error( $response ) ) {
			$trace['fault'] = true;
			$trace['cause'] = [
				'exceptions' => [
					[
						'id' => bin2hex( random_bytes( 8 ) ),
						'message' => sprintf( '%s (%s)', $response->get_error_message(), $response->get_error_code() ),
					],
				],
			];
		} else {
			$trace['http']['response'] = [
				'status' => $response['response']['code'],
			];
		}

		send_trace_to_daemon( $trace );
		return $response;
	};
	add_action( 'http_api_debug', $on_complete );

	return $url;
}

/**
 * Trace a DB query.
 *
 * @param string $query
 * @param float $start_time
 * @param float $end_time
 * @param boolean $errored
 * @param string|null $host
 *
 * @return void
 */
function trace_wpdb_query( string $query, float $start_time, float $end_time, $errored, $host = null ) {
	// Truncate long query to ensure it does not exceed max limit.
	$query = truncate_value( $query );

	$trace = [
		'name'       => $host ?: DB_HOST,
		'id'         => bin2hex( random_bytes( 8 ) ),
		'trace_id'   => get_root_trace_id(),
		'parent_id'  => get_main_trace_id(),
		'type'       => 'subsegment',
		'start_time' => $start_time,
		'end_time'   => $end_time,
		'namespace'  => 'remote',
		'sql'        => [
			'user'            => DB_USER,
			'url'             => $host ?: DB_HOST,
			'database_type'   => 'mysql',
			'sanitized_query' => $query,
		],
		'in_progress' => false,
	];
	if ( $errored ) {
		$trace['fault'] = true;
		$trace['cause'] = [
			'exceptions' => [
				[
					'id' => bin2hex( random_bytes( 8 ) ),
					'message' => $errored,
				],
			],
		];
	}
	send_trace_to_daemon( $trace );
}

/**
 * Send a XRay trace document to AWS using the local daemon running on port 2000.
 *
 * @param array $trace
 */
function send_trace_to_daemon( array $trace ) {
	if ( function_exists( 'apply_filters' ) ) {
		/**
		 * Filters the X-Ray Segment trace before sending it to the daemon.
		 *
		 * @param array $trace The associative array of trace data.
		 */
		$trace = apply_filters( 'aws_xray.trace_to_daemon', $trace );
	}

	if ( function_exists( 'do_action' ) ) {
		do_action( 'aws_xray.send_trace_to_daemon', $trace );
	}

	$header = '{"format": "json", "version": 1}';
	$messages = get_flattened_segments_from_trace( $trace );
	$socket   = socket_create( AF_INET, SOCK_DGRAM, SOL_UDP );
	foreach ( $messages as $message ) {
		$string = $header . "\n" . json_encode( $message ); // @codingStandardsIgnoreLine wp_json_encode not available.
		$sent_bytes = socket_sendto( $socket, $string, mb_strlen( $string ), 0, AWS_XRAY_DAEMON_IP_ADDRESS, 2000 );
		if ( $sent_bytes === false ) {
			$error = socket_last_error( $socket );
			trigger_error( sprintf( 'Error sending trace to X-Ray daemon, due to error %d (%s) with trace: %s', $error, socket_strerror( $error ), $string ) ); // @codingStandardsIgnoreLine trigger_error ok
		}
	}

	socket_close( $socket );
}

/**
 * To handle traces larger than 64kb we have to flatted out the array of subsegments when required.
 *
 * @param array $trace
 */
function get_flattened_segments_from_trace( array $trace ) : array {
	$max_size = 63 * 1024; // 63 KB, leaving room for UDP headers etc.
	$segments = [];
	$size = mb_strlen( json_encode( $trace ) ); // @codingStandardsIgnoreLine wp_json_encode not available.
	if ( empty( $trace['subsegments'] ) || $size < $max_size ) {
		// Truncate values until the trace is small enough to deliver.
		$trace = truncate_trace( $trace, $size );
		return [ $trace ];
	}

	$subsegments = $trace['subsegments'];
	unset( $trace['subsegments'] );
	$segments[] = $trace;

	foreach ( $subsegments as $subsegment ) {
		$subsegment['parent_id'] = $trace['id'];
		$subsegment['trace_id'] = get_root_trace_id();
		$subsegment['type'] = 'subsegment';
		$segments = array_merge( $segments, get_flattened_segments_from_trace( $subsegment ) );
	}

	return $segments;
}

/**
 * Get the root trace ID for the request
 */
function get_root_trace_id() : string {
	static $trace_id;
	if ( $trace_id ) {
		return $trace_id;
	}
	if ( isset( $_SERVER['HTTP_X_AMZN_TRACE_ID'] ) ) {
		$traces = explode( ';', $_SERVER['HTTP_X_AMZN_TRACE_ID'] );
		$traces = array_reduce(
			$traces, function ( $traces, $trace ) {
				$parts = explode( '=', $trace );
				$traces[ $parts[0] ] = $parts[1];
				return $traces;
			}, []
		);

		if ( isset( $traces['Self'] ) ) {
			$trace_id = $traces['Self'];
		} elseif ( isset( $traces['Root'] ) ) {
			$trace_id = $traces['Root'];
		}
	}

	if ( ! $trace_id ) {
		$trace_id = '1-' . dechex( time() ) . '-' . bin2hex( random_bytes( 12 ) );
	}

	return $trace_id;
}

/**
 * Provide a main trace ID.
 *
 * @return string
 */
function get_main_trace_id() : string {
	static $id;
	if ( $id ) {
		return $id;
	}
	$id = bin2hex( random_bytes( 8 ) );
	return $id;
}

/**
 * Get the initial in progress trace for the start of the main segment.
 * NOTE: This function is run before WordPress is bootstrapped, so don't use
 * any WordPress functions here.
 */
function get_in_progress_trace() : array {
	global $hm_platform_xray_start_time;
	$trace = [
		'name'       => defined( 'HM_ENV' ) ? HM_ENV : 'local',
		'id'         => get_main_trace_id(),
		'trace_id'   => get_root_trace_id(),
		'start_time' => (float) $_SERVER['REQUEST_TIME_FLOAT'] ?? $hm_platform_xray_start_time,
		'service'    => [
			'version' => defined( 'HM_DEPLOYMENT_REVISION' ) ? HM_DEPLOYMENT_REVISION : 'dev',
		],
		'origin'     => 'AWS::EC2::Instance',
		'http'       => [
			'request' => [
				'method'    => $_SERVER['REQUEST_METHOD'],
				'url'       => ( empty( $_SERVER['HTTPS'] ) ? 'http' : 'https' ) . '://' . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'],
				'client_ip' => $_SERVER['REMOTE_ADDR'],
				'user_agent' => $_SERVER['HTTP_USER_AGENT'],
			],
		],
		'in_progress' => true,
	];
	$metadata = [
		'$_GET'     => $_GET,
		'$_POST'    => $_POST,
		'$_COOKIE'  => $_COOKIE,
		'$_SERVER'  => $_SERVER,
		'response' => [],
	];
	$trace['metadata'] = redact_metadata( $metadata );

	$annotations = [];

	if ( isset( $_SERVER['REQUEST_TIME_FLOAT'] ) && isset( $_SERVER['NGINX_REQUEST_TIME'] ) ) {
		$annotations['fpmQueueTime'] = $_SERVER['REQUEST_TIME_FLOAT'] - $_SERVER['NGINX_REQUEST_TIME'];
	}
	$trace['annotations'] = $annotations;

	return $trace;
}

/**
 * Get the final trace for the main segment.
 */
function get_end_trace() : array {
	global $hm_platform_xray_start_time, $hm_platform_xray_start_rusage, $hm_platform_xray_errors;
	if ( ! $hm_platform_xray_errors ) {
		$hm_platform_xray_errors = [];
	}
	$error_numbers        = _pluck( $hm_platform_xray_errors, 'errno' );
	$is_fatal             = in_array( E_ERROR, $error_numbers, true );
	$has_non_fatal_errors = $error_numbers && ! ! array_diff( [ E_ERROR ], $error_numbers );
	$user                 = function_exists( 'get_current_user_id' ) ?? get_current_user_id();

	$stats = [
		'object_cache' => get_object_cache_stats(),
		'db'           => get_wpdb_stats(),
		'remote'       => get_remote_requests_stats(),
	];

	if ( $hm_platform_xray_start_rusage ) {
		$end_usage = getrusage();

		// ru_utime/ru_stime are "timevalue" structs, consisting of an int seconds (tv_sec) and an int microseconds (tv_usec).
		// We need to assemble these into floats. We perform the diff maths *before* division to avoid rounding errors.
		$user_sec = $end_usage['ru_utime.tv_sec'] - $hm_platform_xray_start_rusage['ru_utime.tv_sec'];
		$user_usec = $end_usage['ru_utime.tv_usec'] - $hm_platform_xray_start_rusage['ru_utime.tv_usec'];
		$user_total = $user_sec + ( $user_usec / 1000000 );
		$sys_sec = $end_usage['ru_stime.tv_sec'] - $hm_platform_xray_start_rusage['ru_stime.tv_sec'];
		$sys_usec = $end_usage['ru_stime.tv_usec'] - $hm_platform_xray_start_rusage['ru_stime.tv_usec'];
		$sys_total = $sys_sec + ( $sys_usec / 1000000 );

		$stats['cpu'] = [
			'user_time' => $user_total,
			'sys_time' => $sys_total,
			'total_time' => $user_total + $sys_total,
		];
	}

	$trace = [
		'name'       => defined( 'HM_ENV' ) ? HM_ENV : 'local',
		'id'         => get_main_trace_id(),
		'trace_id'   => get_root_trace_id(),
		'start_time' => (float) $_SERVER['REQUEST_TIME_FLOAT'] ?? $hm_platform_xray_start_time,
		'end_time'   => microtime( true ),
		'user'       => $user,
		'service'    => [
			'version' => defined( 'HM_DEPLOYMENT_REVISION' ) ? HM_DEPLOYMENT_REVISION : 'dev',
		],
		'origin'     => 'AWS::EC2::Instance',
		'http'       => [
			'request' => [
				'method'    => $_SERVER['REQUEST_METHOD'],
				'url'       => ( empty( $_SERVER['HTTPS'] ) ? 'http' : 'https' ) . '://' . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'],
				'client_ip' => $_SERVER['REMOTE_ADDR'],
				'user_agent' => $_SERVER['HTTP_USER_AGENT'],
			],
			'response' => [
				'status' => http_response_code(),
			],
		],
		'fault' => $is_fatal,
		'error' => $has_non_fatal_errors,
		'cause' => $hm_platform_xray_errors ? [
			'exceptions' => array_map(
				function ( $error ) {
						return [
							'message' => $error['errstr'],
							'type' => get_error_type_for_error_number( $error['errno'] ),
							'stack' => [
								[
									'path' => $error['errfile'],
									'line' => $error['errline'],
								],
							],
						];
				}, array_values( $hm_platform_xray_errors )
			),
		] : null,
		'in_progress' => false,
	];

	$metadata = [
		'$_GET'        => $_GET,
		'$_POST'       => $_POST,
		'$_COOKIE'     => $_COOKIE,
		'$_SERVER'     => $_SERVER,
		'response'     => [
			'headers' => headers_list(),
		],
		'stats'     => $stats,
	];

	$annotations = [
		'memoryUsage' => memory_get_peak_usage() / 1048576, // Convert bytes to mb.
	];

	if ( isset( $_SERVER['REQUEST_TIME_FLOAT'] ) && isset( $_SERVER['NGINX_REQUEST_TIME'] ) ) {
		$annotations['fpmQueueTime'] = $_SERVER['REQUEST_TIME_FLOAT'] - $_SERVER['NGINX_REQUEST_TIME'];
	}

	$trace['metadata'] = redact_metadata( $metadata );
	$trace['annotations'] = $annotations;
	return $trace;
}

/**
 * Get callstack frames from the chosen sampling profiler.
 *
 * @return array
 */
function get_xray_profile() : array {
	if ( use_excimer() ) {
		$trace = array_map( __NAMESPACE__ . '\\get_xray_segmant_for_trace', get_excimer_profile() );
	} else {
		$trace = array_map( __NAMESPACE__ . '\\get_xray_segmant_for_trace', get_xhprof_profile() );
	}

	if ( ! $trace ) {
		return [];
	}

	$trace = $trace[0];
	$trace['trace_id'] = get_root_trace_id();
	$trace['name'] = 'xhprof';
	$trace['parent_id'] = get_main_trace_id();
	$trace['type'] = 'subsegment';
	$trace['in_progress'] = false;

	return $trace;
}

/**
 * Get XRay segment for trace.
 *
 * @param mixed $item
 *
 * @return array
 */
function get_xray_segmant_for_trace( $item ) : array {
	return [
		'name'        => preg_replace( '~[^\\w\\s_\\.:/%&#=+\\\\\\-@]~u', '', $item->name ),
		'subsegments' => array_map( __FUNCTION__, $item->children ),
		'id'          => bin2hex( random_bytes( 8 ) ),
		'start_time'  => $item->start_time,
		'end_time'    => $item->end_time,
	];
}

/**
 * Get callstack frames from Excimer.
 *
 * @return array
 */
function get_excimer_profile() : array {
	global $hm_platform_xray_start_time;
	$excimer = get_excimer_profiler();
	$end_time = microtime( true );
	$excimer->stop();
	$trace = $excimer->flush();
	$frames = explode( "\n", $trace->formatCollapsed() );
	$sample_interval = SAMPLE_INTERVAL;
	$time = $hm_platform_xray_start_time;

	$nodes = [];

	foreach ( $frames as $call_stack ) {
		if ( ! $call_stack ) {
			continue;
		}
		// Format of callstack is `call1;call2 2` for e.g. 2 frames. This differs from XHProf,
		// which will typically output a single frame per line.
		$call_stack = explode( ';', trim( $call_stack, ';' ) );

		// Split the last item into the frame count and replace the last item with the callstack without
		// the frame count.
		$last = $call_stack[ count( $call_stack ) - 1 ];
		$last = explode( ' ', $last );
		$call_stack[ count( $call_stack ) - 1 ] = $last[0];
		$frame_count = $last[1] ?? 1;

		$nodes = add_children_to_nodes( $nodes, $call_stack, (float) $time, $sample_interval * $frame_count );
		$time += $sample_interval;
	}

	return [
		(object) [
			'name'       => 'main()',
			'value'      => 1,
			'children'   => $nodes,
			'start_time' => $hm_platform_xray_start_time,
			'end_time'   => $end_time,
		],
	];
}

/**
 * Get callstack frames from XHProf.
 *
 * @return array
 */
function get_xhprof_profile() : array {
	if ( ! function_exists( 'xhprof_sample_disable' ) ) {
		return [];
	}

	global $hm_platform_xray_start_time;
	$end_time = microtime( true );

	$stack = xhprof_sample_disable();
	if ( ! $stack ) {
		return [];
	}
	$sample_interval = (int) ini_get( 'xhprof.sampling_interval' );
	$max_frames = 1000;

	// Trim to stack to have a theoretical maximum, essentially reducing the resolution.
	if ( count( $stack ) > $max_frames ) {
		$pluck_every_n = ceil( count( $stack ) / $max_frames );
		$sample_interval = ceil( $sample_interval * $pluck_every_n );

		$stack = array_filter(
			$stack, function ( $value ) use ( $pluck_every_n ) : bool {
				static $frame_number = -1;
				$frame_number++;
				return $frame_number % $pluck_every_n === 0;
			}
		);
	}

	$time_seconds = $sample_interval / 1000000;

	$nodes = [
		(object) [
			'name'       => 'main()',
			'value'      => 1,
			'children'   => [],
			'start_time' => $hm_platform_xray_start_time,
			'end_time'   => $hm_platform_xray_start_time, // End time will be set in add_children_to_nodes as each child node's time bubbles up to the parent.
		],
	];

	foreach ( $stack as $time => $call_stack ) {
		$call_stack = explode( '==>', $call_stack );
		$nodes = add_children_to_nodes( $nodes, $call_stack, (float) $time, $time_seconds );
	}

	return $nodes;
}

/**
 * Accepts [ Node, Node ], [ main, wp-settings, sleep ].
 *
 * @param array $nodes
 * @param array $children
 * @param float $sample_time
 * @param float $sample_duration
 *
 * @return array
 */
function add_children_to_nodes( array $nodes, array $children, float $sample_time, float $sample_duration ) : array {
	$last_node = $nodes ? $nodes[ count( $nodes ) - 1 ] : null;
	$this_child = $children[0];

	// If this item is the same as the previous, then the call was still in
	// progress. Increase the existing node by one more sample duration.
	if ( $last_node && $last_node->name === $this_child ) {
		$node            = $last_node;
		$node->value    += ( $sample_duration / 1000 );
		$node->end_time += $sample_duration;
	} else {
		// Not the same, so add a new node.
		$nodes[] = $node = (object) [  // @codingStandardsIgnoreLine
			'name'       => $this_child,
			'value'      => $sample_duration / 1000,
			'children'   => [],
			'start_time' => $sample_time,
			'end_time'   => $sample_time + $sample_duration,
		];
	}
	if ( count( $children ) > 1 ) {
		$node->children = add_children_to_nodes( $node->children, array_slice( $children, 1 ), $sample_time, $sample_duration );
	}

	return $nodes;

}

/**
 * Translates an error number into its textual representation.
 *
 * @param int $type Error number.
 *
 * @return string
 */
function get_error_type_for_error_number( $type ) : string {
	switch ( $type ) {
		case E_ERROR:
			return 'E_ERROR';
		case E_WARNING:
			return 'E_WARNING';
		case E_PARSE:
			return 'E_PARSE';
		case E_NOTICE:
			return 'E_NOTICE';
		case E_CORE_ERROR:
			return 'E_CORE_ERROR';
		case E_CORE_WARNING:
			return 'E_CORE_WARNING';
		case E_COMPILE_ERROR:
			return 'E_COMPILE_ERROR';
		case E_COMPILE_WARNING:
			return 'E_COMPILE_WARNING';
		case E_USER_ERROR:
			return 'E_USER_ERROR';
		case E_USER_WARNING:
			return 'E_USER_WARNING';
		case E_USER_NOTICE:
			return 'E_USER_NOTICE';
		case 2048: // E_STRICT is deprecated in PHP8.4.
			return 'E_STRICT';
		case E_RECOVERABLE_ERROR:
			return 'E_RECOVERABLE_ERROR';
		case E_DEPRECATED:
			return 'E_DEPRECATED';
		case E_USER_DEPRECATED:
			return 'E_USER_DEPRECATED';
	}
	return '';
}

/**
 * When a PHP error is going to be sent to CloudWatch, append the X-Ray
 * Trace ID to it, so error logs can be tied to Xray.
 *
 * @param array $error
 * @return array
 */
function on_cloudwatch_error_handler_error( array $error ) : array {
	$error['trace_id'] = get_root_trace_id();
	return $error;
}

/**
 * Partial extraction from wp_list_pluck. Extracted in the event the function
 * hasn't yet been defined, such as when there is a fatal early in the boot
 * process.
 *
 * @param mixed $list
 * @param text $field
 *
 * @return array
 */
function _pluck( $list, $field ) {
	/*
		* When index_key is not set for a particular item, push the value
		* to the end of the stack. This is how array_column() behaves.
		*/
	$newlist = [];
	foreach ( $list as $key => $value ) {
		if ( is_object( $value ) ) {
			$newlist[ $key ] = $value->$field;
		} else {
			$newlist[ $key ] = $value[ $field ];
		}
	}

	return $newlist;
}

/**
 * Add an 'on_stats' param to all Guzzle requests send via the AWS SDK.
 *
 * This enabled aws-xray to get data on all requests send with the SDK and report them
 * as remote requests.
 *
 * @param array $params
 * @return array
 */
function on_hm_platform_aws_sdk_params( array $params ) : array {
	$params['http']['on_stats'] = __NAMESPACE__ . '\\on_aws_guzzle_request_stats';
	return $params;
}

/**
 * Callback function for GuzzleHTTP's `on_stats` param.
 *
 * This allows us to send all AWS SDK requests to xray.
 *
 * @param TransferStats $stats
 */
function on_aws_guzzle_request_stats( TransferStats $stats ) {
	global $xray_time_spent_in_remote_requests;
	$xray_time_spent_in_remote_requests += $stats->getHandlerStat( 'total_time' );
	$code = $stats->hasResponse() ? $stats->getResponse()->getStatusCode() : null;

	// For some services the header is requestid, for others: request-id.
	$request_id = $stats->hasResponse() ? $stats->getResponse()->getHeader( 'x-amzn-requestid' ) : null;
	if ( ! $request_id ) {
		$stats->hasResponse() ? $stats->getResponse()->getHeader( 'x-amzn-request-id' ) : null;
	}
	$trace = [
		'name'         => $stats->getRequest()->getUri()->getHost(),
		'id'           => bin2hex( random_bytes( 8 ) ),
		'trace_id'     => get_root_trace_id(),
		'parent_id'    => get_main_trace_id(),
		'type'         => 'subsegment',
		'start_time'   => microtime( true ) - $stats->getHandlerStat( 'total_time' ),
		'end_time'     => microtime( true ),
		'namespace'    => 'remote',
		'http'         => [
			'request'     => [
				'method'     => $stats->getRequest()->getMethod(),
				'url'        => $stats->getHandlerStat( 'url' ),
				'user_agent' => $stats->getRequest()->getHeader( 'user-agent' )[0],
			],
			'response'    => [
				'status'     => $code,
			],
		],
		'aws'          => [
			'request_id'  => $request_id[0] ?? null,
			'operation'   => explode( '.', $stats->getRequest()->getHeader( 'x-amz-target' )[0] ?? 'xray.amz-unknown-target' )[1],
		],
		'in_progress'  => false,
		'fault'        => $code > 499,
		'error'        => $code >= 400 && $code <= 499,
	];

	if ( $code >= 400 ) {
		$trace['cause'] = [
			'exceptions' => [
				[
					'id'      => bin2hex( random_bytes( 8 ) ),
					'message' => (string) $stats->getResponse()->getBody(),
				],
			],
		];
	}
	send_trace_to_daemon( $trace );
}

/**
 * Get the WordPress database time usage stats.
 *
 * @return array {
 *     @type int $time
 * }
 */
function get_wpdb_stats() : array {
	global $wpdb;
	$stats = [];

	if ( isset( $wpdb->time_spent ) ) {
		$stats['time'] = $wpdb->time_spent;
	}

	return $stats;
}

/**
 * Get the remote requests time usage stats.
 *
 * @return array {
 *     @type int $time
 * }
 */
function get_remote_requests_stats() {
	global $xray_time_spent_in_remote_requests;
	return [
		'time' => $xray_time_spent_in_remote_requests,
	];
}

/**
 * Get a segment account for all object-cache time.
 *
 * @return array|null
 */
function get_object_cache_trace() : ?array {
	$stats = get_object_cache_stats();
	if ( empty( $stats['time'] ) ) {
		return null;
	}
	global $hm_platform_xray_start_time;
	return [
		'name'        => 'object-cache',
		'id'          => bin2hex( random_bytes( 8 ) ),
		'trace_id'    => get_root_trace_id(),
		'parent_id'   => get_main_trace_id(),
		'type'        => 'subsegment',
		'start_time'  => $hm_platform_xray_start_time,
		'end_time'    => $hm_platform_xray_start_time + $stats['time'],
		'namespace'   => 'remote',
		'in_progress' => false,
	];
}

/**
 * Get the object cache time usage stats.
 *
 * @return array {
 *     @type int $time
 * }
 */
function get_object_cache_stats() : array {
	if ( function_exists( 'Afterburner\ObjectCache\getRequestStats' ) ) {
		$stats = \Afterburner\ObjectCache\getRequestStats();
		global $wp_object_cache;

		// The cache may not have been initialised yet (e.g. shutdown before
		// wp_cache_init()), in which case there are no stats to report.
		if ( ! is_object( $stats ) ) {
			return [];
		}

		if ( isset( $stats->request_cache_hits ) ) {
			$hits = $stats->request_cache_hits;
		} elseif ( isset( $wp_object_cache->cache_hits ) ) {
			$hits = $wp_object_cache->cache_hits;
		} else {
			$hits = 0;
		}

		if ( isset( $stats->request_cache_misses ) ) {
			$misses = $stats->request_cache_misses;
		} elseif ( isset( $wp_object_cache->cache_misses ) ) {
			$misses = $wp_object_cache->cache_misses;
		} else {
			$misses = 0;
		}

		$stats = [
			'remote_calls' => $stats->redis_total_calls,
			// Expected to be in seconds, redis_total_time is in microseconds.
			'time' => $stats->redis_total_time / 1000000,
			'hits' => $hits,
			'misses' => $misses,
			'lru_cache_misses' => $stats->lru_cache_misses,
			'lru_cache_hits' => $stats->lru_cache_hits,
			'lru_cache_items' => $stats->lru_cache_items,
			'lru_cache_size' => $stats->lru_cache_size,
			'redis_bytes_received' => $stats->redis_bytes_received ?? null,
			'redis_bytes_sent' => $stats->redis_bytes_sent ?? null,
		];
		return $stats;
	}
	global $wp_object_cache;
	if ( ! $wp_object_cache || ! $wp_object_cache instanceof WP_Object_Cache ) {
		return [];
	}

	$stats = [];

	if ( isset( $wp_object_cache->cache_hits ) ) {
		$stats['hits'] = $wp_object_cache->cache_hits;
	}

	if ( isset( $wp_object_cache->cache_misses ) ) {
		$stats['misses'] = $wp_object_cache->cache_misses;
	}

	if ( isset( $wp_object_cache->redis_calls ) ) {
		$stats['remote_calls'] = $wp_object_cache->redis_calls;
	}

	if ( isset( $wp_object_cache->redis ) && isset( $wp_object_cache->redis->time_spent ) ) {
		$stats['time'] = $wp_object_cache->redis->time_spent;
	}

	return $stats;
}

/**
 * Redact select metadata from output.
 *
 * @param array $metadata
 *
 * @return array
 */
function redact_metadata( $metadata ) {

	$redact_keys_default = [];
	if ( function_exists( 'apply_filters' ) ) {
		$redact_keys_default = apply_filters( 'aws_xray.redact_metadata_keys', $redact_keys_default );
	}

	// Apache adds a REDIRECT_ prefix to the header on each internal redirect.
	$auth_headers = preg_grep(
		'/^(?:REDIRECT_)*HTTP_(?:PROXY_)?AUTHORIZATION$/D',
		array_keys( $metadata['$_SERVER'] ?? [] )
	);

	$redact_keys_required = [
		'$_SERVER' => array_merge( $auth_headers, [
			'PHP_AUTH_USER',
			'PHP_AUTH_PW',
			'PHP_AUTH_DIGEST',
		] ),
		'$_POST'   => [
			'pwd',
			'pass1',
			'pass2',
			'authcode',
			'two-factor-email-code',
			'two-factor-backup-code',
			'two-factor-totp-authcode',
			'two-factor-totp-key',
		],
	];

	$request_uri = $metadata['$_SERVER']['REQUEST_URI'] ?? '';
	$rest_route = $metadata['$_GET']['rest_route'] ?? '';
	if ( strpos( $request_uri . $rest_route, 'two-factor/1.0/totp' ) !== false ) {
		$redact_keys_required['$_POST'][] = 'key';
		$redact_keys_required['$_POST'][] = 'code';
	}

	$redact_keys = array_merge_recursive( $redact_keys_default, $redact_keys_required );

	$redacted = $metadata;
	foreach ( $redact_keys as $super => $keys ) {
		if ( ! isset( $metadata[ $super ] ) ) {
			continue;
		}

		foreach ( $keys as $key ) {
			if ( isset( $metadata[ $super ][ $key ] ) ) {
				$redacted[ $super ][ $key ] = 'REDACTED';
			}
		}
	}

	if ( function_exists( 'apply_filters' ) ) {
		$redacted = apply_filters( 'aws_xray.redact_metadata', $redacted );
	}

	return $redacted;
}

/**
 * Truncate values in the metadata for a trace.
 *
 * @param array $trace The trace metadata.
 * @param int|null $trace_size Optional full trace size if it has already been calculated.
 * @return array
 */
function truncate_trace( $trace, ?int $trace_size = null ) {
	$max_size = 63 * 1024; // 63 KB, leaving room for UDP headers etc.
	$trace_size = $trace_size ?? mb_strlen( json_encode( $trace ) ); // @codingStandardsIgnoreLine wp_json_encode not available.

	if ( $trace_size <= $max_size ) {
		return $trace;
	}

	// Metadata is currently the only target for truncation.
	if ( ! isset( $trace['metadata'] ) ) {
		return $trace;
	}

	$metadata_size = mb_strlen( json_encode( $trace['metadata'] ) ); // @codingStandardsIgnoreLine wp_json_encode not available.

	// If truncating the metadata won't get us under the size limit then there's no
	// point in further processing.
	if ( $trace_size - $metadata_size > $max_size ) {
		return $trace;
	}

	// Find the amount of bytes we need to restrict metadata values to.
	$metadata_max_size = $max_size - ( $trace_size - $metadata_size );
	$metadata_count = count( $trace['metadata'], COUNT_RECURSIVE );
	$max_value_length = floor( $metadata_max_size / $metadata_count );

	$trace['metadata'] = array_walk_recursive( $trace['metadata'], function ( &$value ) use ( $max_value_length ) {
		$value = truncate_value( $value, max( 0, $max_value_length ) );
	} );

	return $trace;
}

/**
 * Truncate scalar values to given maximum size.
 *
 * @param mixed  $value       Value to truncate.
 * @param int    $max_size    Maximum size in bytes, default 5KB.
 * @param string $replacement String replacement.
 *
 * @return mixed
 */
function truncate_value( $value, int $max_size = 5 * 1024, string $replacement = '…' ) {
	if ( mb_strlen( $value ) < $max_size ) {
		return $value;
	}

	// Truncate query in the middle.
	return substr_replace( (string) $value, $replacement, $max_size / 2, mb_strlen( $value ) - $max_size + strlen( $replacement ) );
}

/**
 * Check whether to use PHP Excimer for profiling.
 *
 * @return boolean
 */
function use_excimer() : bool {
	return class_exists( 'ExcimerProfiler' );
}

/**
 * Get the PHP Excimer profiler object
 *
 * @return ExcimerProfiler
 */
function get_excimer_profiler() : ExcimerProfiler {
	static $excimer = null;
	if ( ! $excimer ) {
		$excimer = new ExcimerProfiler;
	}
	return $excimer;
}
