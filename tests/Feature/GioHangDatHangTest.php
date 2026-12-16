<?php

namespace Tests\Feature;

use App\Models\GioHang;
use App\Models\OrderItem;
use App\Models\Orders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GioHangDatHangTest extends TestCase
{
    use RefreshDatabase;

    private function themVaoGio(array $header, int $productId, int $soLuong = 1)
    {
        return $this->api('POST', '/api/customer/gio-hang/add', ['product_id' => $productId, 'quantity' => $soLuong], $header);
    }

    public function test_them_gio_cong_don_va_khong_vuot_ton_kho(): void
    {
        $sp = $this->taoSanPham(['quantity' => 5]);
        $h = $this->token($this->taoKhach());

        $this->themVaoGio($h, $sp->id, 2)->assertOk();
        $this->themVaoGio($h, $sp->id, 2)->assertOk();
        $this->assertSame(4, (int) GioHang::first()->quantity);

        $this->themVaoGio($h, $sp->id, 2)->assertStatus(422)->assertJsonPath('status', false);
        $this->assertSame(4, (int) GioHang::first()->quantity);
    }

    public function test_them_gio_so_luong_khong_hop_le_va_san_pham_an(): void
    {
        $h = $this->token($this->taoKhach());
        $sp = $this->taoSanPham();
        $an = $this->taoSanPham(['status' => 'inactive']);

        $this->themVaoGio($h, $sp->id, 0)->assertStatus(422);
        $this->themVaoGio($h, $sp->id, -3)->assertStatus(422);
        $this->themVaoGio($h, $an->id)->assertStatus(422);
        $this->themVaoGio($h, 99999)->assertStatus(404);
    }

    public function test_cap_nhat_so_luong_va_xoa_chi_tac_dong_gio_cua_minh(): void
    {
        $sp = $this->taoSanPham(['quantity' => 3]);
        $a = $this->token($this->taoKhach());
        $b = $this->token($this->taoKhach());
        $id = $this->themVaoGio($a, $sp->id)->json('data.id');

        $this->api('POST', "/api/customer/gio-hang/update-quantity/$id", ['quantity' => 3], $a)->assertOk();
        $this->api('POST', "/api/customer/gio-hang/update-quantity/$id", ['quantity' => 4], $a)->assertStatus(422);
        $this->api('POST', "/api/customer/gio-hang/update-quantity/$id", ['quantity' => 0], $a)->assertStatus(422);

        // Khách B không sửa / xoá được giỏ của khách A
        $this->api('POST', "/api/customer/gio-hang/update-quantity/$id", ['quantity' => 1], $b)->assertStatus(404);
        $this->api('POST', "/api/customer/gio-hang/delete/$id", [], $b)->assertOk();
        $this->assertSame(3, (int) GioHang::find($id)->quantity);

        $this->api('POST', "/api/customer/gio-hang/delete/$id", [], $a)->assertOk();
        $this->assertNull(GioHang::find($id));
    }

    public function test_gio_hang_dong_bo_gia_moi_cua_admin(): void
    {
        $sp = $this->taoSanPham(['price' => 1000000]);
        $h = $this->token($this->taoKhach());
        $this->themVaoGio($h, $sp->id);

        $sp->update(['price' => 900000]);

        $gia = $this->api('GET', '/api/customer/gio-hang/data', [], $h)->assertOk()->json('data.0.price');
        $this->assertEquals(900000, (float) $gia);
    }

    public function test_checkout_tao_don_tru_kho_xoa_gio_va_tra_thong_tin_qr(): void
    {
        $sp1 = $this->taoSanPham(['price' => 1000000, 'quantity' => 10]);
        $sp2 = $this->taoSanPham(['price' => 3000000, 'quantity' => 5]);
        $khach = $this->taoKhach();
        $h = $this->token($khach);
        $this->themVaoGio($h, $sp1->id, 2);
        $this->themVaoGio($h, $sp2->id, 1);

        $res = $this->api('POST', '/api/customer/gio-hang/checkout', ['items' => [1]], $h)->assertOk()->assertJson(['status' => true]);

        $this->assertCount(2, $res->json('data'));
        $this->assertSame(5000000, $res->json('payment.tong_tien'));
        $this->assertStringContainsString('vietqr.app', $res->json('payment.qr_url'));

        // Cùng một mã giao dịch cho cả nhóm đơn, mã đơn không trùng
        $this->assertSame(1, Orders::distinct()->count('ma_giao_dich'));
        $this->assertSame(2, Orders::distinct()->count('ma_don_hang'));
        $this->assertSame(2, OrderItem::count());

        $this->assertSame(8, (int) $sp1->fresh()->quantity);
        $this->assertSame(4, (int) $sp2->fresh()->quantity);
        $this->assertSame(0, GioHang::count());

        $don = Orders::first();
        $this->assertSame(Orders::CHO_XU_LY, (int) $don->tinh_trang);
        $this->assertSame(0, (int) $don->is_thanh_toan);
        $this->assertSame($khach->ho_va_ten, $don->ten_nguoi_nhan);
    }

    public function test_checkout_ap_voucher_chia_deu_giam_gia(): void
    {
        $sp1 = $this->taoSanPham(['price' => 1000000, 'quantity' => 10]);
        $sp2 = $this->taoSanPham(['price' => 3000000, 'quantity' => 10]);
        $v = $this->taoVoucher(['loai_giam' => 0, 'so_giam_gia' => 400000, 'so_tien_toi_da' => 0]);
        $h = $this->token($this->taoKhach());
        $this->themVaoGio($h, $sp1->id);
        $this->themVaoGio($h, $sp2->id);

        $res = $this->api('POST', '/api/customer/gio-hang/checkout', ['items' => [1], 'voucher_id' => $v->id], $h)->assertOk();

        $this->assertSame(3600000, $res->json('payment.tong_tien'));
        $this->assertEquals(3600000, Orders::sum('tong_tien'));
        $this->assertSame(2, Orders::where('id_voucher', $v->id)->count());
    }

    public function test_checkout_tu_choi_voucher_het_han_hoac_bi_tat(): void
    {
        $sp = $this->taoSanPham();
        $hetHan = $this->taoVoucher(['thoi_gian_bat_dau' => now()->subDays(10)->toDateString(), 'thoi_gian_ket_thuc' => now()->subDay()->toDateString()]);
        $tat = $this->taoVoucher(['tinh_trang' => 0]);
        $h = $this->token($this->taoKhach());
        $this->themVaoGio($h, $sp->id);

        foreach ([$hetHan, $tat] as $v) {
            $this->api('POST', '/api/customer/gio-hang/checkout', ['items' => [1], 'voucher_id' => $v->id], $h)->assertStatus(422);
        }
        $this->assertSame(0, Orders::count());
        $this->assertSame(10, (int) $sp->fresh()->quantity);
    }

    public function test_checkout_tu_choi_khi_san_pham_bi_an_hoac_het_hang_sau_khi_them_gio(): void
    {
        $sp = $this->taoSanPham(['quantity' => 5]);
        $h = $this->token($this->taoKhach());
        $this->themVaoGio($h, $sp->id, 3);

        $sp->update(['quantity' => 2]);
        $this->api('POST', '/api/customer/gio-hang/checkout', ['items' => [1]], $h)->assertStatus(422);

        $sp->update(['quantity' => 5, 'status' => 'inactive']);
        $this->api('POST', '/api/customer/gio-hang/checkout', ['items' => [1]], $h)->assertStatus(422);

        $this->assertSame(0, Orders::count());
        $this->assertSame(1, GioHang::count());
    }

    public function test_checkout_gio_trong(): void
    {
        $h = $this->token($this->taoKhach());
        $this->api('POST', '/api/customer/gio-hang/checkout', ['items' => [1]], $h)->assertStatus(400);
    }

    public function test_ma_don_hang_tang_dan_qua_nhieu_lan_dat(): void
    {
        $sp = $this->taoSanPham(['quantity' => 100]);
        $h = $this->token($this->taoKhach());

        $ma = [];
        for ($i = 0; $i < 3; $i++) {
            $this->themVaoGio($h, $sp->id);
            $ma[] = $this->api('POST', '/api/customer/gio-hang/checkout', ['items' => [1]], $h)->json('data.0.ma_don_hang');
        }

        $this->assertSame(['DH001', 'DH002', 'DH003'], $ma);
        $this->api('GET', '/api/customer/order/new-code')->assertJsonPath('new_code', 'DH004');
    }
}
