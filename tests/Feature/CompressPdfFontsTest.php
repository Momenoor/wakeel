<?php

namespace Tests\Feature;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Compress PDF made as small as a desktop tool makes it: fonts cut down to the tables a viewer reads and the glyphs
 * the pages show (resources/js/pdf-compressor/fonts.js), and pictures kept at the level's resolution of the size
 * they are shown at on the page (usage.js, compress.js) — run in Node on a small PDF made by tests/js/compress-pdf.mjs.
 */
class CompressPdfFontsTest extends TestCase
{
    /** @var array<string, mixed> */
    private static array $result;

    protected function setUp(): void
    {
        parent::setUp();

        $node = (new ExecutableFinder)->find('node');

        if (! $node || ! is_dir(base_path('node_modules/pdf-lib'))) {
            $this->markTestSkipped('Node and the app\'s node_modules are needed to run the compressor.');
        }

        if (! isset(self::$result)) {
            $process = new Process([$node, base_path('tests/js/compress-pdf.mjs'), base_path('node_modules/pdfjs-dist/standard_fonts/LiberationSans-Regular.ttf')], base_path());
            $process->setTimeout(120)->mustRun();
            self::$result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        }
    }

    public function test_the_text_each_font_shows_and_the_size_each_picture_is_shown_at_are_read_from_the_page(): void
    {
        $result = self::$result;

        $this->assertTrue($result['fontsSure']);
        // <00240025> Tj and [<0026> -20 <0024>] TJ: glyphs 36, 37, 38; (Hi) by WinAnsi codes 72 and 105.
        $this->assertSame([36, 37, 38], $result['cidCodes']);
        $this->assertSame([36, 37, 38], $result['programGids']);
        $this->assertSame([72, 105], $result['copyCodes']);
        // Shown an inch square on the page (and smaller inside a form): its largest size counts.
        $this->assertEquals(['width' => 1, 'height' => 1], $result['scanShown']);
        $this->assertFalse($result['unshownKnown']);
    }

    public function test_a_picture_keeps_the_levels_resolution_of_the_size_it_is_shown_at(): void
    {
        $plans = self::$result['plans'];

        // A 3000-pixel scan shown an inch square: 200, 130, 100 and 75 dpi.
        $this->assertSame([200, 200], $plans['light']['scan']);
        $this->assertSame([130, 130], $plans['balanced']['scan']);
        $this->assertSame([100, 100], $plans['strong']['scan']);
        $this->assertSame([75, 75], $plans['maximum']['scan']);
        // One not seen on a page is only held to the level's longest side.
        $this->assertSame([1000, 1000], $plans['balanced']['unshown']);
        $this->assertSame([900, 900], $plans['maximum']['unshown']);
    }

    public function test_fonts_keep_only_the_tables_a_viewer_reads_and_the_glyphs_shown(): void
    {
        $result = self::$result;
        $viewerTables = ['OS/2', 'cmap', 'gasp', 'glyf', 'head', 'hhea', 'hmtx', 'loca', 'maxp', 'name', 'post'];

        $this->assertContains('GPOS', $result['original']['tags']);
        $this->assertContains('GSUB', $result['original']['tags']);
        $this->assertSame(2, $result['trimmed']);
        $this->assertTrue($result['smaller']);

        // Shown by glyph number: glyph 0 and the three shown keep their outlines, every glyph keeps its number.
        $this->assertSame($viewerTables, $result['cidFontAfter']['tags']);
        $this->assertSame([0, 36, 37, 38], $result['cidFontAfter']['drawn']);
        $this->assertSame($result['original']['glyphs'], $result['cidFontAfter']['glyphs']);
        $this->assertTrue($result['cidFontAfter']['checksumOk']);

        // Shown by character code: "H" and "i" found through the font's own character map.
        $this->assertSame($viewerTables, $result['simpleFontAfter']['tags']);
        $this->assertSame([0, 43, 76], $result['simpleFontAfter']['drawn']);
        $this->assertTrue($result['simpleFontAfter']['checksumOk']);

        $this->assertTrue($result['length1Right']);
        $this->assertTrue($result['reloads']);
    }

    public function test_hinting_stays_unless_the_level_lets_it_go_and_what_is_not_a_font_is_left_alone(): void
    {
        $result = self::$result;

        $this->assertContains('fpgm', $result['withHinting']['tags']);
        $this->assertContains('prep', $result['withHinting']['tags']);
        $this->assertContains('cvt ', $result['withHinting']['tags']);
        $this->assertNotContains('GPOS', $result['withHinting']['tags']);
        $this->assertSame([0, 36], $result['withHinting']['drawn']);
        $this->assertTrue($result['withHinting']['checksumOk']);
        $this->assertNotContains('fpgm', $result['cidFontAfter']['tags']);

        // A font collection: not one to touch.
        $this->assertTrue($result['notAFont']);
    }

    public function test_when_any_text_cannot_be_followed_every_glyph_is_kept(): void
    {
        $this->assertFalse(self::$result['unsure']['fontsSure']);
        $this->assertNull(self::$result['unsure']['programGlyphs']);
    }
}
