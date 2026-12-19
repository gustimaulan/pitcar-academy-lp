<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Promo and knowledge items published in Sokasistem, as they were sent. Dates are kept
        // so an item stops being used the day after it ends, without anyone sending it again.
        Schema::table('csbot_branches', function (Blueprint $table) {
            $table->json('shared_knowledge')->nullable();
            $table->timestamp('shared_knowledge_at')->nullable();
        });

        // Who sent a reply written by a person. Staff sign in to Sokasistem, not here, so it is a name.
        Schema::table('csbot_replies', function (Blueprint $table) {
            $table->string('sent_by', 120)->nullable();
        });

        Schema::table('csbot_handoffs', function (Blueprint $table) {
            $table->string('resolved_by_name', 120)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('csbot_branches', fn (Blueprint $table) => $table->dropColumn(['shared_knowledge', 'shared_knowledge_at']));
        Schema::table('csbot_replies', fn (Blueprint $table) => $table->dropColumn('sent_by'));
        Schema::table('csbot_handoffs', fn (Blueprint $table) => $table->dropColumn('resolved_by_name'));
    }
};
