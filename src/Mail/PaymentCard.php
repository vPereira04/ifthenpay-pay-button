<?php
/**
 * The card layout the payment emails share.
 *
 * @package Ifthenpay\PayButton
 */

declare(strict_types=1);

namespace Ifthenpay\PayButton\Mail;

use Ifthenpay\PayButton\Checkout\CheckoutService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A heading, a line under it, the amount, a table of details, an optional button and a footnote.
 */
final class PaymentCard {

	/**
	 * Static-only helper.
	 */
	private function __construct() {
	}

	/**
	 * Draws the email body.
	 *
	 * @param string                                          $heading    The heading.
	 * @param string                                          $intro      The line under it.
	 * @param float                                           $amount     The amount.
	 * @param array<int, array{label: string, value: string}> $rows       The details; a row with no value is left out.
	 * @param string                                          $link       The button's link, or '' for no button.
	 * @param string                                          $link_label The button's text.
	 * @param string                                          $footnote   The small print at the bottom.
	 */
	public static function render( string $heading, string $intro, float $amount, array $rows, string $link, string $link_label, string $footnote ): string {
		ob_start();
		?>
<!DOCTYPE html>
<html>
<body style="margin:0;padding:0;background:#eef1f6;">
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#eef1f6;padding:32px 12px;font-family:-apple-system,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#121a2c;">
		<tr>
			<td align="center">
				<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;background:#fdfdfe;border-radius:18px;padding:32px 28px;">
					<tr>
						<td style="font-size:13px;font-weight:600;color:#66708a;padding-bottom:18px;"><?php echo esc_html( (string) get_bloginfo( 'name' ) ); ?></td>
					</tr>
					<tr>
						<td style="font-size:22px;font-weight:700;padding-bottom:6px;"><?php echo esc_html( $heading ); ?></td>
					</tr>
					<tr>
						<td style="font-size:15px;line-height:1.5;color:#2f3a50;padding-bottom:20px;"><?php echo esc_html( $intro ); ?></td>
					</tr>
					<tr>
						<td style="font-size:34px;font-weight:750;letter-spacing:-0.02em;padding-bottom:22px;"><?php echo esc_html( CheckoutService::format_money( $amount ) ); ?></td>
					</tr>
					<tr>
						<td>
							<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f2f4f8;border-radius:12px;font-size:14px;">
								<?php foreach ( $rows as $row ) : ?>
									<?php
									if ( '' === $row['value'] ) {
										continue;
									}
									?>
									<tr>
										<td style="padding:9px 14px;color:#66708a;vertical-align:top;"><?php echo esc_html( $row['label'] ); ?></td>
										<td style="padding:9px 14px;font-weight:600;text-align:right;word-break:break-word;"><?php echo nl2br( esc_html( $row['value'] ) ); ?></td>
									</tr>
								<?php endforeach; ?>
							</table>
						</td>
					</tr>
					<?php if ( '' !== $link ) : ?>
						<tr>
							<td style="padding-top:22px;">
								<a href="<?php echo esc_url( $link ); ?>" style="display:inline-block;background:#00609c;color:#ffffff;text-decoration:none;font-weight:600;font-size:15px;padding:12px 20px;border-radius:10px;"><?php echo esc_html( $link_label ); ?></a>
							</td>
						</tr>
					<?php endif; ?>
					<tr>
						<td style="padding-top:26px;font-size:12px;color:#98a1b5;"><?php echo esc_html( $footnote ); ?></td>
					</tr>
				</table>
			</td>
		</tr>
	</table>
</body>
</html>
		<?php
		return (string) ob_get_clean();
	}
}
