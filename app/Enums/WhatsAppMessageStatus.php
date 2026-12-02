<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;

/**
 * What became of a WhatsApp message (WhatsAppMessage): Meta's webhook says sent, delivered, read, or failed.
 */
enum WhatsAppMessageStatus: string implements HasColor, HasIcon, HasLabel
{
    /** Being sent: Meta has not answered yet. */
    case PENDING = 'pending';

    case SENT = 'sent';

    case DELIVERED = 'delivered';

    case READ = 'read';

    case FAILED = 'failed';

    /** Meta's name for it in a status update: null for one it does not know. */
    public static function fromMeta(?string $status): ?self
    {
        return match (strtolower((string) $status)) {
            'sent' => self::SENT,
            'delivered' => self::DELIVERED,
            'read' => self::READ,
            'failed' => self::FAILED,
            default => null,
        };
    }

    /** How far it got: updates may arrive out of order, and a message read is never "delivered" again. */
    public function rank(): int
    {
        return match ($this) {
            self::PENDING => 0,
            self::SENT => 1,
            self::DELIVERED => 2,
            self::READ => 3,
            self::FAILED => 4,
        };
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::PENDING => __('Being sent'),
            self::SENT => __('Sent'),
            self::DELIVERED => __('Delivered'),
            self::READ => __('Read'),
            self::FAILED => __('Failed'),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::PENDING => 'gray',
            self::SENT => 'info',
            self::DELIVERED => 'primary',
            self::READ => 'success',
            self::FAILED => 'danger',
        };
    }

    public function getIcon(): string
    {
        return match ($this) {
            self::PENDING => 'heroicon-o-clock',
            self::SENT => 'heroicon-o-check',
            self::DELIVERED => 'heroicon-o-check-circle',
            self::READ => 'heroicon-o-eye',
            self::FAILED => 'heroicon-o-exclamation-triangle',
        };
    }
}
