<?php

namespace Tests\Feature;

use App\Models\AdminAccount;
use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Quy tắc mật khẩu phải khớp giữa lúc tạo, sửa và đăng nhập (lỗi cũ: tạo được mật khẩu 11–30 ký tự
 * nhưng màn đăng nhập chặn max:10, nên tài khoản đó không bao giờ đăng nhập được).
 */
class MatKhauDongBoTest extends TestCase
{
    use RefreshDatabase;

    private function thongTin(array $ghiDe = []): array
    {
        return array_merge([
            'ho_va_ten' => 'Nhân Viên Mới',
            'so_dien_thoai' => '0912345678',
            'dia_chi' => 'Đà Nẵng',
            'ngay_sinh' => '1995-05-05',
        ], $ghiDe);
    }

    public function test_tao_admin_mat_khau_11_ky_tu_roi_dang_nhap_duoc(): void
    {
        $quanTri = $this->token($this->taoAdmin());

        $this->api('POST', '/api/admin/account/create', $this->thongTin(['email' => 'moi@lifetech.vn', 'password' => 'Admin@123456']), $quanTri)
            ->assertOk();
        $this->api('POST', '/api/admin/dang-nhap', ['email' => 'moi@lifetech.vn', 'password' => 'Admin@123456'])
            ->assertOk()->assertJson(['status' => 1]);

        // Đổi sang mật khẩu dài tối đa (30 ký tự) qua màn cập nhật, vẫn đăng nhập được
        $moi = AdminAccount::where('email', 'moi@lifetech.vn')->first();
        $dai30 = str_repeat('Ab1@', 7) . 'Xy';
        $this->api('POST', '/api/admin/account/update', $this->thongTin(['id' => $moi->id, 'email' => 'moi@lifetech.vn', 'password' => $dai30]), $quanTri)
            ->assertOk();
        $this->api('POST', '/api/admin/dang-nhap', ['email' => 'moi@lifetech.vn', 'password' => $dai30])
            ->assertOk()->assertJson(['status' => 1]);
    }

    public function test_tao_khach_mat_khau_dai_roi_dang_nhap_duoc(): void
    {
        $quanTri = $this->token($this->taoAdmin());

        $this->api('POST', '/api/admin/user-account/create', $this->thongTin(['email' => 'khachmoi@gmail.com', 'password' => 'Khach@2026!xyz']), $quanTri)
            ->assertOk();
        $this->assertNotNull(Customer::where('email', 'khachmoi@gmail.com')->first());
        $this->api('POST', '/api/customer/dang-nhap', ['email' => 'khachmoi@gmail.com', 'password' => 'Khach@2026!xyz'])
            ->assertOk()->assertJson(['status' => 1]);
    }

    public function test_mat_khau_ngoai_khoang_6_den_30_bi_chan_khi_tao(): void
    {
        $quanTri = $this->token($this->taoAdmin());

        $this->api('POST', '/api/admin/account/create', $this->thongTin(['email' => 'ngan@lifetech.vn', 'password' => '12345']), $quanTri)
            ->assertStatus(422)->assertJsonValidationErrors('password');
        $this->api('POST', '/api/admin/account/create', $this->thongTin(['email' => 'dai@lifetech.vn', 'password' => str_repeat('a', 31)]), $quanTri)
            ->assertStatus(422)->assertJsonValidationErrors('password');
    }
}
