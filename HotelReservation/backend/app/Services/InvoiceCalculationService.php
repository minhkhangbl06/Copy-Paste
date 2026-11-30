<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Invoice;
use App\Models\RoomNight;
use Carbon\Carbon;

class InvoiceCalculationService
{
    public function __construct(
        protected LateCheckoutService $lateCheckoutService
    ) {}

    /**
     * Tổng hợp và tính toán chi tiết toàn bộ hóa đơn cho booking.
     * Hỗ trợ cả multi-room (booking_rooms + room_nights) và single-room.
     */
    public function calculateBookingCharges(
        Booking $booking,
        ?Carbon $checkoutTime = null,
        float $otherSurcharges = 0.0,
        float $taxRate = 0.08 // Thuế VAT mặc định 8%
    ): array {
        $invoiceItems = [];

        // 1. Tiền phòng & danh sách chi tiết các đêm (room_nights)
        $roomCharges = 0.0;
        $hasBookingRooms = false;

        if ($booking->relationLoaded('bookingRooms')) {
            $hasBookingRooms = $booking->bookingRooms->isNotEmpty();
        } elseif ($booking->exists && method_exists($booking, 'bookingRooms')) {
            try {
                $hasBookingRooms = $booking->bookingRooms()->exists();
            } catch (\Throwable) {
                $hasBookingRooms = false;
            }
        }

        if ($hasBookingRooms) {
            $bookingRooms = $booking->relationLoaded('bookingRooms') 
                ? $booking->bookingRooms 
                : $booking->bookingRooms()->with(['room', 'roomNights'])->get();

            foreach ($bookingRooms as $br) {
                $roomNumber = $br->room?->room_number ?? 'Phòng ' . $br->room_id;
                $hasNights = false;

                if ($br->relationLoaded('roomNights')) {
                    $hasNights = $br->roomNights->isNotEmpty();
                } elseif ($br->exists && method_exists($br, 'roomNights')) {
                    try {
                        $hasNights = $br->roomNights()->exists();
                    } catch (\Throwable) {
                        $hasNights = false;
                    }
                }

                if ($hasNights) {
                    $nights = $br->relationLoaded('roomNights') ? $br->roomNights : $br->roomNights()->get();
                    foreach ($nights as $rn) {
                        $price = $rn instanceof RoomNight
                            ? $rn->effectiveRate()
                            : (float) (RoomNight::resolveCanonicalRate(
                                $rn->rate_applied ?? null,
                                $rn->price ?? null,
                                $rn->rate ?? null
                            ) ?? 0.0);
                        $roomCharges += $price;

                        $stayDate = Carbon::parse($rn->stay_date)->format('d/m/Y');
                        $invoiceItems[] = [
                            'item_type'       => 'room_night',
                            'booking_room_id' => $br->id,
                            'room_id'         => $br->room_id,
                            'description'     => "Tiền phòng: Phòng {$roomNumber} - Đêm {$stayDate}",
                            'quantity'        => 1,
                            'unit_price'      => $price,
                            'amount'          => $price,
                        ];
                    }
                } else {
                    // Tự sinh các đêm nếu chưa có dòng room_nights chi tiết
                    $in = Carbon::parse($br->check_in_date);
                    $out = Carbon::parse($br->check_out_date);
                    $pricePerNight = (float) $br->price_per_night;
                    [$quotedTotal] = ReservationPricing::quote($in, $out, $pricePerNight);
                    $usesQuotedPricing = abs($quotedTotal - (float) $br->total_room_amount) < 0.005;

                    for ($d = $in->copy(); $d->lt($out); $d->addDay()) {
                        $price = $usesQuotedPricing
                            ? ReservationPricing::quote($d, $d->copy()->addDay(), $pricePerNight)[0]
                            : $pricePerNight;

                        $roomCharges += $price;
                        $invoiceItems[] = [
                            'item_type'       => 'room_night',
                            'booking_room_id' => $br->id,
                            'room_id'         => $br->room_id,
                            'description'     => "Tiền phòng: Phòng {$roomNumber} - Đêm " . $d->format('d/m/Y'),
                            'quantity'        => 1,
                            'unit_price'      => $price,
                            'amount'          => $price,
                        ];
                    }
                }
            }
        }

        // Nếu không có booking_rooms hoặc chưa có tổng tiền từ booking_rooms, dùng total_room_amount của booking
        if ($roomCharges <= 0) {
            $roomCharges = (float) $booking->total_room_amount;

            if ($booking->room && $booking->check_in_date && $booking->check_out_date) {
                $in = Carbon::parse($booking->check_in_date);
                $out = Carbon::parse($booking->check_out_date);
                $nightsCount = max(1, $in->diffInDays($out));
                $nightlyPrice = (float) ($booking->room->price_per_night ?? ($roomCharges / $nightsCount));

                for ($d = $in->copy(); $d->lt($out); $d->addDay()) {
                    $invoiceItems[] = [
                        'item_type'       => 'room_night',
                        'booking_room_id' => null,
                        'room_id'         => $booking->room_id,
                        'description'     => "Tiền phòng: Phòng {$booking->room->room_number} - Đêm " . $d->format('d/m/Y'),
                        'quantity'        => 1,
                        'unit_price'      => $nightlyPrice,
                        'amount'          => $nightlyPrice,
                    ];
                }
            }
        }

        // 2. Tiền dịch vụ phòng ghi nợ chưa trả (charge_to_room = true && is_paid = false && status != cancelled)
        $unpaidServiceOrders = $booking->serviceOrders()
            ->where('charge_to_room', true)
            ->where('is_paid', false)
            ->where('status', '!=', 'cancelled')
            ->with('items.service')
            ->get();

        $serviceCharges = 0.0;

        foreach ($unpaidServiceOrders as $order) {
            $isObj = is_object($order);
            $orderTotal = $isObj ? (float) $order->total_amount : (float) ($order['total_amount'] ?? 0);
            $serviceCharges += $orderTotal;

            $orderId = $isObj ? ($order->id ?? null) : ($order['id'] ?? null);
            $bookingRoomId = $isObj ? ($order->booking_room_id ?? null) : ($order['booking_room_id'] ?? null);
            $orderRoomId = $isObj ? ($order->room_id ?? null) : ($order['room_id'] ?? null);
            $orderCode = $isObj ? ($order->order_code ?? '') : ($order['order_code'] ?? '');

            $roomNum = 'Chung';
            if ($isObj && $bookingRoomId && method_exists($order, 'bookingRoom') && $order->bookingRoom?->room) {
                $roomNum = $order->bookingRoom->room->room_number;
            } elseif ($isObj && $order->room) {
                $roomNum = $order->room->room_number;
            } elseif ($booking->room) {
                $roomNum = $booking->room->room_number;
            }

            $itemsSum = 0.0;
            $items = $isObj ? ($order->items ?? []) : ($order['items'] ?? []);
            foreach ($items as $item) {
                $isItemObj = is_object($item);
                $serviceName = $isItemObj ? ($item->service?->name ?? 'Dịch vụ phòng') : ($item['service']['name'] ?? 'Dịch vụ phòng');
                $qty = (int) ($isItemObj ? $item->quantity : ($item['quantity'] ?? 1));
                $unitPrice = (float) ($isItemObj 
                    ? ($item->unit_price ?: ($item->price_at_order ?: 0)) 
                    : ($item['unit_price'] ?? ($item['price_at_order'] ?? 0)));
                $amt = (float) ($isItemObj 
                    ? ($item->amount ?: ($item->subtotal ?: ($qty * $unitPrice))) 
                    : ($item['amount'] ?? ($item['subtotal'] ?? ($qty * $unitPrice))));
                $itemsSum += $amt;

                $invoiceItems[] = [
                    'item_type'       => 'service',
                    'booking_room_id' => $bookingRoomId,
                    'room_id'         => $orderRoomId,
                    'reference_id'    => $orderId,
                    'reference_type'  => $orderId ? 'service_order' : null,
                    'description'     => "Dịch vụ: {$serviceName} (Phòng {$roomNum})" . ($orderCode ? " - {$orderCode}" : ""),
                    'quantity'        => $qty,
                    'unit_price'      => $unitPrice,
                    'amount'          => $amt,
                ];
            }

            $delta = round($orderTotal - $itemsSum, 2);
            if (abs($delta) >= 0.01) {
                $invoiceItems[] = [
                    'item_type'       => 'service',
                    'booking_room_id' => $bookingRoomId,
                    'room_id'         => $orderRoomId,
                    'reference_id'    => $orderId,
                    'reference_type'  => $orderId ? 'service_order' : null,
                    'description'     => "Điều chỉnh dịch vụ (Phòng {$roomNum})" . ($orderCode ? " - {$orderCode}" : ""),
                    'quantity'        => 1,
                    'unit_price'      => $delta,
                    'amount'          => $delta,
                ];
            }
        }

        // 3. Phụ thu trả phòng muộn
        $lateCheck = $this->lateCheckoutService->calculate($booking, $checkoutTime);
        $lateCheckoutFee = (float) $lateCheck['late_fee'];

        if ($lateCheckoutFee > 0) {
            $note = $lateCheck['note'] ?? 'Trả phòng muộn';
            $invoiceItems[] = [
                'item_type'       => 'late_checkout',
                'booking_room_id' => null,
                'room_id'         => $booking->room_id,
                'description'     => "Phụ thu trả phòng muộn ({$note})",
                'quantity'        => 1,
                'unit_price'      => $lateCheckoutFee,
                'amount'          => $lateCheckoutFee,
            ];
        }

        // 4. Phụ thu phát sinh khác
        if ($otherSurcharges > 0) {
            $invoiceItems[] = [
                'item_type'       => 'surcharge',
                'booking_room_id' => null,
                'room_id'         => null,
                'description'     => 'Phụ thu phát sinh',
                'quantity'        => 1,
                'unit_price'      => $otherSurcharges,
                'amount'          => $otherSurcharges,
            ];
        }

        // 5. Chiết khấu / Giảm giá (nếu có)
        $discount = (float) ($booking->discount_amount ?? 0);
        if ($discount > 0) {
            $invoiceItems[] = [
                'item_type'       => 'discount',
                'booking_room_id' => null,
                'room_id'         => null,
                'description'     => 'Giảm giá / Ưu đãi booking',
                'quantity'        => 1,
                'unit_price'      => -$discount,
                'amount'          => -$discount,
            ];
        }

        // 6. Tiền cọc đã xác nhận thực nhận
        $depositDeducted = $booking->confirmedDepositAmount();

        // 7. Tạm tính trước thuế
        $subtotal = $roomCharges + $serviceCharges + $lateCheckoutFee + $otherSurcharges - $discount;

        // 8. Tiền thuế VAT
        $taxAmount = round(max(0, $subtotal - $depositDeducted) * $taxRate, 2);

        // 9. Tổng cộng phải thanh toán cuối cùng
        $totalAmount = max(0.0, round(($subtotal - $depositDeducted) + $taxAmount, 2));

        return [
            'booking_id'   => $booking->id,
            'booking_code' => $booking->booking_code,
            'guest_name'   => $booking->guest_name,
            'room'         => $booking->room ? [
                'id'          => $booking->room->id,
                'room_number' => $booking->room->room_number,
                'room_type'   => $booking->room->room_type,
            ] : null,
            'charges'      => [
                'room_charges'      => $roomCharges,
                'service_charges'   => $serviceCharges,
                'late_checkout_fee' => $lateCheckoutFee,
                'other_surcharges'  => $otherSurcharges,
                'discount'          => $discount,
                'deposit_deducted'  => $depositDeducted,
                'subtotal'          => $subtotal,
                'tax_rate'          => $taxRate,
                'tax_amount'        => $taxAmount,
                'total_amount'      => $totalAmount,
            ],
            'late_checkout_detail' => $lateCheck,
            'unpaid_service_orders' => $unpaidServiceOrders,
            'invoice_items'         => $invoiceItems,
        ];
    }

