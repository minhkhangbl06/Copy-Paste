<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ReconcileDuplicateTransactionCodes extends Command
{
    protected $signature = 'payments:reconcile-duplicate-transactions
        {--json : Xuất danh sách đối soát dưới dạng JSON}
        {--fail-on-duplicates : Trả về mã thoát lỗi nếu còn mã giao dịch trùng}';

    protected $description = 'Kiểm tra và xuất danh sách đối soát các khoản thu trùng transaction_code trước khi nâng cấp ràng buộc duy nhất.';

    public static function findDuplicates(): Collection
    {
        $duplicateCodes = DB::table('payments')
            ->select('transaction_code')
            ->whereNotNull('transaction_code')
            ->groupBy('transaction_code')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('transaction_code');

        if ($duplicateCodes->isEmpty()) {
            return collect();
        }

        return DB::table('payments')
            ->leftJoin('invoices', 'invoices.id', '=', 'payments.invoice_id')
            ->leftJoin('bookings', 'bookings.id', '=', 'invoices.booking_id')
            ->whereIn('payments.transaction_code', $duplicateCodes)
            ->orderBy('payments.transaction_code')
            ->orderBy('payments.id')
            ->get([
                'payments.id as payment_id',
                'payments.transaction_code',
                'payments.invoice_id',
                'invoices.invoice_code',
                'bookings.booking_code',
                'payments.service_order_id',
                'payments.amount',
                'payments.payment_method',
                'payments.status',
                'payments.created_at',
            ]);
    }

    public function handle(): int
    {
        $rows = self::findDuplicates();

        if ($this->option('json')) {
            $this->line($rows->toJson(JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return ($this->option('fail-on-duplicates') && $rows->isNotEmpty())
                ? self::FAILURE
                : self::SUCCESS;
        }

        if ($rows->isEmpty()) {
            $this->info('Không phát hiện khoản thu trùng transaction_code. An toàn để nâng cấp.');

            return self::SUCCESS;
        }

        $groupCount = $rows->pluck('transaction_code')->unique()->count();
        $this->warn("Phát hiện {$rows->count()} khoản thu thuộc {$groupCount} mã giao dịch bị trùng (giữ nguyên chứng từ, cần đối soát trước khi nâng cấp):");
        $this->table(
            ['Payment ID', 'Mã GD', 'Hóa đơn', 'Mã booking', 'Đơn DV', 'Số tiền', 'Phương thức', 'Trạng thái'],
            $rows->map(fn ($row) => [
                $row->payment_id,
                $row->transaction_code,
                $row->invoice_code ?? ($row->invoice_id ? "#{$row->invoice_id}" : '—'),
                $row->booking_code ?? '—',
                $row->service_order_id ?? '—',
                $row->amount,
                $row->payment_method,
                $row->status,
            ])->all()
        );

        return $this->option('fail-on-duplicates') ? self::FAILURE : self::SUCCESS;
    }
}
