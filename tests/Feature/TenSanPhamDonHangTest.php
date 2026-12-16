<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Danh sách / chi tiết đơn hàng trả kèm tên sản phẩm và đúng số lượng (lỗi tìm thấy khi chạy thật trên trình duyệt) */
class TenSanPhamDonHangTest extends TestCase
{
    use RefreshDatabase;

    public function test_don_hang_tra_ve_ten_san_pham(): void
    {
        $sp = $this->taoSanPham(['title' => 'iPhone 16 Pro', 'quantity' => 10]);
        $khach = $this->token($this->taoKhach());
        $this->api('POST', '/api/customer/gio-hang/add', ['product_id' => $sp->id, 'quantity' => 2], $khach);
        $id = $this->api('POST', '/api/customer/gio-hang/checkout', ['items' => [1]], $khach)->json('data.0.id');
        $admin = $this->token($this->taoAdmin());

        $this->api('GET', '/api/admin/order/data', [], $admin)
            ->assertJsonPath('data.0.ten_san_pham', 'iPhone 16 Pro')
            ->assertJsonPath('data.0.so_luong', 2);
        $this->api('GET', "/api/admin/order/$id", [], $admin)->assertJsonPath('data.ten_san_pham', 'iPhone 16 Pro');
        $this->api('GET', "/api/khach-hang/order/$id", [], $khach)->assertJsonPath('data.ten_san_pham', 'iPhone 16 Pro');
        $this->api('GET', '/api/khach-hang/order/data', [], $khach)->assertJsonPath('data.0.ten_san_pham', 'iPhone 16 Pro');
    }
}
