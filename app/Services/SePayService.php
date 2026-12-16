<?php

namespace App\Services;

use App\Models\Orders;
use Carbon\Carbon;
use GuzzleHttp\Client;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SePayService
{
    private const SEPAY_TRANSACTIONS_URL = 'https://my.sepay.vn/userapi/transactions/list';

    /**
     * Tạo link ảnh VietQR theo đúng định dạng vietqr.app/img
     */
    public function buildQrUrl(float|int $amount, string $description): string
    {
        $bank      = (string) config('sepay.bank_name');
        $acc       = (string) config('sepay.account_number');
        $template  = (string) config('sepay.qr_template', 'compact');
        $holder    = (string) config('sepay.account_holder', 'NGUYEN LE MINH TUAN');
        $intAmount = max(0, (int) round((float) $amount));
        $cleanDes  = trim(ltrim($description, '#'));

        $query = http_build_query([
            'bank'     => $bank,
            'acc'      => $acc,
            'template' => $template,
            'amount'   => $intAmount,
            'des'      => $cleanDes,
            'showinfo' => 'true',
            'holder'   => $holder,
        ], '', '&', PHP_QUERY_RFC3986);

        return 'https://vietqr.app/img?' . $query;
    }

    /**
     * Xây dựng thông tin thanh toán chuẩn cho đơn hàng / nhóm đơn hàng
     */
    public function buildPaymentInfo(string $paymentCode, float|int $totalAmount): array
    {
        $cleanCode = strtoupper(trim(ltrim($paymentCode, '#')));
        $intAmount = max(0, (int) round((float) $totalAmount));

        return [
            'ma_giao_dich' => $cleanCode,
            'tong_tien'    => $intAmount,
            'bank'         => (string) config('sepay.bank_name'),
            'acc'          => (string) config('sepay.account_number'),
            'holder'       => (string) config('sepay.account_holder', 'NGUYEN LE MINH TUAN'),
            'qr_url'       => $this->buildQrUrl($intAmount, $cleanCode),
        ];
    }

    /**
     * Quét lịch sử giao dịch từ SePay API và lưu vào bảng sepay_transactions
     */
    public function syncTransactions(int $limit = 30, bool $force = false): bool
    {
        $apiToken      = trim((string) config('sepay.api_token'));
        $accountNumber = trim((string) config('sepay.account_number'));

        if ($apiToken === '' || $accountNumber === '') {
            // Trang thanh toán hỏi trạng thái vài giây một lần: chỉ ghi cảnh báo tối đa 10 phút/lần cho đỡ đầy log
            if (\Illuminate\Support\Facades\Cache::add('sepay_thieu_cau_hinh_da_bao', true, now()->addMinutes(10))) {
                Log::warning('Thiếu cấu hình SEPAY_API_TOKEN hoặc SEPAY_ACCOUNT_NUMBER: chỉ xác nhận thanh toán được qua webhook.');
            }
            return false;
        }

        $cacheKey = 'sepay_sync_lock_' . $accountNumber;
        if (!$force && Cache::has($cacheKey)) {
            return true;
        }

        try {
            $client = new Client([
                'timeout'     => 10,
                'http_errors' => false,
                'verify'      => !app()->environment('local'),
            ]);

            $response = $client->get(self::SEPAY_TRANSACTIONS_URL, [
                'headers' => [
                    'Authorization' => 'Bearer ' . $apiToken,
                    'Accept'        => 'application/json',
                    'Content-Type'  => 'application/json',
                ],
                'query' => [
                    'account_number' => $accountNumber,
                    'limit'          => $limit,
                ],
            ]);

            // Giữ khoảng nghỉ 2 giây để tránh chạm rate limit (2 req/s) của SePay
            Cache::put($cacheKey, true, now()->addSeconds(2));

            if ($response->getStatusCode() !== 200) {
                Log::warning('SePay API trả về mã lỗi HTTP ' . $response->getStatusCode(), [
                    'body' => (string) $response->getBody(),
                ]);
                return false;
            }

            $payload      = json_decode((string) $response->getBody(), true);
            $transactions = $payload['transactions'] ?? [];

            if (!is_array($transactions)) {
                return false;
            }

            foreach ($transactions as $tx) {
                $txId = (int) ($tx['id'] ?? 0);
                if ($txId <= 0) {
                    continue;
                }

                $amountIn       = (float) ($tx['amount_in'] ?? 0);
                $amountOut      = (float) ($tx['amount_out'] ?? 0);
                $transferType   = $amountIn > 0 ? 'in' : 'out';
                $transferAmount = $amountIn > 0 ? (int) round($amountIn) : (int) round($amountOut);
                $rawContent     = (string) ($tx['transaction_content'] ?? '');

                $existing = DB::table('sepay_transactions')->where('id', $txId)->first();
                $savedCode = $existing?->code ?: ($tx['code'] ?? null);

                $row = [
                    'gateway'         => (string) ($tx['bank_brand_name'] ?? config('sepay.bank_name')),
                    'transactionDate' => (string) ($tx['transaction_date'] ?? now()->toDateTimeString()),
                    'accountNumber'   => (string) ($tx['account_number'] ?? $accountNumber),
                    'subAccount'      => $tx['sub_account'] ?? null,
                    'code'            => $savedCode,
                    'content'         => mb_substr($rawContent, 0, 255),
                    'transferType'    => $transferType,
                    'description'     => mb_substr($rawContent, 0, 1000),
                    'transferAmount'  => $transferAmount,
                    'referenceCode'   => $tx['reference_number'] ?? null,
                    'updated_at'      => now(),
                ];

                if ($existing) {
                    DB::table('sepay_transactions')->where('id', $txId)->update($row);
                } else {
                    $row['id']         = $txId;
                    $row['created_at'] = now();
                    DB::table('sepay_transactions')->insert($row);
                }
            }

            return true;
        } catch (\Throwable $e) {
            Log::error('Lỗi đồng bộ lịch sử giao dịch SePay: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Lưu giao dịch nhận từ Webhook SePay vào bảng sepay_transactions
     */
    public function saveWebhookTransaction(array $data): void
    {
        $txId           = isset($data['id']) ? (int) $data['id'] : 0;
        $rawContent     = (string) ($data['content'] ?? $data['description'] ?? '');
        $rawDescription = (string) ($data['description'] ?? $rawContent);
        $transferAmount = (int) round((float) ($data['transferAmount'] ?? $data['amount_in'] ?? 0));
        $transferType   = (string) ($data['transferType'] ?? ($transferAmount > 0 ? 'in' : 'out'));
        $accountNumber  = (string) ($data['accountNumber'] ?? config('sepay.account_number'));

        $row = [
            'gateway'         => (string) ($data['gateway'] ?? config('sepay.bank_name')),
            'transactionDate' => (string) ($data['transactionDate'] ?? now()->toDateTimeString()),
            'accountNumber'   => $accountNumber,
            'subAccount'      => $data['subAccount'] ?? null,
            'code'            => $data['code'] ?? null,
            'content'         => mb_substr($rawContent !== '' ? $rawContent : $rawDescription, 0, 255),
            'transferType'    => $transferType,
            'description'     => mb_substr($rawDescription, 0, 1000),
            'transferAmount'  => $transferAmount,
            'referenceCode'   => $data['referenceCode'] ?? null,
            'updated_at'      => now(),
        ];

        if ($txId > 0) {
            $existing = DB::table('sepay_transactions')->where('id', $txId)->first();
            if ($existing) {
                $row['code'] = $existing->code ?: $row['code'];
                DB::table('sepay_transactions')->where('id', $txId)->update($row);
                return;
            }
            $row['id'] = $txId;
        }

        $row['created_at'] = now();
        DB::table('sepay_transactions')->insert($row);
    }

    /**
     * Lấy nhóm đơn hàng thuộc cùng một mã giao dịch hoặc mã đơn hàng
     */
    public function findOrderGroup(string $rawCode): Collection
    {
        $code = strtoupper(trim(ltrim($rawCode, '#')));
        if ($code === '') {
            return collect();
        }

        $initial = Orders::where('ma_giao_dich', $code)
            ->orWhere('ma_don_hang', $code)
            ->orWhere('ma_don_hang', '#' . $code)
            ->get();

        if ($initial->isEmpty()) {
            return collect();
        }

        $groupCode = strtoupper(trim(ltrim((string) ($initial->first()->ma_giao_dich ?: $initial->first()->ma_don_hang), '#')));

        return Orders::where('ma_giao_dich', $groupCode)
            ->orWhere('ma_don_hang', $groupCode)
            ->orWhere('ma_don_hang', '#' . $groupCode)
            ->get();
    }

    /**
     * Quét lịch sử chuyển tiền: kiểm tra mã giao dịch khớp và số tiền >= tiền giao dịch
     */
    public function verifyAndMarkPaid(string $rawCode, bool $forceSync = false): array
    {
        $orders = $this->findOrderGroup($rawCode);

        if ($orders->isEmpty()) {
            return [
                'status'      => false,
                'found_order' => false,
                'paid'        => false,
                'message'     => 'Đơn hàng không tồn tại',
            ];
        }

        $firstOrder     = $orders->first();
        $groupCode      = strtoupper(trim(ltrim((string) ($firstOrder->ma_giao_dich ?: $firstOrder->ma_don_hang), '#')));
        $requiredAmount = max(0, (int) round((float) $orders->sum('tong_tien')));
        $paymentInfo    = $this->buildPaymentInfo($groupCode, $requiredAmount);

        $allPaid = $orders->every(fn ($order) => (int) $order->is_thanh_toan === 1);
        if ($allPaid) {
            return [
                'status'      => true,
                'found_order' => true,
                'paid'        => true,
                'message'     => 'Đơn hàng đã thanh toán',
                'payment'     => $paymentInfo,
            ];
        }

        if ($requiredAmount <= 0) {
            Orders::whereIn('id', $orders->pluck('id'))->update(['is_thanh_toan' => 1]);
            return [
                'status'      => true,
                'found_order' => true,
                'paid'        => true,
                'message'     => 'Đơn hàng đã được xác nhận thanh toán',
                'payment'     => $paymentInfo,
            ];
        }

        // Đồng bộ lịch sử chuyển tiền mới nhất từ SePay về bảng sepay_transactions
        $this->syncTransactions(30, $forceSync);

        $accountNumber = trim((string) config('sepay.account_number'));
        $validCodes    = $orders
            ->flatMap(fn ($o) => [$o->ma_giao_dich, $o->ma_don_hang])
            ->filter()
            ->map(fn ($c) => strtoupper(trim(ltrim((string) $c, '#'))))
            ->unique()
            ->values()
            ->all();

        $earliestCreatedAt = $orders
            ->pluck('created_at')
            ->filter()
            ->map(fn ($dt) => Carbon::parse($dt))
            ->sort()
            ->first();

        $txQuery = DB::table('sepay_transactions')
            ->where('transferType', 'in')
            ->orderByDesc('id')
            ->limit(100);

        if ($accountNumber !== '') {
            $txQuery->where('accountNumber', $accountNumber);
        }

        $transactions = $txQuery->get();
        $underpaidTx  = null;

        foreach ($transactions as $tx) {
            // Bỏ qua nếu giao dịch đã được gắn cho một mã đơn hàng khác tồn tại trong hệ thống
            if (!empty($tx->code)) {
                $claimedCode = strtoupper(trim(ltrim((string) $tx->code, '#')));
                if (!in_array($claimedCode, $validCodes, true)) {
                    $claimedByOther = Orders::where('ma_giao_dich', $claimedCode)
                        ->orWhere('ma_don_hang', $claimedCode)
                        ->exists();
                    if ($claimedByOther) {
                        continue;
                    }
                }
            }

            // Bỏ qua các giao dịch cũ trước thời điểm tạo đơn quá 24 giờ (tránh trùng mã khi reset dữ liệu)
            if ($earliestCreatedAt && !empty($tx->transactionDate)) {
                try {
                    $txTime = Carbon::parse($tx->transactionDate);
                    if ($txTime->lt($earliestCreatedAt->copy()->subHours(24))) {
                        continue;
                    }
                } catch (\Throwable) {
                    // Nếu định dạng ngày không parse được thì vẫn tiếp tục kiểm tra nội dung
                }
            }

            $haystack = implode(' ', array_filter([
                $tx->description ?? '',
                $tx->content ?? '',
                $tx->code ?? '',
            ]));

            $codeMatched = false;
            foreach ($validCodes as $candidateCode) {
                if ($this->matchesTransactionCode($haystack, $candidateCode)) {
                    $codeMatched = true;
                    break;
                }
            }

            if (!$codeMatched) {
                continue;
            }

            $receivedAmount = (int) $tx->transferAmount;

            // Điều kiện bắt buộc: số tiền chuyển vào >= số tiền giao dịch cần thanh toán
            if ($receivedAmount >= $requiredAmount) {
                DB::transaction(function () use ($orders, $tx, $groupCode) {
                    Orders::whereIn('id', $orders->pluck('id'))
                        ->update(['is_thanh_toan' => 1]);

                    DB::table('sepay_transactions')
                        ->where('id', $tx->id)
                        ->update([
                            'code'       => $groupCode,
                            'updated_at' => now(),
                        ]);
                });

                Log::info("Thanh toán thành công cho mã {$groupCode}", [
                    'sepay_tx_id'     => $tx->id,
                    'received_amount' => $receivedAmount,
                    'required_amount' => $requiredAmount,
                ]);

                return [
                    'status'      => true,
                    'found_order' => true,
                    'paid'        => true,
                    'message'     => 'Thanh toán thành công',
                    'payment'     => $paymentInfo,
                    'transaction' => [
                        'id'               => $tx->id,
                        'amount'           => $receivedAmount,
                        'reference_code'   => $tx->referenceCode,
                        'transaction_date' => $tx->transactionDate,
                    ],
                ];
            }

            if ($underpaidTx === null || $receivedAmount > (int) $underpaidTx->transferAmount) {
                $underpaidTx = $tx;
            }
        }

        if ($underpaidTx !== null) {
            $receivedFormatted = number_format((int) $underpaidTx->transferAmount, 0, ',', '.');
            $requiredFormatted = number_format($requiredAmount, 0, ',', '.');

            return [
                'status'      => true,
                'found_order' => true,
                'paid'        => false,
                'underpaid'   => true,
                'message'     => "Đã nhận giao dịch mã {$groupCode} ({$receivedFormatted}đ) nhưng chưa đủ số tiền cần thanh toán ({$requiredFormatted}đ).",
                'payment'     => $paymentInfo,
            ];
        }

        return [
            'status'      => true,
            'found_order' => true,
            'paid'        => false,
            'message'     => 'Chưa tìm thấy giao dịch phù hợp trong lịch sử chuyển tiền',
            'payment'     => $paymentInfo,
        ];
    }

    /**
     * Trích xuất tất cả mã giao dịch dạng DHxxx từ nội dung chuyển khoản
     */
    public function extractOrderCodes(string $text): array
    {
        $pattern = (string) config('sepay.pattern', 'DH');
        preg_match_all('/(?<![A-Z])' . preg_quote($pattern, '/') . '[\s\-_]*(\d+)/i', $text, $matches);

        if (empty($matches[1])) {
            return [];
        }

        $codes = [];
        foreach ($matches[1] as $digits) {
            $codes[] = strtoupper($pattern) . $digits;
        }

        return array_values(array_unique($codes));
    }

    /**
     * Kiểm tra chính xác mã giao dịch trong nội dung chuyển khoản (không khớp nhầm DH006 với DH0060)
     */
    public function matchesTransactionCode(string $haystack, string $code): bool
    {
        $cleanCode = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $code));
        if ($cleanCode === '') {
            return false;
        }

        if (preg_match('/^([A-Z]+)(\d+)$/', $cleanCode, $m)) {
            $regex = '/(?<![A-Z])' . preg_quote($m[1], '/') . '[\s\-_]*' . preg_quote($m[2], '/') . '(?![0-9])/i';
            return (bool) preg_match($regex, $haystack);
        }

        $regex = '/(?<![A-Z0-9])' . preg_quote($cleanCode, '/') . '(?![A-Z0-9])/i';
        return (bool) preg_match($regex, $haystack);
    }
}
