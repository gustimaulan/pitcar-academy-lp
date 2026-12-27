<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Posters the team's AI asks the OpenAI image model for. Made on the queue
     * worker and kept on the private disk; the page shows them once done.
     */
    public function up(): void
    {
        Schema::create('ai_images', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ai_message_id')->constrained('ai_messages')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('prompt');
            $table->string('text_in_image', 300)->nullable();
            $table->string('size', 20)->default('1024x1024');
            $table->boolean('use_logo')->default(true);
            $table->string('model', 80)->nullable();
            $table->string('quality', 10)->nullable();
            $table->string('status', 10)->default('queued')->index();
            $table->string('error', 300)->nullable();
            $table->string('path')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_images');
    }
};
