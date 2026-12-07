<?php
/**
 * Saving the codes the AI proposed, into the real table.
 *
 * @package Ifthenpay\PayButton
 */

declare(strict_types=1);

namespace Ifthenpay\PayButton\Tests\Integration;

use Ifthenpay\PayButton\Ai\CouponAssistant;
use Ifthenpay\PayButton\Repository\CouponStore;
use Ifthenpay\PayButton\Repository\ExtrasSchema;
use Ifthenpay\PayButton\Tests\Unit\Support\FakeButtons;

require_once dirname( __DIR__ ) . '/Unit/Support/FakeButtons.php';

/**
 * What the AI proposes only reaches the table through the store's own rules: names, dates, buttons and products are kept, a change
 * keeps the code's id, and a clash is refused.
 */
final class CouponAssistantApplyTest extends TransactionTestCase {

	/**
	 * The codes' storage.
	 *
	 * @var CouponStore
	 */
	private CouponStore $coupons;

	/**
	 * The assistant under test.
	 *
	 * @var CouponAssistant
	 */
	private CouponAssistant $assistant;

	/**
	 * Empty tables and one button before each test.
	 */
	protected function setUp(): void {
		global $wpdb;

		parent::setUp();

		foreach ( array( ExtrasSchema::coupons_table(), ExtrasSchema::uses_table() ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the test tables.
			$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $table ) );
		}

		$buttons = new FakeButtons();
		$buttons->add( 10, 'Small thing', array( 'amount' => 12.0 ) );

		$this->coupons   = new CouponStore();
		$this->assistant = new CouponAssistant( $this->coupons, $buttons );
	}

	/**
	 * A day at the start or end, on the site's calendar.
	 *
	 * @param string $day   Y-m-d.
	 * @param bool   $until Whether it is the last day.
	 */
	private static function time_of( string $day, bool $until ): int {
		return ( new \DateTimeImmutable( $day . ( $until ? ' 23:59:59' : ' 00:00:00' ), wp_timezone() ) )->getTimestamp();
	}

	/**
	 * The name, the dates, the buttons and the product limit all reach the table.
	 */
	public function test_a_proposed_code_is_saved_with_everything(): void {
		$result = $this->assistant->apply(
			array(
				array(
					'id'         => 0,
					'code'       => 'xmas07',
					'name'       => 'Christmas day 7',
					'type'       => 'percent',
					'value'      => 13,
					'min_amount' => 0,
					'max_uses'   => 5,
					'button_ids' => array( 10 ),
					'products'   => array( 10 => array( '@base' ) ),
					'starts'     => '2026-12-07',
					'ends'       => '2026-12-07',
					'active'     => true,
				),
			)
		);

		$this->assertSame( 1, $result['saved'] );
		$this->assertSame( array(), $result['errors'] );

		$code = $this->coupons->find_by_code( 'XMAS07' );

		$this->assertNotNull( $code );
		$this->assertSame( 'Christmas day 7', $code['name'] );
		$this->assertSame( 13.0, $code['value'] );
		$this->assertSame( 5, $code['max_uses'] );
		$this->assertSame( array( 10 ), $code['button_ids'] );
		$this->assertSame( array( 10 => array( '@base' ) ), $code['products'] );
		$this->assertSame( self::time_of( '2026-12-07', false ), $code['starts_at'] );
		$this->assertSame( self::time_of( '2026-12-07', true ), $code['expires_at'], 'a one-day code runs to the end of its day' );
	}

	/**
	 * A change keeps the code's id and its uses, and changes only what was asked.
	 */
	public function test_a_change_keeps_the_id(): void {
		$id = $this->coupons->save(
			array(
				'code'  => 'WELCOME10',
				'name'  => 'Welcome',
				'type'  => 'percent',
				'value' => 10,
			)
		);

		$this->assertIsInt( $id );

		$result = $this->assistant->apply(
			array(
				array(
					'id'    => $id,
					'code'  => 'WELCOME10',
					'name'  => 'Welcome',
					'type'  => 'percent',
					'value' => 15,
					'ends'  => '2027-01-31',
				),
			)
		);

		$this->assertSame( 1, $result['saved'] );
		$this->assertCount( 1, $this->coupons->all() );
		$this->assertSame( 15.0, $this->coupons->find( $id )['value'] );
		$this->assertSame( self::time_of( '2027-01-31', true ), $this->coupons->find( $id )['expires_at'] );
	}

	/**
	 * A code that clashes with an existing one is refused and named; the rest still go in.
	 */
	public function test_a_clash_is_refused_and_the_rest_go_in(): void {
		$this->coupons->save(
			array(
				'code'  => 'TAKEN',
				'type'  => 'percent',
				'value' => 10,
			)
		);

		$result = $this->assistant->apply(
			array(
				array(
					'id'    => 0,
					'code'  => 'taken',
					'type'  => 'percent',
					'value' => 20,
				),
				array(
					'id'    => 0,
					'code'  => 'FRESH',
					'type'  => 'percent',
					'value' => 20,
				),
			)
		);

		$this->assertSame( 1, $result['saved'] );
		$this->assertCount( 1, $result['errors'] );
		$this->assertStringStartsWith( 'TAKEN:', $result['errors'][0] );
		$this->assertNotNull( $this->coupons->find_by_code( 'FRESH' ) );
		$this->assertSame( 10.0, $this->coupons->find_by_code( 'TAKEN' )['value'], 'the existing code was not touched' );
	}

	/**
	 * A button or product that is not real never reaches the table.
	 */
	public function test_made_up_buttons_and_products_are_dropped(): void {
		$this->assistant->apply(
			array(
				array(
					'id'         => 0,
					'code'       => 'ONLYREAL',
					'type'       => 'percent',
					'value'      => 10,
					'button_ids' => array( 10, 777 ),
					'products'   => array(
						array(
							'button_id' => 10,
							'key'       => 'made up',
						),
					),
				),
			)
		);

		$code = $this->coupons->find_by_code( 'ONLYREAL' );

		$this->assertSame( array( 10 ), $code['button_ids'] );
		$this->assertSame( array(), $code['products'] );
	}
}
