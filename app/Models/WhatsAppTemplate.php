<?php

namespace App\Models;

use App\Services\Placeholders\PlaceholderRenderer;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A WhatsApp message template as approved in Meta's WhatsApp Manager: its
 * name and language there, whether a file goes in its header, and the
 * value of each of its {{parameters}} — which may hold the system's own
 * {{placeholders}}. Its text here is for the preview; Meta sends its own.
 */
#[Fillable('name', 'purpose', 'meta_name', 'language', 'header', 'body', 'parameters', 'acknowledgement', 'text_reply', 'is_active', 'is_default')]
class WhatsAppTemplate extends Model
{
    /** Minutes sent to the attendees to sign and send back. */
    public const MINUTES_SIGNATURE = 'minutes_signature';

    /** A report sent to its reviewer to approve, reject or ask for changes (3 quick-reply buttons). */
    public const REPORT_REVIEW = 'report_review';

    /** Any notification to a user (the generic one for every type with no message of its own). */
    public const NOTIFICATION = 'notification';

    /** A notification with a file in its header (a decision's files to the assistant): {{user}}, {{title}}, {{body}}, {{link}}, {{file}}. */
    public const NOTIFICATION_FILE = 'notification_file';

    /** The office's own number told of a letter an assistant issued, to send: {{matter}}, {{letter}}, {{subject}}, {{recipients}}, {{ways}}, {{assistant}}, {{link}}. */
    public const LETTER_TO_SEND = 'letter_to_send';

    /** A letter sent to its recipients, the PDF in its header (LetterWhatsApp): {{recipient}}, {{reference}}, {{subject}} and the letter's placeholders. */
    public const LETTER = 'letter';

    protected $table = 'whatsapp_templates';

    public function casts(): array
    {
        return [
            'parameters' => 'array',
            'is_active' => 'boolean',
            'is_default' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // One default for each purpose.
        static::saved(function (WhatsAppTemplate $template): void {
            if ($template->is_default) {
                static::query()->whereKeyNot($template->getKey())->where('purpose', $template->purpose)->where('is_default', true)->update(['is_default' => false]);
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public static function purposes(): array
    {
        return [self::MINUTES_SIGNATURE => __('Minutes for signature'), self::REPORT_REVIEW => __('Report for review'), self::NOTIFICATION => __('Notification'), self::NOTIFICATION_FILE => __('Notification with a file'), self::LETTER_TO_SEND => __('A letter to send (to the office\'s WhatsApp number)'), self::LETTER => __('A letter to its recipients (with the PDF)')];
    }

    public static function default(string $purpose): ?self
    {
        return static::query()->where('purpose', $purpose)->where('is_active', true)->orderByDesc('is_default')->oldest('id')->first();
    }

    /**
     * Each parameter's value, its placeholders filled.
     *
     * @param  array<string, string>  $values
     * @return array<string, string> parameter name => text
     */
    public function parameterValues(array $values): array
    {
        return collect($this->parameters ?? [])
            ->filter(fn ($p) => is_array($p) && filled($p['name'] ?? null))
            ->mapWithKeys(fn (array $p) => [trim($p['name']) => trim(PlaceholderRenderer::apply((string) ($p['value'] ?? ''), array_map('strip_tags', $values))) ?: '—'])
            ->all();
    }

    /**
     * The message as the recipient reads it: the text with its parameters.
     *
     * @param  array<string, string>  $parameters
     */
    public function preview(array $parameters): string
    {
        return preg_replace_callback('/\{\{\s*([a-z0-9_]+)\s*\}\}/u', fn (array $m) => $parameters[$m[1]] ?? $m[0], (string) $this->body) ?? '';
    }
}
