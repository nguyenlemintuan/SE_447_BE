<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Orders extends Model
{
    use HasFactory;

    // Tên bảng
    protected $table = 'orders';

    // Các cột cho phép fill
    // Trạng thái giao hàng (cột tinh_trang)
    public const DA_HUY    = 0;
    public const DA_GIAO   = 1;
    public const DANG_GIAO = 2;
    public const CHO_XU_LY = 3; // mới đặt / chờ thanh toán / chờ giao

    protected $fillable = [
        'ma_don_hang',
        'ma_giao_dich',
        'hinh_anh',
        'so_luong',
        'id_khach_hang',
        'id_voucher',
        'ten_nguoi_nhan',
        'so_dien_thoai',
        'tien_hang',
        'tong_tien',
        'is_thanh_toan',
        'tinh_trang',
    ];

    /**
     * Mã đơn kế tiếp (DH001, DH002, ...) dựa trên đơn mới nhất; chỉ để hiển thị trước, không giữ chỗ.
     */
    public static function xemTruocMaDonHang(): string
    {
        $lastOrder = static::orderBy('id', 'desc')->first();

        return static::maKeTiep($lastOrder?->ma_don_hang);
    }

    /**
     * Sinh mã đơn mới không trùng. Gọi bên trong DB::transaction: dòng đơn mới nhất bị khoá
     * (lockForUpdate) nên hai lượt đặt hàng cùng lúc phải chờ nhau, không sinh trùng mã.
     */
    public static function taoMaDonHang(): string
    {
        $lastOrder = static::orderBy('id', 'desc')->lockForUpdate()->first();
        $ma = static::maKeTiep($lastOrder?->ma_don_hang);

        while (static::where('ma_don_hang', $ma)->exists()) {
            $ma = static::maKeTiep($ma);
        }

        return $ma;
    }

    private static function maKeTiep(?string $maHienTai): string
    {
        $so = $maHienTai ? (int) preg_replace('/[^0-9]/', '', $maHienTai) : 0;

        return 'DH' . str_pad((string) ($so + 1), 3, '0', STR_PAD_LEFT);
    }

    // Tên sản phẩm của đơn (chỉ có giá trị khi đã eager-load quan hệ product, không phát sinh truy vấn thêm)
    protected $appends = ['ten_san_pham'];

    public function getTenSanPhamAttribute(): ?string
    {
        return $this->relationLoaded('product') ? $this->product?->title : null;
    }

    // Quan hệ với customer
    public function customer()
    {
        return $this->belongsTo(Customer::class, 'id_khach_hang');
    }

    // Quan hệ với voucher
    public function voucher()
    {
        return $this->belongsTo(Voucher::class, 'id_voucher');
    }

    // Các dòng sản phẩm của đơn (bảng order_items)
    public function items()
    {
        return $this->hasMany(OrderItem::class, 'order_id');
    }

    // Mỗi đơn hiện chứa một sản phẩm: lấy qua order_items (bảng orders không có cột id_san_pham)
    public function product()
    {
        return $this->hasOneThrough(Products::class, OrderItem::class, 'order_id', 'id', 'id', 'product_id');
    }
}
