<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Which way a matter type's procedure goes: something that comes in to the expert (وارد), something the expert sends
 * (صادر), either (وارد/صادر), or a check the assistant in charge confirms (تأكيد).
 */
enum ProcedureDirection: string implements HasColor, HasLabel
{
    case INCOMING = 'incoming';
    case OUTGOING = 'outgoing';
    case BOTH = 'both';
    case CONFIRMATION = 'confirmation';

    public function getLabel(): string
    {
        return match ($this) {
            self::INCOMING => __('Incoming'),
            self::OUTGOING => __('Outgoing'),
            self::BOTH => __('Incoming / outgoing'),
            self::CONFIRMATION => __('Confirmation'),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::INCOMING => 'success',
            self::OUTGOING => 'info',
            self::BOTH => 'primary',
            self::CONFIRMATION => 'warning',
        };
    }
}
