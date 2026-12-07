<?php
/**
 * How many limited-spot starts one client gets on one button in an hour.
 *
 * @package Ifthenpay\PayButton
 */

declare(strict_types=1);

namespace Ifthenpay\PayButton\Tests\Integration;

use Ifthenpay\PayButton\Buttons\Button;
use Ifthenpay\PayButton\Checkout\CheckoutService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * An unpaid start holds its spots for days, so the same client mustn't be able to take a button's spots by starting again and again.
 */
final class SpotHoldLimitTest extends TestCase {

	/**
	 * The counter lives in the site's options table, which the suite's test prefix doesn't have; this test borrows the real one.
	 */
	protected function setUp(): void {
		global $wpdb, $table_prefix;

		$wpdb->set_prefix( $table_prefix );

		$_SERVER['REMOTE_ADDR'] = '198.51.100.' . wp_rand( 1, 250 );
	}

	/**
	 * Back to the test prefix, and the filter off.
	 */
	protected function tearDown(): void {
		global $wpdb;

		remove_all_filters( 'iftp_btn_hold_limit' );
		$wpdb->set_prefix( 'iftptest_' );
	}

	/**
	 * Asks the private check without building the whole service, which it doesn't need.
	 *
	 * @param int $button_id The button's ID.
	 */
	private function used_up( int $button_id ): bool {
		$service = ( new \ReflectionClass( CheckoutService::class ) )->newInstanceWithoutConstructor();
		$method  = new ReflectionMethod( CheckoutService::class, 'holds_used_up' );
		$button  = new Button( $button_id, 'Event', '', true, array() );

		return (bool) $method->invoke( $service, $button );
	}

	/**
	 * The default lets a few starts through, then refuses.
	 */
	public function test_a_client_gets_a_few_starts_then_is_refused(): void {
		$id = wp_rand( 900000, 999999 );

		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertFalse( $this->used_up( $id ), 'start ' . ( $i + 1 ) );
		}

		$this->assertTrue( $this->used_up( $id ), 'the sixth' );
	}

	/**
	 * Another button has its own count.
	 */
	public function test_each_button_counts_on_its_own(): void {
		$first  = wp_rand( 900000, 949999 );
		$second = $first + 50000;

		for ( $i = 0; $i < 5; $i++ ) {
			$this->used_up( $first );
		}

		$this->assertTrue( $this->used_up( $first ) );
		$this->assertFalse( $this->used_up( $second ) );
	}

	/**
	 * A site can raise it, or switch it off with 0.
	 */
	public function test_the_limit_can_be_changed_or_switched_off(): void {
		$id = wp_rand( 900000, 999999 );

		add_filter( 'iftp_btn_hold_limit', static fn(): int => 0 );

		for ( $i = 0; $i < 20; $i++ ) {
			$this->assertFalse( $this->used_up( $id ) );
		}
	}
}
