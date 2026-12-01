<?php

namespace HM\Platform\XRay; // @codingStandardsIgnoreLine inc directory ok.

use PHPUnit\Framework\TestCase;

class Test_Redact_Metadata extends TestCase {
	function test_redact_metadata() {
		$metadata = [
			'$_POST' => [
				'pwd' => 'foobar',
			],
		];

		$redacted = redact_metadata( $metadata );
		$this->assertEquals( 'REDACTED', $redacted['$_POST']['pwd'] );
	}

	function test_redact_two_factor_codes() {
		$keys = [
			'authcode',
			'two-factor-email-code',
			'two-factor-backup-code',
			'two-factor-totp-authcode',
			'two-factor-totp-key',
		];
		$metadata = [
			'$_POST' => array_fill_keys( $keys, '123456' ) + [ 'log' => 'admin' ],
		];

		$redacted = redact_metadata( $metadata );
		foreach ( $keys as $key ) {
			$this->assertEquals( 'REDACTED', $redacted['$_POST'][ $key ], $key );
		}
		$this->assertEquals( 'admin', $redacted['$_POST']['log'] );
	}

	function test_redact_two_factor_totp_rest_setup() {
		$metadata = [
			'$_POST' => [
				'user_id' => '1',
				'key'     => 'PRCUONRZ',
				'code'    => '123456',
			],
		];

		$redacted = redact_metadata( $metadata );
		$this->assertEquals( 'REDACTED', $redacted['$_POST']['key'] );
		$this->assertEquals( 'REDACTED', $redacted['$_POST']['code'] );
		$this->assertEquals( '1', $redacted['$_POST']['user_id'] );
	}
}
