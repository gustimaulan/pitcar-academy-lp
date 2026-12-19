<?php

namespace Tests\Unit;

use App\CsBot\Brain\Prompt;
use App\Services\Ai\StrictSchema;
use PHPUnit\Framework\TestCase;

/** Structured outputs take only closed objects and no number or length limits. */
class StrictSchemaTest extends TestCase
{
    public function test_every_object_in_the_bot_schemas_is_closed(): void
    {
        foreach ([(new Prompt)->triageTool(), (new Prompt)->answerTool()] as $tool) {
            $schema = StrictSchema::of($tool['inputSchema']);

            $this->assertFalse($schema['additionalProperties']);
            $this->assertSame(array_keys($tool['inputSchema']['properties']), array_keys($schema['properties']));
            $this->assertSame($tool['inputSchema']['required'], $schema['required']);
        }
    }

    public function test_nested_objects_are_closed_and_limits_removed(): void
    {
        $schema = StrictSchema::of([
            'type' => 'object',
            'properties' => [
                'items' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => ['name' => ['type' => 'string', 'maxLength' => 80], 'start' => ['type' => ['string', 'null']]],
                    'required' => ['name', 'start'],
                ]],
                'yakin' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1, 'description' => '0 sampai 1'],
            ],
            'required' => ['items', 'yakin'],
        ]);

        $item = $schema['properties']['items']['items'];
        $this->assertFalse($item['additionalProperties']);
        $this->assertArrayNotHasKey('maxLength', $item['properties']['name']);
        $this->assertSame(['string', 'null'], $item['properties']['start']['type']);
        $this->assertSame(['type' => 'number', 'description' => '0 sampai 1'], $schema['properties']['yakin']);
    }

    public function test_the_answer_is_the_json_in_the_first_text_block(): void
    {
        $thinking = (object) ['type' => 'thinking', 'thinking' => ''];

        $this->assertSame(['aksi' => 'balas'], StrictSchema::answer([$thinking, (object) ['type' => 'text', 'text' => '{"aksi":"balas"}']]));
        $this->assertNull(StrictSchema::answer([$thinking, (object) ['type' => 'text', 'text' => '{"aksi":']]));
        $this->assertNull(StrictSchema::answer([$thinking]));
    }
}
