<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Bù dữ liệu cho các đơn cũ để phía khách hàng và admin khớp nhau:
 * - Đơn chưa có dòng order_items (checkout cũ không ghi) thì tạo 1 dòng, ghép sản phẩm theo ảnh/giá.
 *   Nhờ đó "đã bán" và hoàn kho khi huỷ đơn hoạt động đúng.
 * - Đơn có created_at rỗng thì lấy updated_at (hoặc thời điểm hiện tại), để ngày đặt và biểu đồ dashboard có dữ liệu.
 * Không thay đổi số tiền của đơn. Chạy lại nhiều lần vẫn an toàn.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        DB::table('orders')->whereNull('created_at')->update([
            'created_at' => DB::raw('COALESCE(updated_at, ' . DB::getPdo()->quote($now->toDateTimeString()) . ')'),
        ]);

        $orders = DB::table('orders')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('order_items')->whereColumn('order_items.order_id', 'orders.id'))
            ->get();

        foreach ($orders as $order) {
            $qty = max((int) $order->so_luong, 1);
            $tienHang = (float) $order->tien_hang;
            $tongTien = (float) $order->tong_tien;

            // Đơn giá: tien_hang nếu khớp với tổng, ngược lại suy ra từ tổng tiền / số lượng
            $unit = abs($tienHang * $qty - $tongTien) < 1 ? $tienHang : round($tongTien / $qty);

            $productId = $this->timSanPham($order->hinh_anh, [$tienHang, $unit]);
            if (!$productId) {
                continue;
            }

            DB::table('order_items')->insert([
                'order_id'   => $order->id,
                'product_id' => $productId,
                'quantity'   => $qty,
                'price'      => $unit,
                'subtotal'   => $unit * $qty,
                'created_at' => $order->created_at ?? $now,
                'updated_at' => $now,
            ]);
        }
    }

    private function timSanPham(?string $image, array $prices): ?int
    {
        $byImage = $image ? DB::table('products')->where('images', $image)->orderBy('id')->get(['id', 'price']) : collect();

        foreach ($byImage as $p) {
            foreach ($prices as $price) {
                if (abs((float) $p->price - $price) < 1) {
                    return (int) $p->id;
                }
            }
        }
        if ($byImage->isNotEmpty()) {
            return (int) $byImage->first()->id;
        }

        foreach ($prices as $price) {
            $id = DB::table('products')->whereBetween('price', [$price - 0.5, $price + 0.5])->orderBy('id')->value('id');
            if ($id) {
                return (int) $id;
            }
        }

        return null;
    }

    public function down(): void
    {
        // Dữ liệu bù không hoàn tác được một cách an toàn.
    }
};
