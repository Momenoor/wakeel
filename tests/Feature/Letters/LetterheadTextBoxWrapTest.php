<?php

namespace Tests\Feature\Letters;

use App\Filament\Mms\Resources\Letterheads\LetterheadResource;
use App\Filament\Mms\Resources\Letterheads\Pages\DesignLetterhead;
use App\Models\Letterhead;
use App\Models\LetterTemplate;
use App\Models\Matter;
use App\Models\MatterParty;
use App\Models\Party;
use App\Models\User;
use App\Services\MMS\Letters\LetterComposer;
use App\Services\MMS\Letters\LetterDocx;
use App\Services\MMS\Letters\LetterPdf;
use App\Services\Placeholders\MatterPlaceholders;
use App\Services\Placeholders\PlaceholderRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use ZipArchive;

/**
 * A letterhead's text box: its lines break at its width (wrapped, as always) or stay whole as typed
 * (not wrapped: no width, as wide as its longest line), and its text can be justified — in the
 * designer, the PDF, the live view of minutes and the Word file.
 */
class LetterheadTextBoxWrapTest extends TestCase
{
    use RefreshDatabase;

    private const LONG = 'one two three four five six seven eight nine ten';

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create()->assignRole(Role::firstOrCreate(['name' => config('filament-shield.super_admin.name', 'super_admin'), 'guard_name' => 'web'])));
    }

    /**
     * @param  array<string, mixed>  $element
     */
    private function composer(array $element, ?Matter $matter = null): LetterComposer
    {
        $letterhead = Letterhead::create(['name' => 'Office', 'orientation' => 'portrait', 'watermark_type' => 'none', 'elements' => [[
            'type' => 'text', 'page' => 'first', 'x' => 20, 'y' => 30, 'width' => 40, 'content' => self::LONG,
            'font_size' => 11, 'bold' => false, 'align' => 'left', 'color' => '#111827', ...$element,
        ]]]);
        $template = new LetterTemplate(['locale' => 'en', 'subject' => 'S', 'body' => '<p>Body</p>']);

        return new LetterComposer($template, $matter ?? new Matter(['number' => '1', 'year' => 2026]), [], [], 'JPA/2026/1/1', now(), $letterhead);
    }

    private function placed(array $element, ?Matter $matter = null): string
    {
        return (new LetterPdf($this->composer($element, $matter)))->liveLayout()['first'];
    }

    private function wordHeader(array $element, ?Matter $matter = null): string
    {
        $docx = (new LetterDocx($this->composer($element, $matter)))->save(storage_path('app/temp/test-wrap-'.uniqid().'.docx'));
        $zip = new ZipArchive;
        $zip->open($docx);
        $headers = collect(range(0, $zip->numFiles - 1))->map(fn ($i) => $zip->getNameIndex($i))
            ->filter(fn ($name) => str_starts_with($name, 'word/header'))->map(fn ($name) => $zip->getFromName($name))->implode('');
        $zip->close();
        @unlink($docx);

        return $headers;
    }

    public function test_a_text_box_wraps_at_its_width_by_default(): void
    {
        // Saved before the option: wrapped, as it always was.
        $html = $this->placed([]);

        $this->assertStringContainsString('width: 40mm;', $html);
        $this->assertStringContainsString(self::LONG, $html);
        $this->assertTrue(Letterhead::wraps(['type' => 'text']));
        $this->assertSame($html, $this->placed(['wrap' => true]));
    }

    public function test_a_text_box_not_wrapped_keeps_each_line_whole(): void
    {
        $html = $this->placed(['wrap' => false, 'content' => "first line here\nsecond line"]);

        // No width: as wide as its longest line; its spaces don't break.
        $this->assertStringNotContainsString('width: 40mm', $html);
        $this->assertStringContainsString('first&nbsp;line&nbsp;here<br />', $html);
        $this->assertStringContainsString('second&nbsp;line', $html);

        // The PDF still renders.
        $this->assertStringStartsWith('%PDF', (new LetterPdf($this->composer(['wrap' => false])))->render());

        // Word: the spaces don't break there either.
        $word = $this->wordHeader(['wrap' => false, 'content' => "first line here\nsecond line"]);
        $this->assertStringContainsString(">\u{00A0}</w:t>", $word);
        $this->assertStringNotContainsString('> </w:t>', $word);
    }

    public function test_the_wrap_option_is_for_text_boxes_only(): void
    {
        $this->assertTrue(Letterhead::wraps(['type' => 'reference', 'wrap' => false]));
        $this->assertFalse(Letterhead::wraps(['type' => 'text', 'wrap' => false]));
    }

    public function test_a_text_box_can_be_justified(): void
    {
        $this->assertStringContainsString('text-align: justify;', $this->placed(['align' => 'justify']));
        $this->assertStringStartsWith('%PDF', (new LetterPdf($this->composer(['align' => 'justify'])))->render());

        // Word: justified ("both").
        $this->assertStringContainsString('<w:jc w:val="both"/>', $this->wordHeader(['align' => 'justify']));

        // An alignment not offered falls back to the default — never written into the style as is.
        $this->assertStringContainsString('text-align: left;', $this->placed(['align' => 'left; color: red']));
    }

    public function test_the_designer_sets_wrapping_and_justify(): void
    {
        $letterhead = Letterhead::create(['name' => 'Main', 'elements' => [
            ['type' => 'text', 'page' => 'first', 'x' => 20, 'y' => 20, 'width' => 80, 'content' => 'Old box', 'font_size' => 11, 'align' => 'left', 'color' => '#111827'],
        ]]);

        $designer = Livewire::test(DesignLetterhead::class, ['record' => $letterhead->getRouteKey()])
            ->assertSuccessful()
            // A box saved before the option shows as wrapped.
            ->assertSet('elements.0.wrap', true)
            ->call('select', 0)
            ->assertSee(__('Wrap text within the box width'))
            ->assertSee(__('Justify'))
            ->call('addElement', 'text')
            ->assertSet('elements.1.wrap', true)
            ->set('elements.0.wrap', false)
            // Not wrapped, a box placed from the right is moved by the width it is drawn at.
            ->call('setAnchor', 0, 'top-right', 5, 30)
            // Justified, it fills its width again: placed by it.
            ->set('elements.0.align', 'justify')
            ->call('select', 1)
            ->call('setAnchor', 1, 'top-right', 5, 30)
            ->call('save');

        $element = $letterhead->fresh()->elements[0];
        $this->assertSame('justify', $element['align']);
        $this->assertFalse($element['wrap']);
        $this->assertSame('top-right', $element['anchor']);
        // 210 - 20 (its left) - 30 (its drawn width), not its 80 mm width setting.
        $this->assertSame(160.0, (float) $element['x']);
        // The new box, wrapped: by its 80 mm width setting — 210 - 20 - 80.
        $this->assertSame(110.0, (float) $letterhead->fresh()->elements[1]['x']);
        $this->assertTrue(Letterhead::hasWidth($element));

        $designer->call('preview')->assertFileDownloaded('letterhead-preview.pdf');

        $this->get(LetterheadResource::getUrl('design', ['record' => $letterhead]))->assertSuccessful();
    }

    private function matterWithExperts(string ...$names): Matter
    {
        $matter = Matter::factory()->create();
        foreach ($names as $name) {
            MatterParty::create([
                'matter_id' => $matter->id,
                'party_id' => Party::factory()->create(['name' => $name, 'role' => ['role' => 'expert', 'type' => 'certified', 'field' => null]])->id,
                'role' => 'expert',
                'type' => 'certified',
            ]);
        }

        return $matter->fresh();
    }

    public function test_a_loop_is_cut_into_its_items(): void
    {
        $values = MatterPlaceholders::values($this->matterWithExperts('Reda', 'Hany', 'Omar'));

        $this->assertSame(
            ["Experts:\n", ['1. Reda', '2. Hany', '3. Omar'], "\nEnd {{matter.number}}"],
            PlaceholderRenderer::eachParts("Experts:\n{{each matter.main_experts}}{{item.number}}. {{item.name}}{{/each}}\nEnd {{matter.number}}", $values),
        );
        // A list not known here stays in the text, as typed.
        $this->assertSame(['{{each nothing}}x{{/each}}'], PlaceholderRenderer::eachParts('{{each nothing}}x{{/each}}', $values));
    }

    public function test_a_justified_loop_spreads_its_names_across_the_box(): void
    {
        $element = ['align' => 'justify', 'width' => 150, 'content' => "Experts\n{{each matter.main_experts}}{{item.name}}{{/each}}"];

        foreach ([['Reda', 'Hany', 'Omar'], ['Reda', 'Hany', 'Omar', 'Sara']] as $names) {
            $html = $this->placed($element, $this->matterWithExperts(...$names));

            // One row across the whole box, a column each of the same width: the gaps follow the count.
            $this->assertStringContainsString('<table class="spread" autosize="1" style="width: 100%;', $html);
            $width = round(100 / count($names), 3);
            $this->assertSame(count($names), substr_count($html, '<td style="width: '.$width.'%;'));
            foreach ($names as $name) {
                $this->assertStringContainsString('text-align: center; vertical-align: top; font-size: 11pt; color: #111827;">'.$name.'</td>', $html);
            }
            // The text before it on its own line; the loop's line break not doubled.
            $this->assertStringContainsString('Experts<table', $html);
        }

        // Not justified: the names run on as before.
        $this->assertStringContainsString('RedaHanyOmar', $this->placed([...$element, 'align' => 'left'], $this->matterWithExperts('Reda', 'Hany', 'Omar')));

        // Justified and not wrapped, the box keeps its width: it is what the names fill.
        $this->assertStringContainsString('width: 150mm;', $this->placed([...$element, 'wrap' => false], $this->matterWithExperts('Reda', 'Hany')));
        $this->assertTrue(Letterhead::hasWidth(['type' => 'text', 'wrap' => false, 'align' => 'justify']));
        $this->assertFalse(Letterhead::hasWidth(['type' => 'text', 'wrap' => false, 'align' => 'left']));

        // The PDF renders it.
        $this->assertStringStartsWith('%PDF', (new LetterPdf($this->composer($element, $this->matterWithExperts('Reda', 'Hany', 'Omar'))))->render());
    }

    public function test_a_justified_loop_spreads_its_names_in_word_too(): void
    {
        $word = $this->wordHeader(['align' => 'justify', 'width' => 150, 'content' => "Experts\n{{each matter.main_experts}}{{item.name}}{{/each}}"], $this->matterWithExperts('Reda', 'Hany', 'Omar'));

        // A one-row table in the box, three columns of 5 cm, each name centred.
        $this->assertSame(1, substr_count($word, '<w:tbl>'));
        $this->assertSame(3, substr_count($word, '<w:tcW w:w="2835" w:type="dxa"/>'));
        foreach (['Reda', 'Hany', 'Omar'] as $name) {
            $this->assertMatchesRegularExpression('~<w:jc w:val="center"/>(?:(?!</w:p>).)*>'.$name.'</w:t>~s', $word);
        }
        $this->assertStringContainsString('>Experts</w:t>', $word);
    }
}
