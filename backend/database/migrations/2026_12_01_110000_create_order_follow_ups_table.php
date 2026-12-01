<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_follow_ups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('step', 4); // 1h | 1d
            $table->string('channel', 10); // email | whatsapp
            // queued (waiting for a retry), sending, sent, failed, skipped
            $table->string('status', 10)->default('sending');
            $table->foreignId('voucher_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('external_id')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            // The guard that keeps one buyer from getting the same message twice.
            $table->unique(['order_id', 'step', 'channel']);
            $table->index(['status', 'updated_at']);
        });

        // Only orders placed after this moment are ever followed up automatically.
        DB::table('app_settings')->insertOrIgnore([
            'key' => 'followup.live_since',
            'value' => now()->toIso8601String(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('order_follow_ups');
        DB::table('app_settings')->where('key', 'followup.live_since')->delete();
    }
};
