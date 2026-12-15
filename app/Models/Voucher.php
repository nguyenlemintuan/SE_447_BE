<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Voucher extends Model
{
    protected $table = 'vouchers';
    protected $fillable = [
        'ma_code',
        'thoi_gian_bat_dau',
        'thoi_gian_ket_thuc',
        'loai_giam',
        'id_san_pham',
        'so_giam_gia',
        'so_tien_toi_da',
        'don_hang_toi_thieu',
        'tinh_trang',
        'hinh_anh',
        'ten_voucher',
    ];

    /**
     * Voucher khách hàng được thấy và dùng: đang bật (tinh_trang = 1) và còn trong thời hạn.
     * Dùng chung cho danh sách voucher của khách và lúc checkout để hai bên luôn khớp.
     */
    public function scopeDangHieuLuc($query)
    {
        $today = now()->toDateString();

        return $query->where('tinh_trang', 1)
            ->where(fn ($q) => $q->whereNull('thoi_gian_bat_dau')->orWhereDate('thoi_gian_bat_dau', '<=', $today))
            ->where(fn ($q) => $q->whereNull('thoi_gian_ket_thuc')->orWhereDate('thoi_gian_ket_thuc', '>=', $today));
    }

    /**
     * Số tiền được giảm cho một đơn có tổng tiền hàng $subtotal.
     * loai_giam = 1: giảm theo %, có trần so_tien_toi_da (nếu > 0); loai_giam = 0: giảm số tiền cố định.
     * Đơn chưa đạt don_hang_toi_thieu thì không được giảm.
     */
    public function tinhGiam(float $subtotal): float
    {
        if ($subtotal <= 0 || $subtotal < (float) ($this->don_hang_toi_thieu ?? 0)) {
            return 0.0;
        }

        $giam = $this->loai_giam
            ? round($subtotal * ((float) $this->so_giam_gia / 100))
            : (float) $this->so_giam_gia;

        $tran = (float) ($this->so_tien_toi_da ?? 0);
        if ($this->loai_giam && $tran > 0) {
            $giam = min($giam, $tran);
        }

        return min($giam, $subtotal);
    }
}
