<?php

use App\Models\Type;
use App\Services\MMS\CreditorFolderLayout;
use Illuminate\Database\Migrations\Migration;

/**
 * Every matter type's email folders put in line with its own folders, and its creditors' correspondence in the claims
 * folder — a folder for each creditor, what is sent to it under الصادر and what comes from it under الوارد
 * (CreditorFolderLayout). Only the settings: the emails already in OneDrive move when a type is saved with "Apply to
 * existing matters".
 */
return new class extends Migration
{
    public function up(): void
    {
        Type::query()->orderBy('id')->each(fn (Type $type) => CreditorFolderLayout::apply($type));
    }

    public function down(): void
    {
        // The folders as they were are not kept: set by hand on the type, as before.
    }
};
