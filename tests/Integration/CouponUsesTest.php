<?php
/**
 * What counts as a use of a discount code.
 *
 * @package Ifthenpay\PayButton
 */

declare(strict_types=1);

namespace Ifthenpay\PayButton\Tests\Integration;

use Ifthenpay\PayButton\Repository\CouponStore;
use Ifthenpay\PayButton\Repository\ExtrasSchema;

/**
 * A payment holds a use while it is pending or paid; a test payment (TEST- reference) never does.
 */
final class CouponUsesTest extends TransactionTestCase {

	/**
	 * The codes' storage.
	 *
	 * @var CouponStore
	 */
	private CouponStore $coupons;

	/**
	 * Empty tables before each test.
	 */
	protected function setUp(): void {
		global $wpdb;

		parent::setUp();

		foreach ( array( ExtrasSchema::coupons_table(), ExtrasSchema::uses_table() ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the test tables.
			$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $table ) );
		}

		$this->coupons = new CouponStore();
	}

	/**
	 * A code to use.
	 */
	private function code(): int {
		$id = $this->coupons->save(
			array(
				'code'     => 'SAVE10',
				'type'     => CouponStore::TYPE_PERCENT,
				'value'    => 10,
				'max_uses' => 5,
			)
		);

		$this->assertIsInt( $id );

		return $id;
	}

	/**
	 * Real payments count, whether pending or paid.
	 */
	public function test_pending_and_paid_payments_count_as_uses(): void {
		$id   = $this->code();
		$paid = $this->spot_payment( 7, time() + 3600, 1 );
		$this->store->mark_paid( $paid, 'MBWAY', 'REQ1' );

		$this->coupons->record_use( $id, $paid, 2.0 );
		$this->coupons->record_use( $id, $this->spot_payment( 7, time() + 3600, 1 ), 2.0 );

		$this->assertSame( 2, $this->coupons->used( $id ) );
	}

	/**
	 * A test payment never counts, however it got a use recorded.
	 */
	public function test_a_test_payment_never_counts_as_a_use(): void {
		$id   = $this->code();
		$test = $this->spot_payment( 7, time() + 3600, 1, array(), array(), true );

		$this->coupons->record_use( $id, $test, 2.0 );
		$this->store->mark_paid( $test, 'MBWAY', 'REQ1' );

		$this->assertSame( 0, $this->coupons->used( $id ) );
		$this->assertSame( 0, $this->coupons->used_many( array( $id ) )[ $id ] );
	}
}
