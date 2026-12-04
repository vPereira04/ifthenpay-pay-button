<?php
/**
 * A chat about discount codes: what was said, and the codes proposed so far.
 *
 * @package Ifthenpay\PayButton
 */

declare(strict_types=1);

namespace Ifthenpay\PayButton\Ai;

use Ifthenpay\PayButton\Buttons\ButtonRepository;
use Ifthenpay\PayButton\Repository\CouponStore;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps the conversation and the latest proposal together, so a chat can be left and picked up later, from any page load.
 * The model's answer is a proposal; nothing reaches the codes until apply() runs, and it saves the stored proposal itself
 * (never what the browser says it is), checking each code again.
 *
 * @phpstan-type Message array{role: string, text: string, error?: bool, ctx?: string, done?: bool}
 * @phpstan-type Thread array{id: string, target: string, messages: array<int, Message>, proposal: array<int, array<string, mixed>>, pending?: array{text: string, at: int}}
 */
class CouponStudio {

	// How long a question may be on its way before the chat gives up on it.
	private const STALE = 240;

	/**
	 * The model's side.
	 *
	 * @var CouponAssistant
	 */
	private CouponAssistant $assistant;

	/**
	 * Sets up the studio.
	 *
	 * @param CouponStore|null      $coupons    Codes storage.
	 * @param ButtonRepository|null $buttons    Buttons storage.
	 * @param Connection|null       $connection The AI connection.
	 */
	public function __construct( ?CouponStore $coupons = null, ?ButtonRepository $buttons = null, ?Connection $connection = null ) {
		$this->assistant = new CouponAssistant( $coupons, $buttons, $connection );
	}

	/**
	 * A chat's thread: what is stored, or an empty one for an id that has none yet.
	 *
	 * @param string $target "new", or a code's id.
	 * @param string $chat   The chat's id.
	 * @phpstan-return Thread
	 * @return array<string, mixed>
	 */
	public function thread( string $target, string $chat ): array {
		$stored = CouponChats::load( $chat );
		$thread = array(
			'id'       => $chat,
			'target'   => $target,
			'messages' => array(),
			'proposal' => array(),
		);

		if ( null === $stored ) {
			return $thread;
		}

		$thread['messages'] = is_array( $stored['messages'] ?? null ) ? array_values( $stored['messages'] ) : array();
		$thread['proposal'] = is_array( $stored['proposal'] ?? null ) ? array_values( $stored['proposal'] ) : array();

		// A question the server never finished (it was stopped, or timed out) is called what it is, so the chat doesn't wait for ever.
		if ( is_array( $stored['pending'] ?? null ) ) {
			if ( time() - (int) ( $stored['pending']['at'] ?? 0 ) > self::STALE ) {
				$thread['messages'][] = array(
					'role' => 'user',
					'text' => (string) ( $stored['pending']['text'] ?? '' ),
				);
				$thread['messages'][] = array(
					'role'  => 'assistant',
					'text'  => __( 'The server stopped before the answer came back. Send it again.', 'ifthenpay-pay-button' ),
					'error' => true,
				);
			} else {
				$thread['pending'] = array(
					'text' => (string) ( $stored['pending']['text'] ?? '' ),
					'at'   => (int) ( $stored['pending']['at'] ?? 0 ),
				);
			}
		}

		return $thread;
	}

	/**
	 * Sends the merchant's message and answers with the chat as it is after the model's reply.
	 *
	 * @param string $target  "new", or a code's id.
	 * @param string $chat    The chat's id.
	 * @param string $message The merchant's words.
	 * @phpstan-return Thread|WP_Error
	 * @return array<string, mixed>|WP_Error
	 */
	public function send( string $target, string $chat, string $message ) {
		$message = mb_substr( trim( sanitize_textarea_field( $message ) ), 0, CouponAssistant::MAX_MESSAGE );
		$thread  = $this->thread( $target, $chat );

		if ( '' === $message ) {
			return new WP_Error( 'iftp_btn_ai_empty', __( 'Write what you want first.', 'ifthenpay-pay-button' ) );
		}

		if ( isset( $thread['pending'] ) ) {
			return new WP_Error( 'iftp_btn_ai_busy', __( 'Still working on your last message. Give it a moment.', 'ifthenpay-pay-button' ) );
		}

		$history = array();

		foreach ( array_slice( $thread['messages'], -12 ) as $turn ) {
			if ( empty( $turn['error'] ) ) {
				$history[] = array(
					'role' => $turn['role'],
					'text' => $turn['text'] . ( isset( $turn['ctx'] ) ? "\n" . $turn['ctx'] : '' ),
				);
			}
		}

		// Kept before the model is asked, so a reload while it thinks still shows the question.
		$stored            = $thread;
		$stored['pending'] = array(
			'text' => $message,
			'at'   => time(),
		);
		CouponChats::save( $chat, $stored, $target );

		$answer = $this->assistant->ask( $message, $history, CouponChats::NEW_TARGET === $target ? 0 : (int) $target );

		// Deleted while it was thinking: the answer has nowhere to go, and saving would bring the chat back.
		if ( null === CouponChats::load( $chat ) ) {
			return new WP_Error( 'iftp_btn_ai_chat_gone', __( 'That chat was deleted.', 'ifthenpay-pay-button' ) );
		}

		$thread['messages'][] = array(
			'role' => 'user',
			'text' => $message,
		);

		if ( is_wp_error( $answer ) ) {
			$thread['messages'][] = array(
				'role'  => 'assistant',
				'text'  => $answer->get_error_message(),
				'error' => true,
			);
		} else {
			$reply = '' !== $answer['reply'] ? $answer['reply'] : ( array() === $answer['items'] ? __( 'No codes in that answer. Tell it a little more.', 'ifthenpay-pay-button' ) : '' );

			$thread['messages'][] = array(
				'role' => 'assistant',
				'text' => $reply,
				// What the model proposed, in its own terms, so the next message builds on it.
				'ctx'  => array() === $answer['items'] ? '' : (string) wp_json_encode( self::summary( $answer['items'] ) ),
			);
			$thread['proposal']   = $answer['items'];
		}

		unset( $thread['pending'] );
		CouponChats::save( $chat, $thread, $target );

		return $thread;
	}

