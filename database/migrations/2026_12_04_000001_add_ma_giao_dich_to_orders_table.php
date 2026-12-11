<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('orders', 'ma_giao_dich')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->string('ma_giao_dich')->nullable()->after('ma_don_hang')->index();
            });
        }

        DB::table('orders')
            ->whereNull('ma_giao_dich')
            ->update(['ma_giao_dich' => DB::raw('ma_don_hang')]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders', 'ma_giao_dich')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dropIndex(['ma_giao_dich']);
                $table->dropColumn('ma_giao_dich');
            });
        }
    }
};