    public function syncInvoiceItems(Invoice $invoice, array $invoiceItems): void
    {
        $invoice->items()->delete();

        foreach ($invoiceItems as $itemData) {
            $invoice->items()->create([
                'booking_room_id' => $itemData['booking_room_id'] ?? null,
                'room_id'         => $itemData['room_id'] ?? null,
                'item_type'       => $itemData['item_type'],
                'description'     => $itemData['description'],
                'reference_id'    => $itemData['reference_id'] ?? null,
                'reference_type'  => $itemData['reference_type'] ?? null,
                'quantity'        => $itemData['quantity'],
                'unit_price'      => $itemData['unit_price'],
                'amount'          => $itemData['amount'],
            ]);
        }
    }

    /**
     * Đồng bộ lại hóa đơn còn mở và chưa phát sinh thanh toán khi đơn dịch vụ của booking thay đổi.
     */
    public function syncUnpaidOpenInvoice(Booking $booking, Invoice $invoice): Invoice
    {
        if (
            $invoice->closed_at !== null
            || $invoice->status !== 'unpaid'
            || $invoice->payments()->where('status', 'success')->exists()
        ) {
            return $invoice;
        }

        $booking->load([
            'room',
            'bookingRooms.room',
            'bookingRooms.roomNights',
            'serviceOrders.items.service',
        ]);

        $checkoutTime = $invoice->quoted_checkout_at
            ? Carbon::parse($invoice->quoted_checkout_at)
            : now();

        $calc = $this->calculateBookingCharges(
            $booking,
            $checkoutTime,
            (float) $invoice->other_surcharges
        );
        $charges = $calc['charges'];

        $invoice->update([
            'room_charges'      => $charges['room_charges'],
            'service_charges'   => $charges['service_charges'],
            'late_checkout_fee' => $charges['late_checkout_fee'],
            'other_surcharges'  => $charges['other_surcharges'],
            'deposit_deducted'  => $charges['deposit_deducted'],
            'tax_amount'        => $charges['tax_amount'],
            'total_amount'      => $charges['total_amount'],
            'status'            => $charges['total_amount'] <= 0 ? 'paid' : 'unpaid',
        ]);

        $this->syncInvoiceItems($invoice, $calc['invoice_items']);

        return $invoice->fresh(['items', 'payments']);
    }
}
