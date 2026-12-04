<?php
/**
 * The AI that writes and edits discount codes.
 *
 * @package Ifthenpay\PayButton
 */

declare(strict_types=1);

namespace Ifthenpay\PayButton\Ai;

use Ifthenpay\PayButton\Buttons\Button;
use Ifthenpay\PayButton\Buttons\ButtonRepository;
use Ifthenpay\PayButton\Buttons\Spots;
use Ifthenpay\PayButton\Checkout\CheckoutService;
use Ifthenpay\PayButton\Dates;
use Ifthenpay\PayButton\Repository\CouponStore;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One question, one answer: the merchant says what codes they want, the model answers with a list of codes to add or change,
 * and nothing is saved until the merchant presses Apply. It uses the same connection, limits and fallback models as the button
 * studio, and every answer is checked again, here and on Apply, before it can touch the table.
 *
 * @phpstan-import-type Coupon from CouponStore
 * @phpstan-type Proposal array{id: int, code: string, name: string, type: string, value: float, min_amount: float, max_uses: int, button_ids: array<int, int>, products: array<int, array<int, string>>, starts: string, ends: string, active: bool, problem: string, changes: array<int, string>}
 */
class CouponAssistant {

	public const MAX_MESSAGE = 1000;
	public const MAX_CODES   = 50;

	// Seconds one message may take, every retry and fallback included.
	private const BUDGET = 150;

	// How many other models to try when the picked one fails, if the merchant allows it.
	private const FALLBACKS = 2;

	private const RETRYABLE = array( 'iftp_btn_ai_big', 'iftp_btn_ai_busy', 'iftp_btn_ai_timeout', 'iftp_btn_ai_gone', 'iftp_btn_ai_cut_off', 'iftp_btn_ai_quota', 'iftp_btn_ai_schema' );

	/**
	 * Codes storage.
	 *
	 * @var CouponStore
	 */
	private CouponStore $coupons;

	/**
	 * Buttons storage.
	 *
	 * @var ButtonRepository
	 */
	private ButtonRepository $buttons;

	/**
	 * The AI connection.
	 *
	 * @var Connection
	 */
	private Connection $connection;

	/**
	 * Sets up the assistant.
	 *
	 * @param CouponStore|null      $coupons    Codes storage.
	 * @param ButtonRepository|null $buttons    Buttons storage.
	 * @param Connection|null       $connection The AI connection.
	 */
	public function __construct( ?CouponStore $coupons = null, ?ButtonRepository $buttons = null, ?Connection $connection = null ) {
		$this->coupons    = $coupons ?? new CouponStore();
		$this->buttons    = $buttons ?? new ButtonRepository();
		$this->connection = $connection ?? new Connection();
	}

	/**
	 * Whether an AI is connected and can answer.
	 */
	public function is_connected(): bool {
		return $this->connection->is_connected();
	}

