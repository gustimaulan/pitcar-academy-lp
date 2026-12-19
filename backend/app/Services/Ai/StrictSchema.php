<?php

namespace App\Services\Ai;

/**
 * A tool schema made fit for structured outputs (output_config.format): every object
 * closed with additionalProperties false, and the number and length limits the API
 * does not take removed. Shared by the Academy AI and the CS bot.
 */
final class StrictSchema
{
    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    public static function of(array $schema): array
    {
        unset($schema['minimum'], $schema['maximum'], $schema['exclusiveMinimum'], $schema['exclusiveMaximum'], $schema['multipleOf'], $schema['minLength'], $schema['maxLength']);

        if (($schema['type'] ?? null) === 'object' || isset($schema['properties'])) {
            $schema['additionalProperties'] = false;
        }

        if (is_array($schema['properties'] ?? null)) {
            $schema['properties'] = array_map(fn ($property) => is_array($property) ? self::of($property) : $property, $schema['properties']);
        }

        if (is_array($schema['items'] ?? null)) {
            $schema['items'] = self::of($schema['items']);
        }

        return $schema;
    }

    /**
     * The JSON object in a structured answer, or null when there is none.
     *
     * @param  iterable<mixed>  $content  response content blocks
     * @return ?array<string, mixed>
     */
    public static function answer(iterable $content): ?array
    {
        foreach ($content as $block) {
            if (($block->type ?? null) === 'text') {
                $input = json_decode((string) $block->text, true);

                return is_array($input) ? $input : null;
            }
        }

        return null;
    }
}
