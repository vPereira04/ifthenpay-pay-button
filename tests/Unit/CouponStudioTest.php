<?php
/**
 * A chat about discount codes, from first message to Apply.
 *
 * @package Ifthenpay\PayButton
 */

declare(strict_types=1);

namespace Ifthenpay\PayButton\Tests\Unit;

use Ifthenpay\PayButton\Ai\CouponChats;
use Ifthenpay\PayButton\Ai\CouponStudio;
use Ifthenpay\PayButton\Tests\Unit\Support\FakeButtons;
use Ifthenpay\PayButton\Tests\Unit\Support\FakeCouponStore;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/FakeCouponStore.php';
require_once __DIR__ . '/Support/FakeButtons.php';

/**
 * The conversation and its proposal are kept together. Apply saves the stored proposal, not what the browser says, and a chat that
 * got everything in is deleted; one that did not is kept, to put right.
 */
final class CouponStudioTest extends TestCase {

	private const CHAT = 'studiochat1';

	/**
	 * The codes.
	 *
	 * @var FakeCouponStore
	 */
	private FakeCouponStore $coupons;

	/**
	 * The studio under test.
	 *
	 * @var CouponStudio
	 */
	private CouponStudio $studio;

	/**
	 * A clean store and a studio on in-memory codes before each test.
	 */
	protected function setUp(): void {
		$GLOBALS['iftp_test_options']   = array();
		$GLOBALS['iftp_test_user_meta'] = array();

		$this->coupons = new FakeCouponStore();
		$this->coupons->seed( array( 'code' => 'WELCOME10' ) );
		$this->studio = new CouponStudio( $this->coupons, new FakeButtons() );
	}

	/**
	 * A stored chat with a proposal of these codes.
	 *
	 * @param array<int, string> $codes The codes.
	 */
	private function chat_proposing( array $codes ): void {
		CouponChats::save(
			self::CHAT,
			array(
				'id'       => self::CHAT,
				'target'   => 'new',
				'messages' => array(
					array(
						'role' => 'user',
						'text' => 'make some',
					),
					array(
						'role' => 'assistant',
						'text' => 'Here.',
					),
				),
				'proposal' => array_map(
					static fn( string $code ): array => array(
						'id'    => 0,
						'code'  => $code,
						'type'  => 'percent',
						'value' => 10,
					),
					$codes
				),
			),
			'new'
		);
	}

	/**
	 * A chat nobody has written in yet is empty, under the id the browser made up.
	 */
	public function test_an_unknown_chat_is_empty(): void {
		$thread = $this->studio->thread( 'new', self::CHAT );

		$this->assertSame( self::CHAT, $thread['id'] );
		$this->assertSame( array(), $thread['messages'] );
		$this->assertSame( array(), $thread['proposal'] );
		$this->assertArrayNotHasKey( 'pending', $thread );
	}

	/**
	 * A question that is still on its way shows as waiting.
	 */
	public function test_a_recent_question_is_still_pending(): void {
		CouponChats::save(
			self::CHAT,
			array(
				'id'       => self::CHAT,
				'target'   => 'new',
				'messages' => array(),
				'proposal' => array(),
				'pending'  => array(
					'text' => 'make 25',
					'at'   => time() - 10,
				),
			),
			'new'
		);

		$view = CouponStudio::view( $this->studio->thread( 'new', self::CHAT ) );

		$this->assertTrue( $view['pending'] );
	}

	/**
	 * One the server never finished is turned into the question and an honest error, so the chat does not wait for ever.
	 */
	public function test_a_stale_question_becomes_an_error(): void {
		CouponChats::save(
			self::CHAT,
			array(
				'id'       => self::CHAT,
				'target'   => 'new',
				'messages' => array(),
				'proposal' => array(),
				'pending'  => array(
					'text' => 'make 25',
					'at'   => time() - 3600,
				),
			),
			'new'
		);

		$thread = $this->studio->thread( 'new', self::CHAT );

		$this->assertArrayNotHasKey( 'pending', $thread );
		$this->assertSame( 'make 25', $thread['messages'][0]['text'] );
		$this->assertTrue( $thread['messages'][1]['error'] ?? false );
	}

