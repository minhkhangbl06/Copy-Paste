<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('invoices') && !Schema::hasColumn('invoices', 'quoted_checkout_at')) {
            Schema::table('invoices', function (Blueprint $table): void {
                $table->dateTime('quoted_checkout_at')->nullable()->after('issued_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('invoices') && Schema::hasColumn('invoices', 'quoted_checkout_at')) {
            Schema::table('invoices', function (Blueprint $table): void {
                $table->dropColumn('quoted_checkout_at');
            });
        }
    }
};
