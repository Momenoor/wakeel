<?php

namespace App\Jobs;

use App\Models\Attachment;
use App\Models\Matter;
use App\Services\MMS\MatterOneDriveFolders;
use App\Support\Documents;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Finalised minutes' PDF put in the matter's folder in its assistant's OneDrive, in its minutes folder (made when
 * missing; MatterOneDriveFolders::minutesFolderFor) — in place of the one of an earlier finalising, under the same
 * name. On the queue, so finalising never waits on Microsoft. How it went is kept on the PDF's attachment: its link,
 * or why it is not there.
 */
class SaveMinutesToOneDrive implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public int $attachmentId) {}

    public function handle(MatterOneDriveFolders $folders): void
    {
        $attachment = Attachment::query()->find($this->attachmentId);
        $matter = $attachment?->matter_id ? Matter::query()->find($attachment->matter_id) : null;

        if ($attachment === null || $matter === null || ! MatterOneDriveFolders::enabled()) {
            return;
        }

        if (MatterOneDriveFolders::folderFor($matter) === null) {
            $attachment->update(['onedrive_status' => 'failed', 'onedrive_error' => __('The matter has no OneDrive folder.')]);

            return;
        }

        $contents = Documents::storage($attachment->path)?->get($attachment->path);

        if ($contents === null) {
            $attachment->update(['onedrive_status' => 'failed', 'onedrive_error' => __('The file is not found.')]);

            return;
        }

        try {
            $url = $folders->uploadToSubfolder($matter, MatterOneDriveFolders::minutesFolderFor($matter), (string) $attachment->name, $contents, 'application/pdf', replace: true);
            $attachment->update(['onedrive_url' => $url, 'onedrive_status' => 'saved', 'onedrive_error' => null]);
        } catch (Throwable $exception) {
            $attachment->update(['onedrive_status' => 'failed', 'onedrive_error' => Str::limit($exception->getMessage(), 1000)]);
            Log::warning('Minutes not put in OneDrive: '.$exception->getMessage(), ['attachment' => $this->attachmentId]);

            throw $exception;
        }
    }
}
