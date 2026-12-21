<?php

namespace Tests\Feature;

use Filament\Forms\Components\FileUpload;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Http\UploadedFile;
use Livewire\Component;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A file uploaded into a form that is saved only much later (left open overnight): the server has cleared it from
 * its temporary uploads by then. The field says to upload it again — the save is not an error 500 ("Unable to
 * retrieve the file_size … livewire-tmp/…").
 */
class ExpiredUploadTest extends TestCase
{
    public function test_a_file_cleared_from_the_server_before_the_save_asks_to_be_uploaded_again(): void
    {
        $form = Livewire::test(UploadForm::class)
            ->set('data.file', UploadedFile::fake()->create('مذكرة.pdf', 100, 'application/pdf'));

        // Cleared from the temporary uploads meanwhile. (Under tests Livewire touches each upload's path as it reads
        // it again — which would make an empty file there anew; a folder in its place stays "no such file".)
        collect($form->get('data.file'))->each(function ($file): void {
            $path = $file->getRealPath();
            $file->delete();
            mkdir($path);
        });

        $form->call('save')
            ->assertHasErrors(['data.file'])
            ->assertSee(__('The file was uploaded too long ago and is no longer on the server. Remove it and upload it again.'));
        $this->assertFalse($form->get('saved'));
    }

    public function test_a_file_still_there_is_saved_as_before(): void
    {
        Livewire::test(UploadForm::class)
            ->set('data.file', UploadedFile::fake()->create('مذكرة.pdf', 100, 'application/pdf'))
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('saved', true);
    }
}

class UploadForm extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    /** @var array<string, mixed> */
    public ?array $data = [];

    public bool $saved = false;

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([FileUpload::make('file')->required()->acceptedFileTypes(['application/pdf'])])->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
        $this->saved = true;
    }

    public function render(): string
    {
        return '<div>{{ $this->form }}</div>';
    }
}
