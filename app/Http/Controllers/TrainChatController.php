<?php

namespace App\Http\Controllers;

use App\Models\DuLieuChat;
use App\Models\Products;
use App\Models\Voucher;
use App\Services\GeminiService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class TrainChatController extends Controller
{
    public function __construct(private GeminiService $gemini)
    {
    }

    /** Train tất cả dữ liệu (static + sản phẩm + voucher) */
    public function trainAll(Request $request)
    {
        if (!$this->gemini->configured()) {
            return response()->json([
                'error' => 'Chưa cấu hình GEMINI_API_KEY trong file .env.',
            ], 503);
        }

        set_time_limit(300);

        DB::beginTransaction();
        try {
            $p1 = $this->trainStatic($request, false);
            $p2 = $this->trainProducts($request, false);
            $p3 = $this->trainVouchers($request, false);
            DB::commit();

            return response()->json([
                'message' => 'Train dữ liệu chatbot thành công!',
                'counts'  => [
                    'static'   => $p1['inserted'],
                    'products' => $p2['inserted'],
                    'vouchers' => $p3['inserted'],
                ],
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /** Train thông tin chung của shop */
    public function trainStatic(Request $request, bool $wrapResponse = true)
    {
        $items = [
            "LifeTech chuyên bán điện thoại, laptop, tablet, smartwatch và phụ kiện công nghệ chính hãng. Cam kết hàng mới 100%.",
            "Giờ làm việc: 08:00 - 21:30 mỗi ngày. Hotline mua hàng: 1900 232 460. Bảo hành: 1900 232 464. Email: support@lifetech.vn.",
            "Chính sách bảo hành: đổi trả trong 7 ngày nếu lỗi phần cứng, bảo hành tối thiểu 12 tháng tùy sản phẩm.",
            "Hỗ trợ giao hàng toàn quốc, thanh toán COD hoặc chuyển khoản ngân hàng qua mã QR.",
            "LifeTech KHÔNG bán: quần áo, giày dép, túi xách, thực phẩm, hoặc các mặt hàng không liên quan công nghệ.",
        ];

        $inserted = 0;
        foreach ($items as $text) {
            $inserted += $this->upsertEmbedding($text);
        }

        return $wrapResponse
            ? response()->json(['inserted' => $inserted])
            : ['inserted' => $inserted];
    }

    /** Train từ bảng products */
    public function trainProducts(Request $request, bool $wrapResponse = true)
    {
        set_time_limit(300);

        $query = Products::query()->where('status', 'active');
        if ($request->filled('ids')) {
            $ids = array_filter(array_map('intval', explode(',', $request->input('ids'))));
            $query->whereIn('id', $ids);
        }

        $products = $query->get();
        $inserted = 0;

        foreach ($products as $p) {
            $specsText = '';
            if (!empty($p->specs)) {
                $specs = is_array($p->specs) ? $p->specs : @json_decode($p->specs, true);
                if (is_array($specs)) {
                    foreach ($specs as $k => $v) {
                        if (is_scalar($v)) {
                            $specsText .= "{$k}: {$v}; ";
                        }
                    }
                }
            }

            $text =
                "Sản phẩm: {$p->title}. " .
                "Thương hiệu: {$p->brand}. " .
                "Giá: " . number_format((float) $p->price, 0, ',', '.') . " VND. " .
                "Bảo hành: {$p->warranty} tháng. " .
                (!empty($p->description) ? "Mô tả: {$p->description}. " : "") .
                (!empty($specsText) ? "Thông số: {$specsText}" : "");

            $inserted += $this->upsertEmbedding($text);
        }

        return $wrapResponse
            ? response()->json(['inserted' => $inserted, 'total' => $products->count()])
            : ['inserted' => $inserted, 'total' => $products->count()];
    }

    /** Train từ bảng vouchers */
    public function trainVouchers(Request $request, bool $wrapResponse = true)
    {
        if (!Schema::hasTable('vouchers')) {
            return $wrapResponse
                ? response()->json(['inserted' => 0, 'note' => 'Bảng vouchers chưa tồn tại'])
                : ['inserted' => 0];
        }

        $vouchers = Voucher::query()->get();
        $inserted = 0;

        foreach ($vouchers as $v) {
            $valueText = $v->loai_giam == 1
                ? "{$v->so_giam_gia}% (giảm tối đa " . number_format((float) $v->so_tien_toi_da, 0, ',', '.') . " VND)"
                : number_format((float) $v->so_giam_gia, 0, ',', '.') . " VND";
            $minOrder = number_format((float) $v->don_hang_toi_thieu, 0, ',', '.');
            $status = $v->tinh_trang == 1 ? 'Hoạt động' : 'Vô hiệu hóa';

            $text =
                "Voucher: {$v->ma_code}. " .
                "Mô tả: {$v->ten_voucher}. " .
                "Giá trị: {$valueText}. " .
                "Điều kiện: Đơn hàng tối thiểu {$minOrder} VND. " .
                "Hiệu lực: từ {$v->thoi_gian_bat_dau} đến {$v->thoi_gian_ket_thuc}. " .
                "Trạng thái: {$status}.";

            $inserted += $this->upsertEmbedding($text);
        }

        return $wrapResponse
            ? response()->json(['inserted' => $inserted, 'total' => $vouchers->count()])
            : ['inserted' => $inserted, 'total' => $vouchers->count()];
    }

    /** Tạo mới hoặc cập nhật embedding nếu đang bị rỗng */
    private function upsertEmbedding(string $content): int
    {
        $hash = sha1(trim($content));
        $existing = DuLieuChat::where('hash', $hash)->first();

        if ($existing) {
            $decoded = json_decode((string) $existing->embedding, true);
            if (is_array($decoded) && count($decoded) > 0) {
                return 0;
            }
        }

        $embedding = $this->gemini->embed($content);
        if (!$embedding) {
            return 0;
        }

        if ($existing) {
            $existing->update([
                'content' => $content,
                'embedding' => json_encode($embedding),
            ]);
        } else {
            DuLieuChat::create([
                'content'   => $content,
                'embedding' => json_encode($embedding),
                'hash'      => $hash,
            ]);
        }

        usleep(100000); // 0.1s để tránh rate limit
        return 1;
    }
}
