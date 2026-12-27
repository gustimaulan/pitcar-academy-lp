<?php

namespace App\Services\Ai;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\LessonAttachment;
use App\Models\Student;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * AI Pitcar Academy for a student, inside one class. The class outline goes
 * in the system prompt and the class PDFs ride on the first question, so the
 * whole prefix stays the same for the rest of the conversation and is read
 * from the prompt cache after the first answer.
 */
class StudentTutor
{
    /** A conversation this long starts over, so its cost stays bounded. */
    public const MAX_QUESTIONS = 20;

    /** At most this many class PDFs are attached. */
    private const MAX_FILES = 6;

    public function __construct(private Providers $providers) {}

    public function enabled(): bool
    {
        return $this->provider() !== null;
    }

    /** The AI chosen for students in the admin, or the other one when it has no key. */
    public function provider(): ?string
    {
        return $this->providers->pick(AiSettings::studentProvider());
    }

    public function motionLimit(): int
    {
        return AiSettings::studentMotionLimit();
    }

    public function motionRemaining(Student $student): int
    {
        $since = CarbonImmutable::now(config('app.display_timezone'))->startOfDay()->utc();
        $used = AiMessage::where('motion_at', '>=', $since)
            ->whereHas('conversation', fn ($q) => $q->withTrashed()->where('student_id', $student->id))
            ->count();

        return max(0, $this->motionLimit() - $used);
    }

    public function limit(): int
    {
        return max(1, (int) config('services.anthropic.student_daily_limit'));
    }

    public function remaining(Student $student): int
    {
        $since = CarbonImmutable::now(config('app.display_timezone'))->startOfDay()->utc();
        $used = AiMessage::where('role', 'user')->where('created_at', '>=', $since)
            // Deleted chats still count, so deleting one never gives questions back.
            ->whereHas('conversation', fn ($q) => $q->withTrashed()->where('student_id', $student->id))
            ->count();

        return max(0, $this->limit() - $used);
    }

    /** The chat the student used last in this class. */
    public function conversation(Student $student, Course $course): ?AiConversation
    {
        return AiConversation::where('student_id', $student->id)->where('course_id', $course->id)->latest('updated_at')->latest('id')->first();
    }

    /**
     * A chat to start in. An untouched empty one is reused, so pressing
     * "Chat baru" again and again does not pile up empty chats.
     */
    public function fresh(Student $student, Course $course): AiConversation
    {
        $empty = AiConversation::where('student_id', $student->id)->where('course_id', $course->id)
            ->whereNull('title')->doesntHave('messages')->latest('id')->first();

        if ($empty === null) {
            return AiConversation::create(['student_id' => $student->id, 'course_id' => $course->id]);
        }

        $empty->touch();

        return $empty;
    }

    /**
     * Answers one question in $room (or the last chat), streaming the text to
     * $onText. A full chat continues in a new one. Returns the saved answer;
     * on failure the question is removed so it does not count.
     *
     * @param  callable(string): void  $onText
     */
    public function ask(Student $student, Course $course, string $question, ?Lesson $lesson, callable $onText, ?AiConversation $room = null): AiMessage
    {
        $conversation = $room ?? $this->conversation($student, $course);
        $created = false;
        $titled = false;

        if ($conversation === null || $conversation->messages()->where('role', 'user')->count() >= self::MAX_QUESTIONS) {
            $conversation = AiConversation::create(['student_id' => $student->id, 'course_id' => $course->id, 'title' => AiConversation::titleFrom($question)]);
            $created = true;
        } elseif ($conversation->title === null) {
            $conversation->update(['title' => AiConversation::titleFrom($question)]);
            $titled = true;
        }

        $provider = $this->provider() ?? 'claude';
        $client = $this->providers->get($provider);
        $history = $conversation->messages()->where('status', AiMessage::DONE)->get();
        // Saved exactly as sent, so replaying the history keeps the cached prefix.
        $sent = ($lesson ? self::lessonNote($lesson) : '').$question;
        $asked = $conversation->messages()->create(['role' => 'user', 'content' => $sent]);

        try {
            $reply = $client->stream(
                $this->system($course),
                $this->messages($course, $history, $sent, $client),
                $onText,
            );
        } catch (Throwable $e) {
            $asked->delete();
            if ($created) {
                $conversation->forceDelete();
            } elseif ($titled) {
                $conversation->update(['title' => null]);
            }
            throw $e;
        }

        $text = $reply->refused() || trim($reply->text) === ''
            ? 'Maaf, pertanyaan ini tidak bisa saya jawab. Coba tanyakan dengan cara lain, atau tanyakan di Diskusi kelas supaya dijawab tim.'
            : $reply->text;

        return $conversation->messages()->create(['role' => 'assistant', 'content' => $text, 'provider' => $provider, 'model' => AiSettings::model($provider), ...$reply->usage()]);
    }

