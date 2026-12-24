<?php

namespace Tests\Support;

use App\Models\MoneyEntry;
use App\Models\TradeDocument;
use App\Services\Accounting\BookPrint;
use Illuminate\Testing\TestResponse;

/** Invoices and receipts as they are printed. */
trait PrintsBooks
{
    /** What an invoice or a receipt says as it is printed, before it is a PDF. */
    protected function printed(TradeDocument|MoneyEntry $record): TestResponse
    {
        return TestResponse::fromBaseResponse(response(BookPrint::composer($record->refresh())->bodyHtml()));
    }

    /** A small PNG, each number another. */
    protected function picture(int $number): string
    {
        $image = imagecreatetruecolor(40 * $number, 20);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
