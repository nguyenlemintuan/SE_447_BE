<?php

namespace App\Http\Controllers;

use App\Services\SePayService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class SePayWebhookController extends Controller
{
    /**
     * Nhận webhook từ SePay (nếu có cấu hình webhook), lưu lịch sử chuyển tiền và đối soát
     */
    public function handle(Request $request, SePayService $sePayService)
    {
        try {
            $data = $request->all();
            Log::info('SePay Webhook data: ', $data);

            $expectedAccount = trim((string) config('sepay.account_number'));
            $incomingAccount = trim((string) ($data['accountNumber'] ?? ''));

            if (($data['transferType'] ?? null) === 'in' &&
                ($expectedAccount === '' || $incomingAccount === '' || $incomingAccount === $expectedAccount)
            ) {
                $sePayService->saveWebhookTransaction($data);

                $candidateCodes = [];
                if (!empty($data['code'])) {
                    $candidateCodes[] = (string) $data['code'];
                }

                $text = implode(' ', array_filter([
                    $data['content'] ?? '',
                    $data['description'] ?? '',
                ]));

                $candidateCodes = array_values(array_unique(array_merge(
                    $candidateCodes,
                    $sePayService->extractOrderCodes($text)
                )));

                foreach ($candidateCodes as $code) {
                    $result = $sePayService->verifyAndMarkPaid($code, false);
                    if (!empty($result['paid'])) {
                        Log::info("Webhook SePay xác nhận thanh toán thành công cho mã {$code}.");
                        break;
                    }
                }
            }

            return response()->json(['status' => 'success']);
        } catch (\Throwable $th) {
            Log::error('Lỗi webhook SePay: ' . $th->getMessage());
            return response()->json(['status' => 'error'], 500);
        }
    }

    /**
     * Quét lịch sử chuyển tiền và kiểm tra trạng thái thanh toán của đơn hàng
     */
    public function checkStatus(Request $request, SePayService $sePayService)
    {
        $code = $request->input('code')
            ?? $request->input('ma_giao_dich')
            ?? $request->input('ma_don_hang');

        if (!$code) {
            return response()->json([
                'status'  => false,
                'paid'    => false,
                'message' => 'Thiếu mã giao dịch / mã đơn hàng',
            ], 400);
        }

        $result = $sePayService->verifyAndMarkPaid((string) $code, $request->boolean('force'));

        if (empty($result['found_order'])) {
            return response()->json($result, 404);
        }

        return response()->json($result);
    }
}
