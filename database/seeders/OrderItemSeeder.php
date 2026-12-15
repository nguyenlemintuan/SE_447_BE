<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class OrderItemSeeder extends Seeder
{

    public function run(): void
    {
        Schema::disableForeignKeyConstraints();
        DB::table('order_items')->truncate();
        Schema::enableForeignKeyConstraints();

        // Tạo order_items cho các đơn mẫu (ghép sản phẩm theo ảnh/giá), dùng chung logic với migration bù dữ liệu
        $migration = require database_path('migrations/2026_12_11_000001_backfill_order_items_and_order_dates.php');
        $migration->up();
    }
}
