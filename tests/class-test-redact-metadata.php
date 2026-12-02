<?php
/**
 * Test coverage for redact_metadata function
 */

namespace HM\Platform\XRay; // @codingStandardsIgnoreLine inc directory ok.

use PHPUnit\Framework\TestCase;

/**
 * Tests for redact_metadata.
 */
class Test_Redact_Metadata extends TestCase {
	/**
	 * Redacts the login password.
	 */
	function test_redact_metadata() {
		$metadata = [
			'$_POST' => [
				'pwd' => 'foobar',
			],
		];

		$redacted = redact_metadata( $metadata );
		$this->assertEquals( 'REDACTED', $redacted['$_POST']['pwd'] );
	}

	/**
	 * Redacts Two Factor form fields.
	 */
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

	/**
	 * Redacts the TOTP key and code sent to the REST API.
	 */
	function test_redact_two_factor_totp_rest_setup() {
		$metadata = [
			'$_SERVER' => [
				'REQUEST_URI' => '/wp-json/two-factor/1.0/totp',
			],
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

	/**
	 * Keeps generic key and code fields on other requests.
	 */
	function test_keeps_key_and_code_on_other_requests() {
		$metadata = [
			'$_SERVER' => [
				'REQUEST_URI' => '/wp-admin/admin-ajax.php',
			],
			'$_POST' => [
				'key'  => 'foo',
				'code' => 'bar',
			],
		];

		$redacted = redact_metadata( $metadata );
		$this->assertEquals( 'foo', $redacted['$_POST']['key'] );
		$this->assertEquals( 'bar', $redacted['$_POST']['code'] );
	}
}
