<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // tebar_profile_id is what the bot sends to Tebar to pick the workspace, and may be
        // the workspace's External ID. This is the workspace's real id, learned from the first
        // message Tebar returns, so a branch can never be handed another workspace's messages.
        Schema::table('csbot_branches', function (Blueprint $table) {
            $table->string('tebar_profile_uuid', 64)->nullable()->after('tebar_profile_id');
        });
    }

    public function down(): void
    {
        Schema::table('csbot_branches', function (Blueprint $table) {
            $table->dropColumn('tebar_profile_uuid');
        });
    }
};
