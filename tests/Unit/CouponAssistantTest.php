<?php
/**
 * What the AI's answer has to pass before it is shown or saved.
 *
 * @package Ifthenpay\PayButton
 */

declare(strict_types=1);

namespace Ifthenpay\PayButton\Tests\Unit;

use Ifthenpay\PayButton\Ai\CouponAssistant;
use Ifthenpay\PayButton\Buttons\Button;
use Ifthenpay\PayButton\Tests\Unit\Support\FakeButtons;
use Ifthenpay\PayButton\Tests\Unit\Support\FakeCouponStore;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

require_once __DIR__ . '/Support/FakeCouponStore.php';
require_once __DIR__ . '/Support/FakeButtons.php';

/**
 * The model is never trusted: each code it proposes is cleaned and judged against the real codes and buttons, both when it is shown
 * and again when it is applied, and a code that fails is named and skipped.
 */
final class CouponAssistantTest extends TestCase {

	/**
	 * The codes.
	 *
	 * @var FakeCouponStore
	 */
	private FakeCouponStore $coupons;

	/**
	 * The buttons.
	 *
	 * @var FakeButtons
	 */
	private FakeButtons $buttons;

	/**
	 * The assistant under test.
	 *
	 * @var CouponAssistant
	 */
	private CouponAssistant $assistant;

	/**
	 * Two buttons and one existing code before each test.
	 */
	protected function setUp(): void {
		$this->coupons = new FakeCouponStore();
		$this->buttons = new FakeButtons();
		$this->buttons->add( 10, 'Small thing', array( 'amount' => 12.0 ) );
		$this->buttons->add( 11, 'Big thing', array( 'amount' => 80.0 ) );
		$this->coupons->seed(
			array(
				'code'  => 'WELCOME10',
				'value' => 10.0,
			)
		);

		$this->assistant = new CouponAssistant( $this->coupons, $this->buttons );
	}

	/**
	 * The proposals as the screen shows them.
	 *
	 * @param array<int, array<string, mixed>> $raw What the model sent.
	 * @return array<int, array<string, mixed>>
	 */
	private function checked( array $raw ): array {
		$method = new ReflectionMethod( $this->assistant, 'checked' );
		$method->setAccessible( true );

		return $method->invoke( $this->assistant, $raw );
	}

	/**
	 * One proposal.
	 *
	 * @param array<string, mixed> $fields What differs from a plain new 10% code.
	 * @return array<string, mixed>
	 */
	private function one( array $fields = array() ): array {
		return $this->checked(
			array(
				$fields + array(
					'id'    => 0,
					'code'  => 'XMAS01',
					'type'  => 'percent',
					'value' => 10,
				),
			)
		)[0];
	}

	/**
	 * A good code passes, tidied up.
	 */
	public function test_a_good_code_passes_and_is_tidied(): void {
		$item = $this->one(
			array(
				'code'  => ' xmas 01 ',
				'name'  => '  Christmas day 1  ',
				'value' => '12.345',
			)
		);

		$this->assertSame( '', $item['problem'] );
		$this->assertSame( 'XMAS01', $item['code'] );
		$this->assertSame( 'Christmas day 1', $item['name'] );
		$this->assertSame( 12.35, $item['value'] );
		$this->assertTrue( $item['active'] );
	}

	/**
	 * Bad codes and values are named, not saved.
	 */
	public function test_bad_codes_and_values_are_flagged(): void {
		$this->assertNotSame( '', $this->one( array( 'code' => 'a' ) )['problem'] );
		$this->assertNotSame( '', $this->one( array( 'code' => 'HAS SPACE!' ) )['problem'] );
		$this->assertNotSame( '', $this->one( array( 'value' => 0 ) )['problem'] );
		$this->assertNotSame( '', $this->one( array( 'value' => 101 ) )['problem'] );
		$this->assertNotSame( '', $this->one( array( 'value' => -5 ) )['problem'] );
		$this->assertSame( '', $this->one( array( 'value' => 100 ) )['problem'] );

		// Euros off may be more than 100.
		$this->assertSame(
			'',
			$this->one(
				array(
					'type'  => 'fixed',
					'value' => 250,
				)
			)['problem']
		);
	}

