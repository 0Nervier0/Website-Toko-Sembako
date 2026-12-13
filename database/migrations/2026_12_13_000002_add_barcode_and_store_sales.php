<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Barcode barang/varian dan penjualan langsung di toko (kasir). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->string('barcode', 32)->nullable()->unique();
        });
        Schema::table('product_variants', function (Blueprint $t) {
            $t->string('barcode', 32)->nullable()->unique();
        });
        Schema::table('orders', function (Blueprint $t) {
            $t->string('channel', 10)->default('online'); // online | store
            $t->unsignedBigInteger('cash_received')->nullable();
            $t->unsignedBigInteger('change_due')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            $t->dropColumn(['channel', 'cash_received', 'change_due']);
        });
        Schema::table('product_variants', function (Blueprint $t) {
            $t->dropUnique(['barcode']);
            $t->dropColumn('barcode');
        });
        Schema::table('products', function (Blueprint $t) {
            $t->dropUnique(['barcode']);
            $t->dropColumn('barcode');
        });
    }
};
