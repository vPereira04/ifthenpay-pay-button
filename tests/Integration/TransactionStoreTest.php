<?php
/**
 * Status transitions and spot holds of the transactions table.
 *
 * @package Ifthenpay\PayButton
 */

declare(strict_types=1);

namespace Ifthenpay\PayButton\Tests\Integration;

use Ifthenpay\PayButton\Checkout\TestMode;
use Ifthenpay\PayButton\Repository\TransactionStore;

/**
 * The rules money depends on: paid is final unless an admin says otherwise, and holds expire on time.
 */
final class TransactionStoreTest extends TransactionTestCase {

	/**
	 * New payment starts pending.
	 */
	public function test_new_payment_starts_pending(): void {
		$this->assertSame( TransactionStore::STATUS_PENDING, $this->row_status( $this->pending() ) );
	}

	/**
	 * Mark paid works once.
	 */
	public function test_mark_paid_works_once(): void {
		$ref = $this->pending();

		$this->assertTrue( $this->store->mark_paid( $ref, 'MBWAY', 'REQ1' ) );
		$this->assertFalse( $this->store->mark_paid( $ref, 'MBWAY', 'REQ1' ), 'A second webhook must not count as a new payment.' );
		$this->assertSame( TransactionStore::STATUS_PAID, $this->row_status( $ref ) );
	}

	/**
	 * Mark paid records method and request.
	 */
	public function test_mark_paid_records_method_and_request(): void {
		$ref = $this->pending();

		$this->store->mark_paid( $ref, 'MULTIBANCO', 'REQ9' );
		$row = $this->store->get( $ref );

		$this->assertSame( 'MULTIBANCO', $row['pay_method'] );
		$this->assertSame( 'REQ9', $row['request_id'] );
	}

	/**
	 * Failed and cancelled never overwrite paid.
	 */
	public function test_failed_and_cancelled_never_overwrite_paid(): void {
		$ref = $this->pending();
		$this->store->mark_paid( $ref, 'MBWAY', 'REQ1' );

		$this->assertFalse( $this->store->mark_failed( $ref ) );
		$this->assertFalse( $this->store->mark_cancelled( $ref ) );
		$this->assertSame( TransactionStore::STATUS_PAID, $this->row_status( $ref ) );
	}

	/**
	 * A late webhook still pays an expired payment.
	 */
	public function test_a_late_webhook_still_pays_an_expired_payment(): void {
		$ref = $this->pending();
		$this->store->expire_pending_before( time() + 10 );

		$this->assertSame( TransactionStore::STATUS_EXPIRED, $this->row_status( $ref ) );
		$this->assertTrue( $this->store->mark_paid( $ref, 'MBWAY', 'REQ1' ) );
		$this->assertSame( TransactionStore::STATUS_PAID, $this->row_status( $ref ) );
	}

	/**
	 * A failed payment can still be paid.
	 */
	public function test_a_failed_payment_can_still_be_paid(): void {
		$ref = $this->pending();
		$this->store->mark_failed( $ref );

		$this->assertTrue( $this->store->mark_paid( $ref, 'CCARD', 'REQ1' ) );
	}

	/**
	 * Expiry leaves paid and manual rows alone.
	 */
	public function test_expiry_leaves_paid_and_manual_rows_alone(): void {
		$paid = $this->pending();
		$this->store->mark_paid( $paid, 'MBWAY', 'REQ1' );
		$manual = $this->store->create_manual( 'Rui', '', 5.0, TransactionStore::STATUS_PENDING );
		$open   = $this->pending();

		$this->assertSame( 1, $this->store->expire_pending_before( time() + 10 ) );
		$this->assertSame( TransactionStore::STATUS_PAID, $this->row_status( $paid ) );
		$this->assertSame( TransactionStore::STATUS_PENDING, $this->row_status( (string) $manual ) );
		$this->assertSame( TransactionStore::STATUS_EXPIRED, $this->row_status( $open ) );
	}

	/**
	 * Expiry spares a payment still holding a spot.
	 */
	public function test_expiry_spares_a_payment_still_holding_a_spot(): void {
		$holding = $this->for_button( 7, time() + 3600 );
		$lapsed  = $this->for_button( 7, time() - 5 );

		$this->store->expire_pending_before( time() + 10 );

		$this->assertSame( TransactionStore::STATUS_PENDING, $this->row_status( $holding ) );
		$this->assertSame( TransactionStore::STATUS_EXPIRED, $this->row_status( $lapsed ) );
	}

	/**
	 * Expire past hold only takes lapsed holds.
	 */
	public function test_expire_past_hold_only_takes_lapsed_holds(): void {
		$holding = $this->for_button( 7, time() + 3600 );
		$lapsed  = $this->for_button( 7, time() - 5 );
		$none    = $this->pending();

		$this->assertSame( 1, $this->store->expire_past_hold( time() ) );
		$this->assertSame( TransactionStore::STATUS_PENDING, $this->row_status( $holding ) );
		$this->assertSame( TransactionStore::STATUS_EXPIRED, $this->row_status( $lapsed ) );
		$this->assertSame( TransactionStore::STATUS_PENDING, $this->row_status( $none ), 'No hold means the day-count expiry owns it.' );
	}

	/**
	 * Admin can move a row off paid.
	 */
	public function test_admin_can_move_a_row_off_paid(): void {
		$ref = $this->pending();
		$this->store->mark_paid( $ref, 'MBWAY', 'REQ1' );

		$this->assertSame( 1, $this->store->admin_set_status_many( array( $ref ), TransactionStore::STATUS_PENDING ) );
		$this->assertSame( TransactionStore::STATUS_PENDING, $this->row_status( $ref ) );
	}

