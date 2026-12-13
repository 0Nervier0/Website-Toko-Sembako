<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Satuan bertingkat dan stok masuk.
 * - product_packs: kemasan sebuah barang (renceng, dus), isinya dihitung dalam satuan dasar barang.
 *   Stok tetap disimpan di products.stock dalam satuan dasar.
 * - stock_entries: riwayat stok masuk dari scan barcode dus/renceng/satuan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_packs', function (Blueprint $t) {
            $t->id();
            $t->string('product_id', 40);
            $t->string('label', 40);
            $t->unsignedInteger('qty'); // isi dalam satuan dasar, misalnya dus = 120 sachet
            $t->unsignedInteger('price')->nullable(); // kosong = tidak dijual per kemasan, hanya untuk stok masuk
            $t->string('barcode', 32)->nullable()->unique();
            $t->integer('position')->default(0);
            $t->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
            $t->index('product_id');
        });

        Schema::table('order_items', function (Blueprint $t) {
            $t->unsignedBigInteger('pack_id')->nullable();
            $t->unsignedInteger('pack_qty')->nullable(); // isi kemasan saat dijual
        });

        Schema::create('stock_entries', function (Blueprint $t) {
            $t->id();
            $t->string('created_at', 30)->index();
            $t->string('product_id', 40)->nullable(); // tanpa relasi: riwayat tetap ada walau barang dihapus
            $t->unsignedBigInteger('variant_id')->nullable();
            $t->string('name', 120);
            $t->string('unit', 60); // satuan yang discan (Dus, Renceng, sachet, 1 liter)
            $t->unsignedInteger('pack_qty'); // isi per satuan yang discan, 1 untuk satuan dasar
            $t->unsignedInteger('qty'); // jumlah yang discan
            $t->unsignedInteger('units'); // tambahan stok dalam satuan dasar
            $t->string('base_unit', 60);
            $t->unsignedInteger('stock_after');
            $t->string('note', 200)->default('');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_entries');
        Schema::table('order_items', function (Blueprint $t) {
            $t->dropColumn(['pack_id', 'pack_qty']);
        });
        Schema::dropIfExists('product_packs');
    }
};
