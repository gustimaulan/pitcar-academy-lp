<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vouchers', function (Blueprint $table) {
            $table->id();
            // Stored uppercase; matching is case-insensitive because the model uppercases what it is given.
            $table->string('code', 40)->unique();
            $table->string('label', 120);
            $table->string('type', 10); // fixed | percent
            $table->unsignedInteger('amount'); // Rupiah, or percent
            $table->unsignedInteger('max_discount')->nullable(); // cap for percent
            $table->unsignedInteger('min_subtotal')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->unsignedInteger('quota')->nullable(); // null = unlimited; counted on paid orders only
            $table->boolean('one_per_email')->default(true);
            $table->boolean('is_active')->default(true);
            $table->boolean('show_at_checkout')->default(false);
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        // No rows for a voucher = valid for every course.
        Schema::create('voucher_courses', function (Blueprint $table) {
            $table->foreignId('voucher_id')->constrained()->cascadeOnDelete();
            $table->foreignId('course_id')->constrained()->cascadeOnDelete();
            $table->primary(['voucher_id', 'course_id']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('voucher_id')->nullable()->constrained()->nullOnDelete();
            $table->string('voucher_code', 40)->nullable();
            $table->unsignedInteger('discount')->default(0);
            // Price before the voucher. Null on orders from before vouchers: read it as amount.
            $table->unsignedInteger('subtotal')->nullable();
            $table->index(['voucher_id', 'status']);
        });

        DB::table('orders')->whereNull('subtotal')->update(['subtotal' => DB::raw('amount')]);
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['voucher_id', 'status']);
            $table->dropConstrainedForeignId('voucher_id');
            $table->dropColumn(['voucher_code', 'discount', 'subtotal']);
        });

        Schema::dropIfExists('voucher_courses');
        Schema::dropIfExists('vouchers');
    }
};
