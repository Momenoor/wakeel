<?php

namespace App\Support;

use Closure;
use Filament\Forms\Components\FileUpload;
use League\Flysystem\FilesystemException;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * A file uploaded into a form and saved only much later (the form left open overnight): by then the server has
 * cleared it from its temporary uploads, and checking its size for the upload's limit stopped the save with an
 * error 500 ("Unable to retrieve the file_size … livewire-tmp/…"). Now the field says so — upload it again — and
 * the other checks of that file (its size, its type) are not made on a file that is not there.
 */
final class ExpiredUploads
{
    /** Before any other check of the field's files (call it before maxSize(), acceptedFileTypes()…). */
    public static function guard(FileUpload $upload): FileUpload
    {
        return $upload
            // Each file's first failure its only one: no size read of a file that is gone.
            ->rule('bail')
            ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                if ($value instanceof TemporaryUploadedFile && ! self::stillThere($value)) {
                    $fail(__('The file was uploaded too long ago and is no longer on the server. Remove it and upload it again.'));
                }
            });
    }

    private static function stillThere(TemporaryUploadedFile $file): bool
    {
        try {
            // A file there, not only a path (exists() is true of a folder too).
            return FileUploadConfiguration::storage()->fileExists(FileUploadConfiguration::path($file->getFilename(), false));
        } catch (FilesystemException) {
            return false;
        }
    }
}
