<?php

namespace App\Services\MMS;

use App\Models\BulkMailCampaign;
use App\Models\BulkMailRecipient;
use App\Services\Placeholders\MatterPlaceholders;
use App\Services\Placeholders\PlaceholderRenderer;
use App\Support\CompanyContact;

/**
 * A bulk mail recipient's placeholder values.
 *
 * Three sources, later ones winning on the same key:
 *  1. the campaign's matter — {{matter.reference}}, {{matter.court}},
 *     {{matter.plaintiffs}}, … — only when the campaign has one; a general
 *     mailing (no matter) has none of these;
 *  2. the recipient's own columns from the imported Excel — any column
 *     besides name and email, e.g. {{amount}} or {{claim_number}};
 *  3. {{name}} and {{email}} of the recipient.
 *
 * PlaceholderRenderer fills the subject and body with them.
 */
class BulkMailPlaceholders
{
    /**
     * @return array<string, string>
     */
    public static function for(BulkMailCampaign $campaign, BulkMailRecipient $recipient): array
    {
        $email = is_array($recipient->email) ? implode('; ', $recipient->email) : (string) $recipient->email;

        return [
            ...CompanyContact::values(),
            ...MatterPlaceholders::values($campaign->matter),
            ...array_map(fn ($value) => PlaceholderRenderer::format($value), $recipient->placeholders ?? []),
            'name' => (string) $recipient->name,
            'email' => $email,
        ];
    }
}
