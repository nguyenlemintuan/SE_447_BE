<?php

namespace Tests\Feature;

use App\Models\AdminAccount;
use App\Models\Customer;
use App\Models\Products;
use App\Models\Voucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SanPhamVoucherTaiKhoanTest extends TestCase
{
    use RefreshDatabase;

    // ---------- Sản phẩm & đánh giá ----------

    public function test_trang_khach_an_san_pham_inactive(): void
    {
        $hien = $this->taoSanPham();
        $an = $this->taoSanPham(['status' => 'inactive']);

        $ids = array_column($this->api('GET', '/api/customer/products/data')->assertOk()->json('data'), 'id');
        $this->assertContains($hien->id, $ids);
        $this->assertNotContains($an->id, $ids);

        $this->api('GET', "/api/customer/products/{$hien->id}")->assertOk();
        $this->api('GET', "/api/customer/products/{$an->id}")->assertStatus(404);
        $this->api('GET', '/api/customer/products/99999')->assertStatus(404);
    }

    public function test_danh_gia_hien_ten_khach_va_khong_lo_mat_khau(): void
    {
        $sp = $this->taoSanPham();
        $khach = $this->taoKhach(['ho_va_ten' => 'Trần Thị Đánh Giá']);
        $h = $this->token($khach);

        $this->api('POST', "/api/customer/products/{$sp->id}/review", ['rating' => 6], $h)->assertStatus(422);
        $this->api('POST', "/api/customer/products/{$sp->id}/review", ['rating' => 5, 'comment' => 'Tốt'], $h)->assertOk()
            ->assertJsonPath('data.user.ho_va_ten', 'Trần Thị Đánh Giá');
        $this->api('POST', '/api/customer/products/99999/review', ['rating' => 5], $h)->assertStatus(404);

        $this->api('GET', "/api/customer/products/{$sp->id}/reviews")->assertOk()
            ->assertJsonPath('data.0.user.ho_va_ten', 'Trần Thị Đánh Giá');

        $ds = $this->api('GET', '/api/customer/products/data')->assertOk();
        $ds->assertJsonPath('data.0.reviewCount', 1)->assertJsonPath('data.0.avgRating', 5);
        $this->assertStringNotContainsString('"password"', $ds->getContent());
    }

    public function test_so_luong_da_ban_tinh_tu_order_items(): void
    {
        $sp = $this->taoSanPham(['quantity' => 10]);
        $h = $this->token($this->taoKhach());
        $this->api('POST', '/api/customer/gio-hang/add', ['product_id' => $sp->id, 'quantity' => 3], $h);
        $this->api('POST', '/api/customer/gio-hang/checkout', ['items' => [1]], $h)->assertOk();

        $this->api('GET', "/api/customer/products/{$sp->id}")->assertJsonPath('data.sold_quantity', 3);
    }

    public function test_admin_them_sua_xoa_san_pham(): void
    {
        $admin = $this->token($this->taoAdmin());
        $du = ['title' => 'Laptop X', 'slug' => 'laptop-x', 'price' => 20000000, 'quantity' => 4, 'status' => 'active', 'specs' => '{"ram":"16GB"}'];

        $this->api('POST', '/api/admin/products/create', $du, $admin)->assertOk();
        $this->api('POST', '/api/admin/products/create', $du, $admin)->assertStatus(422)->assertJsonValidationErrors('slug');
        $this->api('POST', '/api/admin/products/create', array_merge($du, ['slug' => 'y', 'specs' => 'khong-phai-json']), $admin)
            ->assertStatus(422)->assertJsonValidationErrors('specs');

        $sp = Products::where('slug', 'laptop-x')->first();
        $this->api('POST', '/api/admin/products/update', array_merge($du, ['id' => $sp->id, 'price' => 18000000]), $admin)->assertOk();
        $this->assertEquals(18000000, $sp->fresh()->price);

        $this->api('POST', '/api/admin/products/delete', ['id' => $sp->id], $admin)->assertOk();
        $this->assertNull(Products::find($sp->id));
    }

    public function test_admin_xoa_san_pham_dang_nam_trong_gio_khach(): void
    {
        $sp = $this->taoSanPham();
        $this->api('POST', '/api/customer/gio-hang/add', ['product_id' => $sp->id], $this->token($this->taoKhach()))->assertOk();

        $this->api('POST', '/api/admin/products/delete', ['id' => $sp->id], $this->token($this->taoAdmin()))->assertOk();
        $this->assertNull(Products::find($sp->id));
        $this->assertSame(0, \App\Models\GioHang::count());
    }

    public function test_xoa_san_pham_da_ban_chi_chuyen_ngung_ban_va_giu_don(): void
    {
        $sp = $this->taoSanPham(['quantity' => 10]);
        $h = $this->token($this->taoKhach());
        $this->api('POST', '/api/customer/gio-hang/add', ['product_id' => $sp->id], $h);
        $this->api('POST', '/api/customer/gio-hang/checkout', ['items' => [1]], $h)->assertOk();

        $this->api('POST', '/api/admin/products/delete', ['id' => $sp->id], $this->token($this->taoAdmin()))->assertOk();

        $this->assertSame('inactive', $sp->fresh()->status);
        $this->assertSame(1, \App\Models\OrderItem::where('product_id', $sp->id)->count());
        $this->api('GET', "/api/customer/products/{$sp->id}")->assertStatus(404);
    }

    // ---------- Voucher ----------

    public function test_admin_tao_voucher_voi_trang_thai_an_va_bat_tat(): void
    {
        $admin = $this->token($this->taoAdmin());
        $du = [
            'ma_code' => 'TET2027', 'ten_voucher' => 'Tết', 'thoi_gian_bat_dau' => now()->toDateString(),
            'thoi_gian_ket_thuc' => now()->addDays(5)->toDateString(), 'loai_giam' => 1, 'so_giam_gia' => 10,
            'so_tien_toi_da' => 100000, 'don_hang_toi_thieu' => 0, 'tinh_trang' => 0,
        ];

        $this->api('POST', '/api/admin/voucher/create', array_merge($du, ['ten_voucher' => '']), $admin)->assertStatus(422);
        $this->api('POST', '/api/admin/voucher/create', $du, $admin)->assertJson(['status' => 1]);
        $v = Voucher::where('ma_code', 'TET2027')->first();
        $this->assertSame(0, (int) $v->tinh_trang);

        $khach = $this->token($this->taoKhach());
        $this->assertSame([], $this->api('GET', '/api/customer/voucher/data', [], $khach)->json('data'));

        $this->api('POST', '/api/admin/voucher/update', array_merge($du, ['id' => $v->id, 'tinh_trang' => 1]), $admin)->assertJson(['status' => 1]);
        $this->assertSame(1, (int) $v->fresh()->tinh_trang);
        $this->assertSame(['TET2027'], array_column($this->api('GET', '/api/customer/voucher/data', [], $khach)->json('data'), 'ma_code'));

        $this->api('POST', '/api/admin/voucher/delete', ['id' => $v->id], $admin)->assertJson(['status' => 1]);
        $this->assertNull(Voucher::find($v->id));
    }

    public function test_voucher_het_han_khong_hien_cho_khach(): void
    {
        $this->taoVoucher(['ma_code' => 'CU', 'thoi_gian_bat_dau' => now()->subDays(9)->toDateString(), 'thoi_gian_ket_thuc' => now()->subDay()->toDateString()]);
        $this->taoVoucher(['ma_code' => 'CHUA', 'thoi_gian_bat_dau' => now()->addDay()->toDateString(), 'thoi_gian_ket_thuc' => now()->addDays(9)->toDateString()]);
        $this->taoVoucher(['ma_code' => 'DANG']);

        $codes = array_column($this->api('GET', '/api/customer/voucher/data', [], $this->token($this->taoKhach()))->json('data'), 'ma_code');
        $this->assertSame(['DANG'], $codes);
    }

    // ---------- Tài khoản (admin quản lý) ----------

    public function test_admin_sua_khach_co_id_lon_hon_so_admin_va_giu_mat_khau_khi_de_trong(): void
    {
        $admin = $this->token($this->taoAdmin());
        foreach (range(1, 3) as $_) {
            $this->taoKhach();
        }
        $khach = $this->taoKhach(); // id = 4, không có admin id 4

        $this->api('POST', '/api/admin/user-account/update', [
            'id' => $khach->id, 'ho_va_ten' => 'Đổi Tên', 'email' => $khach->email, 'password' => '',
            'so_dien_thoai' => '0933333333', 'dia_chi' => 'HCM', 'ngay_sinh' => '1999-09-09',
        ], $admin)->assertOk()->assertJson(['status' => true]);

        $khach->refresh();
        $this->assertSame('Đổi Tên', $khach->ho_va_ten);
        $this->assertTrue(Hash::check('matkhau123', $khach->password));
    }

    public function test_admin_doi_mat_khau_khach_va_chan_trung_email(): void
    {
        $admin = $this->token($this->taoAdmin());
        $this->taoKhach(['email' => 'dadung@test.vn']);
        $khach = $this->taoKhach();
        $du = ['id' => $khach->id, 'ho_va_ten' => 'A', 'so_dien_thoai' => '0933333333', 'dia_chi' => 'HCM', 'ngay_sinh' => '1999-09-09'];

        $this->api('POST', '/api/admin/user-account/update', $du + ['email' => 'dadung@test.vn'], $admin)
            ->assertStatus(422)->assertJsonValidationErrors('email');
        $this->api('POST', '/api/admin/user-account/update', $du + ['email' => $khach->email, 'password' => 'moi999999'], $admin)->assertOk();
        $this->assertTrue(Hash::check('moi999999', $khach->fresh()->password));
    }

    public function test_admin_tao_va_xoa_tai_khoan(): void
    {
        $admin = $this->token($this->taoAdmin());
        $du = ['ho_va_ten' => 'NV Mới', 'email' => 'nv@test.vn', 'password' => 'abc12345', 'so_dien_thoai' => '0944444444', 'dia_chi' => 'DN', 'ngay_sinh' => '1995-01-01'];

        $this->api('POST', '/api/admin/account/create', $du, $admin)->assertOk();
        $this->api('POST', '/api/admin/account/create', $du, $admin)->assertStatus(422)->assertJsonValidationErrors('email');
        $this->api('POST', '/api/admin/user-account/create', $du, $admin)->assertOk();

        $nv = AdminAccount::where('email', 'nv@test.vn')->first();
        $this->api('POST', '/api/admin/account/delete', ['id' => $nv->id], $admin)->assertOk();
        $kh = Customer::where('email', 'nv@test.vn')->first();
        $this->api('POST', '/api/admin/user-account/delete', ['id' => $kh->id], $admin)->assertOk();
        $this->assertNull(AdminAccount::find($nv->id));
        $this->assertNull(Customer::find($kh->id));
    }

    // ---------- Dashboard & chatbot ----------

    public function test_dashboard_ty_le_huy_don_that(): void
    {
        $sp = $this->taoSanPham(['quantity' => 50]);
        $admin = $this->token($this->taoAdmin());
        $h = $this->token($this->taoKhach());
        $ids = [];
        foreach (range(1, 4) as $_) {
            $this->api('POST', '/api/customer/gio-hang/add', ['product_id' => $sp->id], $h);
            $ids[] = $this->api('POST', '/api/customer/gio-hang/checkout', ['items' => [1]], $h)->json('data.0.id');
        }
        $this->api('POST', '/api/admin/order/update', ['id' => $ids[0], 'tinh_trang' => 0], $admin)->assertOk();

        $this->api('GET', '/api/admin/dashboard/data', [], $admin)->assertOk()
            ->assertJsonPath('data.cancelRate', 25)
            ->assertJsonMissingPath('data.bounceRate');
    }

    public function test_chatbot_khong_co_api_key_tra_503_ro_rang(): void
    {
        // Không gọi AI thật khi test: bỏ cấu hình key để chatbot trả lỗi 503 có thông báo
        config(['services.ai.provider' => 'gemini', 'services.gemini.key' => '']);

        $this->api('POST', '/api/customer/chat', ['message' => 'xin chào'])->assertStatus(503)->assertJsonStructure(['error']);
        $this->api('POST', '/api/customer/chat', ['message' => ''])->assertStatus(422);
        $this->api('POST', '/api/ai/search', ['query' => 'iphone'])->assertStatus(503);
    }
}
