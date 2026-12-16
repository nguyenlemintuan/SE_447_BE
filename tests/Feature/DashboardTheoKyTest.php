<?php

namespace Tests\Feature;

use App\Models\Orders;
use Carbon\Carbon;
use Database\Seeders\DonHangMauSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardTheoKyTest extends TestCase
{
    use RefreshDatabase;

    private function taoDon(string $vnTime, int $tien, int $tinhTrang = Orders::DA_GIAO): void
    {
        static $so = 0;
        $khach = $this->taoKhach(['email' => 'k' . (++$so) . '@test.vn']);
        $utc = (new \DateTimeImmutable($vnTime, new \DateTimeZone('Asia/Ho_Chi_Minh')))
            ->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        Orders::query()->insert([
            'ma_don_hang' => 'DH9' . str_pad((string) $so, 2, '0', STR_PAD_LEFT), 'id_khach_hang' => $khach->id,
            'ten_nguoi_nhan' => 'A', 'so_dien_thoai' => '0900000000', 'tien_hang' => $tien, 'tong_tien' => $tien,
            'is_thanh_toan' => 1, 'tinh_trang' => $tinhTrang, 'created_at' => $utc, 'updated_at' => $utc,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_gom_theo_ngay_tuan_thang_va_dien_so_0(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-16 03:00', 'UTC')); // = 10:00 giờ VN; app chạy UTC như thật
        $admin = $this->token($this->taoAdmin());

        $this->taoDon('2026-12-16 01:30', 1000000);   // 18:30 UTC ngày 15 nhưng là ngày 16 giờ VN
        $this->taoDon('2026-12-15 20:00', 2000000);
        $this->taoDon('2026-12-13 09:00', 3000000);   // Chủ nhật 13/12: thuộc tuần bắt đầu thứ Hai 07/12
        $this->taoDon('2026-11-03 09:00', 4000000);
        $this->taoDon('2026-12-15 09:00', 9000000, Orders::DA_HUY); // đơn huỷ không tính

        $ngay = $this->api('GET', '/api/admin/dashboard/data?kieu=ngay', [], $admin)->assertOk()->json('data');
        $this->assertSame('ngay', $ngay['kieu']);
        $this->assertCount(30, $ngay['sales']);
        $cuoi = end($ngay["sales"]);
        $this->assertSame(['16/12', 1, 1000000], [$cuoi['ngay'], $cuoi['so_don'], (int) $cuoi['tong_tien']]);
        $this->assertSame(0, $ngay['sales'][0]['so_don']);

        $tuan = $this->api('GET', '/api/admin/dashboard/data?kieu=tuan', [], $admin)->json('data.sales');
        $this->assertCount(12, $tuan);
        $this->assertSame(['Tuần 14/12', 2], [end($tuan)['ngay'], end($tuan)['so_don']]);
        $this->assertSame(['Tuần 07/12', 1], [$tuan[10]['ngay'], $tuan[10]['so_don']]);

        $thang = $this->api('GET', '/api/admin/dashboard/data?kieu=thang', [], $admin)->json('data.sales');
        $this->assertCount(12, $thang);
        $this->assertSame(['T12/2026', 3, 6000000], [end($thang)['ngay'], end($thang)['so_don'], (int) end($thang)['tong_tien']]);
        $this->assertSame(['T11/2026', 1], [$thang[10]['ngay'], $thang[10]['so_don']]);
        $this->assertSame('T1/2026', $thang[0]['ngay']);

        // Giá trị lạ thì về mặc định theo ngày
        $this->api('GET', '/api/admin/dashboard/data?kieu=abc', [], $admin)->assertJsonPath('data.kieu', 'ngay');
    }

    public function test_seeder_don_mau_tao_du_lieu_12_thang_va_khong_chay_lap(): void
    {
        for ($i = 1; $i <= 3; $i++) {
            $this->taoKhach(['email' => "mau$i@test.vn"]);
            $this->taoSanPham(['title' => "May $i", 'slug' => "may-$i", 'price' => 5000000 * $i]);
        }
        $this->taoSanPham(['title' => 'Test', 'slug' => 'test-re', 'price' => 2000]);

        $this->seed(DonHangMauSeeder::class);
        $so = Orders::count();
        $this->assertGreaterThan(200, $so);
        $this->assertSame($so, Orders::where('ma_giao_dich', 'like', 'MAU-%')->count());
        $this->assertDatabaseMissing('order_items', ['price' => 2000]);
        $this->assertSame(0, Orders::whereColumn('tong_tien', '<=', 0)->count());
        $this->assertSame('DH' . str_pad((string) ($so + 1), 3, '0', STR_PAD_LEFT), Orders::taoMaDonHang());

        $this->seed(DonHangMauSeeder::class);
        $this->assertSame($so, Orders::count());

        $admin = $this->token($this->taoAdmin());
        $thang = $this->api('GET', '/api/admin/dashboard/data?kieu=thang', [], $admin)->json('data.sales');
        $this->assertSame(12, count(array_filter($thang, fn ($k) => $k['so_don'] > 0)));
    }
}
