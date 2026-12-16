<?php

namespace Tests\Feature;

use App\Models\AdminAccount;
use App\Models\Customer;
use App\Models\Orders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Xoá tài khoản không được làm mất dữ liệu đơn hàng hoặc khoá mất quyền quản trị */
class XoaTaiKhoanAnToanTest extends TestCase
{
    use RefreshDatabase;

    public function test_khong_xoa_khach_da_co_don_hang(): void
    {
        $admin = $this->token($this->taoAdmin());
        $khach = $this->taoKhach();
        $sp = $this->taoSanPham(['quantity' => 5]);
        $tk = $this->token($khach);
        $this->api('POST', '/api/customer/gio-hang/add', ['product_id' => $sp->id, 'quantity' => 1], $tk)->assertOk();
        $this->api('POST', '/api/customer/gio-hang/checkout', ['items' => [1]], $tk)->assertOk();

        $this->api('POST', '/api/admin/user-account/delete', ['id' => $khach->id], $admin)
            ->assertStatus(422)->assertJsonPath('status', false);
        $this->assertNotNull(Customer::find($khach->id));
        $this->assertSame(1, Orders::where('id_khach_hang', $khach->id)->count());
    }

    public function test_xoa_khach_chua_co_don_va_thu_hoi_token(): void
    {
        $admin = $this->token($this->taoAdmin());
        $khach = $this->taoKhach();
        $tk = $this->token($khach);

        $this->api('POST', '/api/admin/user-account/delete', ['id' => $khach->id], $admin)->assertOk();
        $this->assertNull(Customer::find($khach->id));
        $this->api('GET', '/api/users/check-token', [], $tk)->assertJsonPath('status', 0);
        $this->api('GET', '/api/customer/gio-hang/data', [], $tk)->assertStatus(401);
    }

    public function test_admin_khong_tu_xoa_minh_va_khong_xoa_admin_cuoi(): void
    {
        $a = $this->taoAdmin();
        $tkA = $this->token($a);

        // chỉ còn 1 admin, lại là chính mình
        $this->api('POST', '/api/admin/account/delete', ['id' => $a->id], $tkA)->assertStatus(422);

        $b = $this->taoAdmin(['email' => 'admin2@lifetech.test']);
        $this->api('POST', '/api/admin/account/delete', ['id' => $a->id], $tkA)->assertStatus(422);
        $this->api('POST', '/api/admin/account/delete', ['id' => $b->id], $tkA)->assertOk();
        $this->assertSame(1, AdminAccount::count());
    }

    public function test_vuot_gioi_han_goi_api_bao_tieng_viet(): void
    {
        config(['services.ai.provider' => 'gemini', 'services.gemini.key' => '']);
        for ($i = 0; $i < 20; $i++) {
            $this->api('POST', '/api/customer/chat', ['message' => 'hi']);
        }
        $this->api('POST', '/api/customer/chat', ['message' => 'hi'])
            ->assertStatus(429)
            ->assertJsonPath('message', 'Bạn thao tác hơi nhanh, vui lòng đợi khoảng 1 phút rồi thử lại.');
    }
}
