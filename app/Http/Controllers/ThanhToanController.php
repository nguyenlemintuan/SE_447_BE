<?php

namespace App\Http\Controllers;

use App\Services\SePayService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ThanhToanController extends Controller
{
    /**
     * Quét lịch sử chuyển tiền SePay, kiểm tra mã giao dịch khớp & số tiền >= tiền giao dịch
     */
    public function pay(Request $request, SePayService $sePayService)
    {
        $code = $request->input('code')
            ?? $request->input('ma_giao_dich')
            ?? $request->input('ma_don_hang');

        if (!$code) {
            return response()->json([
                'status'  => false,
                'paid'    => false,
                'message' => 'Thiếu thông tin mã đơn hàng / mã giao dịch',
            ], 400);
        }

        $result = $sePayService->verifyAndMarkPaid((string) $code, $request->boolean('force'));

        if (empty($result['found_order'])) {
            return response()->json($result, 404);
        }

        return response()->json($result);
    }

    /**
     * Lấy thông tin VietQR và tổng tiền cần thanh toán cho mã đơn hàng / mã giao dịch
     */
    public function getQrInfo(Request $request, SePayService $sePayService)
    {
        $code = $request->input('code')
            ?? $request->input('ma_giao_dich')
            ?? $request->input('ma_don_hang');

        if (!$code) {
            return response()->json([
                'status'  => false,
                'message' => 'Thiếu mã đơn hàng / mã giao dịch',
            ], 400);
        }

        $orders = $sePayService->findOrderGroup((string) $code);
        if ($orders->isEmpty()) {
            return response()->json([
                'status'  => false,
                'message' => 'Đơn hàng không tồn tại',
            ], 404);
        }

        $firstOrder     = $orders->first();
        $groupCode      = strtoupper(trim(ltrim((string) ($firstOrder->ma_giao_dich ?: $firstOrder->ma_don_hang), '#')));
        $requiredAmount = max(0, (int) round((float) $orders->sum('tong_tien')));
        $allPaid        = $orders->every(fn ($o) => (int) $o->is_thanh_toan === 1);

        return response()->json([
            'status'  => true,
            'paid'    => $allPaid,
            'payment' => $sePayService->buildPaymentInfo($groupCode, $requiredAmount),
        ]);
    }

    /**
     * Đồng bộ và lấy danh sách lịch sử chuyển tiền từ SePay
     */
    public function lichSuChuyenTien(Request $request, SePayService $sePayService)
    {
        $limit = min(max((int) $request->input('limit', 30), 1), 100);
        $sePayService->syncTransactions($limit, $request->boolean('force', true));

        $accountNumber = trim((string) config('sepay.account_number'));
        $query = DB::table('sepay_transactions')->orderByDesc('id')->limit($limit);

        if ($accountNumber !== '') {
            $query->where('accountNumber', $accountNumber);
        }

        return response()->json([
            'status' => true,
            'data'   => $query->get(),
        ]);
    }
}
