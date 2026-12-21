<?php

namespace Tests\Feature;

use App\Services\MMS\EmailPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * An email (a .msg dragged into a matter's OneDrive folder) whose own colours or borders the PDF engine can't draw
 * — "Invalid color input, binary color string expected" — is kept all the same: its PDF made, its words in it.
 */
class EmailPdfColorsTest extends TestCase
{
    use RefreshDatabase;

    private function pdf(string $html): string
    {
        return EmailPdf::render('مستند 4', $html, ['name' => 'Court', 'address' => 'court@gov.ae'], 'JPA', ['iflas@jpa.ae'], received: true);
    }

    public function test_borders_drawn_in_relief_with_no_colour_known_are_drawn_solid(): void
    {
        // An Outlook table: borders "inset" with windowtext, or with no colour at all — mPDF failed on both.
        $html = '<table border="1" style="border:outset 1.5pt"><tr><td style="border:1pt inset windowtext;padding:4px">شهادة المستخدم النهائي</td>'
            .'<td style="border-top:ridge;border-bottom: groove 2px">x</td></tr></table>';

        $this->assertStringStartsWith('%PDF', $this->pdf($html));

        $flat = EmailPdf::flatBorders($html);
        $this->assertStringNotContainsString('inset', $flat);
        $this->assertStringContainsString('border:1pt solid windowtext', $flat);
        $this->assertStringContainsString('border-bottom: solid 2px', $flat);
        // Words that are not a border's left as they are.
        $this->assertSame('<p>The inset of the ridge</p>', EmailPdf::flatBorders('<p>The inset of the ridge</p>'));
    }

    public function test_any_other_colour_it_cannot_draw_is_left_out_and_the_words_kept(): void
    {
        $html = '<style>p { color: red }</style><p style="color:spot(x); font-weight:bold" bgcolor="#fff">البريد المرسل من المدعية</p>';

        $this->assertStringStartsWith('%PDF', $this->pdf($html));
        $this->assertSame('<p style=" font-weight:bold">البريد المرسل من المدعية</p>', EmailPdf::withoutColors($html));
    }
}
