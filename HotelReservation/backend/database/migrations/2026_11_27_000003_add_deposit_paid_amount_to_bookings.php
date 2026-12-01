<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('bookings') && !Schema::hasColumn('bookings', 'deposit_paid_amount')) {
            Schema::table('bookings', function (Blueprint $table): void {
                $table->decimal('deposit_paid_amount', 12, 2)->default(0)->after('deposit_amount');
            });

            DB::table('bookings')
                ->whereNotNull('deposit_received_at')
                ->where('deposit_amount', '>', 0)
                ->update([
                    'deposit_paid_amount' => DB::raw('deposit_amount'),
                ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('bookings') && Schema::hasColumn('bookings', 'deposit_paid_amount')) {
            Schema::table('bookings', function (Blueprint $table): void {
                $table->dropColumn('deposit_paid_amount');
            });
        }
    }
};
