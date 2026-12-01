<?php

namespace App\Services\WhatsAppAi;

use App\Models\User;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Services\Kirimdev\KirimdevClient;
use App\Services\Lms\TeamAlerts;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Gives a chat to the team and takes it back. Order matters: the flag is saved
 * first, so the AI is silent even if the notice, the label or the bell fails.
 * Each of those three is tried on its own and failures are logged, never thrown.
 */
class Handoff
{
    public const REASON_LABELS = [
        'komplain' => 'komplain',
        'refund' => 'refund atau pembatalan',
        'minta_cs' => 'minta bicara dengan tim',
        'pembayaran_bermasalah' => 'masalah pembayaran atau akses',
        'konsultasi_offline' => 'konsultasi pelatihan offline',
        'di_luar_topik' => 'di luar topik',
        'tidak_yakin' => 'AI tidak yakin jawabannya',
        'media' => 'mengirim gambar atau suara',
        'batas_ai' => 'batas biaya AI tercapai',
        'ai_error' => 'AI sedang gangguan',
        'lainnya' => 'perlu bantuan',
    ];

    public function __construct(private Sender $sender, private KirimdevClient $kirimdev, private TeamAlerts $alerts) {}

    /** @param  array<string, mixed>  $usage  model and token columns of the AI call that decided this, kept on the notice for the cost guard */
    public function perform(WaConversation $conversation, string $reason, ?string $summary = null, array $usage = [], bool $notify = true): void
    {
        $conversation->refresh();

        if ($conversation->isHandedOff()) {
            return;
        }

        $conversation->forceFill([
            'handed_off_at' => now(),
            'handoff_reason' => $reason,
            'handoff_summary' => $summary !== null ? mb_substr(trim($summary), 0, 1000) : null,
        ])->save();

        Log::info('wa_ai.handoff', ['conversation' => $conversation->id, 'reason' => $reason]);

        if ($notify) {
            $this->tell($conversation, $usage);
        }

        $this->label($conversation);
        $this->alerts->whatsappHandoff($conversation);
    }

    /** "Kembalikan ke AI": the AI answers this chat again from the next customer message. */
    public function release(WaConversation $conversation, ?User $by = null): void
    {
        $wasLabelled = $conversation->handoff_label_at !== null;

        $conversation->forceFill([
            'handed_off_at' => null,
            'handoff_reason' => null,
            'handoff_summary' => null,
            'handoff_label_at' => null,
            'ai_paused_at' => null,
            'ai_paused_by' => null,
            'human_replied_at' => null,
        ])->save();

        Log::info('wa_ai.released', ['conversation' => $conversation->id, 'by' => $by?->id]);

        if ($wasLabelled) {
            $this->unlabel($conversation);
        }
    }

    public function pause(WaConversation $conversation, ?User $by = null): void
    {
        $conversation->forceFill(['ai_paused_at' => now(), 'ai_paused_by' => $by?->id])->save();
    }

    public function resume(WaConversation $conversation): void
    {
        $conversation->forceFill(['ai_paused_at' => null, 'ai_paused_by' => null])->save();
    }

    private function tell(WaConversation $conversation, array $usage): void
    {
        try {
            $notice = $this->sender->queue($conversation, Settings::handoffMessage(), WaMessage::SYSTEM, 'handoff', $usage);
            $this->sender->deliver($notice);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function label(WaConversation $conversation): void
    {
        $name = Settings::handoffLabel();

        try {
            $contactId = $conversation->kirim_contact_id ?: $this->kirimdev->contactIdForPhone($conversation->phone, $conversation->phone_number_id);

            if ($contactId === null) {
                Log::warning('wa_ai.label_no_contact', ['conversation' => $conversation->id]);

                return;
            }

            // A cached label id goes stale if someone deletes the label in kirimdev; look it up once more then.
            for ($try = 0; $try < 2; $try++) {
                $labelId = $this->kirimdev->labelId($name);

                if ($labelId === null) {
                    break;
                }

                $result = $this->kirimdev->attachContactLabel($contactId, $labelId, $conversation->phone_number_id);

                if ($result['ok']) {
                    $conversation->forceFill(['kirim_contact_id' => $contactId, 'handoff_label_at' => now()])->save();

                    return;
                }

                $this->kirimdev->forgetLabel($name);
            }

            Log::warning('wa_ai.label_failed', ['conversation' => $conversation->id, 'label' => $name]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function unlabel(WaConversation $conversation): void
    {
        try {
            $contactId = $conversation->kirim_contact_id;
            $labelId = $this->kirimdev->labelId(Settings::handoffLabel());

            if ($contactId && $labelId) {
                $this->kirimdev->detachContactLabel($contactId, $labelId, $conversation->phone_number_id);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
