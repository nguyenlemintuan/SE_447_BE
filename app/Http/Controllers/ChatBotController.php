<?php

namespace App\Http\Controllers;

use App\Models\DuLieuChat;
use App\Models\Products;
use App\Models\Voucher;
use App\Services\GeminiService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ChatBotController extends Controller
{
    public function chat(Request $request)
    {
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:1000'],
            'history' => ['nullable', 'array', 'max:20'],
            'history.*.role' => ['required_with:history', 'string'],
            // Không giới hạn chặt độ dài từng tin: câu trả lời tư vấn của AI có thể dài, buildContents tự cắt bớt
            'history.*.text' => ['required_with:history', 'string', 'max:20000'],
        ]);

        $message = trim($validated['message']);
        if ($message === '') {
            return response()->json(['error' => 'Vui lòng nhập nội dung tin nhắn.'], 400);
        }

        $gemini = app(GeminiService::class);

        if (!$gemini->configured()) {
            return response()->json([
                'error' => 'Chatbot chưa được cấu hình. Vui lòng thêm AI_API_KEY (hoặc GEMINI_API_KEY) vào .env.',
            ], 503);
        }

        try {
            set_time_limit(120);

            // 1. Semantic retrieval from trained knowledge base (du_lieu_chats)
            $ragContext = '';
            $bestMatch = null;
            $bestScore = null;

            $userEmbedding = $gemini->embed($message);
            if (is_array($userEmbedding) && count($userEmbedding) > 0) {
                [$topMatches, $bestMatch, $bestScore] = $this->rankKnowledge($userEmbedding);
                if (!empty($topMatches)) {
                    $ragContext = implode("\n", array_column($topMatches, 'content'));
                }
            }

            // 2. Live catalog & voucher context from DB so prices/stock/vouchers are always accurate
            $catalog = Products::query()
                ->where('status', 'active')
                ->orderBy('id')
                ->get(['id', 'title', 'brand', 'price', 'quantity', 'warranty', 'images', 'specs', 'description']);

            $catalogText = $this->formatCatalog($catalog);
            $vouchersText = $this->formatVouchers();

            // 3. Build system instruction + multi-turn history
            $systemInstruction = $this->buildSystemInstruction($ragContext, $catalogText, $vouchersText);
            $contents = $this->buildContents($validated['history'] ?? [], $message);

            // 4. Ask Gemini for structured JSON (reply + suggested product_ids)
            $result = $gemini->chatJsonWithText($systemInstruction, $contents, 0.35);
            $ai = $result['json'];

            $reply = is_array($ai) && !empty($ai['reply']) && is_string($ai['reply'])
                ? trim($ai['reply'])
                : null;

            $productIds = is_array($ai['product_ids'] ?? null)
                ? $ai['product_ids']
                : [];

            // Model trả văn bản thường thay vì JSON: dùng luôn câu trả lời đó, khỏi gọi AI lần hai
            if (!$reply && is_string($result['text']) && !str_starts_with(ltrim($result['text']), '{')) {
                $reply = trim($result['text']);
            }

            // Không có product_ids (model quên hoặc trả văn bản thường): tự dò tên sản phẩm được nhắc trong câu trả lời
            if ($reply && empty($productIds)) {
                $productIds = $this->productIdsInText($catalog, $reply);
            }

            // Fallback to plain text if structured JSON failed
            if (!$reply) {
                $reply = $gemini->chatText(
                    $this->buildPlainTextSystemInstruction($ragContext, $catalogText, $vouchersText),
                    $contents,
                    0.4
                );
                if ($reply) {
                    $productIds = $this->productIdsInText($catalog, $reply);
                }
            }

            if (!$reply) {
                return response()->json([
                    'error' => 'Trợ lý AI đang bận, bạn vui lòng thử lại sau ít phút nhé.',
                ], 503);
            }

            $suggestedProducts = $this->resolveProducts($catalog, $productIds);

            return response()->json([
                'reply' => $reply,
                'products' => $suggestedProducts,
                'match' => $bestMatch,
                'score' => $bestScore !== null ? round($bestScore, 3) : null,
            ]);
        } catch (\Throwable $e) {
            Log::error('Chatbot API failed: ' . preg_replace('/key=[^&\s]+/', 'key=***', $e->getMessage()));

            return response()->json([
                'error' => 'Không thể kết nối tới trợ lý AI lúc này. Bạn vui lòng thử lại sau.',
            ], 500);
        }
    }

    private function rankKnowledge(array $userEmbedding): array
    {
        $ranked = [];
        $dim = count($userEmbedding);
        $normA = 0.0;
        foreach ($userEmbedding as $v) {
            $normA += $v * $v;
        }
        $normA = sqrt($normA);

        if ($normA <= 0.0) {
            return [[], null, null];
        }

        foreach (DuLieuChat::all() as $item) {
            $dataEmbedding = json_decode((string) $item->embedding, true);
            if (!is_array($dataEmbedding) || count($dataEmbedding) !== $dim) {
                continue;
            }

            $dot = 0.0;
            $normB = 0.0;

            foreach ($userEmbedding as $i => $v) {
                $b = (float) ($dataEmbedding[$i] ?? 0);
                $dot += $v * $b;
                $normB += $b * $b;
            }

            $normB = sqrt($normB);
            if ($normB <= 0.0) {
                continue;
            }

            $ranked[] = [
                'content' => $item->content,
                'score' => $dot / ($normA * $normB),
            ];
        }

        usort($ranked, fn ($a, $b) => $b['score'] <=> $a['score']);
        $topMatches = array_slice($ranked, 0, 6);
        $bestMatch = $topMatches[0]['content'] ?? null;
        $bestScore = isset($topMatches[0]['score']) ? (float) $topMatches[0]['score'] : null;

        return [$topMatches, $bestMatch, $bestScore];
    }

    private function formatCatalog(Collection $catalog): string
    {
        return $catalog->map(function (Products $p) {
            $specs = is_array($p->specs) ? $p->specs : json_decode((string) $p->specs, true);
            $specParts = [];
            if (is_array($specs)) {
                foreach ($specs as $k => $v) {
                    if (is_scalar($v)) {
                        $specParts[] = "{$k}: {$v}";
                    }
                }
            }

            $stock = (int) $p->quantity > 0 ? "còn {$p->quantity}" : 'hết hàng';
            $price = number_format((float) $p->price, 0, ',', '.');
            $specStr = !empty($specParts) ? ' | Thông số: ' . implode(', ', $specParts) : '';
            $desc = trim((string) $p->description);
            $descStr = $desc !== '' ? ' | Mô tả: ' . mb_substr($desc, 0, 120) : '';

            return "[ID:{$p->id}] {$p->title} ({$p->brand}) - {$price}₫ - BH {$p->warranty} tháng - {$stock}{$specStr}{$descStr}";
        })->implode("\n");
    }

    private function formatVouchers(): string
    {
        // Chỉ voucher đang bật và còn hạn, cùng điều kiện với lúc khách checkout
        $vouchers = Voucher::dangHieuLuc()->get();

        if ($vouchers->isEmpty()) {
            return 'Hiện chưa có mã giảm giá nào đang hoạt động.';
        }

        return $vouchers->map(function (Voucher $v) {
            $value = $v->loai_giam == 1
                ? "{$v->so_giam_gia}% (tối đa " . number_format((float) $v->so_tien_toi_da, 0, ',', '.') . '₫)'
                : number_format((float) $v->so_giam_gia, 0, ',', '.') . '₫';
            $minOrder = number_format((float) $v->don_hang_toi_thieu, 0, ',', '.');

            return "- Mã {$v->ma_code} ({$v->ten_voucher}): Giảm {$value}, đơn tối thiểu {$minOrder}₫, hiệu lực {$v->thoi_gian_bat_dau} đến {$v->thoi_gian_ket_thuc}.";
        })->implode("\n");
    }

    private function buildSystemInstruction(string $ragContext, string $catalogText, string $vouchersText): string
    {
        $base = $this->buildPlainTextSystemInstruction($ragContext, $catalogText, $vouchersText);

        return $base . "\n\n"
            . "ĐỊNH DẠNG ĐẦU RA BẮT BUỘC (JSON hợp lệ, không kèm text ngoài JSON):\n"
            . '{"reply":"Câu trả lời tiếng Việt thân thiện, tự nhiên, rõ ràng (có thể dùng **in đậm** và gạch đầu dòng - cho dễ đọc)","product_ids":[1,2]}' . "\n"
            . "- `product_ids`: Mảng tối đa 4 ID sản phẩm (số nguyên) có trong danh sách sản phẩm ở trên mà bạn đang gợi ý hoặc đề cập trực tiếp. Nếu câu hỏi chỉ hỏi chung chung, về voucher, bảo hành, hoặc ngoài lĩnh vực công nghệ thì trả mảng rỗng [].\n"
            . "- Tuyệt đối KHÔNG bịa product_id không có trong danh sách.";
    }

    private function buildPlainTextSystemInstruction(string $ragContext, string $catalogText, string $vouchersText): string
    {
        $ragBlock = $ragContext !== ''
            ? "THÔNG TIN NỘI BỘ LIÊN QUAN NHẤT (RAG):\n{$ragContext}\n\n"
            : '';

        return "Bạn là nhân viên tư vấn AI thông minh, thân thiện của cửa hàng công nghệ **LifeTech**.\n\n"
            . "THÔNG TIN CỬA HÀNG LIFETECH:\n"
            . "- Lĩnh vực kinh doanh: Chỉ bán điện thoại, laptop, máy tính bảng (tablet), smartwatch và phụ kiện công nghệ chính hãng.\n"
            . "- Giờ làm việc: 08:00 - 21:30 mỗi ngày.\n"
            . "- Hotline mua hàng: 1900 232 460 | Bảo hành: 1900 232 464 | Khiếu nại: 1800 1062 | Email: support@lifetech.vn.\n"
            . "- Chính sách: Đổi trả trong 7 ngày nếu lỗi phần cứng, bảo hành tối thiểu 12 tháng tùy sản phẩm, giao hàng toàn quốc, thanh toán COD hoặc chuyển khoản QR.\n\n"
            . $ragBlock
            . "DANH SÁCH VOUCHER ĐANG HOẠT ĐỘNG:\n{$vouchersText}\n\n"
            . "DANH SÁCH SẢN PHẨM HIỆN CÓ TẠI LIFETECH:\n{$catalogText}\n\n"
            . "NGUYÊN TẮC TRẢ LỜI:\n"
            . "1. Trả lời bằng tiếng Việt tự nhiên, ngắn gọn, thân thiện như nhân viên tư vấn thực thụ.\n"
            . "2. Dựa hoàn toàn vào dữ liệu thực tế ở trên. Không bịa giá, thông số hay sản phẩm không có trong kho. Ghi giá theo định dạng Việt Nam (ví dụ: 28.990.000₫).\n"
            . "3. Hiểu tiếng Việt tự nhiên, từ đồng nghĩa và lỗi chính tả (ví dụ: 'boucher'/'vourcher'/'mã giảm giá' -> voucher; 'đt'/'dth' -> điện thoại; 'lap' -> laptop).\n"
            . "4. Khi hỏi về voucher, nêu rõ mã code, mức giảm, đơn tối thiểu và thời gian hiệu lực.\n"
            . "5. Khi hỏi về sản phẩm, nêu tên, giá, điểm nổi bật chính, bảo hành và tình trạng còn hàng.\n"
            . "6. **Tư vấn chọn mua theo tầm tiền & nhu cầu sử dụng**: Khi khách nói muốn mua điện thoại, laptop, tablet, smartwatch hoặc phụ kiện với một mức ngân sách cụ thể (ví dụ: tầm 10 triệu, dưới 15tr, khoảng 25 triệu...) và/hoặc mục đích sử dụng (chụp ảnh đẹp, quay video, chơi game nặng, pin trâu, học tập, văn phòng, đồ họa, gọn nhẹ...):\n"
            . "   - Đối chiếu thông số & mô tả thực tế của các sản phẩm đang còn hàng trong shop để chọn ra **2-3 sản phẩm phù hợp nhất** trong tầm giá (nếu có mã voucher phù hợp giúp giá sau giảm vừa ngân sách khách thì chủ động nhắc thêm).\n"
            . "   - Với mỗi mẫu đề xuất, nêu rõ: tên sản phẩm, giá bán, và **lý do cụ thể vì sao phù hợp với nhu cầu** (ví dụ: camera Leica/chống rung cho chụp ảnh; chip mạnh, RAM lớn, màn 120Hz/144Hz, pin khỏe cho chơi game; gọn nhẹ, pin bền cho học tập/văn phòng).\n"
            . "   - Cuối cùng **chốt 1 gợi ý đáng mua nhất** kèm lý do ngắn gọn để khách dễ ra quyết định. Nếu không có mẫu nào đúng hẳn tầm tiền, hãy gợi ý mẫu gần ngân sách nhất và giải thích rõ.\n"
            . "   - Bắt buộc đưa đúng ID các sản phẩm vừa tư vấn vào `product_ids` để khách bấm xem ngay.\n"
            . "7. Nếu khách hỏi mặt hàng ngoài công nghệ (quần áo, giày dép, thực phẩm, v.v.), lịch sự trả lời: \"Xin lỗi, LifeTech hiện chỉ chuyên bán các sản phẩm công nghệ (điện thoại, laptop, tablet, smartwatch và phụ kiện). Chúng tôi không kinh doanh mặt hàng bạn đang tìm.\"\n"
            . "8. Ghi nhớ ngữ cảnh các tin nhắn trước trong cuộc hội thoại để trả lời mạch lạc câu hỏi nối tiếp.";
    }

    private function buildContents(array $history, string $currentMessage): array
    {
        $contents = [];

        foreach (array_slice($history, -10) as $item) {
            $text = trim((string) ($item['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            // Giữ prompt gọn: tin cũ quá dài chỉ cần phần đầu để AI nắm ngữ cảnh
            if (mb_strlen($text) > 1500) {
                $text = mb_substr($text, 0, 1500) . '…';
            }

            $rawRole = strtolower((string) ($item['role'] ?? 'user'));
            $role = in_array($rawRole, ['model', 'assistant', 'ai', 'bot'], true) ? 'model' : 'user';

            $contents[] = [
                'role' => $role,
                'parts' => [['text' => $text]],
            ];
        }

        $contents[] = [
            'role' => 'user',
            'parts' => [['text' => $currentMessage]],
        ];

        return $contents;
    }

    /**
     * Tìm các sản phẩm trong danh mục được nhắc tên trong câu trả lời (theo thứ tự xuất hiện, tối đa 4).
     * Chấp nhận tên rút gọn bỏ bớt chữ đầu ("Sony WH-1000XM5" cho "Tai nghe Sony WH-1000XM5");
     * tên dài hơn được ưu tiên để "iPhone 15 Pro Max" không bị nhận nhầm thành "iPhone 15".
     */
    public function productIdsInText(Collection $catalog, string $text): array
    {
        $norm = fn (string $s) => ' ' . trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::ascii(mb_strtolower($s)))) . ' ';
        $haystack = $norm($text);
        $generic = ['pro', 'plus', 'max', 'ultra', 'mini', 'lite', '5g', '4g', 'gb', 'tb', 'inch', 'gen'];

        $found = [];
        foreach ($catalog as $p) {
            $tokens = array_values(array_filter(explode(' ', trim($norm((string) $p->title)))));
            for ($i = 0; $i <= count($tokens) - 2; $i++) {
                $variant = array_slice($tokens, $i);
                if ($i > 0 && in_array($variant[0], $generic, true)) {
                    break;
                }
                $needle = ' ' . implode(' ', $variant) . ' ';
                $offset = 0;
                while (($pos = strpos($haystack, $needle, $offset)) !== false) {
                    $found[] = ['id' => $p->id, 'pos' => $pos, 'len' => strlen($needle)];
                    $offset = $pos + 1;
                }
            }
        }

        // Tên dài nhận trước; tên ngắn nằm lọt trong vùng của tên dài đã nhận thì bỏ
        usort($found, fn ($a, $b) => $b['len'] <=> $a['len']);
        $taken = [];
        foreach ($found as $m) {
            foreach ($taken as $t) {
                if ($m['pos'] < $t['pos'] + $t['len'] && $t['pos'] < $m['pos'] + $m['len']) {
                    continue 2;
                }
            }
            $taken[] = $m;
        }
        usort($taken, fn ($a, $b) => $a['pos'] <=> $b['pos']);

        return array_slice(array_values(array_unique(array_column($taken, 'id'))), 0, 4);
    }

    private function resolveProducts(Collection $catalog, array $productIds): array
    {
        if (empty($productIds)) {
            return [];
        }

        $byId = $catalog->keyBy('id');

        return collect($productIds)
            ->map(fn ($id) => $byId->get((int) $id))
            ->filter()
            ->unique('id')
            ->take(4)
            ->map(fn (Products $p) => [
                'id' => $p->id,
                'title' => $p->title,
                'brand' => $p->brand,
                'price' => (float) $p->price,
                'image' => $this->firstImage($p->images),
                'warranty' => (int) $p->warranty,
                'quantity' => (int) $p->quantity,
            ])
            ->values()
            ->all();
    }

    private function firstImage(?string $images): string
    {
        if (!$images) {
            return '';
        }

        $decoded = json_decode($images, true);
        if (is_array($decoded) && !empty($decoded[0]) && is_string($decoded[0])) {
            return $decoded[0];
        }

        return trim($images);
    }
}
