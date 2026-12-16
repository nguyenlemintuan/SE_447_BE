<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Orders;
use App\Models\Products;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DonHangTest extends TestCase
{
    use RefreshDatabase;

    /** Đặt hàng thật qua API giỏ hàng, trả về đơn vừa tạo */
    private function datHang(Customer $khach, Products $sp, int $soLuong = 1): Orders
    {
        $h = $this->token($khach);
        $this->api('POST', '/api/customer/gio-hang/add', ['product_id' => $sp->id, 'quantity' => $soLuong], $h)->assertOk();
        $id = $this->api('POST', '/api/customer/gio-hang/checkout', ['items' => [1]], $h)->assertOk()->json('data.0.id');

        return Orders::findOrFail($id);
    }

    public function test_khach_chi_xem_duoc_don_cua_minh(): void
    {
        $sp = $this->taoSanPham();
        $a = $this->taoKhach();
        $b = $this->taoKhach();
        $donA = $this->datHang($a, $sp);
        $donB = $this->datHang($b, $sp);
        $ha = $this->token($a);

        $this->api('GET', "/api/khach-hang/order/{$donA->id}", [], $ha)->assertOk()->assertJsonPath('data.id', $donA->id);
        $this->api('GET', "/api/khach-hang/order/{$donB->id}", [], $ha)->assertStatus(404);

        $ds = $this->api('GET', '/api/khach-hang/order/data', [], $ha)->assertOk()->json('data');
        $this->assertSame([$donA->id], array_column($ds, 'id'));

        $ds2 = $this->api('GET', '/api/customer/order/data', [], $ha)->assertOk()->json('data');
        $this->assertSame([$donA->id], array_column($ds2, 'id'));

        $this->api('POST', '/api/customer/order/data-chi-tiet', ['id' => $donB->id], $ha)->assertJsonPath('data', null);
    }

    public function test_huy_don_hoan_kho_mo_lai_tru_kho(): void
    {
        $sp = $this->taoSanPham(['quantity' => 10]);
        $don = $this->datHang($this->taoKhach(), $sp, 3);
        $admin = $this->token($this->taoAdmin());
        $this->assertSame(7, (int) $sp->fresh()->quantity);

        $this->api('POST', '/api/admin/order/update', ['id' => $don->id, 'tinh_trang' => 0], $admin)->assertOk();
        $this->assertSame(10, (int) $sp->fresh()->quantity);

        // Huỷ lại lần nữa không được cộng kho thêm
        $this->api('POST', '/api/admin/order/update', ['id' => $don->id, 'tinh_trang' => 0], $admin)->assertOk();
        $this->assertSame(10, (int) $sp->fresh()->quantity);

        $this->api('POST', '/api/admin/order/update', ['id' => $don->id, 'tinh_trang' => 3], $admin)->assertOk();
        $this->assertSame(7, (int) $sp->fresh()->quantity);
    }

    public function test_mo_lai_don_huy_bi_chan_khi_khong_du_hang(): void
    {
        $sp = $this->taoSanPham(['quantity' => 5]);
        $don = $this->datHang($this->taoKhach(), $sp, 3);
        $admin = $this->token($this->taoAdmin());

        $this->api('POST', '/api/admin/order/update', ['id' => $don->id, 'tinh_trang' => 0], $admin)->assertOk();
        $sp->update(['quantity' => 1]);

        $this->api('POST', '/api/admin/order/update', ['id' => $don->id, 'tinh_trang' => 3], $admin)->assertStatus(422);
        $this->assertSame(0, (int) $don->fresh()->tinh_trang);
        $this->assertSame(1, (int) $sp->fresh()->quantity);
    }

    public function test_chua_thanh_toan_thi_khong_duoc_giao(): void
    {
        $don = $this->datHang($this->taoKhach(), $this->taoSanPham());
        $admin = $this->token($this->taoAdmin());

        $this->api('POST', '/api/admin/order/update', ['id' => $don->id, 'tinh_trang' => Orders::DANG_GIAO], $admin)->assertStatus(422);

        $this->api('POST', '/api/admin/order/update', ['id' => $don->id, 'tinh_trang' => Orders::DANG_GIAO, 'is_thanh_toan' => true], $admin)->assertOk();
        $this->assertSame(Orders::DANG_GIAO, (int) $don->fresh()->tinh_trang);
        $this->assertSame(1, (int) $don->fresh()->is_thanh_toan);
    }

    public function test_xoa_don_hoan_kho(): void
    {
        $sp = $this->taoSanPham(['quantity' => 10]);
        $don = $this->datHang($this->taoKhach(), $sp, 4);
        $admin = $this->token($this->taoAdmin());

        $this->api('POST', '/api/admin/order/delete', ['id' => $don->id], $admin)->assertOk();
        $this->assertNull(Orders::find($don->id));
        $this->assertSame(10, (int) $sp->fresh()->quantity);
    }

    public function test_thanh_toan_khop_giao_dich_sepay(): void
    {
        config(['sepay.api_token' => '', 'sepay.account_number' => '123456']);
        $don = $this->datHang($this->taoKhach(), $this->taoSanPham(['price' => 2000000]));
        $ma = $don->ma_giao_dich;

        // Chưa có giao dịch
        $this->api('POST', '/api/thanh-toan/check', ['code' => $ma])->assertOk()->assertJson(['paid' => false]);

        // Chuyển thiếu tiền
        DB::table('sepay_transactions')->insert([
            'id' => 1, 'gateway' => 'TPBank', 'transactionDate' => now()->toDateTimeString(), 'accountNumber' => '123456',
            'content' => "Thanh toan $ma", 'transferType' => 'in', 'transferAmount' => 1500000,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->api('POST', '/api/thanh-toan/check', ['code' => $ma])->assertOk()->assertJson(['paid' => false, 'underpaid' => true]);

        // Chuyển đủ tiền
        DB::table('sepay_transactions')->insert([
            'id' => 2, 'gateway' => 'TPBank', 'transactionDate' => now()->toDateTimeString(), 'accountNumber' => '123456',
            'content' => "CK $ma", 'transferType' => 'in', 'transferAmount' => 2000000,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->api('POST', '/api/thanh-toan/check', ['code' => $ma])->assertOk()->assertJson(['paid' => true]);
        $this->assertSame(1, (int) $don->fresh()->is_thanh_toan);
    }

    public function test_webhook_sepay_sai_api_key_bi_tu_choi(): void
    {
        config(['sepay.webhook_token' => 'khoa-bi-mat']);
        $don = $this->datHang($this->taoKhach(), $this->taoSanPham(['price' => 1000000]));
        $body = ['id' => 99, 'transferType' => 'in', 'transferAmount' => 1000000, 'content' => "TT {$don->ma_giao_dich}", 'accountNumber' => ''];

        $this->api('POST', '/api/sepay/webhook', $body)->assertStatus(401);
        $this->api('POST', '/api/sepay/webhook', $body, ['Authorization' => 'Apikey sai'])->assertStatus(401);
        $this->assertSame(0, (int) $don->fresh()->is_thanh_toan);

        config(['sepay.account_number' => '']);
        $this->api('POST', '/api/sepay/webhook', $body, ['Authorization' => 'Apikey khoa-bi-mat'])->assertOk();
        $this->assertSame(1, (int) $don->fresh()->is_thanh_toan);
    }

    public function test_ma_don_khong_ton_tai(): void
    {
        $this->api('POST', '/api/thanh-toan/check', ['code' => 'DH999'])->assertStatus(404);
        $this->api('GET', '/api/thanh-toan/qr-info', ['code' => 'DH999'])->assertStatus(404);
    }
}
