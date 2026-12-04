<?php
/**
 * Paid receipts: one for the payer, one for the site owner.
 *
 * @package Ifthenpay\PayButton
 */

declare(strict_types=1);

namespace Ifthenpay\PayButton\Mail;

use Ifthenpay\PayButton\Admin\Entries\EntriesPage;
use Ifthenpay\PayButton\Checkout\CheckoutService;
use Ifthenpay\PayButton\Dates;
use Ifthenpay\PayButton\Pdf\ReceiptPdf;
use Ifthenpay\PayButton\Repository\CheckoutSettings;
use Ifthenpay\PayButton\Repository\TransactionStore;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends both emails once ifthenpay confirms a payment. Only then: a payer coming back to the site proves nothing.
 *
 * @phpstan-import-type Transaction from TransactionStore
 */
class ReceiptEmail {

	/**
	 * Transactions storage.
	 *
	 * @var TransactionStore
	 */
	private TransactionStore $transactions;

	/**
	 * Checkout settings.
	 *
	 * @var CheckoutSettings
	 */
	private CheckoutSettings $settings;

	/**
	 * Sets up the sender.
	 *
	 * @param TransactionStore|null $transactions Transactions storage.
	 * @param CheckoutSettings|null $settings     Checkout settings.
	 */
	public function __construct( ?TransactionStore $transactions = null, ?CheckoutSettings $settings = null ) {
		$this->transactions = $transactions ?? new TransactionStore();
		$this->settings     = $settings ?? new CheckoutSettings();
	}

	/**
	 * Hooks the paid event.
	 */
	public function register(): void {
		add_action( 'iftp_btn_payment_paid', array( $this, 'send' ) );
	}

	/**
	 * Sends whichever of the two emails is switched on.
	 *
	 * @param string $ref The transaction reference.
	 */
	public function send( string $ref ): void {
		$record = $this->transactions->get( $ref );

		if ( null === $record ) {
			return;
		}

		$switched = switch_to_locale( get_locale() );
		$pairs    = $this->transactions->entry_data_pairs( $record );
		$headers  = array( 'Content-Type: text/html; charset=UTF-8' );

		if ( $this->settings->get_receipt_payer() && is_email( $record['customer_email'] ) ) {
			$this->mail_payer( $record, $pairs );
		}

		if ( $this->settings->get_notify_admin() ) {
			wp_mail(
				$this->settings->get_notify_email(),
				/* translators: 1: the amount, 2: the payer's name or email */
				sprintf( __( 'New payment: %1$s from %2$s', 'ifthenpay-pay-button' ), CheckoutService::format_money( $record['amount'] ), '' !== $record['customer_name'] ? $record['customer_name'] : ( '' !== $record['customer_email'] ? $record['customer_email'] : __( 'a payer', 'ifthenpay-pay-button' ) ) ),
				self::render( __( 'New payment', 'ifthenpay-pay-button' ), __( 'ifthenpay confirmed this payment.', 'ifthenpay-pay-button' ), $record, $pairs, EntriesPage::search_url( $record['ref'] ) ),
				$headers
			);
		}

		if ( $switched ) {
			restore_previous_locale();
		}
	}

	/**
	 * Whether a row is a paid payment with a valid customer email to send a receipt to.
	 *
	 * @param array<string, mixed> $record A transaction row.
	 * @phpstan-param Transaction $record
	 */
	public static function can_resend( array $record ): bool {
		return TransactionStore::STATUS_PAID === $record['status'] && false !== is_email( $record['customer_email'] );
	}

	/**
	 * Sends the payer's receipt again, on an admin's say-so. The "Receipt to the payer" setting doesn't apply here,
	 * and I never send the owner's notice a second time.
	 *
	 * @param array<string, mixed>|null $record The transaction row, or null when the ref is gone.
	 * @phpstan-param Transaction|null $record
	 * @return string PaymentEmailSender::SENT, INELIGIBLE or MAIL_FAILED.
	 */
	public function resend_to_payer( ?array $record ): string {
		if ( null === $record || ! self::can_resend( $record ) ) {
			return PaymentEmailSender::INELIGIBLE;
		}

		$switched = switch_to_locale( get_locale() );
		$sent     = $this->mail_payer( $record, $this->transactions->entry_data_pairs( $record ) );

		if ( $switched ) {
			restore_previous_locale();
		}

		return $sent ? PaymentEmailSender::SENT : PaymentEmailSender::MAIL_FAILED;
	}

