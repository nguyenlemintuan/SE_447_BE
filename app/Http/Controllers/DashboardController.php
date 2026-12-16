<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Orders;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class DashboardController extends Controller
{
    public function getData(Request $request)
    {
        // Tính tổng số đơn hàng đã hoàn tất (tinh_trang = 1) hoặc tính toàn bộ đơn nếu chưa có đơn hoàn tất
        $hasCompletedOrders = Orders::where('tinh_trang', 1)->exists();
        $condition = $hasCompletedOrders ? [['tinh_trang', '=', 1]] : [];

        $totalOrders = Orders::where($condition)->count();
        $totalRevenue = Orders::where($condition)->sum('tong_tien');

        $totalCustomers = Customer::count();
        // Tỷ lệ đơn bị huỷ (tinh_trang = 0) trên tổng số đơn, tính từ dữ liệu thật
        $allOrders  = Orders::count();
        $cancelRate = $allOrders > 0
            ? round(Orders::where('tinh_trang', Orders::DA_HUY)->count() * 100 / $allOrders, 1)
            : 0;

        // Biểu đồ theo kỳ: ngày (30 ngày), tuần (12 tuần), tháng (12 tháng) gần nhất, kỳ không có đơn vẫn hiện số 0
        $kieu  = in_array($request->query('kieu'), ['ngay', 'tuan', 'thang'], true) ? $request->query('kieu') : 'ngay';
        $sales = $this->thongKeTheoKy(Orders::where($condition), $kieu);
        return response()->json([
            'status' => true,
            'data' => [
                'totalOrders' => $totalOrders,
                'totalRevenue' => $totalRevenue,
                'totalCustomers' => $totalCustomers,
                'cancelRate' => $cancelRate,
                'sales' => $sales,
                'kieu' => $kieu,
            ]
        ]);
    }

    /**
     * Gom số đơn và doanh thu theo ngày / tuần (bắt đầu thứ Hai) / tháng theo giờ Việt Nam.
     * Gom bằng PHP để chạy giống nhau trên MySQL/MariaDB và SQLite (test).
     */
    private function thongKeTheoKy($query, string $kieu): array
    {
        $tz  = 'Asia/Ho_Chi_Minh';
        $now = Carbon::now($tz);

        [$batDau, $soKy, $buoc] = match ($kieu) {
            'tuan'  => [$now->copy()->startOfWeek(Carbon::MONDAY)->subWeeks(11), 12, 'addWeek'],
            'thang' => [$now->copy()->startOfMonth()->subMonths(11), 12, 'addMonth'],
            default => [$now->copy()->subDays(29)->startOfDay(), 30, 'addDay'],
        };

        $khoa = fn (Carbon $t) => match ($kieu) {
            'tuan'  => $t->copy()->startOfWeek(Carbon::MONDAY)->format('Y-m-d'),
            'thang' => $t->format('Y-m'),
            default => $t->format('Y-m-d'),
        };

        $nhan = fn (Carbon $t) => match ($kieu) {
            'tuan'  => 'Tuần ' . $t->format('d/m'),
            'thang' => 'T' . $t->format('n/Y'),
            default => $t->format('d/m'),
        };

        $ky = [];
        for ($i = 0, $t = $batDau->copy(); $i < $soKy; $i++, $t->{$buoc}()) {
            $ky[$khoa($t)] = ['ngay' => $nhan($t), 'bat_dau' => $t->format('Y-m-d'), 'so_don' => 0, 'tong_tien' => 0];
        }

        $query->where('created_at', '>=', $batDau->copy()->utc())
            ->get(['created_at', 'tong_tien'])
            ->each(function ($don) use (&$ky, $khoa, $tz) {
                $k = $khoa(Carbon::parse($don->created_at)->setTimezone($tz));
                if (isset($ky[$k])) {
                    $ky[$k]['so_don']++;
                    $ky[$k]['tong_tien'] += (float) $don->tong_tien;
                }
            });

        return array_values($ky);
    }

    public function thongkeDoanhThu(Request $request)
    {
        return $this->getData($request);
    }
}
