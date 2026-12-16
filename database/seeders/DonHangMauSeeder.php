<?php

namespace Database\Seeders;

use App\Models\Orders;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Đơn hàng mẫu trải đều 12 tháng gần nhất để biểu đồ ngày / tuần / tháng có số liệu.
 *
 * - Chạy riêng:  php artisan db:seed --class=DonHangMauSeeder
 * - Đơn mẫu đánh dấu ma_giao_dich = "MAU-<mã đơn>"; chạy lại sẽ bỏ qua nếu đã có.
 * - Xoá đơn mẫu: DELETE FROM orders WHERE ma_giao_dich LIKE 'MAU-%' (order_items xoá theo khoá ngoại).
 * - Không trừ tồn kho: đây là lịch sử bán hàng giả lập, tồn kho hiện tại giữ nguyên.
 */
class DonHangMauSeeder extends Seeder
{
    public function run(): void
    {
        if (Orders::where('ma_giao_dich', 'like', 'MAU-%')->exists()) {
            $this->command?->info('Đã có đơn hàng mẫu, bỏ qua.');
            return;
        }

        $khachHang = DB::table('customers')->get(['id', 'ho_va_ten', 'so_dien_thoai']);
        // Chỉ lấy sản phẩm thật đang bán (bỏ các sản phẩm thử giá vài nghìn đồng)
        $sanPham = DB::table('products')
            ->where('price', '>=', 300000)
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'inactive'))
            ->get(['id', 'title', 'price', 'images']);

        if ($khachHang->isEmpty() || $sanPham->isEmpty()) {
            $this->command?->warn('Chưa có khách hàng hoặc sản phẩm, không tạo được đơn mẫu.');
            return;
        }

        // Phụ kiện giá thấp bán nhiều hơn máy giá cao
        $trongSo = $sanPham->map(fn ($p) => match (true) {
            $p->price < 3000000  => 5,
            $p->price < 12000000 => 4,
            $p->price < 25000000 => 3,
            default              => 2,
        })->all();
        $tongTrongSo = array_sum($trongSo);
        $chonSanPham = function () use ($sanPham, $trongSo, $tongTrongSo) {
            $r = mt_rand(1, $tongTrongSo);
            foreach ($trongSo as $i => $w) {
                if (($r -= $w) <= 0) {
                    return $sanPham[$i];
                }
            }
            return $sanPham->last();
        };

        mt_srand(447); // cố định để mỗi máy chạy ra cùng một bộ dữ liệu
        $tz      = 'Asia/Ho_Chi_Minh';
        $homNay  = Carbon::now($tz)->startOfDay();
        $batDau  = $homNay->copy()->subMonths(12)->addDay();
        $tongNgay = $batDau->diffInDays($homNay);

        $lastOrder = Orders::orderByDesc('id')->first();
        $so = $lastOrder ? (int) preg_replace('/[^0-9]/', '', $lastOrder->ma_don_hang) : 0;
        $dem = 0;

        DB::transaction(function () use (&$so, &$dem, $batDau, $homNay, $tongNgay, $tz, $khachHang, $chonSanPham) {
            for ($ngay = $batDau->copy(); $ngay->lt($homNay); $ngay->addDay()) {
                $tienDo = $batDau->diffInDays($ngay) / max(1, $tongNgay); // 0 → 1: cửa hàng tăng trưởng dần
                $kyVong = 0.35 + 1.1 * $tienDo;
                if ($ngay->isWeekend()) {
                    $kyVong *= 1.45;
                }
                if (in_array($ngay->format('m-d'), ['11-11', '12-12', '09-09', '10-10'], true)) {
                    $kyVong *= 3; // ngày đôi khuyến mãi
                }
                if ($ngay->month === 1 || $ngay->month === 2) {
                    $kyVong *= 1.25; // mùa Tết
                }

                $soDon = (int) floor($kyVong) + (mt_rand() / mt_getrandmax() < ($kyVong - floor($kyVong)) ? 1 : 0);

                for ($i = 0; $i < $soDon; $i++) {
                    $khach = $khachHang[mt_rand(0, $khachHang->count() - 1)];
                    $taoLuc = $ngay->copy()->setTime(mt_rand(8, 22), mt_rand(0, 59), mt_rand(0, 59));

                    $dong = [];
                    $soMon = mt_rand(1, 100) <= 22 ? 2 : 1;
                    for ($m = 0; $m < $soMon; $m++) {
                        $p = $chonSanPham();
                        if (isset($dong[$p->id])) {
                            continue;
                        }
                        $sl = ($p->price < 3000000 && mt_rand(1, 100) <= 30) ? 2 : 1;
                        $dong[$p->id] = ['p' => $p, 'sl' => $sl];
                    }

                    $tienHang = array_sum(array_map(fn ($d) => $d['p']->price * $d['sl'], $dong));
                    $soNgayTruoc = $homNay->diffInDays($ngay->copy()->startOfDay(), true);
                    $r = mt_rand(1, 100);
                    // Đơn cũ hầu hết đã giao, vài đơn huỷ; đơn vài ngày gần đây còn đang giao / chờ xử lý
                    [$tinhTrang, $daTra] = match (true) {
                        $r <= 7                              => [Orders::DA_HUY, 0],
                        $soNgayTruoc <= 2 && $r <= 60        => [Orders::CHO_XU_LY, $r % 2],
                        $soNgayTruoc <= 5 && $r <= 55        => [Orders::DANG_GIAO, 1],
                        default                              => [Orders::DA_GIAO, 1],
                    };

                    $ma = 'DH' . str_pad((string) ++$so, 3, '0', STR_PAD_LEFT);
                    $dauTien = reset($dong)['p'];
                    $anh = $dauTien->images;
                    if (is_string($anh) && str_starts_with(trim($anh), '[')) {
                        $anh = json_decode($anh, true)[0] ?? null;
                    }
                    $utc = $taoLuc->copy()->utc();

                    $orderId = DB::table('orders')->insertGetId([
                        'ma_don_hang'    => $ma,
                        'ma_giao_dich'   => 'MAU-' . $ma,
                        'hinh_anh'       => $anh,
                        'so_luong'       => array_sum(array_column($dong, 'sl')),
                        'id_khach_hang'  => $khach->id,
                        'id_voucher'     => null,
                        'ten_nguoi_nhan' => $khach->ho_va_ten,
                        'so_dien_thoai'  => $khach->so_dien_thoai,
                        'tien_hang'      => $tienHang,
                        'tong_tien'      => $tienHang,
                        'is_thanh_toan'  => $daTra,
                        'tinh_trang'     => $tinhTrang,
                        'created_at'     => $utc,
                        'updated_at'     => $utc->copy()->addHours(mt_rand(1, 72)),
                    ]);

                    DB::table('order_items')->insert(array_map(fn ($d) => [
                        'order_id'   => $orderId,
                        'product_id' => $d['p']->id,
                        'quantity'   => $d['sl'],
                        'price'      => $d['p']->price,
                        'subtotal'   => $d['p']->price * $d['sl'],
                        'created_at' => $utc,
                        'updated_at' => $utc,
                    ], array_values($dong)));

                    $dem++;
                }
            }
        });

        $this->command?->info("Đã tạo {$dem} đơn hàng mẫu.");
    }
}
