<?php

use App\Support\ScreenPermissions;
use Illuminate\Database\Migrations\Migration;

/** Accounting → Customers and Suppliers: seen by whoever keeps the books or approves its vouchers. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['View:Customers', 'View:Suppliers'] as $permission) {
            ScreenPermissions::grant($permission, ['Post:JournalVoucher', 'Approve:JournalVoucher']);
        }
    }

    public function down(): void {}
};
