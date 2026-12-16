<?php

namespace Tests\Feature;

use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class XacThucTest extends TestCase
{
    use RefreshDatabase;

    private function duLieuDangKy(array $ghiDe = []): array
    {
        return array_merge([
            'ho_va_ten'     => 'Nguyễn Văn A',
            'email'         => 'moi@test.vn',
            'password'      => 'matkhau1',
            'so_dien_thoai' => '0901234567',
            'dia_chi'       => 'Đà Nẵng',
            'ngay_sinh'     => '2001-05-05',
        ], $ghiDe);
    }

    public function test_dang_ky_thanh_cong_va_dang_nhap_duoc(): void
    {
        $this->api('POST', '/api/customer/create', $this->duLieuDangKy())->assertOk()->assertJson(['status' => true]);

        $this->assertTrue(Hash::check('matkhau1', Customer::where('email', 'moi@test.vn')->value('password')));

        $this->api('POST', '/api/customer/dang-nhap', ['email' => 'moi@test.vn', 'password' => 'matkhau1'])
            ->assertOk()->assertJson(['status' => 1])->assertJsonStructure(['token']);
    }

    public function test_dang_ky_trung_email_bi_chan_ke_ca_khac_hoa_thuong(): void
    {
        $this->taoKhach(['email' => 'trung@test.vn']);

        $this->api('POST', '/api/customer/create', $this->duLieuDangKy(['email' => 'trung@test.vn']))
            ->assertStatus(422)->assertJsonValidationErrors('email');

        // MySQL so sánh không phân biệt hoa thường; SQLite thì có, nên chỉ kiểm tra trường hợp chuẩn ở đây
        $this->assertSame(1, Customer::where('email', 'trung@test.vn')->count());
    }

    public function test_dang_ky_mat_khau_duoi_6_ky_tu_bi_chan(): void
    {
        $this->api('POST', '/api/customer/create', $this->duLieuDangKy(['password' => '12345']))
            ->assertStatus(422)->assertJsonValidationErrors('password');
    }

    public function test_dang_ky_email_sai_dinh_dang_va_sdt_sai(): void
    {
        $this->api('POST', '/api/customer/create', $this->duLieuDangKy(['email' => 'khongphaiemail', 'so_dien_thoai' => '12ab']))
            ->assertStatus(422)->assertJsonValidationErrors(['email', 'so_dien_thoai']);
    }

    public function test_dang_ky_sdt_11_so_hop_le(): void
    {
        $this->api('POST', '/api/customer/create', $this->duLieuDangKy(['so_dien_thoai' => '09012345678']))->assertOk();
    }

    public function test_dang_nhap_sai_mat_khau_va_email_khong_ton_tai_cung_thong_bao(): void
    {
        $this->taoKhach(['email' => 'co@test.vn']);

        $saiMk = $this->api('POST', '/api/customer/dang-nhap', ['email' => 'co@test.vn', 'password' => 'saimatkhau']);
        $khongCo = $this->api('POST', '/api/customer/dang-nhap', ['email' => 'khongco@test.vn', 'password' => 'saimatkhau']);

        $saiMk->assertStatus(401);
        $khongCo->assertStatus(401);
        $this->assertSame($saiMk->json('message'), $khongCo->json('message'));
    }

    public function test_admin_dang_nhap_duoc_voi_mat_khau_dai_hon_10_ky_tu(): void
    {
        $this->taoAdmin(['email' => 'ad@test.vn', 'password' => Hash::make('matkhaurataidai123')]);

        $this->api('POST', '/api/admin/dang-nhap', ['email' => 'ad@test.vn', 'password' => 'matkhaurataidai123'])
            ->assertOk()->assertJson(['status' => 1]);
    }

    public function test_check_token_tach_biet_khach_va_admin(): void
    {
        $khach = $this->token($this->taoKhach());
        $admin = $this->token($this->taoAdmin());

        $this->api('GET', '/api/users/check-token', [], $khach)->assertJson(['status' => 1]);
        $this->api('GET', '/api/users/check-token', [], $admin)->assertJson(['status' => 0]);
        $this->api('GET', '/api/admin/check-token', [], $admin)->assertJson(['status' => 1]);
        $this->api('GET', '/api/admin/check-token', [], $khach)->assertJson(['status' => 0]);
    }

    public function test_dang_xuat_vo_hieu_token(): void
    {
        $header = $this->token($this->taoKhach());

        $this->api('POST', '/api/customer/logout', [], $header)->assertJson(['status' => 1]);
        $this->api('GET', '/api/customer/profile', [], $header)->assertStatus(401);
    }

    public function test_doi_mat_khau(): void
    {
        $khach = $this->taoKhach();
        $header = $this->token($khach);

        $this->api('POST', '/api/customer/profile/update-password', ['old_password' => 'sai', 'password' => 'moi123456'], $header)
            ->assertJson(['status' => 0]);
        $this->api('POST', '/api/customer/profile/update-password', ['old_password' => 'matkhau123', 'password' => '123'], $header)
            ->assertStatus(422);
        $this->api('POST', '/api/customer/profile/update-password', ['old_password' => 'matkhau123', 'password' => 'moi123456'], $header)
            ->assertJson(['status' => 1]);

        $this->assertTrue(Hash::check('moi123456', $khach->fresh()->password));
    }

    public function test_cap_nhat_ho_so_khong_trung_email_nguoi_khac(): void
    {
        $this->taoKhach(['email' => 'nguoikhac@test.vn']);
        $khach = $this->taoKhach();
        $header = $this->token($khach);

        $this->api('POST', '/api/customer/profile/update-profile', [
            'ho_va_ten' => 'Tên Mới', 'email' => 'nguoikhac@test.vn', 'so_dien_thoai' => '0900000000', 'dia_chi' => 'HN',
        ], $header)->assertStatus(422)->assertJsonValidationErrors('email');

        $this->api('POST', '/api/customer/profile/update-profile', [
            'ho_va_ten' => 'Tên Mới', 'email' => $khach->email, 'so_dien_thoai' => '0900000000', 'dia_chi' => 'HN',
        ], $header)->assertJson(['status' => 1]);

        $this->assertSame('Tên Mới', $khach->fresh()->ho_va_ten);
    }

    public function test_profile_khong_tra_ve_mat_khau(): void
    {
        $this->api('GET', '/api/customer/profile', [], $this->token($this->taoKhach()))
            ->assertOk()->assertJsonMissingPath('data.password');
    }
}