	/**
	 * Sending nothing, or sending while a question is open, never reaches the model.
	 */
	public function test_empty_and_overlapping_messages_are_refused(): void {
		$empty = $this->studio->send( 'new', self::CHAT, "  \n " );

		$this->assertTrue( is_wp_error( $empty ) );
		$this->assertSame( 'iftp_btn_ai_empty', $empty->get_error_code() );

		CouponChats::save(
			self::CHAT,
			array(
				'id'       => self::CHAT,
				'target'   => 'new',
				'messages' => array(),
				'proposal' => array(),
				'pending'  => array(
					'text' => 'first',
					'at'   => time(),
				),
			),
			'new'
		);

		$busy = $this->studio->send( 'new', self::CHAT, 'second' );

		$this->assertTrue( is_wp_error( $busy ) );
		$this->assertSame( 'iftp_btn_ai_busy', $busy->get_error_code() );
	}

	/**
	 * What the screen gets leaves out what only the model needs.
	 */
	public function test_the_view_hides_the_models_notes(): void {
		$view = CouponStudio::view(
			array(
				'id'       => self::CHAT,
				'target'   => 'new',
				'messages' => array(
					array(
						'role' => 'assistant',
						'text' => 'Made 2.',
						'ctx'  => '[{"id":0}]',
					),
				),
				'proposal' => array(),
			)
		);

		$this->assertSame( array( 'role', 'text', 'error', 'done' ), array_keys( $view['messages'][0] ) );
		$this->assertFalse( $view['pending'] );
	}

	/**
	 * When every code goes in, the chat is deleted.
	 */
	public function test_apply_deletes_the_chat_when_everything_saved(): void {
		$this->chat_proposing( array( 'ONE111', 'TWO222' ) );

		$result = $this->studio->apply( 'new', self::CHAT );

		$this->assertIsArray( $result );
		$this->assertSame( 2, $result['saved'] );
		$this->assertTrue( $result['done'] );
		$this->assertNull( CouponChats::load( self::CHAT ), 'the chat is gone' );
		$this->assertSame( array(), CouponChats::all() );
		$this->assertCount( 3, $this->coupons->rows );
	}

	/**
	 * When some do not, the chat stays, with what went wrong, and the ones that did go in are not offered again.
	 */
	public function test_apply_keeps_the_chat_when_something_failed(): void {
		$this->chat_proposing( array( 'ONE111', 'WELCOME10' ) );

		$result = $this->studio->apply( 'new', self::CHAT );

		$this->assertIsArray( $result );
		$this->assertSame( 1, $result['saved'] );
		$this->assertFalse( $result['done'] );
		$this->assertNotNull( CouponChats::load( self::CHAT ) );

		$last = $result['thread']['messages'][ count( $result['thread']['messages'] ) - 1 ];

		$this->assertStringContainsString( 'Not saved:', $last['text'] );
		$this->assertStringContainsString( 'WELCOME10', $last['text'] );
		$this->assertSame( array(), $result['thread']['proposal'] );
	}

	/**
	 * When nothing can be saved it says so and leaves the chat as it was.
	 */
	public function test_apply_with_nothing_valid_is_an_error_and_changes_nothing(): void {
		$this->chat_proposing( array( 'WELCOME10' ) );

		$result = $this->studio->apply( 'new', self::CHAT );

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertCount( 1, CouponChats::load( self::CHAT )['proposal'] );
		$this->assertCount( 1, $this->coupons->rows );
	}

	/**
	 * Discarding drops the proposal and keeps the conversation.
	 */
	public function test_discard_keeps_the_conversation(): void {
		$this->chat_proposing( array( 'ONE111' ) );

		$thread = $this->studio->discard( 'new', self::CHAT );

		$this->assertSame( array(), $thread['proposal'] );
		$this->assertCount( 2, CouponChats::load( self::CHAT )['messages'] );
		$this->assertSame( array(), CouponChats::load( self::CHAT )['proposal'] );
	}
}