	/**
	 * Saves the proposal. When every code went in, the chat is deleted; otherwise it stays, with what went wrong.
	 *
	 * @param string $target "new", or a code's id.
	 * @param string $chat   The chat's id.
	 * @phpstan-return array{thread: Thread, saved: int, errors: array<int, string>, done: bool}|WP_Error
	 * @return array<string, mixed>|WP_Error
	 */
	public function apply( string $target, string $chat ) {
		$thread = $this->thread( $target, $chat );
		$result = $this->assistant->apply( $thread['proposal'] );

		if ( 0 === $result['saved'] ) {
			return new WP_Error( 'iftp_btn_ai_nothing', array() !== $result['errors'] ? implode( ' ', $result['errors'] ) : __( 'Nothing to save.', 'ifthenpay-pay-button' ) );
		}

		$text = sprintf(
			/* translators: %d: how many codes */
			_n( 'Saved %d code.', 'Saved %d codes.', $result['saved'], 'ifthenpay-pay-button' ),
			$result['saved']
		);

		if ( array() !== $result['errors'] ) {
			$text .= ' ' . __( 'Not saved:', 'ifthenpay-pay-button' ) . ' ' . implode( ' ', $result['errors'] );
		}

		$thread['messages'][] = array(
			'role' => 'assistant',
			'text' => $text,
			'done' => true,
		);
		$thread['proposal']   = array();

		// Everything went in: the chat has done its job, so it goes. If some codes did not, it stays, to put right.
		$done = array() === $result['errors'];

		if ( $done ) {
			CouponChats::delete( $chat );
		} else {
			CouponChats::save( $chat, $thread, $target );
		}

		return array(
			'thread' => $thread,
			'saved'  => $result['saved'],
			'errors' => $result['errors'],
			'done'   => $done,
		);
	}

	/**
	 * Drops the proposal, keeping the conversation.
	 *
	 * @param string $target "new", or a code's id.
	 * @param string $chat   The chat's id.
	 * @phpstan-return Thread
	 * @return array<string, mixed>
	 */
	public function discard( string $target, string $chat ): array {
		$thread             = $this->thread( $target, $chat );
		$thread['proposal'] = array();

		if ( null !== CouponChats::load( $chat ) ) {
			CouponChats::save( $chat, $thread, $target );
		}

		return $thread;
	}

	/**
	 * What the screen shows of a chat.
	 *
	 * @param array<string, mixed> $thread The chat.
	 * @phpstan-param Thread $thread
	 * @return array<string, mixed>
	 */
	public static function view( array $thread ): array {
		return array(
			'chat'     => $thread['id'],
			'target'   => $thread['target'],
			'pending'  => isset( $thread['pending'] ),
			'messages' => array_map(
				static fn( array $message ): array => array(
					'role'  => $message['role'],
					'text'  => $message['text'],
					'error' => ! empty( $message['error'] ),
					'done'  => ! empty( $message['done'] ),
				),
				$thread['messages']
			),
			'proposal' => $thread['proposal'],
		);
	}

	/**
	 * A proposal boiled down to what the model sent, for its next turn.
	 *
	 * @param array<int, array<string, mixed>> $items The proposal.
	 * @return array<int, array<string, mixed>>
	 */
	private static function summary( array $items ): array {
		return array_map(
			static fn( array $item ): array => array_intersect_key( $item, array_flip( array( 'id', 'code', 'name', 'type', 'value', 'min_amount', 'max_uses', 'button_ids', 'products', 'starts', 'ends', 'active' ) ) ),
			$items
		);
	}
}
