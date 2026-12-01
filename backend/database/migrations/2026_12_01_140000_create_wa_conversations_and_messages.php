<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per customer phone number that chats with the academy's WhatsApp.
        // Purely additive: nothing existing is touched, and the AI switch is off by default.
        Schema::create('wa_conversations', function (Blueprint $table) {
            $table->id();
            $table->string('phone', 24)->unique(); // digits only, as WhatsApp reports it (wa_id)
            $table->string('name')->nullable();
            $table->string('phone_number_id', 24)->nullable(); // our WhatsApp number, from the webhook
            $table->string('kirim_conversation_id', 40)->nullable();
            $table->string('kirim_contact_id', 40)->nullable();
            $table->foreignId('lead_id')->nullable()->constrained('leads')->nullOnDelete();

            $table->timestamp('last_inbound_at')->nullable(); // the 24 hour service window runs from here
            $table->timestamp('last_message_at')->nullable()->index();
            $table->string('last_message_preview', 200)->nullable();

            // Handed to the team: the AI stays silent until someone releases it.
            $table->timestamp('handed_off_at')->nullable()->index();
            $table->string('handoff_reason', 60)->nullable();
            $table->text('handoff_summary')->nullable();
            $table->timestamp('handoff_label_at')->nullable(); // when the kirimdev label was attached; null = not yet / failed

            // Paused by hand from the panel.
            $table->timestamp('ai_paused_at')->nullable();
            $table->foreignId('ai_paused_by')->nullable()->constrained('users')->nullOnDelete();

            // Last time someone from the team wrote in this chat (dashboard or phone app).
            $table->timestamp('human_replied_at')->nullable();
            // Last time we asked the customer to write instead of sending media.
            $table->timestamp('media_notice_at')->nullable();

            $table->timestamps();
        });

        Schema::create('wa_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('wa_conversation_id')->constrained('wa_conversations')->cascadeOnDelete();
            $table->string('direction', 3); // in | out
            $table->string('sender', 12); // customer | ai | team | system
            $table->string('type', 24)->default('text');
            $table->text('body')->nullable();
            $table->text('media_url')->nullable();

            // wamid.*, unique: the dedupe key for webhook retries. Null until known for our own sends.
            $table->string('provider_id', 191)->nullable()->unique();
            $table->string('kirim_id', 40)->nullable()->index(); // msg_*, returned when we send
            $table->string('source', 24)->nullable(); // api | dashboard | app | broadcast ...
            $table->string('status', 16)->nullable(); // received | queued | sent | delivered | read | failed
            $table->text('error')->nullable();
            $table->string('intent', 40)->nullable();

            $table->timestamp('sent_at')->nullable(); // when WhatsApp says it happened
            $table->timestamp('processed_at')->nullable(); // inbound: the AI has looked at it

            $table->string('model', 60)->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedInteger('cache_read_tokens')->default(0);
            $table->unsignedInteger('cache_write_tokens')->default(0);

            $table->timestamps();

            $table->index(['wa_conversation_id', 'sent_at']);
            $table->index(['sender', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_messages');
        Schema::dropIfExists('wa_conversations');
    }
};