	/**
	 * A code can't be added twice, nor look like one that exists.
	 */
	public function test_duplicates_are_flagged(): void {
		$this->assertNotSame( '', $this->one( array( 'code' => 'welcome10' ) )['problem'] );

		$items = $this->checked(
			array(
				array(
					'id'    => 0,
					'code'  => 'TWICE',
					'type'  => 'percent',
					'value' => 5,
				),
				array(
					'id'    => 0,
					'code'  => 'twice',
					'type'  => 'percent',
					'value' => 6,
				),
			)
		);

		$this->assertSame( '', $items[0]['problem'] );
		$this->assertNotSame( '', $items[1]['problem'] );
	}

	/**
	 * Changing a code that exists may keep its own code; one that does not exist can't be changed.
	 */
	public function test_editing_a_code_keeps_its_own_code_and_needs_it_to_exist(): void {
		$this->assertSame(
			'',
			$this->one(
				array(
					'id'    => 1,
					'code'  => 'WELCOME10',
					'value' => 15,
				)
			)['problem']
		);

		$this->assertNotSame( '', $this->one( array( 'id' => 99 ) )['problem'] );
	}

	/**
	 * Dates have to be real days, and an end can't come before its start.
	 */
	public function test_dates_are_checked(): void {
		$this->assertSame( '', $this->one( array( 'starts' => '2026-02-30' ) )['starts'] );
		$this->assertSame( '', $this->one( array( 'ends' => 'tomorrow' ) )['ends'] );
		$this->assertSame( '2026-12-24', $this->one( array( 'ends' => '2026-12-24' ) )['ends'] );

		$this->assertNotSame(
			'',
			$this->one(
				array(
					'starts' => '2026-12-25',
					'ends'   => '2026-12-24',
				)
			)['problem']
		);

		// One day long is fine.
		$this->assertSame(
			'',
			$this->one(
				array(
					'starts' => '2026-12-24',
					'ends'   => '2026-12-24',
				)
			)['problem']
		);
	}

	/**
	 * Only buttons that exist are kept, and a product only counts on a button the code works on.
	 */
	public function test_buttons_and_products_must_exist(): void {
		$item = $this->one(
			array(
				'button_ids' => array( 10, 999, '11', 10 ),
				'products'   => array(
					array(
						'button_id' => 10,
						'key'       => '@base',
					),
					array(
						'button_id' => 10,
						'key'       => 'made up',
					),
					array(
						'button_id' => 12,
						'key'       => '@base',
					),
				),
			)
		);

		$this->assertSame( array( 10, 11 ), $item['button_ids'] );
		$this->assertSame( array( 10 => array( '@base' ) ), $item['products'] );
	}

	/**
	 * The screen sends products back as button => keys; that reads the same as the model's pairs.
	 */
	public function test_products_read_the_same_either_way(): void {
		$item = $this->one(
			array(
				'button_ids' => array( 11 ),
				'products'   => array( 11 => array( '@base', '@base', 'nope' ) ),
			)
		);

		$this->assertSame( array( 11 => array( '@base' ) ), $item['products'] );
	}

	/**
	 * An edit lists what moves, and nothing when nothing does.
	 */
	public function test_an_edit_lists_what_changes(): void {
		$item = $this->one(
			array(
				'id'    => 1,
				'code'  => 'WELCOME10',
				'value' => 15,
				'ends'  => '2027-01-31',
			)
		);

		$this->assertContains( 'Discount: 10 % → 15 %', $item['changes'] );
		$this->assertContains( 'Ends: — → 2027-01-31', $item['changes'] );

		$same = $this->one(
			array(
				'id'    => 1,
				'code'  => 'WELCOME10',
				'value' => 10,
			)
		);

		$this->assertSame( array(), $same['changes'] );
	}

