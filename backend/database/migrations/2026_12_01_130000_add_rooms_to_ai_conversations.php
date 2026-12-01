<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A student keeps several chats per class. A deleted chat is only hidden:
     * its questions still count toward the day's limit, and its tokens stay
     * on the bill.
     */
    public function up(): void
    {
        Schema::table('ai_conversations', function (Blueprint $table) {
            $table->softDeletes();
            $table->index(['student_id', 'course_id', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::table('ai_conversations', function (Blueprint $table) {
            $table->dropIndex(['student_id', 'course_id', 'updated_at']);
            $table->dropSoftDeletes();
        });
    }
};
