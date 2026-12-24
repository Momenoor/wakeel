<?php

namespace App\Filament\Forms\Components;

use Filament\Forms\Components\Field;

/**
 * A bank's statement chosen as a PDF. The browser reads its words (resources/js/statement-pdf-field.js), opened with
 * its password when it has one: only the words and their places are sent, for BankStatementFile::readPdf(). Neither the
 * file nor the password leaves the computer.
 */
class StatementPdf extends Field
{
    protected string $view = 'filament.forms.components.statement-pdf';

    protected function setUp(): void
    {
        parent::setUp();

        $this->rules(['nullable', 'string', 'max:6000000']);
    }
}
