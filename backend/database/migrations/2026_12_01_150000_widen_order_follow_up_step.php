<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Room for bulk sends, whose step names their batch ("bulk-261201153000").
        Schema::table('order_follow_ups', function (Blueprint $table) {
            $table->string('step', 20)->change();
        });
    }

    public function down(): void
    {
        Schema::table('order_follow_ups', function (Blueprint $table) {
            $table->string('step', 4)->change();
        });
    }
};
