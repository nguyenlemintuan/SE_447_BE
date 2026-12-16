<?php

namespace Tests\Feature;

use App\Models\Orders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Các lỗi tìm thấy khi rà soát trang quản trị. */
class AdminRaSoatTest extends TestCase
{
    use RefreshDatabase;

    private function voucher(array $ghiDe = []): array
    {
        return array_merge([
            'ma_code' => 'QA' . uniqid(), 'ten_voucher' => 'Thử', 'thoi_gian_bat_dau' => '2026-12-01',
            'thoi_gian_ket_thuc' => '2026-12-31', 'loai_giam' => 1, 'so_giam_gia' => 10,
            'so_tien_toi_da' => 0, 'don_hang_toi_thieu' => 0, 'tinh_trang' => 1,
        ], $ghiDe);
    }

    public function test_voucher_phan_tram_khong_duoc_qua_100(): void
    {
        $admin = $this->token($this->taoAdmin());

        $this->api('POST', '/api/admin/voucher/create', $this->voucher(['so_giam_gia' => 150]), $admin)
            ->assertStatus(422)->assertJsonPath('errors.so_giam_gia.0', 'Voucher giảm theo phần trăm chỉ được giảm tối đa 100%.');
        $this->api('POST', '/api/admin/voucher/create', $this->voucher(['loai_giam' => 5]), $admin)->assertStatus(422);
        // Giảm tiền cố định thì vẫn được nhập số lớn
        $this->api('POST', '/api/admin/voucher/create', $this->voucher(['loai_giam' => 0, 'so_giam_gia' => 500000]), $admin)->assertOk();

        $v = $this->taoVoucher(['loai_giam' => 1, 'so_giam_gia' => 10]);
        $this->api('POST', '/api/admin/voucher/update', $this->voucher(['id' => $v->id, 'ma_code' => $v->ma_code, 'so_giam_gia' => 101]), $admin)
            ->assertStatus(422);
    }

    public function test_san_pham_het_hang_khong_them_gio_va_khong_dat_duoc(): void
    {
        $sp = $this->taoSanPham(['quantity' => 10]);
        $khach = $this->taoKhach();
        $tk = $this->token($khach);

        $this->api('POST', '/api/customer/gio-hang/add', ['product_id' => $sp->id, 'quantity' => 1], $tk)->assertOk();
        $sp->update(['status' => 'out_of_stock']);

        $this->api('POST', '/api/customer/gio-hang/add', ['product_id' => $sp->id, 'quantity' => 1], $tk)
            ->assertStatus(422)->assertJsonPath('message', 'Sản phẩm tạm hết hàng');
        $this->api('POST', '/api/customer/gio-hang/checkout', ['items' => \App\Models\GioHang::pluck('id')->all()], $tk)->assertStatus(422)->assertJsonFragment(['status' => false]);
        $this->assertSame(0, Orders::count());
    }

    public function test_thong_ke_khach_gom_theo_khach_bo_don_huy_va_loc_theo_gio_vn(): void
    {
        $admin = $this->token($this->taoAdmin());
        $a = $this->taoKhach(['ho_va_ten' => 'Khách A', 'email' => 'a@test.vn']);
        $b = $this->taoKhach(['ho_va_ten' => 'Khách B', 'email' => 'b@test.vn']);
        $so = 0;
        $don = function ($khach, $nguoiNhan, $tien, $utc, $tt = Orders::DA_GIAO) use (&$so) {
            Orders::query()->insert(['ma_don_hang' => 'DH' . (++$so), 'id_khach_hang' => $khach->id, 'ten_nguoi_nhan' => $nguoiNhan,
                'so_dien_thoai' => '0900000000', 'tien_hang' => $tien, 'tong_tien' => $tien, 'is_thanh_toan' => 1,
                'tinh_trang' => $tt, 'created_at' => $utc, 'updated_at' => $utc]);
        };
        $don($a, 'Mẹ của A', 1000000, '2026-12-10 03:00:00');
        $don($a, 'Khách A', 2000000, '2026-12-11 03:00:00');
        $don($a, 'Khách A', 9000000, '2026-12-11 04:00:00', Orders::DA_HUY);   // huỷ: không tính
        $don($b, 'Khách B', 5000000, '2026-12-14 18:00:00');                  // = 01:00 ngày 15/12 giờ VN

        $tatCa = $this->api('GET', '/api/admin/statistical/customers', [], $admin)->assertOk()->json('data');
        $this->assertCount(2, $tatCa);
        $this->assertSame(['Khách B', 1, 5000000], [$tatCa[0]['ten_nguoi_nhan'], (int) $tatCa[0]['orders'], (int) $tatCa[0]['total']]);
        $this->assertSame(['Khách A', 2, 3000000], [$tatCa[1]['ten_nguoi_nhan'], (int) $tatCa[1]['orders'], (int) $tatCa[1]['total']]);

        // Lọc ngày 14/12 giờ VN: đơn của B (15/12 giờ VN) không thuộc ngày này
        $this->assertCount(0, $this->api('GET', '/api/admin/statistical/customers?from=2026-12-14&to=2026-12-14', [], $admin)->json('data'));
        $this->assertCount(1, $this->api('GET', '/api/admin/statistical/customers?from=2026-12-15&to=2026-12-15', [], $admin)->json('data'));

        $this->api('GET', '/api/admin/statistical/customers?from=2026-12-15&to=2026-12-01', [], $admin)->assertStatus(422);
        $this->api('GET', '/api/admin/statistical/customers?from=abc', [], $admin)->assertStatus(422);
    }
}
