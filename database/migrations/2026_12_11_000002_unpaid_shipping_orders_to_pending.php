<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Đơn chưa thanh toán trước đây được tạo thẳng ở trạng thái "Đang giao" (2).
// Chuyển chúng về "Chờ" (3): chưa thanh toán thì chưa giao hàng.
return new class extends Migration
{
    public function up(): void
    {
        DB::table('orders')
            ->where('tinh_trang', 2)
            ->where('is_thanh_toan', 0)
            ->update(['tinh_trang' => 3]);
    }

    public function down(): void
    {
        DB::table('orders')
            ->where('tinh_trang', 3)
            ->update(['tinh_trang' => 2]);
    }
};