	/**
	 * The shape the model answers in: a short reply and the codes to add (id 0) or change (an existing id).
	 *
	 * @return array<string, mixed>
	 */
	public static function schema(): array {
		$text   = static fn( string $about ): array => array(
			'type'        => 'string',
			'description' => $about,
		);
		$number = static fn( string $type, string $about ): array => array(
			'type'        => $type,
			'description' => $about,
		);

		return array(
			'type'       => 'object',
			'properties' => array(
				'reply'   => $text( 'One or two short sentences to the merchant: what you did, or the one thing you need to know.' ),
				'coupons' => array(
					'type'        => 'array',
					'description' => 'The codes to add or change. Empty when you only have a question.',
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'id'         => $number( 'integer', '0 for a new code, or the id of an existing code you change.' ),
							'code'       => $text( 'The code payers type: 3 to 40 letters, numbers, dashes or underscores, upper case.' ),
							'name'       => $text( 'A short name only the merchant sees (up to 40 characters) that says what the code is for, such as the campaign, the audience or the day. Give every code one.' ),
							'type'       => array(
								'type'        => 'string',
								'enum'        => array( CouponStore::TYPE_PERCENT, CouponStore::TYPE_FIXED ),
								'description' => 'percent takes a percentage off; fixed takes euros off.',
							),
							'value'      => $number( 'number', 'The percentage (above 0, up to 100) or the euros off.' ),
							'min_amount' => $number( 'number', 'The smallest total in euros the code works from; 0 for none.' ),
							'max_uses'   => $number( 'integer', 'How many times it can be used in all; 0 for no limit.' ),
							'button_ids' => array(
								'type'        => 'array',
								'items'       => array( 'type' => 'integer' ),
								'description' => 'Ids of the buttons it works on; an empty list means every button.',
							),
							'products'   => array(
								'type'        => 'array',
								'description' => 'Only to limit the code to some products of a button that sells several: each entry names the button and the product key from the list. Empty means every product of the buttons it works on.',
								'items'       => array(
									'type'       => 'object',
									'properties' => array(
										'button_id' => $number( 'integer', 'The id of the button the product belongs to.' ),
										'key'       => $text( 'The product key exactly as listed for that button.' ),
									),
									'required'   => array( 'button_id', 'key' ),
								),
							),
							'starts'     => $text( 'First valid day as YYYY-MM-DD, or an empty string when it starts right away.' ),
							'ends'       => $text( 'Last valid day as YYYY-MM-DD, or an empty string when it never ends.' ),
							'active'     => $number( 'boolean', 'Whether payers can use it.' ),
						),
						'required'   => array( 'id', 'code', 'name', 'type', 'value', 'min_amount', 'max_uses', 'button_ids', 'products', 'starts', 'ends', 'active' ),
					),
				),
			),
			'required'   => array( 'reply', 'coupons' ),
		);
	}

	/**
	 * Asks the model, and answers with what it proposes. Nothing is saved.
	 *
	 * @param string                            $message The merchant's words.
	 * @param array<int, array<string, string>> $history The conversation so far, oldest first.
	 * @param int                               $target  A code to change, or 0 to add codes.
	 * @return array{reply: string, items: array<int, array<string, mixed>>}|WP_Error
	 */
	public function ask( string $message, array $history, int $target ) {
		$stored   = $this->connection->get();
		$provider = $this->connection->provider();
		$message  = mb_substr( trim( sanitize_textarea_field( $message ) ), 0, self::MAX_MESSAGE );
		$existing = $target > 0 ? $this->coupons->find( $target ) : null;

		if ( null === $stored || null === $provider ) {
			return new WP_Error( 'iftp_btn_ai_off', __( 'Connect an AI first.', 'ifthenpay-pay-button' ) );
		}

		if ( '' === $message ) {
			return new WP_Error( 'iftp_btn_ai_empty', __( 'Write what you want first.', 'ifthenpay-pay-button' ) );
		}

		if ( $target > 0 && null === $existing ) {
			return new WP_Error( 'iftp_btn_ai_gone_code', __( 'That code no longer exists.', 'ifthenpay-pay-button' ) );
		}

		// The same limits and one-at-a-time rule as the button studio.
		$studio = new Studio( $this->connection );
		$gate   = $studio->open_gate();

		if ( is_wp_error( $gate ) ) {
			return $gate;
		}

		register_shutdown_function( array( $studio, 'finish' ), '' );
		ignore_user_abort( true );

		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( self::BUDGET + 30 );
		}

		$settings = AiSettings::get();
		$turns    = array();

		foreach ( array_slice( $history, -6 ) as $turn ) {
			$turns[] = array(
				'role' => 'assistant' === ( $turn['role'] ?? '' ) ? 'assistant' : 'user',
				'text' => mb_substr( (string) ( $turn['text'] ?? '' ), 0, 2000 ),
			);
		}

		$turns[] = array(
			'role' => 'user',
			'text' => $this->context( $existing ) . "\n\n" . $message,
		);

		$provider->set_style( 'quick', AiSettings::temperature( 'focused' ) );
		// A long run of codes needs room: 25 codes with their dates and products is several thousand tokens.
		$provider->set_answer_size( max( 8192, $settings['answer'] ) );

		$answer = $this->complete( $provider, $stored, $settings, self::instructions( null !== $existing ), $turns );
		$studio->finish( '' );

		if ( is_wp_error( $answer ) ) {
			return $answer;
		}

		$raw   = is_array( $answer['coupons'] ?? null ) ? array_slice( array_values( $answer['coupons'] ), 0, self::MAX_CODES ) : array();
		$items = array();

		foreach ( $raw as $one ) {
			if ( is_array( $one ) ) {
				// Editing one code can only change that one.
				$one['id'] = null !== $existing ? $existing['id'] : ( $one['id'] ?? 0 );
				$items[]   = $one;
			}
		}

		if ( null !== $existing ) {
			$items = array_slice( $items, 0, 1 );
		}

		return array(
			'reply' => is_string( $answer['reply'] ?? null ) ? mb_substr( sanitize_text_field( $answer['reply'] ), 0, 400 ) : '',
			'items' => $this->checked( $items ),
		);
	}

	/**
	 * Saves what the merchant approved. Each code is checked again; a code that fails is skipped and named.
	 *
	 * @param array<int, mixed> $items The proposals as the screen sent them back.
	 * @return array{saved: int, errors: array<int, string>}
	 */
	public function apply( array $items ): array {
		$saved  = 0;
		$errors = array();

		foreach ( $this->checked( array_slice( $items, 0, self::MAX_CODES ) ) as $item ) {
			if ( '' !== $item['problem'] ) {
				$errors[] = $item['code'] . ': ' . $item['problem'];
				continue;
			}

			$data = array(
				'code'       => $item['code'],
				'name'       => $item['name'],
				'type'       => $item['type'],
				'value'      => $item['value'],
				'min_amount' => $item['min_amount'],
				'max_uses'   => $item['max_uses'],
				'button_ids' => $item['button_ids'],
				'products'   => $item['products'],
				'starts_at'  => self::day_to_time( $item['starts'], false ),
				'expires_at' => self::day_to_time( $item['ends'], true ),
				'active'     => $item['active'],
			);

			$result = $this->coupons->save( $data, $item['id'] );

			if ( is_wp_error( $result ) ) {
				$errors[] = $item['code'] . ': ' . $result->get_error_message();
				continue;
			}

			++$saved;
		}

		return array(
			'saved'  => $saved,
			'errors' => $errors,
		);
	}

	/**
	 * Cleans proposals into what the screen shows and Apply saves, noting what is wrong with each.
	 *
	 * @param array<int, mixed> $raw What came in.
	 * @return array<int, array<string, mixed>>
	 */
	private function checked( array $raw ): array {
		$by_id   = array();
		$by_code = array();
		$known   = array();
		$seen    = array();

		// Every button, with the product keys it really has, so a made-up key or id never gets through.
		foreach ( $this->buttons->all() as $button ) {
			$known[ $button->id ] = array_map( 'strval', array_keys( Spots::products( $button ) ) );
		}

		$ids = array_keys( $known );
		$out = array();

		foreach ( $this->coupons->all() as $coupon ) {
			$by_id[ $coupon['id'] ]     = $coupon;
			$by_code[ $coupon['code'] ] = $coupon['id'];
		}

		foreach ( $raw as $one ) {
			if ( ! is_array( $one ) ) {
				continue;
			}

			$id      = is_numeric( $one['id'] ?? null ) ? max( 0, (int) $one['id'] ) : 0;
			$old     = $by_id[ $id ] ?? null;
			$code    = CouponStore::normalize( is_string( $one['code'] ?? null ) ? $one['code'] : '' );
			$type    = CouponStore::TYPE_FIXED === ( $one['type'] ?? '' ) ? CouponStore::TYPE_FIXED : CouponStore::TYPE_PERCENT;
			$value   = is_numeric( $one['value'] ?? null ) ? round( (float) $one['value'], 2 ) : 0.0;
			$starts  = self::day( $one['starts'] ?? '' );
			$ends    = self::day( $one['ends'] ?? '' );
			$buttons = array_values( array_intersect( array_values( array_unique( array_map( 'intval', is_array( $one['button_ids'] ?? null ) ? $one['button_ids'] : array() ) ) ), $ids ) );
			$problem = '';
			$picked  = array();

			// The model sends pairs (button_id, key); the screen sends them back as button id => keys. Both are read the same way.
			$pairs = array();

			foreach ( is_array( $one['products'] ?? null ) ? $one['products'] : array() as $at => $product ) {
				if ( is_array( $product ) && isset( $product['button_id'] ) ) {
					$pairs[] = array( is_numeric( $product['button_id'] ) ? (int) $product['button_id'] : 0, is_string( $product['key'] ?? null ) ? $product['key'] : '' );
				} elseif ( is_array( $product ) ) {
					foreach ( $product as $key ) {
						$pairs[] = array( (int) $at, is_scalar( $key ) ? (string) $key : '' );
					}
				}
			}

			foreach ( $pairs as $pair ) {
				if ( in_array( $pair[0], $buttons, true ) && in_array( $pair[1], $known[ $pair[0] ] ?? array(), true ) && ! in_array( $pair[1], $picked[ $pair[0] ] ?? array(), true ) ) {
					$picked[ $pair[0] ][] = $pair[1];
				}
			}

			if ( $id > 0 && null === $old ) {
				$problem = __( 'That code no longer exists.', 'ifthenpay-pay-button' );
			} elseif ( 1 !== preg_match( CouponStore::CODE_PATTERN, $code ) ) {
				$problem = __( 'A code is 3 to 40 letters, numbers, dashes or underscores.', 'ifthenpay-pay-button' );
			} elseif ( $value <= 0 || ( CouponStore::TYPE_PERCENT === $type && $value > 100 ) ) {
				$problem = CouponStore::TYPE_PERCENT === $type ? __( 'A percentage is between 0 and 100.', 'ifthenpay-pay-button' ) : __( 'Enter how much it takes off.', 'ifthenpay-pay-button' );
			} elseif ( '' !== $starts && '' !== $ends && $starts > $ends ) {
				$problem = __( 'It ends before it starts.', 'ifthenpay-pay-button' );
			} elseif ( isset( $by_code[ $code ] ) && $by_code[ $code ] !== $id ) {
				$problem = __( 'There is already a code like that.', 'ifthenpay-pay-button' );
			} elseif ( isset( $seen[ $code ] ) ) {
				$problem = __( 'The same code is in the list twice.', 'ifthenpay-pay-button' );
			}

			$seen[ $code ] = true;
			$item          = array(
				'id'         => $id,
				'code'       => $code,
				'name'       => mb_substr( sanitize_text_field( is_string( $one['name'] ?? null ) ? $one['name'] : '' ), 0, 80 ),
				'type'       => $type,
				'value'      => $value,
				'min_amount' => is_numeric( $one['min_amount'] ?? null ) ? max( 0.0, round( (float) $one['min_amount'], 2 ) ) : 0.0,
				'max_uses'   => is_numeric( $one['max_uses'] ?? null ) ? max( 0, (int) $one['max_uses'] ) : 0,
				'button_ids' => $buttons,
				'products'   => $picked,
				'starts'     => $starts,
				'ends'       => $ends,
				'active'     => ! array_key_exists( 'active', $one ) || ! empty( $one['active'] ),
				'problem'    => $problem,
			);

			$item['changes'] = null !== $old ? self::changes( $old, $item ) : array();
			$out[]           = $item;
		}

		return $out;
	}

	/**
	 * What an edit changes, in words, so the merchant sees it before applying.
	 *
	 * @param array<string, mixed> $old  The code now.
	 * @param array<string, mixed> $item The proposal.
	 * @phpstan-param Coupon $old
	 * @return array<int, string>
	 */
	private static function changes( array $old, array $item ): array {
		$show = static fn( string $type, float $value ): string => CouponStore::TYPE_PERCENT === $type ? rtrim( rtrim( number_format( $value, 2, '.', '' ), '0' ), '.' ) . ' %' : CheckoutService::format_money( $value );
		$day  = static fn( int $time ): string => $time > 0 ? Dates::local( 'Y-m-d', $time ) : '—';
		$list = array();
		$rows = array(
			array( __( 'Code', 'ifthenpay-pay-button' ), $old['code'], (string) $item['code'] ),
			array( __( 'Name', 'ifthenpay-pay-button' ), '' !== $old['name'] ? $old['name'] : '—', '' !== $item['name'] ? (string) $item['name'] : '—' ),
			array( __( 'Discount', 'ifthenpay-pay-button' ), $show( $old['type'], $old['value'] ), $show( (string) $item['type'], (float) $item['value'] ) ),
			array( __( 'Minimum', 'ifthenpay-pay-button' ), $old['min_amount'] > 0 ? CheckoutService::format_money( $old['min_amount'] ) : '—', (float) $item['min_amount'] > 0 ? CheckoutService::format_money( (float) $item['min_amount'] ) : '—' ),
			array( __( 'Uses', 'ifthenpay-pay-button' ), $old['max_uses'] > 0 ? (string) $old['max_uses'] : '∞', (int) $item['max_uses'] > 0 ? (string) $item['max_uses'] : '∞' ),
			array( __( 'Starts', 'ifthenpay-pay-button' ), $day( $old['starts_at'] ), '' !== $item['starts'] ? (string) $item['starts'] : '—' ),
			array( __( 'Ends', 'ifthenpay-pay-button' ), $day( $old['expires_at'] ), '' !== $item['ends'] ? (string) $item['ends'] : '—' ),
			array( __( 'Status', 'ifthenpay-pay-button' ), $old['active'] ? __( 'On', 'ifthenpay-pay-button' ) : __( 'Off', 'ifthenpay-pay-button' ), $item['active'] ? __( 'On', 'ifthenpay-pay-button' ) : __( 'Off', 'ifthenpay-pay-button' ) ),
		);

		foreach ( $rows as $row ) {
			if ( $row[1] !== $row[2] ) {
				$list[] = $row[0] . ': ' . $row[1] . ' → ' . $row[2];
			}
		}

		if ( $old['button_ids'] !== $item['button_ids'] ) {
			$list[] = __( 'Buttons', 'ifthenpay-pay-button' ) . ': ' . ( array() === $old['button_ids'] ? __( 'All', 'ifthenpay-pay-button' ) : count( $old['button_ids'] ) ) . ' → ' . ( array() === $item['button_ids'] ? __( 'All', 'ifthenpay-pay-button' ) : count( $item['button_ids'] ) );
		}

		if ( $old['products'] !== $item['products'] ) {
			$list[] = __( 'Products', 'ifthenpay-pay-button' ) . ': ' . ( array() === $old['products'] ? __( 'All', 'ifthenpay-pay-button' ) : array_sum( array_map( 'count', $old['products'] ) ) ) . ' → ' . ( array() === $item['products'] ? __( 'All', 'ifthenpay-pay-button' ) : array_sum( array_map( 'count', $item['products'] ) ) );
		}

		return $list;
	}

	/**
	 * Asks the picked model, then the other models of its key if it is overloaded, rate limited, gone or too slow.
	 *
	 * @param \Ifthenpay\PayButton\Ai\Providers\Provider $provider The provider.
	 * @param array<string, mixed>                       $stored   The connection.
	 * @phpstan-param array{provider: string, key: string, model: string, models: array<string, string>, since: int} $stored
	 * @param array<string, mixed>                       $settings Configuration › AI.
	 * @phpstan-param array{fallback: bool, wait: int} $settings
	 * @param string                                     $system   The instructions.
	 * @param array<int, array<string, string>>          $turns    The chat, ending with the merchant's turn.
	 * @phpstan-param array<int, array{role: string, text: string}> $turns
	 * @return array<string, mixed>|WP_Error
	 */
	private function complete( $provider, array $stored, array $settings, string $system, array $turns ) {
		$started = time();
		$models  = array_merge( array( $stored['model'] ), $settings['fallback'] ? array_slice( $provider->fallbacks( $stored['models'], $stored['model'] ), 0, self::FALLBACKS ) : array() );
		$answer  = new WP_Error( 'iftp_btn_ai_off', __( 'Connect an AI first.', 'ifthenpay-pay-button' ) );

		foreach ( $models as $model ) {
			$left = self::BUDGET - ( time() - $started );

			if ( $left < 15 ) {
				break;
			}

			$provider->set_timeout( min( $left, $settings['wait'] > 0 ? $settings['wait'] : 90 ) );
			$answer = $provider->complete( $stored['key'], $model, $system, $turns, self::schema() );

			if ( ! is_wp_error( $answer ) || ! in_array( (string) $answer->get_error_code(), self::RETRYABLE, true ) ) {
				break;
			}
		}

		return $answer;
	}

	/**
	 * What the model needs to know that changes by the day: today, the codes there are and the buttons they can work on.
	 *
	 * @param array<string, mixed>|null $existing The code being changed, if any.
	 * @phpstan-param Coupon|null $existing
	 */
	private function context( ?array $existing ): string {
		$lines = array( 'Today is ' . wp_date( 'Y-m-d, l' ) . '.' );
		$codes = array();

		foreach ( array_slice( $this->coupons->all(), 0, 60 ) as $coupon ) {
			$codes[] = wp_json_encode(
				array(
					'id'         => $coupon['id'],
					'code'       => $coupon['code'],
					'name'       => $coupon['name'],
					'type'       => $coupon['type'],
					'value'      => $coupon['value'],
					'min_amount' => $coupon['min_amount'],
					'max_uses'   => $coupon['max_uses'],
					'button_ids' => $coupon['button_ids'],
					'products'   => $coupon['products'],
					'starts'     => $coupon['starts_at'] > 0 ? Dates::local( 'Y-m-d', $coupon['starts_at'] ) : '',
					'ends'       => $coupon['expires_at'] > 0 ? Dates::local( 'Y-m-d', $coupon['expires_at'] ) : '',
					'active'     => $coupon['active'],
				)
			);
		}

		$lines[] = array() === $codes ? 'There are no codes yet.' : "The codes that exist now:\n" . implode( "\n", $codes );

		$buttons = array();

		foreach ( array_slice( $this->buttons->all(), 0, 50 ) as $button ) {
			$buttons[] = self::describe( $button );
		}

		$lines[] = array() === $buttons ? 'There are no buttons yet.' : "The buttons, with what they sell and the price, in euros:\n" . implode( "\n", $buttons );

		if ( null !== $existing ) {
			$lines[] = 'The merchant is editing the code with id ' . $existing['id'] . ' (' . $existing['code'] . '). Answer with exactly that one code, keeping its id, and repeat every value that does not change.';
		}

		$lines[] = 'The merchant says:';

		return implode( "\n\n", $lines );
	}

	/**
	 * A button for the model: its id, title, what it charges and, when it sells several things, each product with its key and price.
	 * Read from the merchant's own buttons each time, so the model can tell small from big without being told.
	 *
	 * @param Button $button The button.
	 */
	private static function describe( Button $button ): string {
		$title = wp_specialchars_decode( $button->title, ENT_QUOTES );
		$mode  = $button->mode();

		if ( Button::MODE_FIXED !== $mode ) {
			// No fixed price: say what is known about the amounts, so the model can place it or leave it out.
			if ( Button::MODE_LINK === $mode ) {
				return $button->id . ': ' . $title . ' (no fixed price: the amount comes from each pay link)';
			}

			$hints = array();

			if ( $button->config['min'] > 0 ) {
				$hints[] = 'from ' . number_format( $button->config['min'], 2, '.', '' );
			}

			if ( $button->config['max'] > 0 ) {
				$hints[] = 'up to ' . number_format( $button->config['max'], 2, '.', '' );
			}

			if ( array() !== $button->config['presets'] ) {
				$hints[] = 'suggested ' . implode( ', ', array_map( static fn( $preset ): string => number_format( (float) $preset, 2, '.', '' ), array_slice( $button->config['presets'], 0, 6 ) ) );
			}

			return $button->id . ': ' . $title . ' (no fixed price: the payer chooses the amount' . ( array() !== $hints ? '; ' . implode( ', ', $hints ) : '' ) . ')';
		}

		$products = Spots::products( $button );
		$line     = $button->id . ': ' . $title . ' (' . number_format( $button->config['amount'], 2, '.', '' ) . ' fixed)';

		if ( count( $products ) > 1 ) {
			$parts = array();

			foreach ( array_slice( $products, 0, 12, true ) as $key => $product ) {
				$parts[] = wp_json_encode( (string) $key ) . ' = ' . wp_specialchars_decode( $product['label'], ENT_QUOTES ) . ' ' . number_format( $product['price'], 2, '.', '' );
			}

			$line .= '; products (key = name price): ' . implode( ' | ', $parts );
		}

		return $line;
	}

	/**
	 * The instructions for the model.
	 *
	 * @param bool $editing Whether one code is being changed.
	 */
	private static function instructions( bool $editing ): string {
		return implode(
			"\n",
			array(
				'You manage discount codes for "ifthenpay | Pay Button", a WordPress plugin that takes payments in Portugal. Amounts are euros. A merchant tells you what codes they want and you answer with the codes to ' . ( $editing ? 'change' : 'add or change' ) . '. Nothing is saved until the merchant reviews your answer and applies it.',
				'',
				'# Rules',
				'- Answer only in the JSON shape you are given.',
				'- Do exactly what was asked, nothing more. If they ask for 5 codes, send 5; if they ask for 25, send all 25 (never fewer than asked, up to ' . self::MAX_CODES . ' in one answer; beyond that, send the first ' . self::MAX_CODES . ' and say so). If they ask for a change, send only the codes that change, each with its id and every value repeated, changed or not.',
				'- A new code has id 0. To change a code that exists, use its id from the list; never invent an id, and never reuse a code that is already in the list for a new one.',
				'- A code is upper case letters, numbers, dashes or underscores, 3 to 40 characters, easy to type and to remember (SUMMER15, WELCOME10). When the merchant asks for several codes for a campaign, give each its own code unless they ask for one shared code.',
				'- type "percent" takes value percent off (above 0, at most 100); type "fixed" takes value euros off. Use the type the merchant says; with no hint, a percentage.',
				'- Name every code. The name is for the merchant: short and clear, saying what the code is for ("Christmas day 7", "Welcome offer", "VIP customers"). Leave it empty only if the merchant says they do not want names. When you change a code, keep its name unless asked.',
				'- Dates are YYYY-MM-DD in the merchant\'s calendar, worked out from today, always the next time it comes round (never a date in the past unless asked). "Until the end of the month" is that month\'s last day.',
				'- Set starts and ends yourself whenever the request implies a time, not only when dates are spelled out: an event or season (Christmas, Black Friday, back to school, summer) means its usual days; "a week", "this weekend", "until Friday" are worked out from today; a run of codes "one for each of N days" means each code is valid on its own single day (starts and ends the same day), in order, unless told otherwise. Say in your reply which dates you chose, so they can be corrected. Leave starts and ends empty only when nothing suggests a time (a welcome code, a loyalty code).',
				'- Unless told otherwise: min_amount 0, max_uses 0 (no limit), button_ids empty (every button), products empty (every product), active true.',
				'- You can see every button with its price. When the merchant describes buttons by size or price ("small", "cheap", "the expensive ones", "under 20 euros"), pick the buttons yourself by comparing those prices, and say in the reply which ones you picked. Small and expensive are relative: compare the prices of this merchant\'s own buttons, splitting them into low, middle and high thirds; ask only if there are no buttons or all cost the same. A button marked "no fixed price" has no real price: leave it out of size or price picks unless it shows suggested amounts or a range you can compare, and when you leave buttons out for that reason, say so in your reply.',
				'- button_ids is the buttons a code works on. Use products only to narrow a button that sells several things (list the button id and the product key exactly as shown); a code on a button with one product needs no products entry. Never invent ids or keys.',
				'- Do not make up limits, minimums or dates the merchant did not ask for. When you are asked for a run of codes, vary the number in the code (01, 02, …) and the discount as described, and keep each code\'s button_ids and products as asked.',
				'- If a request cannot be done, or you need one fact first (for example, how large the discount should be), send an empty list and put the question in the reply. Never guess a discount value.',
				'- Reply in the language the merchant writes in, in one or two short sentences, with no markdown.',
			)
		);
	}

	/**
	 * A day as Y-m-d, or an empty string when it is not one.
	 *
	 * @param mixed $day What came in.
	 */
	private static function day( $day ): string {
		if ( ! is_string( $day ) || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', trim( $day ), $match ) || ! checkdate( (int) $match[2], (int) $match[3], (int) $match[1] ) ) {
			return '';
		}

		return trim( $day );
	}

	/**
	 * A day as a time on the site's calendar, 0 for none.
	 *
	 * @param string $day   Y-m-d, or ''.
	 * @param bool   $until Whether it is the last day, which runs to the end of it.
	 */
	private static function day_to_time( string $day, bool $until ): int {
		if ( '' === $day ) {
			return 0;
		}

		$date = date_create_immutable( $day . ( $until ? ' 23:59:59' : ' 00:00:00' ), wp_timezone() );

		return false !== $date ? $date->getTimestamp() : 0;
	}
}