	/**
	 * Applying saves the good codes, skips the bad ones and says why.
	 */
	public function test_apply_saves_what_passes_and_names_what_does_not(): void {
		$result = $this->assistant->apply(
			array(
				array(
					'id'         => 0,
					'code'       => 'GOOD1',
					'name'       => 'First',
					'type'       => 'percent',
					'value'      => 10,
					'button_ids' => array( 10 ),
					'products'   => array( 10 => array( '@base' ) ),
					'starts'     => '2026-12-01',
					'ends'       => '2026-12-31',
				),
				array(
					'id'    => 0,
					'code'  => 'WELCOME10',
					'type'  => 'percent',
					'value' => 5,
				),
				array(
					'id'    => 0,
					'code'  => 'x',
					'type'  => 'percent',
					'value' => 5,
				),
			)
		);

		$this->assertSame( 1, $result['saved'] );
		$this->assertCount( 2, $result['errors'] );
		$this->assertStringStartsWith( 'WELCOME10:', $result['errors'][0] );

		$saved = $this->coupons->saved[0];

		$this->assertSame( 'GOOD1', $saved['code'] );
		$this->assertSame( array( 10 ), $saved['button_ids'] );
		$this->assertSame( array( 10 => array( '@base' ) ), $saved['products'] );
		$this->assertSame( gmmktime( 0, 0, 0, 12, 1, 2026 ), $saved['starts_at'] );
		$this->assertSame( gmmktime( 23, 59, 59, 12, 31, 2026 ), $saved['expires_at'], 'the last day runs to its end' );
	}

	/**
	 * The model's answer has to name every property, which two of the three providers insist on.
	 */
	public function test_every_property_in_the_schema_is_required(): void {
		$schema = CouponAssistant::schema();
		$item   = $schema['properties']['coupons']['items'];

		$this->assertEqualsCanonicalizing( array_keys( $schema['properties'] ), $schema['required'] );
		$this->assertEqualsCanonicalizing( array_keys( $item['properties'] ), $item['required'] );
		$this->assertContains( 'products', $item['required'] );
		$this->assertContains( 'name', $item['required'] );
	}

	/**
	 * What the model is told: how many codes it may send, and to name codes and set dates.
	 */
	public function test_the_instructions_ask_for_names_dates_and_the_limit(): void {
		$method = new ReflectionMethod( CouponAssistant::class, 'instructions' );
		$method->setAccessible( true );

		$text = $method->invoke( null, false );

		$this->assertStringContainsString( 'up to ' . CouponAssistant::MAX_CODES, $text );
		$this->assertStringContainsString( 'Name every code', $text );
		$this->assertStringContainsString( 'Set starts and ends yourself', $text );
		$this->assertStringContainsString( 'no fixed price', $text );
	}

	/**
	 * A button is described with its price, so "the cheap ones" can be worked out; one without a fixed price says so.
	 */
	public function test_buttons_are_described_with_what_they_cost(): void {
		$method = new ReflectionMethod( CouponAssistant::class, 'describe' );
		$method->setAccessible( true );

		$fixed = $method->invoke( null, $this->buttons->buttons[10] );
		$payer = $method->invoke(
			null,
			new Button(
				20,
				'Donate',
				'donate',
				true,
				array(
					'amount_mode' => Button::MODE_PAYER,
					'min'         => 5.0,
					'max'         => 200.0,
					'presets'     => array( 10.0, 20.0 ),
				)
			)
		);
		$link  = $method->invoke( null, new Button( 21, 'Invoice', 'invoice', true, array( 'amount_mode' => Button::MODE_LINK ) ) );

		$this->assertSame( '10: Small thing (12.00 fixed)', $fixed );
		$this->assertStringContainsString( 'no fixed price: the payer chooses the amount; from 5.00, up to 200.00, suggested 10.00, 20.00', $payer );
		$this->assertStringContainsString( 'no fixed price: the amount comes from each pay link', $link );
	}
}
