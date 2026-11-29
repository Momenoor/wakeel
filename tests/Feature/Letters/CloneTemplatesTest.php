<?php

namespace Tests\Feature\Letters;

use App\Enums\LetterTemplateCategories;
use App\Enums\MatterCommissiong;
use App\Filament\Mms\Resources\LetterTemplates\LetterTemplateResource;
use App\Filament\Mms\Resources\LetterTemplates\Pages\EditLetterTemplate;
use App\Filament\Mms\Resources\LetterTemplates\Pages\ListLetterTemplates;
use App\Filament\Mms\Resources\Letterheads\LetterheadResource;
use App\Filament\Mms\Resources\Letterheads\Pages\EditLetterhead;
use App\Filament\Mms\Resources\Letterheads\Pages\ListLetterheads;
use App\Models\Court;
use App\Models\Letterhead;
use App\Models\LetterTemplate;
use App\Models\Party;
use App\Models\Type;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Clone on a letter template (minutes templates are letter templates too)
 * or a letterhead: a copy named "<name> (copy)", not the default, opened
 * for editing — a letterhead's images copied to files of its own.
 */
class CloneTemplatesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Gate::before(fn () => true);
        Filament::setCurrentPanel('mms');
        $this->actingAs(User::factory()->create());
    }

    private function template(array $attributes = []): LetterTemplate
    {
        return LetterTemplate::create([
            'name' => 'Notice', 'slug' => 'notice', 'locale' => 'ar', 'subject' => 'Notice {{matter.reference}}', 'body' => '<p>Body</p>',
            'is_active' => true, 'is_default' => true, 'category' => LetterTemplateCategories::LETTER,
            'commissioning' => MatterCommissiong::COMMITTEE,
            'inputs' => [['key' => 'date', 'label' => 'Date', 'type' => 'date', 'required' => true]],
            ...$attributes,
        ]);
    }

    public function test_a_letter_template_is_cloned_with_its_settings_and_links_and_opened_for_editing(): void
    {
        $template = $this->template();
        $civil = Type::factory()->create();
        $labour = Type::factory()->create();
        $template->types()->sync([$civil->id => ['excluded' => false], $labour->id => ['excluded' => true]]);
        $court = Court::factory()->create();
        $template->courts()->sync([$court->id]);
        $police = Party::factory()->create(['role' => ['role' => ['external']]]);
        $template->entities()->sync([$police->id]);

        $test = Livewire::test(ListLetterTemplates::class)
            ->callAction(TestAction::make('clone')->table($template))
            ->assertHasNoActionErrors();

        $copy = LetterTemplate::query()->whereKeyNot($template->id)->where('name', 'like', 'Notice%')->sole();
        $test->assertRedirect(LetterTemplateResource::getUrl('edit', ['record' => $copy]));

        $this->assertSame('Notice (copy)', $copy->name);
        $this->assertSame('notice-copy', $copy->slug);
        $this->assertFalse($copy->is_default);
        $this->assertTrue($template->fresh()->is_default);
        $this->assertSame(MatterCommissiong::COMMITTEE, $copy->commissioning);
        $this->assertSame($template->subject, $copy->subject);
        $this->assertSame($template->body, $copy->body);
        $this->assertSame($template->inputs, $copy->inputs);
        $this->assertEqualsCanonicalizing(
            [$civil->id => false, $labour->id => true],
            $copy->types()->get()->mapWithKeys(fn (Type $t) => [$t->id => (bool) $t->pivot->excluded])->all(),
        );
        $this->assertSame([$court->id], $copy->courts()->pluck('courts.id')->all());
        $this->assertSame([$police->id], $copy->entities()->pluck('parties.id')->all());
    }

    public function test_cloning_again_gives_each_copy_a_slug_of_its_own(): void
    {
        $template = $this->template(['category' => LetterTemplateCategories::MINUTES]);

        Livewire::test(EditLetterTemplate::class, ['record' => $template->getRouteKey()])->callAction('clone')->assertHasNoActionErrors();
        Livewire::test(EditLetterTemplate::class, ['record' => $template->getRouteKey()])->callAction('clone')->assertHasNoActionErrors();

        $this->assertEqualsCanonicalizing(['notice', 'notice-copy', 'notice-copy-2'], LetterTemplate::query()->where('name', 'like', 'Notice%')->pluck('slug')->all());
        $this->assertSame(3, LetterTemplate::query()->where('name', 'like', 'Notice%')->where('category', LetterTemplateCategories::MINUTES->value)->count());
    }

    public function test_a_letterhead_is_cloned_with_its_images_copied_and_opened_for_editing(): void
    {
        Storage::fake(Letterhead::DISK);
        $store = fn (string $name) => UploadedFile::fake()->image($name)->store(Letterhead::DIRECTORY, Letterhead::DISK);

        $letterhead = Letterhead::create([
            'name' => 'Main', 'is_default' => true, 'orientation' => 'portrait',
            'margin_top' => 50, 'margin_right' => 20, 'margin_bottom' => 30, 'margin_left' => 20,
            'watermark_type' => 'image', 'watermark_image' => $store('mark.png'), 'watermark_opacity' => 0.1,
            'first_page_background' => $store('first.png'), 'signature_image' => $store('sign.png'),
            'signature_height' => 45, 'stamp_height' => 40,
            'elements' => [...Letterhead::defaultElements(), ['type' => 'logo', 'page' => 'first', 'x' => 10, 'y' => 10, 'width' => 40, 'content' => $store('logo.png')]],
        ]);

        $test = Livewire::test(ListLetterheads::class)
            ->callAction(TestAction::make('clone')->table($letterhead))
            ->assertHasNoActionErrors();

        $copy = Letterhead::query()->where('name', 'Main (copy)')->sole();
        $test->assertRedirect(LetterheadResource::getUrl('edit', ['record' => $copy]));
        $letterhead->refresh();

        $this->assertSame('Main (copy)', $copy->name);
        $this->assertFalse($copy->is_default);
        $this->assertTrue($letterhead->is_default);
        $this->assertSame(50.0, $copy->margin_top);
        $this->assertNull($copy->other_pages_background);

        $disk = Storage::disk(Letterhead::DISK);
        foreach (['first_page_background', 'watermark_image', 'signature_image'] as $image) {
            $this->assertNotSame($letterhead->{$image}, $copy->{$image}, $image);
            $this->assertTrue($disk->exists($copy->{$image}), $image);
        }
        $logo = fn (Letterhead $l) => collect($l->elements)->firstWhere('type', 'logo')['content'];
        $this->assertNotSame($logo($letterhead), $logo($copy));
        $this->assertTrue($disk->exists($logo($copy)));
        $this->assertCount(count($letterhead->elements), $copy->elements);

        // Deleting the copy's file leaves the original's.
        $disk->delete($copy->signature_image);
        $this->assertTrue($disk->exists($letterhead->signature_image));
    }

    public function test_a_letterhead_is_cloned_from_its_edit_page(): void
    {
        $letterhead = Letterhead::create(['name' => 'Plain', 'orientation' => 'portrait', 'margin_top' => 45, 'margin_right' => 20, 'margin_bottom' => 30, 'margin_left' => 20, 'watermark_type' => 'none', 'signature_height' => 45, 'stamp_height' => 40]);

        Livewire::test(EditLetterhead::class, ['record' => $letterhead->getRouteKey()])
            ->callAction('clone')
            ->assertHasNoActionErrors();

        $this->assertSame(['Plain', 'Plain (copy)'], Letterhead::query()->where('name', 'like', 'Plain%')->orderBy('id')->pluck('name')->all());
    }
}
