<?php

use App\Console\Commands\ReconcileDuplicateTransactionCodes;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('bookings') && Schema::hasColumn('bookings', 'deposit_received_at')) {
            $unreconciledCount = DB::table('bookings')
                ->whereNull('deposit_received_at')
                ->where('deposit_amount', '>', 0)
                ->where(function ($query): void {
                    $query->whereIn('status', ['checked_in', 'checked_out'])
                        ->orWhereExists(function ($sub): void {
                            $sub->select(DB::raw(1))
                                ->from('invoices')
                                ->whereColumn('invoices.booking_id', 'bookings.id')
                                ->where('invoices.deposit_deducted', '>', 0);
                        });
                })
                ->count();

            if ($unreconciledCount > 0) {
                Log::warning("Phát hiện {$unreconciledCount} booking cũ chưa có chứng từ deposit_received_at. Chạy `php artisan bookings:reconcile-deposits` để đối soát.");
            }
        }

        if (
            Schema::hasTable('payments')
            && Schema::hasColumn('payments', 'transaction_code')
            && !Schema::hasIndex('payments', 'uq_payments_transaction_code')
        ) {
            $duplicates = ReconcileDuplicateTransactionCodes::findDuplicates();

            if ($duplicates->isNotEmpty()) {
                $codes = $duplicates->pluck('transaction_code')->unique()->values();
                $exportPath = storage_path('app/reconcile_duplicate_transaction_codes.json');

                File::ensureDirectoryExists(dirname($exportPath));
                File::put(
                    $exportPath,
                    $duplicates->toJson(JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
                );

                Log::error('Không thể thêm khóa duy nhất transaction_code vì còn dữ liệu trùng.', [
                    'duplicate_codes' => $codes->all(),
                    'payment_count'   => $duplicates->count(),
                    'export_path'     => $exportPath,
                ]);

                throw new \RuntimeException(
                    "Phát hiện {$duplicates->count()} khoản thu thuộc {$codes->count()} mã giao dịch bị trùng ("
                    . $codes->implode(', ')
                    . "). Chứng từ tiền đã được giữ nguyên; chạy `php artisan payments:reconcile-duplicate-transactions` hoặc xem {$exportPath} để đối soát trước khi nâng cấp."
                );
            }

            Schema::table('payments', function (Blueprint $table): void {
                $table->unique('transaction_code', 'uq_payments_transaction_code');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('payments') && Schema::hasIndex('payments', 'uq_payments_transaction_code')) {
            Schema::table('payments', function (Blueprint $table): void {
                $table->dropUnique('uq_payments_transaction_code');
            });
        }
    }
};
