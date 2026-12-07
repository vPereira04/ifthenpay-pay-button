<?php
/**
 * Checks the signed pay links: what the signature locks, who may pass it, and how raw amounts and references are cleaned.
 *
 * @package Ifthenpay\PayButton
 */

declare(strict_types=1);

namespace Ifthenpay\PayButton\Tests\Unit;

use Ifthenpay\PayButton\Bridge\PayLinks;
use Ifthenpay\PayButton\Repository\CheckoutSettings;
use PHPUnit\Framework\TestCase;

/**
 * A signed link fixes its amount and reference, so a payer can't edit them; these tests pin that down.
 */
final class PayLinksTest extends TestCase
{

    private function links(string $secret = 'unit-test-secret-of-at-least-32-characters'): PayLinks
    {
        $settings = new class ($secret) extends CheckoutSettings {
            private string $secret;

            public function __construct(string $secret)
            {
                $this->secret = $secret;
            }

            public function get_signing_secret(): string
            {
                return $this->secret;
            }
        };

        return new PayLinks($settings);
    }

    public function test_a_signature_verifies_for_exactly_what_it_signed(): void
    {
        $links     = $this->links();
        $signature = $links->signature(12, 25.5, 'ORDER-9', 0);

        $this->assertTrue($links->verify(12, 25.5, 'ORDER-9', 0, $signature));
    }

    public function test_changing_any_locked_part_breaks_the_signature(): void
    {
        $links     = $this->links();
        $signature = $links->signature(12, 25.5, 'ORDER-9', 0);

        $this->assertFalse($links->verify(13, 25.5, 'ORDER-9', 0, $signature), 'another button');
        $this->assertFalse($links->verify(12, 1.0, 'ORDER-9', 0, $signature), 'a cheaper amount');
        $this->assertFalse($links->verify(12, 25.5, 'ORDER-10', 0, $signature), 'another reference');
        $this->assertFalse($links->verify(12, 25.5, 'ORDER-9', time() + 3600, $signature), 'a later expiry');
    }

    public function test_another_sites_secret_does_not_verify(): void
    {
        $signature = $this->links('one-site-secret-that-is-long-enough-123')->signature(12, 10.0, '', 0);

        $this->assertFalse($this->links('another-site-secret-long-enough-456')->verify(12, 10.0, '', 0, $signature));
    }

    public function test_an_empty_or_expired_signature_never_verifies(): void
    {
        $links   = $this->links();
        $expired = time() - 60;

        $this->assertFalse($links->verify(12, 10.0, '', 0, ''));
        $this->assertFalse($links->verify(12, 10.0, '', $expired, $links->signature(12, 10.0, '', $expired)), 'a valid signature past its expiry');
    }

    public function test_a_link_with_no_amount_signs_the_same_as_a_zero_amount(): void
    {
        $links = $this->links();

        $this->assertSame($links->signature(5, 0.0, '', 0), $links->signature(5, -0.0, '', 0));
        $this->assertNotSame($links->signature(5, 0.0, '', 0), $links->signature(5, 0.01, '', 0));
    }

    /**
     * @dataProvider amounts
     */
    public function test_amounts_from_form_plugins_are_normalised(string $raw, string $expected): void
    {
        $this->assertSame($expected, PayLinks::clean_amount($raw));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function amounts(): array
    {
        return array(
            'comma decimal'          => array('12,50', '12.50'),
            'euro sign and dot'      => array('€ 12.50', '12.50'),
            'thousands then decimal' => array('1.234,56', '1234.56'),
            'english thousands'      => array('1,234.56', '1234.56'),
            'thousands only'         => array('1.234', '1234.00'),
            'whole number'           => array('7', '7.00'),
            'one decimal'            => array('3.5', '3.50'),
            'zero'                   => array('0', ''),
            'zero with decimals'     => array('0,00', ''),
            'letters only'           => array('abc', ''),
            'empty'                  => array('', ''),
        );
    }

    public function test_a_reference_is_trimmed_stripped_and_cut_to_the_table_width(): void
    {
        $this->assertSame('ORDER-9', PayLinks::clean_reference("  <b>ORDER-9</b>  "));

        $long = PayLinks::clean_reference(str_repeat('x', 500));

        $this->assertLessThanOrEqual(500, strlen($long));
        $this->assertLessThan(500, strlen($long), 'cut to the column width');
    }
}
