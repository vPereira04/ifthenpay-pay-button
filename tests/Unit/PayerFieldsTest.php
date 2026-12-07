<?php
/**
 * The payer's name, email and phone are ordinary form fields, and an old button's "details" block turns into them.
 *
 * @package Ifthenpay\PayButton
 */

declare(strict_types=1);

namespace Ifthenpay\PayButton\Tests\Unit;

use Ifthenpay\PayButton\Buttons\Button;
use Ifthenpay\PayButton\Buttons\FormFields;
use PHPUnit\Framework\TestCase;

class PayerFieldsTest extends TestCase {

	public function test_a_new_form_asks_name_email_and_phone(): void {
		$form = FormFields::sanitize( FormFields::defaults() );

		$this->assertSame( array( 'amount', 'name', 'email', 'phone' ), array_column( $form, 'id' ) );
		$this->assertSame( array( false, true, true, false ), array_column( $form, 'required' ) );
	}

	public function test_an_old_details_block_becomes_the_fields_that_were_on_in_their_old_order(): void {
		$old = array(
			array( 'id' => 'amount', 'type' => 'amount' ),
			array( 'id' => 'details', 'type' => 'details' ),
			array( 'id' => 'size', 'type' => 'text', 'label' => 'Size' ),
		);

		$states = array( 'name' => 'required', 'email' => 'optional', 'phone' => 'off', 'nif' => 'required', 'note' => 'off' );
		$form   = FormFields::sanitize( FormFields::expand_details( $old, $states, array( 'email' => 'mail' ), '' ) );

		$this->assertSame( array( 'amount', 'name', 'email', 'nif', 'size' ), array_column( $form, 'id' ) );
		$this->assertSame( array( false, true, false, true, false ), array_column( $form, 'required' ) );
		$this->assertSame( 'mail', $form[2]['icon'] );
	}

	public function test_a_button_that_never_saved_a_form_gets_its_switches_as_fields(): void {
		$config = Button::sanitize_config( array( 'fields' => array( 'name' => 'required', 'email' => 'required', 'phone' => 'optional' ) ) );

		$this->assertSame( array( 'amount', 'name', 'email', 'phone' ), array_column( $config['form'], 'id' ) );
		$this->assertSame( array( 'off' ), array_values( array_unique( $config['fields'] ) ) );
	}

	public function test_a_saved_form_without_them_stays_without_them(): void {
		$config = Button::sanitize_config( array( 'form' => array( array( 'id' => 'amount', 'type' => 'amount' ) ), 'fields' => array( 'name' => 'required' ) ) );

		$this->assertSame( array( 'amount' ), array_column( $config['form'], 'id' ) );
	}

	public function test_only_a_field_of_the_right_type_is_kept_as_the_payer(): void {
		$form = FormFields::sanitize( FormFields::defaults() );

		$this->assertSame( 'customer_name', FormFields::payer_key( $form[1] ) );
		$this->assertSame( 'customer_email', FormFields::payer_key( $form[2] ) );

		$form[2]['type'] = 'number';

		$this->assertNull( FormFields::payer_key( $form[2] ) );
	}
}
