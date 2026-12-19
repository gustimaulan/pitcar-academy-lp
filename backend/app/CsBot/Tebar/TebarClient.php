<?php

namespace App\CsBot\Tebar;

/**
 * What the bot needs from Tebar. One interface so the transport (MCP today)
 * can change without touching the bot, and so tests run without the network.
 * Every method throws TebarError when Tebar refuses or cannot be reached.
 */
interface TebarClient
{
    public function configured(): bool;

    /**
     * The same client, looking at one workspace. $profile is the workspace's
     * id or its External ID, as set in Tebar. Without it Tebar answers for
     * the key's default workspace only.
     */
    public function forProfile(?string $profile): static;

    /** @return array{data: list<array<string, mixed>>, next_cursor: ?string} comments nobody answered yet, newest first */
    public function unrepliedComments(?string $cursor = null): array;

    /** @return array{data: list<array<string, mixed>>, next_cursor: ?string} DM conversations waiting for a reply, newest first */
    public function openConversations(?string $cursor = null): array;

    /** @return array{conversation: array<string, mixed>, messages: list<array<string, mixed>>} messages oldest first */
    public function conversation(string $id): array;

    /** @return list<array<string, mixed>> the social accounts of the workspace */
    public function accounts(): array;

    /** @return list<array<string, mixed>> an account's own posts, newest first, also those made in the platform's app */
    public function posts(string $accountId, int $limit = 30): array;

    public function replyToComment(string $commentId, string $text): void;

    public function sendDm(string $conversationId, string $text): void;

    /** $status: replied, ignored or unreplied. Changes Tebar's inbox only. */
    public function setCommentStatus(string $commentId, string $status): void;

    public function markConversationDone(string $conversationId): void;

    public function hideComment(string $commentId): void;
}
