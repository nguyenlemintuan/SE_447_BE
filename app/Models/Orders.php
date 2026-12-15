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
