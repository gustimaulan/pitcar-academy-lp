<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Filament\Pages\AiAssistant;
use App\Filament\Pages\AiSettingsPage;
use App\Jobs\AnswerAdminQuestion;
use App\Jobs\GenerateAiImage;
use App\Models\AiConversation;
use App\Models\AiImage;
use App\Models\AiMessage;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\Ai\AdminAssistant;
use App\Services\Ai\Claude;
use App\Services\Ai\OpenAi;
use App\Services\Ai\Posters;
use App\Services\Ai\Reply;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class AiPosterTest extends TestCase
{
    use RefreshDatabase;

    private PosterClaude $claude;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->claude = new PosterClaude;
        $this->app->instance(Claude::class, $this->claude);
        config(['services.openai.key' => null, 'services.openai.model' => '', 'services.openai.image_model' => '']);
        $this->admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function posters(): void
    {
        AppSetting::putSecret('ai.openai_key', 'sk-test');
        AppSetting::put('ai.image_model', 'image-test');
    }

    private function answer(User $user, array $image = []): AiImage
    {
        $room = AiConversation::create(['user_id' => $user->id, 'title' => 'Promo']);
        $room->messages()->create(['role' => 'user', 'content' => 'Buat poster']);
        $answer = $room->messages()->create(['role' => 'assistant', 'content' => 'Poster sedang dibuat.', 'status' => AiMessage::DONE]);

        return $answer->images()->create(['user_id' => $user->id, 'prompt' => 'Mekanik memeriksa AC', 'text_in_image' => 'Kelas AC Mobil', 'size' => '1024x1536', ...$image]);
    }

    public function test_the_team_asks_for_a_poster_and_it_is_queued_for_the_image_model(): void
    {
        $this->posters();
        Queue::fake();
        $this->actingAs($this->admin);

        Livewire::test(AiAssistant::class)->set('question', 'Buat poster promosi kelas AC')->call('ask');
        $pending = AiMessage::where('status', AiMessage::PENDING)->sole();
        (new AnswerAdminQuestion($pending->id))->handle(app(AdminAssistant::class));

        $image = AiImage::sole();
        $this->assertSame(AiImage::QUEUED, $image->status);
        $this->assertSame($this->admin->id, $image->user_id);
        $this->assertSame('1024x1536', $image->size);
        $this->assertSame('Kelas AC Mobil Rp149.000', $image->text_in_image);
        $this->assertSame(['image-test', 'medium'], [$image->model, $image->quality]);
        Queue::assertPushed(GenerateAiImage::class, fn ($job) => $job->imageId === $image->id);
        $this->assertContains('buat_poster', array_column($this->claude->tools, 'name'));
        $this->assertStringContainsString('buat_poster', $this->claude->system);
        $this->assertSame('Poster siap dibuat.', $pending->fresh()->content);

        Livewire::test(AiAssistant::class)->assertSee('Membuat poster')->assertSee('wire:poll.2s', false);
    }

    public function test_without_an_image_model_the_ai_says_posters_are_off(): void
    {
        AppSetting::putSecret('ai.openai_key', 'sk-test');
        Queue::fake();
        $this->actingAs($this->admin);

        Livewire::test(AiAssistant::class)->set('question', 'Buat poster promosi kelas AC')->call('ask');
        (new AnswerAdminQuestion(AiMessage::where('status', AiMessage::PENDING)->sole()->id))->handle(app(AdminAssistant::class));

        $this->assertNotContains('buat_poster', array_column($this->claude->tools, 'name'));
        $this->assertStringContainsString('Pembuatan poster belum aktif', $this->claude->system);
        $this->assertSame(0, AiImage::count());
    }

    public function test_the_worker_makes_the_png_and_the_owner_can_open_it(): void
    {
        $this->posters();
        Storage::fake();
        Http::fake(['api.openai.com/v1/images/generations' => Http::response(['data' => [['b64_json' => base64_encode('PNGDATA')]]])]);
        $image = $this->answer($this->admin);

        (new GenerateAiImage($image->id))->handle(app(OpenAi::class));

        $image->refresh();
        $this->assertSame(AiImage::DONE, $image->status);
        $this->assertSame('PNGDATA', Storage::get($image->path));
        $body = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/images/generations'))->first()[0]->data();
        $this->assertSame(['image-test', '1024x1536', 'medium', 1], [$body['model'], $body['size'], $body['quality'], $body['n']]);
        $this->assertStringContainsString('Mekanik memeriksa AC', $body['prompt']);
        $this->assertStringContainsString('persis: "Kelas AC Mobil"', $body['prompt']);
        $this->assertStringContainsString('Kosongkan pojok kiri bawah', $body['prompt']);
        $this->assertStringContainsString('jangan menambah teks lain', $body['prompt']);

        $this->actingAs($this->admin)->get(route('ai-images.show', $image))->assertOk()->assertHeader('Content-Type', 'image/png');
        $consultant = User::factory()->create(['role' => UserRole::Consultant, 'is_active' => true]);
        $this->actingAs($consultant)->get(route('ai-images.show', $image))->assertForbidden();

        Livewire::actingAs($this->admin)->test(AiAssistant::class)
            ->set('conversationId', $image->message->conversation_id)
            ->assertSee('data-pa-poster', false)
            ->assertSee(route('ai-images.show', $image), false);
    }

    public function test_a_guest_cannot_open_a_poster(): void
    {
        Storage::fake();
        $image = $this->answer($this->admin, ['status' => AiImage::DONE, 'path' => 'ai-images/1.png']);
        Storage::put('ai-images/1.png', 'PNG');

        $this->get(route('ai-images.show', $image))->assertForbidden();
    }

    public function test_the_daily_limit_and_a_failed_poster_made_again(): void
    {
        $this->posters();
        AppSetting::put('ai.image_daily_limit', '1');
        Queue::fake();
        $done = $this->answer($this->admin, ['status' => AiImage::DONE]);

        $result = json_decode(Posters::queue($done->message, $this->admin->id, ['prompt' => 'x', 'teks' => 'y', 'ukuran' => 'persegi', 'pakai_logo' => true]), true);
        $this->assertSame('ditolak', $result['status']);
        $this->assertStringContainsString('Batas 1 poster', $result['alasan']);
        $this->assertSame(1, AiImage::count());

        $done->update(['status' => AiImage::FAILED, 'error' => 'OpenAI gagal']);
        $this->actingAs($this->admin);
        Livewire::test(AiAssistant::class)
            ->set('conversationId', $done->message->conversation_id)
            ->assertSee('Poster gagal dibuat: OpenAI gagal')
            ->call('retryImage', $done->id);
        $this->assertSame(AiImage::QUEUED, $done->fresh()->status);
        Queue::assertPushed(GenerateAiImage::class);
    }

    public function test_a_poster_cut_off_by_a_restart_stops_the_waiting(): void
    {
        $image = $this->answer($this->admin);
        $image->forceFill(['created_at' => now()->subMinutes(10)])->save();

        AiImage::expireStale();

        $this->assertSame(AiImage::FAILED, $image->fresh()->status);
    }

    public function test_admins_save_the_image_model_after_openai_knows_it(): void
    {
        AppSetting::putSecret('ai.openai_key', 'sk-test');
        Http::fake(['api.openai.com/v1/models/*' => Http::sequence()->push(['error' => ['message' => 'no']], 404)->push(['id' => 'image-test'])]);
        $this->actingAs($this->admin);

        Livewire::test(AiSettingsPage::class)->set('data.image_model', 'image-wrong')->call('save');
        $this->assertNull(AppSetting::get('ai.image_model'));

        Livewire::test(AiSettingsPage::class)
            ->set('data.image_model', 'image-test')->set('data.image_quality', 'high')->set('data.image_daily_limit', 7)->call('save');
        $this->assertSame(['image-test', 'high', '7'], [AppSetting::get('ai.image_model'), AppSetting::get('ai.image_quality'), AppSetting::get('ai.image_daily_limit')]);
    }
}

class PosterClaude extends Claude
{
    public array $tools = [];

    public string $system = '';

    public function configured(): bool
    {
        return true;
    }

    public function runTools(array $system, array $messages, array $tools, callable $runTool, int $maxRounds = 8): Reply
    {
        $this->tools = $tools;
        $this->system = implode("\n", array_column($system, 'text'));
        $reply = new Reply;
        if (in_array('buat_poster', array_column($tools, 'name'), true)) {
            $result = json_decode($runTool('buat_poster', ['prompt' => 'Mekanik memeriksa AC mobil di bengkel', 'teks' => 'Kelas AC Mobil Rp149.000', 'ukuran' => 'potret', 'pakai_logo' => true]), true);
            $reply->text = $result['status'] === 'poster sedang dibuat' ? 'Poster siap dibuat.' : $result['alasan'];
        } else {
            $reply->text = 'Pembuatan poster belum aktif.';
        }

        return $reply;
    }
}