	/**
	 * Spots count paid and held but not lapsed or expired.
	 */
	public function test_spots_count_paid_and_held_but_not_lapsed_or_expired(): void {
		$paid = $this->for_button( 7, time() - 5, 2 );
		$this->store->mark_paid( $paid, 'MBWAY', 'REQ1' );
		$this->for_button( 7, time() + 3600, 1 );
		$this->for_button( 7, time() - 5, 4 );

		$taken = $this->store->spots_taken( array( 7 ) );

		$this->assertSame( 3, $taken[7]['total'] );
	}

	/**
	 * Releasing spots frees them at once.
	 */
	public function test_releasing_spots_frees_them_at_once(): void {
		$ref = $this->for_button( 7, time() + 3600, 2 );

		$this->assertSame( 2, $this->store->spots_taken( array( 7 ) )[7]['total'] );

		$this->store->release_spots( $ref );

		$this->assertArrayNotHasKey( 7, $this->store->spots_taken( array( 7 ) ) );
	}

	/**
	 * A test payment never holds a spot, paid or pending.
	 */
	public function test_a_test_payment_never_takes_a_spot(): void {
		$ref = $this->spot_payment( 7, time() + 3600, 3, array( 'Day 1' ), array(), true );

		$this->assertStringStartsWith( TestMode::PREFIX, $ref );
		$this->assertSame( 0, ( $this->store->get( $ref ) ?? array( 'spots' => -1 ) )['spots'] );
		$this->assertArrayNotHasKey( 7, $this->store->spots_taken( array( 7 ) ) );

		$this->store->mark_paid( $ref, 'MBWAY', 'REQ1' );

		$this->assertArrayNotHasKey( 7, $this->store->spots_taken( array( 7 ), true ) );
	}

	/**
	 * Even a test row that carries spots (from an old release) is ignored when counting.
	 */
	public function test_test_rows_with_spots_are_not_counted(): void {
		global $wpdb;

		$ref = $this->spot_payment( 7, time() + 3600, 0, array(), array(), true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the test table.
		$wpdb->update( TransactionStore::table_name(), array( 'spots' => 5 ), array( 'ref' => $ref ) );
		$this->spot_payment( 7, time() + 3600, 1 );

		$this->assertSame( 1, $this->store->spots_taken( array( 7 ), true )[7]['total'] );
	}

	/**
	 * The upgrade gives old real payments a spot, leaves tests at none, and takes back what an old upgrade gave them.
	 */
	public function test_the_spots_backfill_skips_and_repairs_test_rows(): void {
		global $wpdb;

		$legacy  = $this->spot_payment( 7, 0, 0 );
		$test    = $this->spot_payment( 7, 0, 0, array(), array(), true );
		$damaged = $this->spot_payment( 7, 0, 0, array( 'Day 1' ), array(), true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the test table.
		$wpdb->update(
			TransactionStore::table_name(),
			array(
				'spots'       => 2,
				'spot_option' => 'Day 1',
			),
			array( 'ref' => $damaged )
		);

		TransactionStore::maybe_create_table();

		$this->assertSame( 1, ( $this->store->get( $legacy ) ?? array( 'spots' => -1 ) )['spots'] );
		$this->assertSame( 0, ( $this->store->get( $test ) ?? array( 'spots' => -1 ) )['spots'] );
		$this->assertSame( 0, ( $this->store->get( $damaged ) ?? array( 'spots' => -1 ) )['spots'] );
	}

	/**
	 * Counting under the lock reads the database, not a cached count.
	 */
	public function test_a_fresh_count_ignores_the_cache(): void {
		global $wpdb;

		$this->spot_payment( 7, time() + 3600, 1 );
		$this->assertSame( 1, $this->store->spots_taken( array( 7 ) )[7]['total'] );

		// A payment another server wrote: this one's cache never heard of it.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the test table.
		$wpdb->insert(
			TransactionStore::table_name(),
			array(
				'ref'         => 'IFTP_OTHER00001',
				'button_id'   => 7,
				'status'      => TransactionStore::STATUS_PENDING,
				'spots'       => 2,
				'spot_option' => '',
				'hold_until'  => time() + 3600,
			)
		);

		$this->assertSame( 1, $this->store->spots_taken( array( 7 ) )[7]['total'] );
		$this->assertSame( 3, $this->store->spots_taken( array( 7 ), true )[7]['total'] );
	}

	/**
	 * An option whose label starts with "@" is still a main option, so it counts toward the total.
	 */
	public function test_an_option_starting_with_at_still_counts_toward_the_total(): void {
		$this->spot_payment( 7, time() + 3600, 1, array( '@home' ) );

		$taken = $this->store->spots_taken( array( 7 ) );

		$this->assertSame( 1, $taken[7]['total'] );
		$this->assertSame( 1, $taken[7]['options']['@home'] );
	}

	/**
	 * Options on other fields have their own counts and never use up the total.
	 */
	public function test_other_field_options_do_not_use_up_the_total(): void {
		$this->spot_payment( 7, time() + 3600, 2, array( 'Day 1' ), array( '@size:XL' ) );

		$taken = $this->store->spots_taken( array( 7 ) );

		$this->assertSame( 2, $taken[7]['total'] );
		$this->assertSame( 2, $taken[7]['options']['@size:XL'] );
		$this->assertSame( 2, $taken[7]['options']['Day 1'] );
	}

	/**
	 * Refs are unique.
	 */
	public function test_refs_are_unique(): void {
		$refs = array();

		for ( $i = 0; $i < 20; $i++ ) {
			$refs[] = $this->pending();
		}

		$this->assertCount( 20, array_unique( $refs ) );
	}
}
