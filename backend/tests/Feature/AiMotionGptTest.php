<?php

namespace Tests\Feature;

use App\Enums\CourseStatus;
use App\Enums\EnrollmentSource;
use App\Enums\UserRole;
use App\Filament\Pages\AiAssistant;
use App\Filament\Pages\AiSettingsPage;
use App\Jobs\AnswerAdminQuestion;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AppSetting;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\Lesson;
use App\Models\LessonAttachment;
use App\Models\Student;
use App\Models\User;
use App\Services\Ai\AdminAssistant;
use App\Services\Ai\Claude;
use App\Services\Ai\MotionPlan;
use App\Services\Ai\OpenAi;
use App\Services\Ai\Reply;
use App\Services\Lms\StudentSessions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class AiMotionGptTest extends TestCase
{
    use RefreshDatabase;

    private MotionClaude $claude;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();
        $this->claude = new MotionClaude;
        $this->app->instance(Claude::class, $this->claude);
        config(['services.anthropic.student_daily_limit' => 5, 'services.openai.key' => null, 'services.openai.model' => '']);

        $this->course = Course::create(['title' => 'Kelas AC Mobil', 'slug' => 'kelas-online-ac', 'price' => 149000, 'status' => CourseStatus::Published]);
        $module = CourseModule::create(['course_id' => $this->course->id, 'title' => 'Dasar', 'sort' => 1]);
        Lesson::create(['course_module_id' => $module->id, 'title' => 'Vakum sistem AC', 'sort' => 1]);
    }

    private function student(): Student
    {
        $student = Student::create(['name' => 'Budi', 'email' => 'budi'.uniqid().'@example.test']);
        $student->enrollments()->create(['course_id' => $this->course->id, 'source' => EnrollmentSource::Manual, 'granted_at' => now()]);

        return $student;
    }

    private function as(Student $student): array
    {
        return ['Authorization' => 'Bearer '.app(StudentSessions::class)->start($student)];
    }

    private function gpt(): void
    {
        AppSetting::putSecret('ai.openai_key', 'sk-test');
        AppSetting::put('ai.openai_model', 'gpt-test');
    }

    private function answered(Student $student, string $text = 'Langkah 1 pasang manifold. Langkah 2 vakum 15 menit.'): AiMessage
    {
        $room = AiConversation::create(['student_id' => $student->id, 'course_id' => $this->course->id, 'title' => 'Vakum']);
        $room->messages()->create(['role' => 'user', 'content' => 'Bagaimana cara vakum AC?']);

        return $room->messages()->create(['role' => 'assistant', 'content' => $text, 'provider' => 'claude']);
    }

    public function test_a_motion_plan_is_clamped_to_what_the_player_can_show(): void
    {
        $scene = fn (array $over = []) => [
            'durasi' => 9, 'aksen' => 'lingkaran', 'gerak_latar' => 'zoom_masuk', 'transisi' => 'pudar',
            'teks' => [
                ['isi' => '  Vakum   dulu  ', 'peran' => 'judul', 'posisi' => 'tengah', 'masuk' => 'naik', 'tunda' => 20],
                ['isi' => '', 'peran' => 'kecil', 'posisi' => 'bawah', 'masuk' => 'naik', 'tunda' => 0],
            ],
            ...$over,
        ];
        $plan = MotionPlan::clean(['judul' => 'Vakum', 'format' => 'reels', 'latar' => 'biru', 'adegan' => array_fill(0, 8, $scene()), 'penutup' => ['logo' => true, 'ajakan' => 'Tonton', 'kontak' => '']]);

        $this->assertSame('story', $plan['format']);
        $this->assertSame('malam', $plan['latar']);
        $this->assertCount(5, $plan['adegan'], 'six seconds each, at most 30 seconds');
        $this->assertSame(6.0, $plan['adegan'][0]['durasi']);
        $this->assertSame('tidak', $plan['adegan'][0]['aksen']);
        $this->assertCount(1, $plan['adegan'][0]['teks']);
        $this->assertSame('Vakum dulu', $plan['adegan'][0]['teks'][0]['isi']);
        $this->assertSame(5.4, $plan['adegan'][0]['teks'][0]['tunda']);
        $this->assertSame(32.5, MotionPlan::seconds($plan));

        $this->expectException(InvalidArgumentException::class);
        MotionPlan::clean(['adegan' => [$scene(['teks' => []])]]);
    }

    public function test_tool_schemas_become_strict_for_gpt(): void
    {
        $schema = OpenAi::strict(['type' => 'object', 'properties' => [
            'from' => ['type' => 'string'],
            'by' => ['type' => 'string', 'enum' => ['day', 'week']],
            'limit' => ['type' => 'integer', 'minimum' => 1],
        ], 'required' => ['limit']]);

        $this->assertSame(['from', 'by', 'limit'], $schema['required']);
        $this->assertSame(['string', 'null'], $schema['properties']['from']['type']);
        $this->assertSame(['day', 'week', null], $schema['properties']['by']['enum']);
        $this->assertSame('integer', $schema['properties']['limit']['type']);
        $this->assertArrayNotHasKey('minimum', $schema['properties']['limit']);
        $this->assertFalse($schema['additionalProperties']);
        $this->assertSame('{}', json_encode(OpenAi::strict(['type' => 'object'])['properties']));
    }

    public function test_the_team_can_ask_gpt_and_get_a_promo_motion(): void
    {
        $this->gpt();
        Queue::fake();
        $call = ['type' => 'function_call', 'call_id' => 'c1', 'name' => 'buat_motion', 'arguments' => json_encode([
            'judul' => 'Promo AC', 'format' => 'story', 'latar' => 'merah',
            'adegan' => [['durasi' => 3, 'aksen' => 'kurung', 'gerak_latar' => 'diam', 'transisi' => 'geser', 'teks' => [['isi' => 'Kelas AC Mobil', 'peran' => 'judul', 'posisi' => 'tengah', 'masuk' => 'zoom', 'tunda' => 0]]]],
            'penutup' => ['logo' => true, 'ajakan' => 'Daftar sekarang', 'kontak' => ''],
        ])];
        Http::fakeSequence('api.openai.com/v1/responses')
            ->push(['output' => [['type' => 'reasoning', 'id' => 'r1', 'encrypted_content' => 'x'], $call], 'usage' => ['input_tokens' => 900, 'output_tokens' => 80, 'input_tokens_details' => ['cached_tokens' => 100]]])
            ->push(['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => "Motion siap.\n\n**Caption**\nBelajar AC dari bengkel."]]]], 'usage' => ['input_tokens' => 1000, 'output_tokens' => 40]]);

        $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(AiAssistant::class)
            ->assertSet('provider', 'claude')
            ->set('provider', 'gpt')->set('question', 'Buat motion promosi kelas AC')->call('ask')->assertHasNoErrors();
        $pending = AiMessage::where('status', AiMessage::PENDING)->sole();
        $this->assertSame('gpt', $pending->provider);

        (new AnswerAdminQuestion($pending->id))->handle(app(AdminAssistant::class));
        $answer = $pending->fresh();

        $this->assertSame(AiMessage::DONE, $answer->status);
        $this->assertSame('gpt-test', $answer->model);
        $this->assertSame('Kelas AC Mobil', $answer->motion['adegan'][0]['teks'][0]['isi']);
        $this->assertSame('kurung', $answer->motion['adegan'][0]['aksen']);
        $this->assertSame(1800, $answer->input_tokens);
        $this->assertSame(100, $answer->cache_read_tokens);

        $requests = Http::recorded()->map(fn ($pair) => $pair[0]->data())->values();
        $first = $requests[0];
        $this->assertSame('gpt-test', $first['model']);
        $this->assertFalse($first['store']);
        $this->assertContains('buat_motion', array_column($first['tools'], 'name'));
        $this->assertStringContainsString('buat_motion', $first['instructions']);
        $second = $requests[1]['input'];
        $this->assertSame('function_call_output', end($second)['type']);
        $this->assertStringContainsString('motion siap', end($second)['output']);

        Livewire::test(AiAssistant::class)
            ->assertSee('data-pa-motion', false)
            ->assertSee('Dijawab GPT')
            ->assertSee('Panduan dan tutorial');
    }

    public function test_the_class_tutor_streams_from_gpt_when_chosen(): void
    {
        $this->gpt();
        AppSetting::put('ai.student_provider', 'gpt');
        Storage::fake();
        Storage::put('modul.pdf', '%PDF-1.4 test');
        LessonAttachment::create(['course_id' => $this->course->id, 'name' => 'Modul AC.pdf', 'path' => 'modul.pdf', 'mime' => 'application/pdf', 'size' => 100]);
        $events = implode('', [
            "event: response.output_text.delta\ndata: ".json_encode(['type' => 'response.output_text.delta', 'delta' => 'Vakum '])."\n\n",
            "event: response.output_text.delta\ndata: ".json_encode(['type' => 'response.output_text.delta', 'delta' => 'buang uap air.'])."\n\n",
            "event: response.completed\ndata: ".json_encode(['type' => 'response.completed', 'response' => ['status' => 'completed', 'usage' => ['input_tokens' => 500, 'output_tokens' => 20]]])."\n\n",
        ]);
        Http::fake([
            'api.openai.com/v1/files' => Http::response(['id' => 'file-oa1']),
            'api.openai.com/v1/responses' => Http::response($events, 200, ['Content-Type' => 'text/event-stream']),
        ]);
        $budi = $this->student();

        $stream = $this->post('/api/learn/courses/kelas-online-ac/ai', ['question' => 'Kenapa harus vakum?'], $this->as($budi))->assertOk()->streamedContent();

        $this->assertStringContainsString('"text":"Vakum "', $stream);
        $answer = AiMessage::where('role', 'assistant')->sole();
        $this->assertSame('Vakum buang uap air.', $answer->content);
        $this->assertSame('gpt', $answer->provider);
        $this->assertStringContainsString('"id":'.$answer->id, $stream);
        $this->assertSame('file-oa1', LessonAttachment::sole()->openai_file_id);
        $this->assertSame([], $this->claude->calls, 'Claude is not asked');

        $body = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/responses'))->first()[0]->data();
        $this->assertTrue($body['stream']);
        $this->assertSame(['type' => 'input_file', 'file_id' => 'file-oa1'], $body['input'][0]['content'][0]);
        $this->assertStringContainsString('Kelas AC Mobil', $body['instructions']);
    }

    public function test_a_student_turns_an_answer_into_a_motion_once_within_the_limit(): void
    {
        AppSetting::put('ai.student_motion_limit', '1');
        $budi = $this->student();
        $answer = $this->answered($budi);
        $other = $this->answered($budi, 'Jawaban lain.');

        $this->getJson('/api/learn/courses/kelas-online-ac/ai', $this->as($budi))
            ->assertOk()->assertJson(['motion_limit' => 1, 'motion_remaining' => 1]);

        $res = $this->postJson("/api/learn/courses/kelas-online-ac/ai/messages/{$answer->id}/motion", [], $this->as($budi))->assertOk();
        $this->assertSame('01', $res->json('motion.adegan.0.teks.0.isi'));
        $this->assertSame(0, $res->json('motion_remaining'));
        $this->assertStringContainsString('Langkah 1 pasang manifold', json_encode($this->claude->decided[0]['messages']));
        $this->assertStringContainsString('Bagaimana cara vakum AC?', json_encode($this->claude->decided[0]['messages']));

        // Asking again for the same answer returns the saved motion without a new call.
        $this->postJson("/api/learn/courses/kelas-online-ac/ai/messages/{$answer->id}/motion", [], $this->as($budi))->assertOk();
        $this->assertCount(1, $this->claude->decided);

        $this->postJson("/api/learn/courses/kelas-online-ac/ai/messages/{$other->id}/motion", [], $this->as($budi))
            ->assertStatus(429)->assertJsonFragment(['message' => 'Jatah 1 motion hari ini sudah habis. Bisa membuat lagi besok.']);

        $this->getJson("/api/learn/courses/kelas-online-ac/ai/conversations/{$answer->conversation_id}", $this->as($budi))
            ->assertOk()->assertJsonPath('messages.1.id', $answer->id)->assertJsonPath('messages.1.motion.format', 'story');

        $this->postJson("/api/learn/courses/kelas-online-ac/ai/messages/{$answer->id}/motion", [], $this->as($this->student()))->assertNotFound();
    }

    public function test_admins_save_gpt_only_after_openai_accepts_it(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Http::fake(['api.openai.com/v1/models/*' => Http::sequence()->push(['error' => ['message' => 'bad key']], 401)->push(['id' => 'gpt-test'])]);

        Livewire::test(AiSettingsPage::class)
            ->set('data.openai_key', 'sk-wrong')->set('data.openai_model', 'gpt-test')->call('save');
        $this->assertNull(AppSetting::get('ai.openai_key'));

        Livewire::test(AiSettingsPage::class)
            ->set('data.openai_key', 'sk-good')->set('data.openai_model', 'gpt-test')
            ->set('data.student_provider', 'gpt')->set('data.student_motion_limit', 3)->call('save')
            ->assertSet('data.openai_key', '');
        $this->assertSame('sk-good', AppSetting::secret('ai.openai_key'));
        $this->assertNotSame('sk-good', AppSetting::get('ai.openai_key'), 'stored encrypted');
        $this->assertSame('gpt', AppSetting::get('ai.student_provider'));
        $this->assertSame('3', AppSetting::get('ai.student_motion_limit'));

        $consultant = User::factory()->create(['role' => UserRole::Consultant, 'is_active' => true]);
        $this->actingAs($consultant)->get(AiSettingsPage::getUrl())->assertForbidden();
    }
}

class MotionClaude extends Claude
{
    public array $calls = [];

    public array $decided = [];

    public function configured(): bool
    {
        return true;
    }

    public function stream(array $system, array $messages, callable $onText, string $effort = 'medium'): Reply
    {
        $this->calls[] = compact('system', 'messages');
        $onText('Jawaban.');
        $reply = new Reply;
        $reply->text = 'Jawaban.';

        return $reply;
    }

    public function decide(array $system, array $messages, array $tool, ?string $model = null, int $maxTokens = 1500, string $effort = 'low'): array
    {
        $this->decided[] = compact('system', 'messages', 'tool');

        return ['input' => [
            'judul' => 'Vakum AC', 'format' => 'story', 'latar' => 'malam',
            'adegan' => [['durasi' => 3, 'aksen' => 'tidak', 'gerak_latar' => 'diam', 'transisi' => 'pudar', 'teks' => [
                ['isi' => '01', 'peran' => 'angka', 'posisi' => 'atas', 'masuk' => 'zoom', 'tunda' => 0],
                ['isi' => 'Pasang manifold', 'peran' => 'judul', 'posisi' => 'tengah', 'masuk' => 'naik', 'tunda' => 0.3],
            ]]],
            'penutup' => ['logo' => true, 'ajakan' => '', 'kontak' => ''],
        ], 'reply' => new Reply];
    }

    public function fileId(LessonAttachment $attachment): ?string
    {
        return 'file_claude';
    }
}
