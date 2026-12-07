<?php
/**
 * The saved chats about discount codes.
 *
 * @package Ifthenpay\PayButton
 */

declare(strict_types=1);

namespace Ifthenpay\PayButton\Tests\Unit;

use Ifthenpay\PayButton\Ai\CouponChats;
use PHPUnit\Framework\TestCase;

/**
 * A chat is one option and a line in the admin's list. The list is newest first, capped, and forgets old chats; a chat's name is the
 * first thing said, unless the merchant gave it one.
 */
final class CouponChatsTest extends TestCase {

	/**
	 * A clean store before each test.
	 */
	protected function setUp(): void {
		$GLOBALS['iftp_test_options']   = array();
		$GLOBALS['iftp_test_user_meta'] = array();
	}

	/**
	 * A thread that says something.
	 *
	 * @param string $first What the merchant said.
	 * @return array<string, mixed>
	 */
	private function thread( string $first = 'make 5 codes' ): array {
		return array(
			'messages' => array(
				array(
					'role' => 'user',
					'text' => $first,
				),
				array(
					'role' => 'assistant',
					'text' => 'Done.',
				),
			),
			'proposal' => array(),
		);
	}

	/**
	 * A target is "new" or a code's id, nothing else.
	 */
	public function test_a_target_is_new_or_a_code_id(): void {
		$this->assertTrue( CouponChats::valid_target( 'new' ) );
		$this->assertTrue( CouponChats::valid_target( '7' ) );
		$this->assertTrue( CouponChats::valid_target( '4294967295' ) );

		foreach ( array( '', '0', '01', 'abc', '1x', '-1', '12345678901', 'NEW' ) as $bad ) {
			$this->assertFalse( CouponChats::valid_target( $bad ), "'{$bad}' is not a target" );
		}
	}

	/**
	 * What is saved comes back, named after the first thing said.
	 */
	public function test_a_saved_chat_comes_back_named_after_the_first_message(): void {
		CouponChats::save( 'abcdefgh12', $this->thread(), 'new' );

		$this->assertSame( 'make 5 codes', CouponChats::load( 'abcdefgh12' )['messages'][0]['text'] );
		$this->assertSame( 'make 5 codes', CouponChats::all()[0]['title'] );
		$this->assertSame( 'new', CouponChats::all()[0]['target'] );
	}

	/**
	 * A long first message is cut to fit one line of the list.
	 */
	public function test_a_long_name_is_shortened(): void {
		CouponChats::save( 'abcdefgh12', $this->thread( str_repeat( 'word ', 40 ) ), 'new' );

		$title = CouponChats::all()[0]['title'];

		$this->assertLessThanOrEqual( 60, mb_strlen( $title ) );
		$this->assertStringEndsWith( '…', $title );
	}

	/**
	 * An id that can't be one is never stored.
	 */
	public function test_a_bad_chat_id_is_refused(): void {
		CouponChats::save( 'NOPE', $this->thread(), 'new' );
		CouponChats::save( 'abcdefgh12', $this->thread(), 'sideways' );

		$this->assertSame( array(), CouponChats::all() );
		$this->assertNull( CouponChats::load( 'NOPE' ) );
	}

	/**
	 * The newest chat is first, and "latest for" finds the newest of one target.
	 */
	public function test_the_list_is_newest_first(): void {
		CouponChats::save( 'chatone111', $this->thread( 'one' ), 'new' );
		$entries = $GLOBALS['iftp_test_user_meta'][1]['iftp_btn_ai_code_chats'];

		// Make the first one older, as if a day had passed.
		$entries[0]['updated']                                      -= 100;
		$GLOBALS['iftp_test_user_meta'][1]['iftp_btn_ai_code_chats'] = $entries;

		CouponChats::save( 'chattwo222', $this->thread( 'two' ), 'new' );

		$this->assertSame( array( 'chattwo222', 'chatone111' ), array_column( CouponChats::all(), 'id' ) );
		$this->assertSame( 'chattwo222', CouponChats::latest_for( 'new' ) );
		$this->assertSame( '', CouponChats::latest_for( '9' ) );
	}

	/**
	 * A name the merchant gave stays; clearing it brings the automatic one back.
	 */
	public function test_a_custom_name_survives_new_messages(): void {
		CouponChats::save( 'abcdefgh12', $this->thread(), 'new' );

		$this->assertTrue( CouponChats::rename( 'abcdefgh12', 'Christmas run' ) );

		CouponChats::save( 'abcdefgh12', $this->thread( 'something else' ), 'new' );
		$this->assertSame( 'Christmas run', CouponChats::all()[0]['title'] );
		$this->assertTrue( CouponChats::all()[0]['custom'] );

		CouponChats::rename( 'abcdefgh12', '' );
		$this->assertSame( 'something else', CouponChats::all()[0]['title'] );
		$this->assertFalse( CouponChats::all()[0]['custom'] );
	}

	/**
	 * Renaming a chat that is not there says so.
	 */
	public function test_renaming_a_missing_chat_fails(): void {
		$this->assertFalse( CouponChats::rename( 'ghostchat1', 'x' ) );
	}

	/**
	 * A deleted chat is gone from the list and from storage.
	 */
	public function test_a_deleted_chat_is_gone(): void {
		CouponChats::save( 'abcdefgh12', $this->thread(), 'new' );
		CouponChats::save( 'abcdefgh13', $this->thread(), 'new' );

		CouponChats::delete( 'abcdefgh12' );

		$this->assertNull( CouponChats::load( 'abcdefgh12' ) );
		$this->assertSame( array( 'abcdefgh13' ), array_column( CouponChats::all(), 'id' ) );
	}

	/**
	 * Chats older than the days kept are dropped, with their threads.
	 */
	public function test_old_chats_are_forgotten(): void {
		CouponChats::save( 'abcdefgh12', $this->thread(), 'new' );

		// Three days old, with the default of two days kept.
		$entries               = $GLOBALS['iftp_test_user_meta'][1]['iftp_btn_ai_code_chats'];
		$entries[0]['updated'] = time() - 3 * DAY_IN_SECONDS;
		$GLOBALS['iftp_test_user_meta'][1]['iftp_btn_ai_code_chats'] = $entries;

		$this->assertSame( array(), CouponChats::all() );
		$this->assertNull( CouponChats::load( 'abcdefgh12' ) );
	}

	/**
	 * Only the newest chats are kept.
	 */
	public function test_the_oldest_chats_go_past_the_limit(): void {
		for ( $i = 0; $i < CouponChats::MAX + 3; $i++ ) {
			CouponChats::save( sprintf( 'chat%06d', $i ), $this->thread( 'n' . $i ), 'new' );
		}

		$this->assertCount( CouponChats::MAX, CouponChats::all() );
		$this->assertNull( CouponChats::load( 'chat000000' ) );
		$this->assertNotNull( CouponChats::load( sprintf( 'chat%06d', CouponChats::MAX + 2 ) ) );
	}
}
