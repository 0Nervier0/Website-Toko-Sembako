<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Di MySQL nama kategori dibandingkan persis (huruf besar/kecil dibedakan), sama seperti SQLite.
        $bin = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) ? 'utf8mb4_bin' : null;

        Schema::create('settings', function (Blueprint $t) {
            $t->string('key', 64)->primary();
            $t->text('value');
        });

        Schema::create('categories', function (Blueprint $t) use ($bin) {
            $t->string('name', 60)->collation($bin)->primary();
            $t->integer('position')->default(0);
        });

        Schema::create('products', function (Blueprint $t) use ($bin) {
            $t->string('id', 40)->primary();
            $t->string('name', 120);
            $t->string('unit', 60);
            $t->unsignedInteger('price');
            $t->string('category', 60)->collation($bin);
            $t->string('emoji', 32)->default('');
            $t->unsignedInteger('stock')->default(0);
            $t->string('color', 7)->default('#e8eddf');
            $t->string('tag', 60)->default('');
            $t->string('image', 64)->default('');
            $t->unsignedInteger('discount_price')->nullable();
            $t->text('description')->nullable();
            $t->integer('position')->default(0);
            $t->string('created_at', 30);
            $t->string('updated_at', 30);
            $t->foreign('category')->references('name')->on('categories')->cascadeOnUpdate()->restrictOnDelete();
        });

        Schema::create('product_variants', function (Blueprint $t) {
            $t->id();
            $t->string('product_id', 40);
            $t->string('label', 60);
            $t->unsignedInteger('price');
            $t->unsignedInteger('discount_price')->nullable();
            $t->unsignedInteger('stock')->default(0);
            $t->integer('position')->default(0);
            $t->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
            $t->index('product_id');
        });

        Schema::create('orders', function (Blueprint $t) {
            $t->id('seq'); // urutan masuk (pengganti rowid SQLite)
            $t->string('id', 16)->unique();
            $t->string('created_at', 30)->index();
            $t->string('confirmed_at', 30)->nullable();
            $t->string('status', 10); // pending | paid | cancelled
            $t->string('customer_name', 120);
            $t->string('customer_phone', 60);
            $t->string('customer_phone_norm', 30)->index();
            $t->text('customer_address');
            $t->string('delivery_type', 10); // instant | scheduled
            $t->string('delivery_date', 10)->nullable();
            $t->string('delivery_time', 5)->nullable();
            $t->string('delivery_label', 80);
            $t->string('payment', 40);
            $t->text('note')->nullable();
            $t->unsignedBigInteger('subtotal');
            $t->unsignedBigInteger('shipping');
            $t->unsignedBigInteger('total');
            $t->boolean('stock_returned')->default(false);
        });

        Schema::create('order_items', function (Blueprint $t) {
            $t->id();
            $t->string('order_id', 16);
            $t->string('product_id', 40)->nullable(); // sengaja tanpa relasi: barang boleh dihapus, pesanan tetap utuh
            $t->unsignedBigInteger('variant_id')->nullable();
            $t->string('name', 120);
            $t->string('unit', 60);
            $t->unsignedInteger('price');
            $t->unsignedInteger('list_price')->nullable();
            $t->unsignedInteger('qty');
            $t->unsignedInteger('stock_reserved')->default(0);
            $t->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
            $t->index('order_id');
        });

        Schema::create('admins', function (Blueprint $t) {
            $t->id();
            $t->string('username', 40)->unique();
            $t->string('password_hash');
            $t->string('created_at', 30);
        });

        Schema::create('admin_sessions', function (Blueprint $t) {
            $t->char('token_hash', 64)->primary();
            $t->foreignId('admin_id')->constrained('admins')->cascadeOnDelete();
            $t->unsignedBigInteger('expires_at'); // milidetik
        });
    }

    public function down(): void
    {
        foreach (['admin_sessions', 'admins', 'order_items', 'orders', 'product_variants', 'products', 'categories', 'settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
