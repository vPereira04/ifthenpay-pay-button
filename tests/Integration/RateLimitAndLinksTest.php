<?php
/**
 * The rate limiter's counting and the result link's expiry.
 *
 * @package Ifthenpay\PayButton
 */

declare(strict_types=1);

namespace Ifthenpay\PayButton\Tests\Integration;

use Ifthenpay\PayButton\Api\ReturnHandler;
use Ifthenpay\PayButton\Security\RateLimiter;
use PHPUnit\Framework\TestCase;

/**
 * Hits are counted exactly, and a result link only works until its expiry.
 */
final class RateLimitAndLinksTest extends TestCase {

	/**
	 * The counter lives in the site's options table, which the suite's test prefix doesn't have; this test borrows the real one.
	 */
	protected function setUp(): void {
		global $wpdb, $table_prefix;

		$wpdb->set_prefix( $table_prefix );
	}

	/**
	 * Back to the test prefix for the other tests.
	 */
	protected function tearDown(): void {
		global $wpdb;

		$wpdb->set_prefix( 'iftptest_' );
	}

	/**
	 * The limit holds exactly: N hits pass, the next one is refused.
	 */
	public function test_limit_is_exact(): void {
		$key = 'iftp_btn_test_' . wp_generate_password( 8, false );

		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertFalse( RateLimiter::exceeded( $key, 3, 60 ), 'hit ' . $i );
		}

		$this->assertTrue( RateLimiter::exceeded( $key, 3, 60 ) );
	}

	/**
	 * Behind a proxy the forwarded header counts only once the site opts in.
	 */
	public function test_forwarded_header_needs_opt_in(): void {
		$_SERVER['REMOTE_ADDR']          = '10.0.0.1';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9, 10.0.0.1';

		$this->assertSame( '10.0.0.1', RateLimiter::client_ip() );

		add_filter( 'iftp_btn_client_ip_header', static fn(): string => 'HTTP_X_FORWARDED_FOR' );
		$this->assertSame( '203.0.113.9', RateLimiter::client_ip() );

		$_SERVER['HTTP_X_FORWARDED_FOR'] = 'not an address';
		$this->assertSame( '10.0.0.1', RateLimiter::client_ip() );

		unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );
		remove_all_filters( 'iftp_btn_client_ip_header' );
	}

	/**
	 * A fresh link works, an expired one doesn't, and the expiry can't be moved.
	 */
	public function test_result_link_expires(): void {
		$sig = ReturnHandler::result_signature( 'IFTP_ABC' );

		$this->assertTrue( ReturnHandler::result_signature_valid( 'IFTP_ABC', $sig ) );
		$this->assertFalse( ReturnHandler::result_signature_valid( 'IFTP_OTHER', $sig ) );

		$expired = ReturnHandler::result_signature( 'IFTP_ABC', time() - 5 );
		$this->assertFalse( ReturnHandler::result_signature_valid( 'IFTP_ABC', $expired ) );

		$hash   = explode( '.', $expired )[1];
		$forged = ( time() + 9999 ) . '.' . $hash;
		$this->assertFalse( ReturnHandler::result_signature_valid( 'IFTP_ABC', $forged ) );
		$this->assertFalse( ReturnHandler::result_signature_valid( 'IFTP_ABC', 'garbage' ) );
	}
}
