<?php

namespace Tests\Feature;

use App\Models\Products;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** So sánh AI chỉ cho phép sản phẩm cùng loại (lỗi: danh sách trộn điện thoại, tai nghe, laptop...) */
class SoSanhCungLoaiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.ai.provider' => 'anthropic',
            'services.ai.base_url' => 'https://gateway.test/v1',
            'services.ai.key' => 'khoa-test',
            'services.ai.chat_model' => 'model-test',
        ]);
        Http::fake(['gateway.test/v1/messages' => Http::response([
            'content' => [['type' => 'text', 'text' => '{"summary":"ok","winner_id":null,"best_for":[],"pros":[],"cons":[]}']],
        ])]);
    }

    public function test_phan_loai_theo_ten(): void
    {
        $mong = [
            'iPhone 16 Pro' => 'Điện thoại',
            'Samsung Galaxy S24 Ultra' => 'Điện thoại',
            'Tai nghe Sony WH-1000XM5' => 'Tai nghe',          // trước đây bị xếp vào Điện thoại vì có "Sony"
            'Samsung Galaxy Watch6 Classic 47mm' => 'Đồng hồ', // trước đây bị xếp vào Điện thoại vì có "Samsung"
            'Xiaomi Pad 6' => 'Máy tính bảng',                 // trước đây bị xếp vào Điện thoại vì có "Xiaomi"
            'Samsung Galaxy Tab S9 Ultra' => 'Máy tính bảng',
            'Apple Pencil 2' => 'Phụ kiện khác',
            'Củ sạc nhanh Apple 20W Type-C' => 'Phụ kiện khác',
            'Bàn phím cơ Keychron K2 Pro' => 'Phụ kiện khác',
            'HP Pavilion 15' => 'Laptop',
            'MacBook Air 13 inch M2' => 'Laptop',
            'Test' => null,
        ];
        foreach ($mong as $ten => $nhom) {
            $this->assertSame($nhom, Products::nhomSoSanh($ten), $ten);
        }
    }

    public function test_khong_cho_so_sanh_khac_loai(): void
    {
        $dt = $this->taoSanPham(['title' => 'iPhone 16 Pro']);
        $tn = $this->taoSanPham(['title' => 'Tai nghe Sony WH-1000XM5']);
        $test = $this->taoSanPham(['title' => 'Test']);
        $test2 = $this->taoSanPham(['title' => 'Sản phẩm test']);

        $this->api('POST', '/api/ai/compare', ['product_ids' => [$dt->id, $tn->id]])
            ->assertStatus(422)->assertJsonPath('status', false);
        $this->api('POST', '/api/ai/compare', ['product_ids' => [$test->id, $test2->id]])->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_so_sanh_cung_loai_van_chay(): void
    {
        $a = $this->taoSanPham(['title' => 'iPhone 16 Pro']);
        $b = $this->taoSanPham(['title' => 'Samsung Galaxy S24 Ultra']);

        $this->api('POST', '/api/ai/compare', ['product_ids' => [$a->id, $b->id]])
            ->assertOk()
            ->assertJsonPath('data.0.title', 'iPhone 16 Pro')
            ->assertJsonPath('data.1.title', 'Samsung Galaxy S24 Ultra')
            ->assertJsonPath('ai.summary', 'ok')
            ->assertJsonPath('data.0.sold_quantity', 0);

        // Số đã bán lấy từ order_items thật (trước đây API AI luôn trả 0)
        $tk = $this->token($this->taoKhach());
        $this->api('POST', '/api/customer/gio-hang/add', ['product_id' => $a->id, 'quantity' => 2], $tk)->assertOk();
        $this->api('POST', '/api/customer/gio-hang/checkout', ['items' => [1]], $tk)->assertOk();
        $this->api('POST', '/api/ai/compare', ['product_ids' => [$a->id, $b->id]])
            ->assertJsonPath('data.0.sold_quantity', 2)
            ->assertJsonPath('data.1.sold_quantity', 0);
    }
}