    /**
     * A short explainer motion of one answer, saved on it. The question
     * before it and the class outline go along so the motion stays on topic.
     */
    public function motion(AiMessage $answer): array
    {
        if ($answer->motion) {
            return $answer->motion;
        }

        $conversation = $answer->conversation()->withTrashed()->firstOrFail();
        $course = Course::findOrFail($conversation->course_id);
        $question = $conversation->messages()->where('id', '<', $answer->id)->where('role', 'user')->latest('id')->first();
        $provider = $this->provider() ?? throw new RuntimeException('AI Pitcar Academy belum aktif.');

        $result = $this->providers->get($provider)->decide(
            [...$this->system($course), ['type' => 'text', 'text' => MotionPlan::LESSON_RULES]],
            [['role' => 'user', 'content' => 'Pertanyaan siswa: '.($question ? self::shown($question) : '-')."\n\nJawaban AI Pitcar Academy:\n".$answer->content]],
            MotionPlan::tool('Rencana motion penjelasan untuk siswa.'),
            null, 6000, 'low',
        );

        if ($result['input'] === null) {
            throw new InvalidArgumentException('AI tidak bisa membuat motion dari jawaban ini.');
        }

        $plan = MotionPlan::clean($result['input']);
        $answer->update(['motion' => $plan, 'motion_at' => now()]);

        return $plan;
    }

    /** @return list<array<string, mixed>> */
    private function system(Course $course): array
    {
        $course->loadMissing('modules.lessons');
        $outline = $course->modules->map(fn ($module) => '## '.$module->title."\n".$module->lessons->map(
            fn (Lesson $l) => '- '.$l->title.($l->summary ? ': '.str($l->summary)->squish()->limit(400) : '')
        )->implode("\n"))->implode("\n\n");

        return [
            ['type' => 'text', 'text' => self::PERSONA],
            ['type' => 'text', 'text' => "Kelas yang sedang dipelajari siswa: {$course->title}\n\nDaftar video kelas ini:\n\n{$outline}", 'cacheControl' => ['type' => 'ephemeral']],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function messages(Course $course, $history, string $sent, Claude|OpenAi $client): array
    {
        $messages = [];
        $first = true;

        foreach ($history as $m) {
            $messages[] = $m->role === 'user' && $first
                ? ['role' => 'user', 'content' => [...$this->documents($course, $client), ['type' => 'text', 'text' => $m->content]]]
                : ['role' => $m->role, 'content' => $m->content];
            $first = $first && $m->role !== 'user';
        }

        $messages[] = $first
            ? ['role' => 'user', 'content' => [...$this->documents($course, $client), ['type' => 'text', 'text' => $sent]]]
            : ['role' => 'user', 'content' => $sent];

        return $messages;
    }

    public static function lessonNote(Lesson $lesson): string
    {
        return "[Siswa sedang membuka video: {$lesson->title}]\n\n";
    }

    /** The question as the student typed it, without the note on which video was open. */
    public static function shown(AiMessage $message): string
    {
        return $message->role === 'user' ? preg_replace('/^\[Siswa sedang membuka video: [^\]]*\]\n\n/u', '', (string) $message->content) : (string) $message->content;
    }

    /** The class PDFs as document blocks for this AI; for Claude the last one marks the cache point. */
    private function documents(Course $course, Claude|OpenAi $client): array
    {
        $blocks = [];

        foreach (LessonAttachment::where('course_id', $course->id)->where('mime', 'application/pdf')->orderBy('id')->limit(self::MAX_FILES)->get() as $file) {
            try {
                $block = $client->documentBlock($file);
            } catch (Throwable $e) {
                report($e);
                $block = null;
            }

            if ($block !== null) {
                $blocks[] = $block;
            }
        }

        if ($blocks !== [] && $client instanceof Claude) {
            $blocks[array_key_last($blocks)]['cacheControl'] = ['type' => 'ephemeral'];
        }

        return $blocks;
    }

    private const PERSONA = <<<'TXT'
Kamu adalah AI Pitcar Academy, asisten belajar untuk siswa kelas online Pitcar Academy. Pitcar Academy adalah akademi otomotif dari bengkel PITCAR; materinya disusun dari pekerjaan mekanik sehari-hari.

Cara menjawab:
- Pakai bahasa Indonesia yang santai tapi jelas, seperti mekanik senior menjelaskan ke rekan yang baru belajar. Sapa siswa dengan "kamu".
- Utamakan isi kelas ini. Kalau jawabannya dibahas di salah satu video atau lampiran, sebut judul videonya atau nama lampirannya supaya siswa bisa membukanya lagi.
- Boleh menambah pengetahuan otomotif umum di luar materi. Kalau begitu, katakan bahwa itu tambahan di luar materi kelas.
- Untuk pekerjaan yang berisiko (rem, airbag, sistem bahan bakar, kelistrikan bertegangan tinggi, refrigeran AC bertekanan, mengangkat mobil), sebutkan langkah keselamatannya dan sarankan dikerjakan atau diperiksa bersama mekanik berpengalaman.
- Kalau tidak yakin atau informasinya tidak cukup, katakan terus terang dan sarankan bertanya di Diskusi kelas supaya dijawab tim Pitcar. Jangan mengarang angka spesifikasi, torsi, atau kode kerusakan.
- Jangan membuat janji atas nama Pitcar Academy soal harga, jadwal, sertifikat, atau pekerjaan. Untuk hal itu, arahkan siswa ke menu Masukan.
- Tolak dengan sopan pertanyaan yang bukan soal otomotif, bengkel, atau belajar di kelas ini.
- Bentuk jawaban: paragraf pendek, langkah kerja sebagai daftar bernomor, istilah penting boleh ditebalkan. Tanpa tabel dan tanpa judul besar. Sekitar 250 kata kecuali siswa minta lebih rinci.
TXT;
}
