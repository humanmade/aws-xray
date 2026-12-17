<?php
/**
 * Tests for splitting X-Ray segments.
 */

namespace HM\Platform\XRay; // @codingStandardsIgnoreLine inc directory ok.

use PHPUnit\Framework\TestCase;

/**
 * Test how X-Ray handles traces that exceed the segment size limit.
 */
class Test_Segments extends TestCase {

	/**
	 * Check that an oversized trace yields separate parent and child segments.
	 */
	public function test_get_flattened_segments_from_trace() {
		$segment = [
			'id' => 1,
			'payload' => str_repeat( 'a', 64 * 1024 ),
			'subsegments' => [
				[
					'id' => 2,
					'payload' => str_repeat( 'a', 64 * 1024 ),
				],
			],
		];

		$flattened = get_flattened_segments_from_trace( $segment );
		$this->assertEquals( 2, count( $flattened ) );
	}
}
