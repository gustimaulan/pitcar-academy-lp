<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per Pitcar branch. A branch is one Tebar workspace (profile);
        // adding a branch is adding a row here, from the panel.
        Schema::create('csbot_branches', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('slug', 100)->unique();
            $table->string('tebar_profile_id', 64)->nullable()->unique();
            $table->boolean('is_active')->default(false);
            // draft: the bot writes its decision down and sends nothing. live: it sends.
            $table->string('mode', 10)->default('draft');
            $table->text('knowledge')->nullable();
            $table->string('cs_whatsapp', 30)->nullable();
            $table->timestamps();
        });

        // Every comment and DM the bot has seen. (kind, tebar_id) is unique, so
        // polling twice, or polling next to a webhook later, never duplicates work.
        Schema::create('csbot_inbound', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('csbot_branches')->cascadeOnDelete();
            $table->string('kind', 10);
            $table->string('tebar_id', 120);
            $table->string('conversation_id', 64)->nullable();
            $table->string('account_id', 64)->nullable();
            $table->string('account_username', 100)->nullable();
            $table->string('platform', 20)->nullable();
            $table->string('author_username', 100)->nullable();
            $table->string('author_name', 150)->nullable();
            $table->text('text')->nullable();
            $table->json('context')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->string('status', 20)->default('pending');
            $table->string('skip_reason', 40)->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['kind', 'tebar_id']);
            $table->index(['branch_id', 'status']);
            $table->index(['conversation_id']);
        });

        // What the bot decided for an inbound row, what it cost, and whether it went out.
        Schema::create('csbot_replies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inbound_id')->constrained('csbot_inbound')->cascadeOnDelete();
            $table->string('action', 20);
            $table->string('category', 20)->nullable();
            $table->text('text')->nullable();
            $table->string('reason', 500)->nullable();
            $table->decimal('confidence', 3, 2)->nullable();
            $table->string('model', 60)->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedInteger('cache_read_tokens')->default(0);
            $table->unsignedInteger('cache_write_tokens')->default(0);
            $table->string('mode', 10);
            $table->timestamp('sent_at')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamps();

            $table->index(['mode', 'sent_at']);
        });

        // Messages given to the branch's CS, until someone marks them done.
        Schema::create('csbot_handoffs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inbound_id')->unique()->constrained('csbot_inbound')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('csbot_branches')->cascadeOnDelete();
            $table->string('reason', 40);
            $table->string('summary', 1000)->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('wa_sent_at')->nullable();
            $table->timestamps();

            $table->index(['branch_id', 'resolved_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('csbot_handoffs');
        Schema::dropIfExists('csbot_replies');
        Schema::dropIfExists('csbot_inbound');
        Schema::dropIfExists('csbot_branches');
    }
};
