<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Payment;
use Illuminate\Http\JsonResponse;

class ReportController extends Controller
{
    public function completedStayReceipts(): JsonResponse
    {
        // Load each source separately: rooms and line items must never multiply receipts.
        $bookings = Booking::where('status', 'checked_out')
            ->with(['invoice.payments', 'invoice.items', 'serviceOrders.payments'])->get();
        $duplicateCodes = Payment::where('status', 'success')->whereNotNull('transaction_code')
            ->where('transaction_code', '<>', '')->groupBy('transaction_code')
            ->havingRaw('COUNT(*) > 1')->pluck('transaction_code')->flip();
        $totals = ['deposit' => 0, 'invoice_payments' => 0, 'separate_service_payments' => 0];
        $verified = 0;
        $reconciliation = 0;

        foreach ($bookings as $booking) {
            $invoice = $booking->invoice;
            $deposit = $this->cents(number_format($booking->confirmedDepositAmount(), 2, '.', ''));
            $valid = $invoice && $invoice->status === 'paid' && $invoice->closed_at !== null;
            $valid = $valid && $deposit >= 0
                && $deposit === $this->cents($invoice->deposit_deducted)
                && !(!$booking->deposit_received_at && $this->cents($booking->deposit_paid_amount) !== 0);
            $seen = [];
            $sumPayments = function ($payments) use (&$valid, &$seen, $duplicateCodes): int {
                $sum = 0;
                foreach ($payments as $payment) {
                    if ($payment->status !== 'success') {
                        continue;
                    }
                    $amount = $this->cents($payment->amount);
                    if (isset($seen[$payment->id]) || $amount <= 0
                        || ($payment->invoice_id !== null && $payment->service_order_id !== null)
                        || $duplicateCodes->has($payment->transaction_code)) {
                        $valid = false;
                        continue;
                    }
                    $seen[$payment->id] = true;
                    $sum += $amount;
                }
                return $sum;
            };
            $invoicePaid = $invoice ? $sumPayments($invoice->payments) : 0;
            if ($invoice && ($this->cents($invoice->total_amount) < 0
                || $invoicePaid !== $this->cents($invoice->total_amount))) {
                $valid = false;
            }
            $servicePaid = 0;
            foreach ($booking->serviceOrders as $order) {
                $paid = $sumPayments($order->payments);
                if ($order->charge_to_room || $order->status === 'cancelled') {
                    if ($paid !== 0) {
                        $valid = false;
                    }
                    continue;
                }
                if (!$order->is_paid || $this->cents($order->total_amount) < 0
                    || $paid !== $this->cents($order->total_amount)
                    || ($invoice && $invoice->items->contains(fn ($item) =>
                        $item->reference_type === 'service_order' && (int) $item->reference_id === $order->id))) {
                    $valid = false;
                }
                $servicePaid += $paid;
            }
            if (!$valid) {
                $reconciliation++;
                continue;
            }
            $verified++;
            $totals['deposit'] += $deposit;
            $totals['invoice_payments'] += $invoicePaid;
            $totals['separate_service_payments'] += $servicePaid;
        }

        return response()->json(['status' => 'success', 'data' => [
            'scope' => 'all_time',
            'complete' => $reconciliation === 0,
            'checked_out_bookings_count' => $bookings->count(),
            'verified_bookings_count' => $verified,
            'reconciliation_bookings_count' => $reconciliation,
            'verified_total' => $this->money(array_sum($totals)),
            'breakdown' => array_map(fn (int $amount) => $this->money($amount), $totals),
        ]]);
    }

    private function cents($amount): int
    {
        $value = (string) ($amount ?? '0');
        $parts = explode('.', ltrim($value, '-'));
        $cents = (int) $parts[0] * 100 + (int) substr(str_pad($parts[1] ?? '', 2, '0'), 0, 2);
        return str_starts_with($value, '-') ? -$cents : $cents;
    }

    private function money(int $cents): string
    {
        return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
