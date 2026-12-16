<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Products extends Model
{
    protected $table = 'products';
    protected $fillable = [
        'title',        // tên sản phẩm
        'slug',         // đường dẫn SEO
        'images',       // lưu link ảnh hoặc JSON nhiều ảnh
        'price',        // giá
        'quantity',     // số lượng tồn kho
        'brand',        // thương hiệu
        'description',  // mô tả chi tiết
        'specs',        // thông số kỹ thuật
        'warranty',     // bảo hành (tháng)
        'status',       // tình trạng (active, inactive, out_of_stock)
    ];
    public function reviews()
{
    return $this->hasMany(Review::class, 'product_id', 'id');
}

    public function orderItems()
    {
        return $this->hasMany(OrderItem::class, 'product_id', 'id');
    }

    /**
     * Nhóm sản phẩm theo tên (bảng chưa có cột danh mục): Điện thoại, Laptop, Máy tính bảng, Đồng hồ,
     * Tai nghe, Phụ kiện khác; null nếu không nhận ra. Giữ đồng bộ với SE_447_FE/src/productCategory.js.
     * Kiểm tra phụ kiện trước vì "Tai nghe Sony", "Galaxy Watch", "Apple Pencil" chứa tên hãng điện thoại.
     */
    public static function nhomSoSanh(?string $title): ?string
    {
        $text = str_replace('đ', 'd', \Illuminate\Support\Str::ascii(mb_strtolower((string) $title)));
        $rules = [
            'Đồng hồ' => '/watch|dong ho/',
            'Tai nghe' => '/tai nghe|airpods|\bbuds\b|headphone|earbud/',
            'Phụ kiện khác' => '/\bsac\b|pin du phong|\bcap\b|op lung|chuot|ban phim|pencil|\bloa\b|\bhub\b|adapter|mieng dan|gia do/',
            'Máy tính bảng' => '/\bipad\b|galaxy tab|\btab\b|\bpad\b|tablet|may tinh bang/',
            'Laptop' => '/macbook|laptop|thinkpad|inspiron|\bxps\b|zenbook|vivobook|\brog\b|tuf gaming|legion|ideapad|yoga|victus|pavilion|envy|omen|aspire|nitro|swift|\bmsi\b|surface laptop/',
            'Điện thoại' => '/iphone|galaxy|xiaomi|redmi|\bpoco\b|oppo|reno|vivo|realme|pixel|nokia|dien thoai/',
        ];
        foreach ($rules as $nhom => $pattern) {
            if (preg_match($pattern, $text)) {
                return $nhom;
            }
        }

        return null;
    }
}