	/**
	 * Mails the payer's receipt.
	 *
	 * @param array<string, mixed>                            $record The transaction row.
	 * @param array<int, array{label: string, value: string}> $pairs  The submitted details.
	 * @phpstan-param Transaction $record
	 */
	private function mail_payer( array $record, array $pairs ): bool {
		$site    = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		$reply   = (string) get_option( 'admin_email' );

		$pdf = $this->settings->get_receipt_pdf() ? self::write_pdf( $record, $pairs ) : '';

		$sent = wp_mail(
			$record['customer_email'],
			/* translators: %s: the site name */
			sprintf( __( 'Your payment to %s', 'ifthenpay-pay-button' ), $site ),
			self::render(
				__( 'Payment received', 'ifthenpay-pay-button' ),
				'' !== $record['customer_name']
					/* translators: %s: the payer's name */
					? sprintf( __( 'Hi %s, thank you. Your payment was received.', 'ifthenpay-pay-button' ), $record['customer_name'] )
					: __( 'Thank you. Your payment was received.', 'ifthenpay-pay-button' ),
				$record,
				$pairs,
				''
			),
			is_email( $reply ) ? array_merge( $headers, array( 'Reply-To: ' . $reply ) ) : $headers,
			'' !== $pdf ? array( $pdf ) : array()
		);

		if ( '' !== $pdf ) {
			wp_delete_file( $pdf );
		}

		return $sent;
	}

	/**
	 * Writes the receipt PDF to a temporary file wp_mail() can attach, named like the download.
	 *
	 * @param array<string, mixed>                            $record The transaction row.
	 * @param array<int, array{label: string, value: string}> $pairs  The submitted details.
	 * @phpstan-param Transaction $record
	 * @return string The file's path, or '' when it couldn't be written (the email then goes without it).
	 */
	private static function write_pdf( array $record, array $pairs ): string {
		$dir  = get_temp_dir();
		$path = trailingslashit( $dir ) . wp_unique_filename( $dir, ReceiptPdf::filename( $record ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a short-lived temp file to attach; WP_Filesystem is for the content folders.
		return false !== file_put_contents( $path, ReceiptPdf::build( $record, $pairs ) ) ? $path : '';
	}

	/**
	 * The email body: a card with the amount, the details table and, for the owner, a link to the payment.
	 *
	 * @param string                                          $heading The heading.
	 * @param string                                          $intro   The line under it.
	 * @param array<string, mixed>                            $record  The transaction row.
	 * @param array<int, array{label: string, value: string}> $pairs   The submitted details.
	 * @param string                                          $link    The admin link, or '' for the payer.
	 * @phpstan-param Transaction $record
	 */
	public static function render( string $heading, string $intro, array $record, array $pairs, string $link ): string {
		$rows = array_merge(
			array(
				array(
					'label' => __( 'Reference', 'ifthenpay-pay-button' ),
					'value' => $record['ref'],
				),
				array(
					'label' => __( 'Method', 'ifthenpay-pay-button' ),
					'value' => $record['pay_method'],
				),
				array(
					'label' => __( 'Date', 'ifthenpay-pay-button' ),
					'value' => Dates::local( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), $record['updated_at'] ),
				),
			),
			'' !== $record['external_ref'] ? array(
				array(
					'label' => __( 'Your reference', 'ifthenpay-pay-button' ),
					'value' => $record['external_ref'],
				),
			) : array(),
			$pairs
		);

		return PaymentCard::render(
			$heading,
			$intro,
			$record['amount'],
			$rows,
			$link,
			__( 'Open the payment', 'ifthenpay-pay-button' ),
			__( 'Payment processed securely by ifthenpay.', 'ifthenpay-pay-button' )
		);
	}
}
