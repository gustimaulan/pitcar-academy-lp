<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Course;
use App\Models\Student;
use App\Services\Ai\StudentTutor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * AI Pitcar Academy inside a class. The answer streams as server-sent events
 * (delta, then done or error), so the student reads it as it is written and
 * the connection never sits idle long enough for a proxy to cut it.
 */
class LearnAiController extends Controller
{
    private const LIST_LIMIT = 50;

    public function show(Request $request, string $slug, StudentTutor $tutor): JsonResponse
    {
        [$student, $course] = $this->access($request, $slug);
        $conversation = $tutor->conversation($student, $course);

        return response()->json([
            'enabled' => $tutor->enabled(),
            'limit' => $tutor->limit(),
            'remaining' => $tutor->remaining($student),
            'motion_limit' => $tutor->motionLimit(),
            'motion_remaining' => $tutor->motionRemaining($student),
            'conversation_id' => $conversation?->id,
            'title' => $conversation?->title,
            'messages' => $conversation ? $this->messages($conversation) : [],
        ]);
    }

    /** The student's chats in this class that have at least one answer, newest first. */
    public function conversations(Request $request, string $slug): JsonResponse
    {
        [$student, $course] = $this->access($request, $slug);
        $done = fn ($q) => $q->where('status', AiMessage::DONE);

        $rooms = AiConversation::where('student_id', $student->id)->where('course_id', $course->id)
            ->whereHas('messages', $done)->withCount(['messages' => $done])
            ->latest('updated_at')->latest('id')->limit(self::LIST_LIMIT)->get();

        return response()->json(['conversations' => $rooms->map(fn (AiConversation $c) => $this->summary($c))->all()]);
    }

    public function conversation(Request $request, string $slug, int $conversation): JsonResponse
    {
        [$student, $course] = $this->access($request, $slug);
        $room = $this->room($student, $course, $conversation);

        return response()->json([...$this->summary($room), 'messages' => $this->messages($room)]);
    }

    public function store(Request $request, string $slug, StudentTutor $tutor): JsonResponse
    {
        [$student, $course] = $this->access($request, $slug);
        $room = $tutor->fresh($student, $course);

        return response()->json(['conversation' => $this->summary($room)], $room->wasRecentlyCreated ? 201 : 200);
    }

