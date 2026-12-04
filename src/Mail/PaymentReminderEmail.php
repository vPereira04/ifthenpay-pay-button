<?php
/**
 * The reminder to a payer whose payment link is about to run out.
 *
 * @package Ifthenpay\PayButton
 */

declare(strict_types=1);

namespace Ifthenpay\PayButton\Mail;

use Ifthenpay\PayButton\Dates;
use Ifthenpay\PayButton\Repository\TransactionStore;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One short email with the amount, when the link ends and a button to finish paying.
 *
 * @phpstan-import-type Transaction from TransactionStore
 */
final class PaymentReminderEmail {

	/**
	 * Static-only helper.
	 */
	private function __construct() {
	}

	/**
	 * Mails the reminder, in the site's language.
	 *
	 * @param array<string, mixed> $record  The pending payment.
	 * @param int                  $ends_at When its link stops working.
	 * @phpstan-param Transaction $record
	 */
	public static function send( array $record, int $ends_at ): bool {
		$switched = switch_to_locale( get_locale() );
		$site     = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$headers  = array( 'Content-Type: text/html; charset=UTF-8' );
		$reply    = (string) get_option( 'admin_email' );

		if ( is_email( $reply ) ) {
			$headers[] = 'Reply-To: ' . $reply;
		}

		$sent = wp_mail(
			$record['customer_email'],
			/* translators: %s: the site name */
			sprintf( __( 'Your payment to %s is still waiting', 'ifthenpay-pay-button' ), $site ),
			self::render( $record, $ends_at ),
			$headers
		);

		if ( $switched ) {
			restore_previous_locale();
		}

		return $sent;
	}

	/**
	 * The email body.
	 *
	 * @param array<string, mixed> $record  The pending payment.
	 * @param int                  $ends_at When its link stops working.
	 * @phpstan-param Transaction $record
	 */
	public static function render( array $record, int $ends_at ): string {
		$greeting = '' !== $record['customer_name']
			/* translators: %s: the payer's name */
			? sprintf( __( 'Hi %s,', 'ifthenpay-pay-button' ), $record['customer_name'] )
			: __( 'Hi,', 'ifthenpay-pay-button' );
		$ends = Dates::local( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), $ends_at );

		return PaymentCard::render(
			__( 'Your payment is still waiting', 'ifthenpay-pay-button' ),
			$greeting . ' ' . __( 'you started a payment and it isn\'t finished yet. You can still complete it with the button below.', 'ifthenpay-pay-button' ),
			$record['amount'],
			array(
				array(
					'label' => __( 'Reference', 'ifthenpay-pay-button' ),
					'value' => $record['ref'],
				),
				array(
					'label' => __( 'Pay before', 'ifthenpay-pay-button' ),
					'value' => $ends,
				),
			),
			$record['payment_url'],
			__( 'Pay now', 'ifthenpay-pay-button' ),
			__( 'If you already paid or no longer want to, you can ignore this email. Payment processed securely by ifthenpay.', 'ifthenpay-pay-button' )
		);
	}
}
