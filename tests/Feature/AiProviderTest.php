<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Chatbot qua gateway chuẩn Anthropic (AI_PROVIDER=anthropic): dùng HTTP giả, không gọi mạng thật.
 */
class AiProviderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.ai.provider'        => 'anthropic',
            'services.ai.base_url'        => 'https://gateway.test/v1',
            'services.ai.key'             => 'khoa-test',
            'services.ai.chat_model'      => 'model-test',
            'services.ai.embedding_model' => '',
        ]);
    }

    public function test_chatbot_goi_endpoint_messages_dung_dinh_dang(): void
    {
        $sp = $this->taoSanPham(['title' => 'Xiaomi 14']);
        Http::fake([
            'gateway.test/v1/messages' => Http::response([
                'content' => [
                    ['type' => 'thinking', 'thinking' => 'suy nghĩ nội bộ'],
                    ['type' => 'text', 'text' => json_encode(['reply' => 'Gợi ý Xiaomi 14', 'product_ids' => [$sp->id]])],
                ],
            ]),
        ]);

        $this->api('POST', '/api/customer/chat', [
            'message' => 'điện thoại chụp ảnh',
            'history' => [
                ['role' => 'model', 'text' => 'Tin chào đầu tiên của bot'],  // tin đầu là bot: phải bị bỏ
                ['role' => 'user', 'text' => 'Chào shop'],
            ],
        ])->assertOk()
            ->assertJsonPath('reply', 'Gợi ý Xiaomi 14')
            ->assertJsonPath('products.0.title', 'Xiaomi 14');

        Http::assertSent(function (Request $req) {
            $body = $req->data();
            $vaiTro = array_column($body['messages'], 'role');

            return $req->url() === 'https://gateway.test/v1/messages'
                && $req->hasHeader('x-api-key', 'khoa-test')
                && $req->hasHeader('anthropic-version')
                && $body['model'] === 'model-test'
                && is_string($body['system']) && $body['system'] !== ''
                && $vaiTro[0] === 'user'
                // hai tin user liền nhau ("Chào shop" + câu hỏi) được gộp lại; cuối là "{" điền sẵn để ép JSON
                && $vaiTro === ['user', 'assistant']
                && end($body['messages'])['content'] === '{';
        });
    }

    public function test_model_viet_tiep_sau_dau_ngoac_da_dien_san_van_doc_duoc_json(): void
    {
        $sp = $this->taoSanPham(['title' => 'Dell Inspiron 15 3520']);
        Http::fake(['gateway.test/v1/messages' => Http::response([
            // không lặp lại "{" đã điền sẵn
            'content' => [['type' => 'text', 'text' => '"reply":"Laptop học tập: Dell","product_ids":[' . $sp->id . ']}']],
        ])]);

        $this->api('POST', '/api/customer/chat', ['message' => 'laptop học tập'])
            ->assertOk()
            ->assertJsonPath('reply', 'Laptop học tập: Dell')
            ->assertJsonPath('products.0.id', $sp->id);
    }

    public function test_model_tra_van_ban_thuong_van_hien_san_pham_va_khong_goi_ai_lan_hai(): void
    {
        $dell = $this->taoSanPham(['title' => 'Dell Inspiron 15 3520']);
        $tai = $this->taoSanPham(['title' => 'Tai nghe Sony WH-1000XM5']);
        $this->taoSanPham(['title' => 'Sony WF-1000XM5']);
        Http::fake(['gateway.test/v1/messages' => Http::response([
            'content' => [['type' => 'text', 'text' => "Gợi ý:\n- **Dell Inspiron 15 3520 — 14.490.000₫**\n- **Sony WH-1000XM5** chống ồn tốt"]],
        ])]);

        $this->api('POST', '/api/customer/chat', ['message' => 'laptop và tai nghe'])
            ->assertOk()
            ->assertJsonPath('reply', "Gợi ý:\n- **Dell Inspiron 15 3520 — 14.490.000₫**\n- **Sony WH-1000XM5** chống ồn tốt")
            ->assertJsonPath('products.0.id', $dell->id)
            ->assertJsonPath('products.1.id', $tai->id)
            ->assertJsonCount(2, 'products');

        Http::assertSentCount(1);
    }

    public function test_lich_su_co_cau_tra_loi_dai_khong_bi_tu_choi(): void
    {
        Http::fake(['gateway.test/v1/messages' => Http::response([
            'content' => [['type' => 'text', 'text' => '{"reply":"Được bạn","product_ids":[]}']],
        ])]);

        $this->api('POST', '/api/customer/chat', [
            'message' => 'còn mẫu nào rẻ hơn?',
            'history' => [
                ['role' => 'user', 'text' => 'laptop gaming'],
                ['role' => 'model', 'text' => str_repeat('Asus TUF Gaming A15 — 20.990.000₫, RTX 4050. ', 80)],
            ],
        ])->assertOk()->assertJsonPath('reply', 'Được bạn');

        // tin cũ quá dài được cắt bớt trước khi gửi cho AI
        Http::assertSent(fn (Request $req) => mb_strlen($req->data()['messages'][1]['content']) <= 1501);
    }

    public function test_do_ten_san_pham_uu_tien_ten_dai_nhat(): void
    {
        $a = $this->taoSanPham(['title' => 'iPhone 15']);
        $b = $this->taoSanPham(['title' => 'iPhone 15 Pro Max']);
        $c = $this->taoSanPham(['title' => 'OPPO Reno11 Pro 5G']);
        $d = $this->taoSanPham(['title' => 'Xiaomi Poco X6 Pro 5G']);
        $catalog = \App\Models\Products::orderBy('id')->get();
        $ctl = new \App\Http\Controllers\ChatBotController;

        // "iPhone 15 Pro Max" không được nhận thêm thành "iPhone 15"; "Pro 5G" không nhận nhầm OPPO
        $this->assertSame([$b->id, $d->id], $ctl->productIdsInText($catalog, 'Chọn iPhone 15 Pro Max hoặc Poco X6 Pro 5G'));
        $this->assertSame([$a->id, $c->id], $ctl->productIdsInText($catalog, 'iphone 15 và Reno11 Pro 5G'));
        $this->assertSame([], $ctl->productIdsInText($catalog, 'Mã SALE10 giảm 10%'));
    }

    public function test_chat_gioi_han_so_lan_goi_moi_phut(): void
    {
        Http::fake(['gateway.test/v1/messages' => Http::response([
            'content' => [['type' => 'text', 'text' => '{"reply":"ok","product_ids":[]}']],
        ])]);

        for ($i = 0; $i < 20; $i++) {
            $this->api('POST', '/api/customer/chat', ['message' => 'hi'])->assertOk();
        }
        $this->api('POST', '/api/customer/chat', ['message' => 'hi'])->assertStatus(429);
    }

    public function test_gateway_loi_thi_chatbot_tra_503(): void
    {
        Http::fake(['gateway.test/*' => Http::response(['error' => 'blocked'], 403)]);

        $this->api('POST', '/api/customer/chat', ['message' => 'xin chào'])->assertStatus(503)->assertJsonStructure(['error']);
    }
}
