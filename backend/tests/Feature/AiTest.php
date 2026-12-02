<?php

namespace Tests\Feature;

use App\Enums\CourseStatus;
use App\Enums\EnrollmentSource;
use App\Enums\UserRole;
use App\Filament\Pages\AiAssistant;
use App\Jobs\AnswerAdminQuestion;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\Lesson;
use App\Models\LessonAttachment;
use App\Models\McpToken;
use App\Models\Student;
use App\Models\User;
use App\Services\Ai\AdminAssistant;
use App\Services\Ai\BusinessTools;
use App\Services\Ai\Claude;
use App\Services\Ai\Reply;
use App\Services\Ai\StudentTutor;
use App\Services\Lms\StudentSessions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class AiTest extends TestCase
{
    use RefreshDatabase;

    private FakeClaude $claude;

    private Course $course;

    private Lesson $lesson;

    protected function setUp(): void
    {
        parent::setUp();
        $this->claude = new FakeClaude;
        $this->app->instance(Claude::class, $this->claude);
        config(['services.anthropic.student_daily_limit' => 2]);

        $this->course = Course::create(['title' => 'Kelas AC Mobil', 'slug' => 'kelas-online-ac', 'price' => 149000, 'status' => CourseStatus::Published]);
        $module = CourseModule::create(['course_id' => $this->course->id, 'title' => 'Dasar', 'sort' => 1]);
        $this->lesson = Lesson::create(['course_module_id' => $module->id, 'title' => 'Cara kerja kompresor', 'summary' => 'Siklus refrigeran.', 'sort' => 1]);
        LessonAttachment::create(['course_id' => $this->course->id, 'name' => 'Modul AC.pdf', 'path' => 'x.pdf', 'mime' => 'application/pdf', 'size' => 100]);
    }

    private function student(bool $enrolled = true): Student
    {
        $student = Student::create(['name' => 'Budi', 'email' => 'budi'.uniqid().'@example.test']);
        if ($enrolled) {
            $student->enrollments()->create(['course_id' => $this->course->id, 'source' => EnrollmentSource::Manual, 'granted_at' => now()]);
        }

        return $student;
    }

    private function as(Student $student): array
    {
        return ['Authorization' => 'Bearer '.app(StudentSessions::class)->start($student)];
    }

    public function test_a_student_gets_a_streamed_answer_grounded_on_the_class(): void
    {
        $budi = $this->student();

        $this->getJson('/api/learn/courses/kelas-online-ac/ai', $this->as($budi))
            ->assertOk()->assertJson(['enabled' => true, 'limit' => 2, 'remaining' => 2, 'messages' => []]);

        $stream = $this->post('/api/learn/courses/kelas-online-ac/ai', ['question' => 'Kenapa freon harus divakum?', 'lesson_id' => $this->lesson->id], $this->as($budi))
            ->assertOk()->streamedContent();

        $this->assertStringContainsString("event: delta\ndata: {\"text\":\"Karena \"}", $stream);
        $this->assertStringContainsString('"remaining":1', $stream);

        // The outline is in the system prompt; the PDF rides on the first question only.
        $first = $this->claude->calls[0];
        $this->assertStringContainsString('Cara kerja kompresor: Siklus refrigeran.', $first['system'][1]['text']);
        $this->assertSame('file_test', $first['messages'][0]['content'][0]['source']['fileID']);
        $this->assertStringContainsString('[Siswa sedang membuka video: Cara kerja kompresor]', $first['messages'][0]['content'][1]['text']);

        $this->post('/api/learn/courses/kelas-online-ac/ai', ['question' => 'Berapa lama vakumnya?'], $this->as($budi))->assertOk()->streamedContent();
        $second = $this->claude->calls[1];
        $this->assertSame($first['messages'][0], $second['messages'][0], 'history replays byte for byte, so the cache prefix holds');
        $this->assertSame('Karena udara dan air merusak sistem.', $second['messages'][1]['content']);
        $this->assertSame('Berapa lama vakumnya?', $second['messages'][2]['content']);

        $this->getJson('/api/learn/courses/kelas-online-ac/ai', $this->as($budi))
            ->assertJsonPath('remaining', 0)
            ->assertJsonPath('messages.0.text', 'Kenapa freon harus divakum?')
            ->assertJsonCount(4, 'messages');

        $this->postJson('/api/learn/courses/kelas-online-ac/ai', ['question' => 'Satu lagi?'], $this->as($budi))->assertStatus(429);
    }

    public function test_a_failed_answer_does_not_use_up_the_daily_limit(): void
    {
        $budi = $this->student();
        $this->claude->fail = true;

        $stream = $this->post('/api/learn/courses/kelas-online-ac/ai', ['question' => 'Halo AI?'], $this->as($budi))->streamedContent();

        $this->assertStringContainsString('event: error', $stream);
        $this->assertSame(0, AiMessage::count());
        $this->getJson('/api/learn/courses/kelas-online-ac/ai', $this->as($budi))->assertJsonPath('remaining', 2);
    }

    public function test_the_ai_needs_the_class_and_a_key(): void
    {
        $this->postJson('/api/learn/courses/kelas-online-ac/ai', ['question' => 'Halo AI?'], $this->as($this->student(enrolled: false)))->assertForbidden();

        $this->claude->on = false;
        $this->postJson('/api/learn/courses/kelas-online-ac/ai', ['question' => 'Halo AI?'], $this->as($this->student()))
            ->assertStatus(503)->assertJsonPath('message', 'AI Pitcar Academy belum aktif. Tanyakan di Diskusi kelas dulu, ya.');
    }

    public function test_a_new_conversation_starts_empty(): void
    {
        $budi = $this->student();
        $this->post('/api/learn/courses/kelas-online-ac/ai', ['question' => 'Halo AI?'], $this->as($budi))->streamedContent();
        $this->postJson('/api/learn/courses/kelas-online-ac/ai/new', [], $this->as($budi))->assertOk();

        $this->getJson('/api/learn/courses/kelas-online-ac/ai', $this->as($budi))->assertJsonCount(0, 'messages')->assertJsonPath('remaining', 1);
    }

    /** Asks over the stream and returns the payload of the done event. */
    private function askInto(Student $student, string $question, ?int $room = null): array
    {
        $stream = $this->post('/api/learn/courses/kelas-online-ac/ai', ['question' => $question, 'conversation_id' => $room], $this->as($student))
            ->assertOk()->streamedContent();
        $this->assertSame(1, preg_match('/^event: done\ndata: (.*)$/m', $stream, $m), $stream);

        return json_decode($m[1], true);
    }

    public function test_chats_are_listed_newest_first_and_titled_from_the_first_question(): void
    {
        config(['services.anthropic.student_daily_limit' => 10]);
        $budi = $this->student();
        $base = '/api/learn/courses/kelas-online-ac/ai/conversations';

        $this->getJson($base, $this->as($budi))->assertOk()->assertExactJson(['conversations' => []]);

        // A new chat is created only on request, and pressing it twice reuses the empty one.
        $first = $this->postJson($base, [], $this->as($budi))->assertCreated()->json('conversation.id');
        $this->postJson($base, [], $this->as($budi))->assertOk()->assertJsonPath('conversation.id', $first);
        $this->getJson($base, $this->as($budi))->assertJsonCount(0, 'conversations');

        $done = $this->askInto($budi, 'Kenapa freon harus divakum sebelum diisi ulang dan berapa lama waktu vakumnya yang benar?', $first);
        $this->assertSame($first, $done['conversation']['id']);
        $this->assertSame('Kenapa freon harus divakum sebelum diisi ulang dan berapa…', $done['conversation']['title']);
        $this->assertSame(2, $done['conversation']['message_count']);

        $this->travel(1)->minute();
        $second = $this->postJson($base, [], $this->as($budi))->assertCreated()->json('conversation.id');
        $this->askInto($budi, 'Apa itu kompresor?', $second);

        $this->getJson($base, $this->as($budi))
            ->assertJsonCount(2, 'conversations')
            ->assertJsonPath('conversations.0.id', $second)
            ->assertJsonPath('conversations.0.title', 'Apa itu kompresor?')
            ->assertJsonPath('conversations.1.id', $first)
            ->assertJsonPath('conversations.1.message_count', 2);

        $this->getJson("{$base}/{$first}", $this->as($budi))->assertOk()
            ->assertJsonPath('id', $first)
            ->assertJsonPath('messages.0.text', 'Kenapa freon harus divakum sebelum diisi ulang dan berapa lama waktu vakumnya yang benar?')
            ->assertJsonCount(2, 'messages');
    }

    public function test_a_question_goes_to_the_chat_it_names(): void
    {
        config(['services.anthropic.student_daily_limit' => 10]);
        $budi = $this->student();
        $older = $this->askInto($budi, 'Pertanyaan lama soal vakum')['conversation']['id'];
        $this->travel(1)->minute();
        $newer = $this->postJson('/api/learn/courses/kelas-online-ac/ai/conversations', [], $this->as($budi))->json('conversation.id');
        $this->askInto($budi, 'Pertanyaan baru soal kompresor', $newer);
        $this->travel(1)->minute();

        $done = $this->askInto($budi, 'Lanjut soal vakum', $older);

        $this->assertSame($older, $done['conversation']['id']);
        $this->assertSame(4, $done['conversation']['message_count']);
        $sent = end($this->claude->calls)['messages'];
        $this->assertCount(3, $sent, 'only the history of the chat asked into is sent');
        $this->assertSame('Pertanyaan lama soal vakum', $sent[0]['content'][1]['text']);
        $this->assertSame('Lanjut soal vakum', $sent[2]['content']);
        $this->assertSame(2, AiMessage::where('conversation_id', $newer)->count());

        // The legacy endpoints follow the chat used last.
        $this->getJson('/api/learn/courses/kelas-online-ac/ai', $this->as($budi))
            ->assertJsonPath('conversation_id', $older)->assertJsonCount(4, 'messages');
        $this->post('/api/learn/courses/kelas-online-ac/ai', ['question' => 'Tanpa nomor chat'], $this->as($budi))->assertOk()->streamedContent();
        $this->assertSame(6, AiMessage::where('conversation_id', $older)->count());
    }

    public function test_a_student_cannot_reach_someone_elses_chat(): void
    {
        $budi = $this->student();
        $sari = $this->student();
        $room = $this->askInto($budi, 'Rahasia Budi')['conversation']['id'];
        $url = "/api/learn/courses/kelas-online-ac/ai/conversations/{$room}";

        $this->getJson($url, $this->as($sari))->assertNotFound();
        $this->patchJson($url, ['title' => 'Punya Sari'], $this->as($sari))->assertNotFound();
        $this->deleteJson($url, [], $this->as($sari))->assertNotFound();
        $this->postJson('/api/learn/courses/kelas-online-ac/ai', ['question' => 'Masuk ke chat Budi?', 'conversation_id' => $room], $this->as($sari))->assertNotFound();
        $this->getJson('/api/learn/courses/kelas-online-ac/ai/conversations', $this->as($sari))->assertJsonCount(0, 'conversations');

        $this->getJson($url, $this->as($this->student(enrolled: false)))->assertForbidden();
        $this->assertSame('Rahasia Budi', AiConversation::find($room)->title);
        $this->assertSame(2, AiMessage::count());
    }

    public function test_a_chat_can_be_renamed_and_keeps_its_name(): void
    {
        config(['services.anthropic.student_daily_limit' => 10]);
        $budi = $this->student();
        $room = $this->postJson('/api/learn/courses/kelas-online-ac/ai/conversations', [], $this->as($budi))->json('conversation.id');
        $url = "/api/learn/courses/kelas-online-ac/ai/conversations/{$room}";

        $this->patchJson($url, ['title' => '   '], $this->as($budi))->assertUnprocessable()->assertJsonPath('errors.title.0', 'Tulis nama chatnya dulu.');
        $this->patchJson($url, ['title' => str_repeat('a', 81)], $this->as($budi))->assertUnprocessable();
        $this->patchJson($url, ['title' => '  Vakum   AC  '], $this->as($budi))->assertOk()->assertJsonPath('conversation.title', 'Vakum AC');

        // A name given before the first question is not replaced by it.
        $this->assertSame('Vakum AC', $this->askInto($budi, 'Berapa lama vakum?', $room)['conversation']['title']);
        $this->patchJson($url, ['title' => 'Vakum dan isi freon'], $this->as($budi))->assertOk();
        $this->askInto($budi, 'Lalu isi freonnya?', $room);
        $this->getJson($url, $this->as($budi))->assertJsonPath('title', 'Vakum dan isi freon');
    }

    public function test_deleting_a_chat_hides_it_but_keeps_the_daily_count(): void
    {
        $budi = $this->student();
        $room = $this->askInto($budi, 'Halo AI?')['conversation']['id'];
        $url = "/api/learn/courses/kelas-online-ac/ai/conversations/{$room}";

        $this->deleteJson($url, [], $this->as($budi))->assertOk();

        $this->getJson($url, $this->as($budi))->assertNotFound();
        $this->getJson('/api/learn/courses/kelas-online-ac/ai/conversations', $this->as($budi))->assertJsonCount(0, 'conversations');
        $this->getJson('/api/learn/courses/kelas-online-ac/ai', $this->as($budi))
            ->assertJsonPath('remaining', 1)->assertJsonPath('conversation_id', null)->assertJsonCount(0, 'messages');
        $this->postJson('/api/learn/courses/kelas-online-ac/ai', ['question' => 'Masih ada?', 'conversation_id' => $room], $this->as($budi))->assertNotFound();
        $this->assertSoftDeleted('ai_conversations', ['id' => $room]);
    }

    public function test_a_full_chat_continues_in_a_new_one(): void
    {
        config(['services.anthropic.student_daily_limit' => 50]);
        $budi = $this->student();
        $room = AiConversation::create(['student_id' => $budi->id, 'course_id' => $this->course->id, 'title' => 'Penuh']);
        for ($i = 0; $i < StudentTutor::MAX_QUESTIONS; $i++) {
            $room->messages()->create(['role' => 'user', 'content' => "Tanya {$i}"]);
            $room->messages()->create(['role' => 'assistant', 'content' => "Jawab {$i}"]);
        }

        $done = $this->askInto($budi, 'Satu lagi', $room->id);

        $this->assertNotSame($room->id, $done['conversation']['id']);
        $this->assertSame('Satu lagi', $done['conversation']['title']);
        $this->assertSame(40, $room->messages()->count());
    }

    public function test_a_failed_first_question_leaves_the_new_chat_untitled(): void
    {
        $budi = $this->student();
        $room = $this->postJson('/api/learn/courses/kelas-online-ac/ai/conversations', [], $this->as($budi))->json('conversation.id');
        $this->claude->fail = true;

        $this->post('/api/learn/courses/kelas-online-ac/ai', ['question' => 'Halo AI?', 'conversation_id' => $room], $this->as($budi))->streamedContent();

        $this->assertNull(AiConversation::find($room)->title);
        $this->assertSame(0, AiMessage::count());
        $this->postJson('/api/learn/courses/kelas-online-ac/ai/conversations', [], $this->as($budi))->assertJsonPath('conversation.id', $room);
    }

    public function test_the_admin_assistant_answers_on_the_queue_with_tools(): void
    {
        Filament::setCurrentPanel('admin');
        Queue::fake();
        $this->actingAs(User::factory()->create(['role' => UserRole::Manager, 'is_active' => true]));

        $page = Livewire::test(AiAssistant::class)->set('question', 'Berapa kelas yang ada?')->call('ask')->assertHasNoErrors();
        Queue::assertPushed(AnswerAdminQuestion::class);

        $pending = AiMessage::where('status', AiMessage::PENDING)->firstOrFail();
        (new AnswerAdminQuestion($pending->id))->handle(app(AdminAssistant::class));

        $this->assertSame(AiMessage::DONE, $pending->fresh()->status);
        $this->assertSame('Ada 1 kelas: Kelas AC Mobil.', $pending->fresh()->content);
        $this->assertSame('courses', $this->claude->toolCalls[0][0]);
        $this->assertStringContainsString('"slug":"kelas-online-ac"', $this->claude->toolCalls[0][1]);
        $page->call('$refresh')->assertSee('Ada 1 kelas: Kelas AC Mobil.');
    }

    public function test_consultants_cannot_open_the_admin_assistant(): void
    {
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->create(['role' => UserRole::Consultant, 'is_active' => true]));
        $this->get('/admin/ai-pitcar-academy')->assertForbidden();
    }

    public function test_every_business_tool_returns_json(): void
    {
        $this->student();
        $tools = app(BusinessTools::class);
        $inputs = [
            'courses' => [], 'sales_summary' => [], 'traffic' => ['from' => '2026-11-01', 'to' => '2026-11-20'],
            'orders' => ['status' => 'unpaid'], 'find_student' => ['query' => 'budi'], 'course_students' => ['course' => 'kelas-online-ac', 'filter' => 'not_started'],
            'discussions' => ['filter' => 'recent'], 'student_feedback' => ['kind' => 'reviews'],
            'traffic_trend' => [], 'funnel' => ['by' => 'source'], 'landing_pages' => [], 'visitor_insights' => [],
            'vouchers' => [], 'follow_ups' => [], 'leads' => [],
        ];

        foreach ($tools->definitions() as $def) {
            $json = json_decode($tools->run($def['name'], $inputs[$def['name']]), true);
            $this->assertIsArray($json, $def['name']);
        }

        $this->assertCount(1, json_decode($tools->run('course_students', ['course' => 'AC', 'filter' => 'not_started']), true)['students']);
    }

    public function test_the_mcp_server_needs_a_token_and_lists_read_only_tools(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
        $token = McpToken::issue($admin, 'Laptop');
        $rpc = fn (string $method, array $params = []) => ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params];

        $this->postJson('/mcp', $rpc('tools/list'))->assertUnauthorized();

        $list = $this->postJson('/mcp', $rpc('tools/list'), ['Authorization' => "Bearer {$token}"])->assertOk()->json('result.tools');
        $this->assertCount(15, $list);
        $this->assertTrue(collect($list)->every(fn ($t) => $t['annotations']['readOnlyHint'] === true));
        $this->assertContains('sales_summary', array_column($list, 'name'));

        $call = $this->postJson('/mcp', $rpc('tools/call', ['name' => 'courses', 'arguments' => (object) []]), ['Authorization' => "Bearer {$token}"])->assertOk();
        $this->assertStringContainsString('kelas-online-ac', $call->json('result.content.0.text'));
        $this->assertNotNull(McpToken::first()->last_used_at);

        // The claude.ai connector form takes only a URL: the token can ride in the path.
        $this->postJson("/mcp/{$token}", $rpc('tools/list'))->assertOk()->assertJsonCount(15, 'result.tools');
        $this->postJson('/mcp/pa_mcp_wrong', $rpc('tools/list'))->assertUnauthorized();

        $admin->forceFill(['is_active' => false])->save();
        $this->postJson('/mcp', $rpc('tools/list'), ['Authorization' => "Bearer {$token}"])->assertUnauthorized();
        $this->postJson("/mcp/{$token}", $rpc('tools/list'))->assertUnauthorized();
    }
}

/** Stands in for the Claude API: fixed answers, records what it was sent. */
class FakeClaude extends Claude
{
    public bool $on = true;

    public bool $fail = false;

    public array $calls = [];

    public array $toolCalls = [];

    public function configured(): bool
    {
        return $this->on;
    }

    public function stream(array $system, array $messages, callable $onText, string $effort = 'medium'): Reply
    {
        $this->calls[] = compact('system', 'messages');
        if ($this->fail) {
            throw new RuntimeException('overloaded');
        }
        foreach (['Karena ', 'udara dan air ', 'merusak sistem.'] as $piece) {
            $onText($piece);
        }
        $reply = new Reply;
        $reply->text = 'Karena udara dan air merusak sistem.';
        $reply->inputTokens = 1200;
        $reply->outputTokens = 40;

        return $reply;
    }

    public function runTools(array $system, array $messages, array $tools, callable $runTool, int $maxRounds = 8): Reply
    {
        $this->toolCalls[] = ['courses', $runTool('courses', [])];
        $reply = new Reply;
        $reply->text = 'Ada 1 kelas: Kelas AC Mobil.';

        return $reply;
    }

    public function fileId(LessonAttachment $attachment): ?string
    {
        return 'file_test';
    }
}
