<?php
/**
 * When a button's checkout shows the discount code box.
 *
 * @package Ifthenpay\PayButton
 */

declare(strict_types=1);

namespace Ifthenpay\PayButton\Tests\Integration;

use Ifthenpay\PayButton\Repository\CouponStore;
use Ifthenpay\PayButton\Repository\ExtrasSchema;

/**
 * The box is shown only when a payer could really use a code: switched on, started, not ended, on this button and not used up.
 */
final class CouponOfferedTest extends TransactionTestCase {

	private const BUTTON = 5;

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
	 * Adds a code, which also clears what the store remembers about which buttons offer one.
	 *
	 * @param array<string, mixed> $fields What differs from a plain 10% code.
	 */
	private function code( array $fields = array() ): int {
		$id = $this->coupons->save(
			$fields + array(
				'code'  => 'CODE' . wp_rand( 1000, 9999 ),
				'type'  => CouponStore::TYPE_PERCENT,
				'value' => 10,
			)
		);

		$this->assertIsInt( $id );

		return $id;
	}

	/**
	 * Clears what the store remembers for the rest of a request, as a new page load would.
	 */
	private function forget(): void {
		$cache = new \ReflectionProperty( CouponStore::class, 'button_cache' );
		$cache->setAccessible( true );
		$cache->setValue( null, array() );
	}

	/**
	 * Nothing to offer without a code.
	 */
	public function test_no_codes_no_box(): void {
		$this->assertFalse( $this->coupons->offered_on( self::BUTTON ) );
	}

	/**
	 * A plain code is offered on every button.
	 */
	public function test_a_plain_code_is_offered(): void {
		$this->code();

		$this->assertTrue( $this->coupons->offered_on( self::BUTTON ) );
	}

	/**
	 * A code that has not started yet is not offered; once it has, it is.
	 */
	public function test_a_code_that_has_not_started_is_not_offered(): void {
		$this->code( array( 'starts_at' => time() + 3600 ) );
		$this->assertFalse( $this->coupons->offered_on( self::BUTTON ) );

		$this->code( array( 'starts_at' => time() - 60 ) );
		$this->assertTrue( $this->coupons->offered_on( self::BUTTON ) );
	}

	/**
	 * An ended code is not offered, nor a switched-off one.
	 */
	public function test_ended_and_switched_off_codes_are_not_offered(): void {
		$this->code( array( 'expires_at' => time() - 60 ) );
		$this->code( array( 'active' => false ) );

		$this->assertFalse( $this->coupons->offered_on( self::BUTTON ) );
	}

	/**
	 * A code for other buttons is not offered here.
	 */
	public function test_a_code_for_other_buttons_is_not_offered(): void {
		$this->code( array( 'button_ids' => array( 99 ) ) );
		$this->assertFalse( $this->coupons->offered_on( self::BUTTON ) );

		$this->code( array( 'button_ids' => array( self::BUTTON ) ) );
		$this->assertTrue( $this->coupons->offered_on( self::BUTTON ) );
	}

	/**
	 * A code with every use taken is not offered; a payment that is a test does not take one.
	 */
	public function test_a_used_up_code_is_not_offered(): void {
		$id = $this->code( array( 'max_uses' => 1 ) );

		$this->coupons->record_use( $id, $this->spot_payment( self::BUTTON, time() + 3600, 1, array(), array(), true ), 1.0 );
		$this->assertTrue( $this->coupons->offered_on( self::BUTTON ), 'a test payment holds no use' );
		$this->forget();

		$this->coupons->record_use( $id, $this->spot_payment( self::BUTTON, time() + 3600, 1 ), 1.0 );

		$this->forget();

		$this->assertFalse( $this->coupons->offered_on( self::BUTTON ), 'a real payment took the only use' );
	}

	/**
	 * One usable code is enough, whatever else is on the list.
	 */
	public function test_one_usable_code_is_enough(): void {
		$this->code( array( 'expires_at' => time() - 60 ) );
		$this->code( array( 'starts_at' => time() + 3600 ) );
		$this->code( array( 'max_uses' => 0 ) );

		$this->assertTrue( $this->coupons->offered_on( self::BUTTON ) );
	}
}
