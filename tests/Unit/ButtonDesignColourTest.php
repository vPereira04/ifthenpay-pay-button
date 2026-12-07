<?php
/**
 * Checks the colour helpers the button design uses to keep text readable.
 *
 * @package Ifthenpay\PayButton
 */

declare(strict_types=1);

namespace Ifthenpay\PayButton\Tests\Unit;

use Ifthenpay\PayButton\Buttons\ButtonDesign;
use PHPUnit\Framework\TestCase;

/**
 * A wrong hex or a wrong text colour ends up on a payer's screen, so both helpers are pinned.
 */
final class ButtonDesignColourTest extends TestCase
{

    /**
     * @dataProvider hexes
     */
    public function test_hex_accepts_only_real_colours(string $raw, string $expected): void
    {
        $this->assertSame($expected, ButtonDesign::hex($raw));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function hexes(): array
    {
        return array(
            'six digits'         => array('#00609C', '#00609c'),
            'short form'         => array('#0af', '#00aaff'),
            'padded'             => array('  #FFF ', '#ffffff'),
            'no hash'            => array('00609c', ''),
            'wrong length'       => array('#12345', ''),
            'not hex'            => array('#zzzzzz', ''),
            'a css function'     => array('rgb(0,0,0)', ''),
            'an injection try'   => array('#fff;}body{x:y', ''),
            'empty'              => array('', ''),
        );
    }

    public function test_text_on_a_dark_colour_is_white_and_on_a_light_one_is_dark(): void
    {
        $this->assertSame(ButtonDesign::on_color('#ffffff'), ButtonDesign::on_color('#fafafa'));
        $this->assertNotSame(ButtonDesign::on_color('#000000'), ButtonDesign::on_color('#ffffff'));
        $this->assertSame('#ffffff', strtolower(ButtonDesign::on_color('#00609c')), 'the ifthenpay blue takes white text');
        $this->assertNotSame('#ffffff', strtolower(ButtonDesign::on_color('#ffd400')), 'a bright yellow takes dark text');
    }
}
