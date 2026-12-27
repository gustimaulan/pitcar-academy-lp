<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An answer remembers which AI wrote it (Claude or GPT) and can carry a
     * motion plan the browser draws. Class PDFs get a second file id for GPT.
     */
    public function up(): void
    {
        Schema::table('ai_messages', function (Blueprint $table) {
            $table->string('provider', 20)->nullable()->after('status');
            $table->string('model', 80)->nullable()->after('provider');
            $table->json('motion')->nullable()->after('content');
            $table->timestamp('motion_at')->nullable()->after('motion');
        });

        Schema::table('lesson_attachments', function (Blueprint $table) {
            $table->string('openai_file_id')->nullable()->after('ai_file_id');
        });
    }

    public function down(): void
    {
        Schema::table('lesson_attachments', fn (Blueprint $table) => $table->dropColumn('openai_file_id'));
        Schema::table('ai_messages', fn (Blueprint $table) => $table->dropColumn(['provider', 'model', 'motion', 'motion_at']));
    }
};
