<?php
/**
 * Checks how {tags} in a message are swapped for the payer's values.
 *
 * @package Ifthenpay\PayButton
 */

declare(strict_types=1);

namespace Ifthenpay\PayButton\Tests\Unit;

use Ifthenpay\PayButton\Checkout\MergeTags;
use PHPUnit\Framework\TestCase;

/**
 * Messages and emails carry payer-typed values, so escaping and the unknown-tag rules matter.
 */
final class MergeTagsTest extends TestCase
{

    public function test_known_tags_are_swapped(): void
    {
        $text = MergeTags::replace('Thanks {name}, {amount} received.', array('name' => 'Ana', 'amount' => '10.00 €'), false);

        $this->assertSame('Thanks Ana, 10.00 € received.', $text);
    }

    public function test_html_values_are_escaped_but_plain_text_is_not(): void
    {
        $values = array('name' => '<script>alert(1)</script>');

        $this->assertSame('Hi &lt;script&gt;alert(1)&lt;/script&gt;', MergeTags::replace('Hi {name}', $values, true));
        $this->assertSame('Hi <script>alert(1)</script>', MergeTags::replace('Hi {name}', $values, false));
    }

    public function test_an_unknown_tag_stays_visible_so_a_typo_is_noticed(): void
    {
        $this->assertSame('Hello {nmae}', MergeTags::replace('Hello {nmae}', array('name' => 'Ana'), false));
    }

    public function test_an_unanswered_field_tag_is_empty(): void
    {
        $this->assertSame('Seat: .', MergeTags::replace('Seat: {field:seat}.', array(), false));
        $this->assertSame('Seat: 12B.', MergeTags::replace('Seat: {field:seat}.', array('field:seat' => '12B'), false));
    }

    public function test_text_without_braces_is_returned_untouched(): void
    {
        $this->assertSame('Plain text', MergeTags::replace('Plain text', array('name' => 'Ana'), true));
    }

    public function test_a_value_that_looks_like_a_tag_is_not_swapped_again(): void
    {
        $text = MergeTags::replace('{name}', array('name' => '{amount}', 'amount' => 'SECRET'), false);

        $this->assertSame('{amount}', $text);
    }
}