    public function rename(Request $request, string $slug, int $conversation): JsonResponse
    {
        [$student, $course] = $this->access($request, $slug);
        $room = $this->room($student, $course, $conversation);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:80'],
        ], [
            'title.required' => 'Tulis nama chatnya dulu.',
            'title.max' => 'Nama chat maksimal 80 karakter.',
        ]);

        // Renaming does not move the chat up the list.
        AiConversation::withoutTimestamps(fn () => $room->update(['title' => str($data['title'])->squish()->toString()]));

        return response()->json(['conversation' => $this->summary($room)]);
    }

    /** Hidden, not erased: its questions still count toward today's limit. */
    public function destroy(Request $request, string $slug, int $conversation): JsonResponse
    {
        [$student, $course] = $this->access($request, $slug);
        $this->room($student, $course, $conversation)->delete();

        return response()->json(['ok' => true]);
    }

    public function ask(Request $request, string $slug, StudentTutor $tutor): StreamedResponse|JsonResponse
    {
        [$student, $course] = $this->access($request, $slug);
        $data = $request->validate([
            'question' => ['required', 'string', 'min:3', 'max:1500'],
            'lesson_id' => ['nullable', 'integer'],
            'conversation_id' => ['nullable', 'integer'],
        ], [
            'question.required' => 'Tulis pertanyaanmu dulu.',
            'question.min' => 'Pertanyaannya terlalu pendek.',
            'question.max' => 'Pertanyaannya terlalu panjang, maksimal 1.500 karakter.',
        ]);

        if (! $tutor->enabled()) {
            return response()->json(['message' => 'AI Pitcar Academy belum aktif. Tanyakan di Diskusi kelas dulu, ya.'], 503);
        }

        if ($tutor->remaining($student) <= 0) {
            return response()->json(['message' => 'Jatah '.$tutor->limit().' pertanyaan hari ini sudah habis. Bisa bertanya lagi besok, atau tanyakan di Diskusi kelas.'], 429);
        }

        $room = isset($data['conversation_id']) ? $this->room($student, $course, (int) $data['conversation_id']) : null;
        $lesson = isset($data['lesson_id']) ? $course->lessons()->whereKey($data['lesson_id'])->first() : null;

        return response()->stream(function () use ($tutor, $student, $course, $data, $lesson, $room) {
            @set_time_limit(180);
            $send = function (string $event, array $payload) {
                echo "event: {$event}\ndata: ".json_encode($payload, JSON_UNESCAPED_UNICODE)."\n\n";
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                flush();
            };

            try {
                $answer = $tutor->ask($student, $course, trim($data['question']), $lesson, fn (string $text) => $send('delta', ['text' => $text]), $room);
                $send('done', [
                    'id' => $answer->id,
                    'text' => $answer->content,
                    'remaining' => $tutor->remaining($student),
                    // Differs from the room asked into when that chat was full.
                    'conversation' => $this->summary($answer->conversation()->withTrashed()->first()),
                ]);
            } catch (Throwable $e) {
                report($e);
                $send('error', ['message' => 'AI Pitcar Academy sedang tidak bisa menjawab. Coba lagi sebentar lagi.']);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=utf-8',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * A short motion that explains one answer, drawn by the page. Made once
     * per answer; each new one counts toward the day's motion limit.
     */
    public function motion(Request $request, string $slug, int $message, StudentTutor $tutor): JsonResponse
    {
        [$student, $course] = $this->access($request, $slug);
        $answer = AiMessage::whereKey($message)->where('role', 'assistant')->where('status', AiMessage::DONE)
            ->whereHas('conversation', fn ($q) => $q->where('student_id', $student->id)->where('course_id', $course->id))
            ->first();
        abort_if($answer === null, 404, 'Jawaban ini tidak ditemukan. Mungkin chatnya sudah dihapus.');

        if (! $answer->motion) {
            if (! $tutor->enabled()) {
                return response()->json(['message' => 'AI Pitcar Academy belum aktif.'], 503);
            }
            if ($tutor->motionRemaining($student) <= 0) {
                return response()->json(['message' => 'Jatah '.$tutor->motionLimit().' motion hari ini sudah habis. Bisa membuat lagi besok.'], 429);
            }

            try {
                $tutor->motion($answer);
            } catch (\InvalidArgumentException $e) {
                return response()->json(['message' => 'Motion tidak bisa dibuat dari jawaban ini. Coba jawaban lain yang berisi langkah atau penjelasan.'], 422);
            } catch (Throwable $e) {
                report($e);

                return response()->json(['message' => 'Motion gagal dibuat. Coba lagi sebentar lagi.'], 503);
            }
        }

        return response()->json(['motion' => $answer->fresh()->motion, 'motion_remaining' => $tutor->motionRemaining($student)]);
    }

    /** Starts a new conversation; the old one stays in the list. Kept for older pages. */
    public function reset(Request $request, string $slug, StudentTutor $tutor): JsonResponse
    {
        [$student, $course] = $this->access($request, $slug);
        $tutor->fresh($student, $course);

        return response()->json(['ok' => true]);
    }

    /** @return array{id: int, title: ?string, updated_at: ?string, message_count: int} */
    private function summary(AiConversation $conversation): array
    {
        return [
            'id' => $conversation->id,
            'title' => $conversation->title,
            'updated_at' => $conversation->updated_at?->toIso8601String(),
            'message_count' => $conversation->messages_count ?? $conversation->messages()->where('status', AiMessage::DONE)->count(),
        ];
    }

    /** One of the student's own chats in this class; anyone else's is a 404. */
    private function room(Student $student, Course $course, int $id): AiConversation
    {
        $room = AiConversation::whereKey($id)->where('student_id', $student->id)->where('course_id', $course->id)->first();
        abort_if($room === null, 404, 'Chat ini tidak ditemukan. Mungkin sudah dihapus.');

        return $room;
    }

    private function messages(AiConversation $conversation): array
    {
        return $conversation->messages()->where('status', AiMessage::DONE)->get()
            ->map(fn (AiMessage $m) => ['id' => $m->id, 'role' => $m->role, 'text' => StudentTutor::shown($m), 'motion' => $m->motion])
            ->all();
    }

    /** @return array{0: Student, 1: Course} */
    private function access(Request $request, string $slug): array
    {
        $student = $request->attributes->get('student');
        $course = Course::where('slug', $slug)->firstOrFail();
        abort_unless($student->hasAccessTo($course), 403, 'Kamu belum punya akses ke kelas ini.');

        return [$student, $course];
    }
}
