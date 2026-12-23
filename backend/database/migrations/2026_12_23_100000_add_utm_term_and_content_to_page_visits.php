<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The ad creative, as the ad's URL parameters send it; stored as-is.
        Schema::table('page_visits', function (Blueprint $table) {
            $table->string('utm_term', 191)->nullable()->after('utm_campaign');
            $table->string('utm_content', 191)->nullable()->after('utm_term');
        });
    }

    public function down(): void
    {
        Schema::table('page_visits', function (Blueprint $table) {
            $table->dropColumn(['utm_term', 'utm_content']);
        });
    }
};
