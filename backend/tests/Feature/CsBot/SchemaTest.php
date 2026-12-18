<?php

namespace Tests\Feature\CsBot;

use App\CsBot\Brain\Claude;
use App\CsBot\Models\Branch;
use App\CsBot\Models\Inbound;
use App\CsBot\Settings;
use App\Models\AppSetting;
use Illuminate\Database\UniqueConstraintViolationException;

class SchemaTest extends CsBotTestCase
{
    public function test_a_new_branch_is_off_and_in_draft(): void
    {
        $branch = Branch::create(['name' => 'Pitcar Batam', 'slug' => 'batam'])->refresh();

        $this->assertFalse($branch->is_active);
        $this->assertSame(Branch::DRAFT, $branch->mode);
        $this->assertFalse($branch->isLive());
    }

    public function test_the_same_tebar_message_cannot_be_stored_twice(): void
    {
        $first = $this->comment();

        $this->expectException(UniqueConstraintViolationException::class);

        Inbound::create(['branch_id' => $this->branch->id, 'kind' => Inbound::COMMENT, 'tebar_id' => $first->tebar_id]);
    }

    public function test_the_bot_is_off_until_someone_turns_it_on(): void
    {
        AppSetting::where('key', 'csbot.enabled')->delete();
        $this->assertFalse(Settings::enabled());

        Settings::put('enabled', true);
        $this->assertTrue(Settings::enabled());
    }

    public function test_models_fall_back_to_haiku_and_sonnet_and_the_bot_has_its_own_key(): void
    {
        $this->assertSame('claude-haiku-5-5', config('csbot.models.triage'));
        $this->assertSame('claude-haiku-5-5', config('csbot.models.answer'));
        $this->assertSame('claude-sonnet-5-5', config('csbot.models.technical'));

        config(['services.anthropic.key' => 'academy-key', 'csbot.anthropic.key' => null]);
        $this->assertFalse((new Claude)->configured());
    }
}
