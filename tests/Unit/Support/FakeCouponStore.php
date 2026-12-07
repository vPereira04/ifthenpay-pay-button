<?php
/**
 * In-memory stand-in for the codes' storage, so the AI's checks can run without a database.
 *
 * @package Ifthenpay\PayButton
 */

declare(strict_types=1);

namespace Ifthenpay\PayButton\Tests\Unit\Support;

use Ifthenpay\PayButton\Repository\CouponStore;
use WP_Error;

/**
 * Codes kept in an array. save() follows the real one's two rules that matter here: a code is unique, and the code and value are valid.
 */
final class FakeCouponStore extends CouponStore {

	/**
	 * The codes, by id.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public array $rows = array();

	/**
	 * What save() was given, in order.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public array $saved = array();

	/**
	 * Adds a code to the store.
	 *
	 * @param array<string, mixed> $fields What differs from a plain 10% code.
	 */
	public function seed( array $fields ): int {
		$id = count( $this->rows ) + 1;

		$this->rows[ $id ] = $fields + array(
			'id'         => $id,
			'code'       => 'CODE' . $id,
			'name'       => '',
			'type'       => self::TYPE_PERCENT,
			'value'      => 10.0,
			'min_amount' => 0.0,
			'max_uses'   => 0,
			'button_ids' => array(),
			'products'   => array(),
			'starts_at'  => 0,
			'expires_at' => 0,
			'active'     => true,
			'created_at' => 0,
		);

		return $id;
	}

	/**
	 * Every code, newest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all(): array {
		return array_reverse( array_values( $this->rows ) );
	}

	/**
	 * One code.
	 *
	 * @param int $id The id.
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		return $this->rows[ $id ] ?? null;
	}

	/**
	 * Stores a code the way the real one would.
	 *
	 * @param array<string, mixed> $data The form.
	 * @param int                  $id   The code to change, or 0.
	 * @return int|WP_Error
	 */
	public function save( array $data, int $id = 0 ) {
		$code = self::normalize( is_string( $data['code'] ?? null ) ? $data['code'] : '' );

		foreach ( $this->rows as $row ) {
			if ( $row['code'] === $code && $row['id'] !== $id ) {
				return new WP_Error( 'taken', 'There is already a code like that.' );
			}
		}

		if ( 1 !== preg_match( self::CODE_PATTERN, $code ) || ( $data['value'] ?? 0 ) <= 0 ) {
			return new WP_Error( 'invalid', 'Not a valid code.' );
		}

		$this->saved[] = $data;

		if ( $id > 0 ) {
			$this->rows[ $id ] = array_merge( $this->rows[ $id ], array( 'code' => $code ), array_diff_key( $data, array( 'code' => 1 ) ) );

			return $id;
		}

		return $this->seed( array( 'code' => $code ) + $data );
	}
}
