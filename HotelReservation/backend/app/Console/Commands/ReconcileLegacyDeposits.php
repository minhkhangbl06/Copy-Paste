<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReconcileLegacyDeposits extends Command
{
    protected $signature = 'bookings:reconcile-deposits {--json : Xuất danh sách đối soát dưới dạng JSON}';

    protected $description = 'Liệt kê các booking cũ đã nhận/trả phòng hoặc đã khấu trừ cọc trên hóa đơn nhưng chưa có xác nhận thu cọc thực tế.';

    public function handle(): int
    {
        $rows = DB::table('bookings')
            ->leftJoin('invoices', 'invoices.booking_id', '=', 'bookings.id')
            ->whereNull('bookings.deposit_received_at')
            ->where('bookings.deposit_amount', '>', 0)
            ->where(function ($query): void {
                $query->whereIn('bookings.status', ['checked_in', 'checked_out'])
                    ->orWhere('invoices.deposit_deducted', '>', 0);
            })
            ->orderBy('bookings.id')
            ->get([
                'bookings.id as booking_id',
                'bookings.booking_code',
                'bookings.status as booking_status',
                'bookings.guest_name',
                'bookings.deposit_amount',
                'invoices.invoice_code',
                'invoices.deposit_deducted',
                'invoices.status as invoice_status',
            ]);

        if ($this->option('json')) {
            $this->line($rows->toJson(JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        if ($rows->isEmpty()) {
            $this->info('Không có booking cũ cần đối soát cọc.');

            return self::SUCCESS;
        }

        $this->warn("Tìm thấy {$rows->count()} booking cần đối soát chứng từ thu cọc:");
        $this->table(
            ['ID', 'Mã booking', 'Trạng thái', 'Khách', 'Cọc yêu cầu', 'Hóa đơn', 'Đã trừ trên HĐ', 'TT HĐ'],
            $rows->map(fn ($row) => [
                $row->booking_id,
                $row->booking_code,
                $row->booking_status,
                $row->guest_name,
                $row->deposit_amount,
                $row->invoice_code ?? '—',
                $row->deposit_deducted ?? '0.00',
                $row->invoice_status ?? '—',
            ])->all()
        );

        return self::SUCCESS;
    }
}
