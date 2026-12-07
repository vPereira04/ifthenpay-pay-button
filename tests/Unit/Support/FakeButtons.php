<?php
/**
 * In-memory stand-in for the buttons' storage.
 *
 * @package Ifthenpay\PayButton
 */

declare(strict_types=1);

namespace Ifthenpay\PayButton\Tests\Unit\Support;

use Ifthenpay\PayButton\Buttons\Button;
use Ifthenpay\PayButton\Buttons\ButtonRepository;

/**
 * Buttons kept in an array.
 */
final class FakeButtons extends ButtonRepository {

	/**
	 * The buttons.
	 *
	 * @var array<int, Button>
	 */
	public array $buttons = array();

	/**
	 * Adds a fixed-price button.
	 *
	 * @param int                  $id     The id.
	 * @param string               $title  The title.
	 * @param array<string, mixed> $config What differs from the defaults.
	 */
	public function add( int $id, string $title, array $config = array() ): Button {
		$this->buttons[ $id ] = new Button( $id, $title, 'button-' . $id, true, $config );

		return $this->buttons[ $id ];
	}

	/**
	 * Every button.
	 *
	 * @return array<int, Button>
	 */
	public function all(): array {
		return array_values( $this->buttons );
	}
}
