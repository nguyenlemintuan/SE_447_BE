<?php

namespace Tests;

use App\Models\AdminAccount;
use App\Models\Customer;
use App\Models\Products;
use App\Models\Voucher;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

abstract class TestCase extends BaseTestCase
{
    /** Tạo tài khoản quản trị */
    protected function taoAdmin(array $ghiDe = []): AdminAccount
    {
        return AdminAccount::create(array_merge([
            'ho_va_ten'     => 'Quản Trị Viên',
            'email'         => 'admin' . Str::random(6) . '@test.vn',
            'password'      => Hash::make('matkhau123'),
            'so_dien_thoai' => '0911111111',
            'dia_chi'       => 'Đà Nẵng',
            'ngay_sinh'     => '1990-01-01',
        ], $ghiDe));
    }

    /** Tạo tài khoản khách hàng */
    protected function taoKhach(array $ghiDe = []): Customer
    {
        return Customer::create(array_merge([
            'ho_va_ten'     => 'Khách Hàng ' . Str::random(4),
            'email'         => 'kh' . Str::random(6) . '@test.vn',
            'password'      => Hash::make('matkhau123'),
            'so_dien_thoai' => '0922222222',
            'dia_chi'       => 'Huế',
            'ngay_sinh'     => '2000-01-01',
        ], $ghiDe));
    }

    protected function taoSanPham(array $ghiDe = []): Products
    {
        $ten = $ghiDe['title'] ?? 'Điện thoại ' . Str::random(5);

        return Products::create(array_merge([
            'title'    => $ten,
            'slug'     => Str::slug($ten) . '-' . Str::random(4),
            'images'   => 'https://example.com/anh.jpg',
            'price'    => 10000000,
            'quantity' => 10,
            'brand'    => 'Apple',
            'warranty' => 12,
            'status'   => 'active',
        ], $ghiDe));
    }

    protected function taoVoucher(array $ghiDe = []): Voucher
    {
        return Voucher::create(array_merge([
            'ma_code'            => 'VC' . strtoupper(Str::random(5)),
            'ten_voucher'        => 'Giảm giá thử',
            'thoi_gian_bat_dau'  => now()->subDay()->toDateString(),
            'thoi_gian_ket_thuc' => now()->addDays(10)->toDateString(),
            'loai_giam'          => 1,
            'id_san_pham'        => 1,
            'so_giam_gia'        => 10,
            'so_tien_toi_da'     => 500000,
            'don_hang_toi_thieu' => 0,
            'tinh_trang'         => 1,
        ], $ghiDe));
    }

    /** Header Bearer token thật (Sanctum) cho một tài khoản */
    protected function token($user): array
    {
        return ['Authorization' => 'Bearer ' . $user->createToken('test')->plainTextToken];
    }

    /**
     * Gọi API như một client thật: xoá guard đã cache giữa các request trong cùng một test,
     * để mỗi request tự xác thực lại theo header của nó.
     */
    protected function api(string $method, string $uri, array $data = [], array $headers = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->json($method, $uri, $data, $headers);
    }
}
