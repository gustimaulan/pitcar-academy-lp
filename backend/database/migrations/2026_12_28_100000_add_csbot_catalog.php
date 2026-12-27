<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The Odoo product catalog of one branch, replaced whole on every sync.
        Schema::create('csbot_catalog_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('csbot_branches')->cascadeOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->string('code', 64)->nullable();
            $table->string('name', 300);
            $table->string('category', 200)->nullable();
            $table->unsignedInteger('price');
            $table->boolean('in_stock');
            $table->string('search', 700);
            $table->timestamps();

            $table->unique(['branch_id', 'product_id']);
        });

        Schema::table('csbot_branches', function (Blueprint $table) {
            $table->timestamp('catalog_at')->nullable();
            $table->unsignedInteger('catalog_count')->default(0);
        });

        // The catalog rows a reply was written from, so the price guard can check against them.
        Schema::table('csbot_replies', function (Blueprint $table) {
            $table->json('catalog_hits')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('csbot_replies', fn (Blueprint $table) => $table->dropColumn('catalog_hits'));
        Schema::table('csbot_branches', fn (Blueprint $table) => $table->dropColumn(['catalog_at', 'catalog_count']));
        Schema::dropIfExists('csbot_catalog_items');
    }
};
