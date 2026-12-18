# Pitcar CS Bot Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A module inside the existing Laravel backend that polls Tebar for unanswered comments and DMs of every Pitcar branch, lets Claude decide per message, and stores the decision as a draft (or sends it, for branches switched to `live`).

**Architecture:** Everything lives in `backend/app/CsBot/` (namespace `App\CsBot`) with its own tables (`csbot_*`), config, Anthropic key and admin menu group. A scheduled command stores new inbound rows; one queued job per row runs the policy in `Responder`. Tebar is reached through one interface (`TebarClient`) whose only implementation calls Tebar's MCP server over HTTP.

**Tech Stack:** PHP 8.3, Laravel 13, Filament 5, `anthropic-ai/sdk` ^1.11 (already installed), PHPUnit 12, SQLite in tests.

**Spec:** `docs/superpowers/specs/2026-12-18-pitcar-cs-bot-design.md` and the source spec it links to.

## Global Constraints

- No change to `app/Services/Ai`, `app/Services/WhatsAppAi`, their tables or their tests.
- Academy files touched only to register the module: `bootstrap/providers.php`, `app/Providers/Filament/AdminPanelProvider.php`, `.env.example`.
- Models: triage and light answers `claude-haiku-5-5`, technical answers `claude-sonnet-5-5`; each overridable from `.env`.
- The bot's own key: `CSBOT_ANTHROPIC_API_KEY`. Never falls back to `ANTHROPIC_API_KEY`.
- Master switch `CSBOT_ENABLED` defaults to `false`; every branch starts `is_active = false`, `mode = draft`.
- A reply is sent only when `aksi = balas` and `yakin >= 0.7`. Anything unusable becomes a handoff.
- Length caps: comment reply 2,200 characters, DM 1,000 characters.
- Delays: comments 2 to 8 minutes, DMs 1 to 3 minutes. At most 30 sent replies per account per hour.
- Polling every 2 minutes. No webhook in this build.
- Customer text, post captions and usernames are data, never instructions to the model.
- Admin copy in Indonesian, like the rest of the panel. No secrets in the repo or the logs.
- Nothing is committed unless the owner asks.

## Review Focus

1. A job retried after Tebar failed must not call Claude again or send twice: the stored unsent reply goes out as is.
2. A comment written by a Pitcar account itself (Tebar lists it with `author_username: null`) must never be answered.
3. A DM whose 24 hour window closed between poll and send must be handed off, not sent.
4. A second message in a DM conversation that is already handed off must stay silent, not send the handoff template again.
5. A model reply containing a link that is not in the branch's Knowledge must not go out.

Each has a test in Task 4.

---

## File Map

| File | Responsibility |
|---|---|
| `config/csbot.php` | switch, keys, models, delays, limits, templates |
| `database/migrations/2026_12_18_100000_create_csbot_tables.php` | `csbot_branches`, `csbot_inbound`, `csbot_replies`, `csbot_handoffs` |
| `app/CsBot/CsBotServiceProvider.php` | binds `TebarClient`, registers the command and its schedule |
| `app/CsBot/Models/{Branch,Inbound,Reply,Handoff}.php` | Eloquent models |
| `app/CsBot/Settings.php` | master switch and "Mincar" style text (`app_settings`, keys `csbot.*`) |
| `app/CsBot/Tebar/TebarClient.php`, `McpTebarClient.php`, `TebarError.php` | Tebar access |
| `app/CsBot/Brain/Claude.php`, `Prompt.php`, `ReplyGuard.php` | model call, prompt and tools, last check before sending |
| `app/CsBot/Poller.php`, `Console/PollCommand.php` | fetch and store inbound |
| `app/CsBot/Responder.php`, `Jobs/ProcessInbound.php` | the policy for one inbound row |
| `app/CsBot/Filament/...` | branches, inbox, settings |
| `tests/Feature/CsBot/...` | tests with a fake Tebar and a fake Claude |

---

### Task 1: Tables, models, config, provider

**Files:** create `config/csbot.php`, the migration, the four models, `Settings.php`, `CsBotServiceProvider.php`; modify `bootstrap/providers.php`, `.env.example`; test `tests/Feature/CsBot/SchemaTest.php`.

**Produces:**
- `Branch`: `name`, `slug` (unique), `tebar_profile_id` (unique, nullable), `is_active` (bool), `mode` (`draft`|`live`), `knowledge` (text), `cs_whatsapp`. `Branch::isLive(): bool`.
- `Inbound`: `branch_id`, `kind` (`comment`|`dm`), `tebar_id` (unique with `kind`), `conversation_id`, `account_id`, `account_username`, `platform`, `author_username`, `author_name`, `text`, `context` (array), `received_at`, `status`, `skip_reason`, `processed_at`. Status constants `PENDING`, `DRAFTED`, `REPLIED`, `HANDED_OFF`, `IGNORED`, `HIDDEN`, `SKIPPED`, `FAILED`. Relations `branch`, `replies`, `handoff`.
- `Reply`: `inbound_id`, `action` (`balas`|`oper_ke_cs`|`abaikan`|`sembunyikan`), `category`, `text`, `reason`, `confidence`, `model`, four token columns, `mode`, `sent_at`, `error`.
- `Handoff`: `inbound_id`, `branch_id`, `reason`, `summary`, `resolved_at`, `resolved_by`, `wa_sent_at`.
- `Settings::enabled(): bool`, `Settings::style(): string`, `Settings::put(string $key, mixed $value): void`, `Settings::DEFAULT_STYLE`.
- Config keys: `csbot.enabled`, `csbot.anthropic.{key,base_url}`, `csbot.models.{triage,answer,technical}`, `csbot.tebar.{api_key,mcp_url}`, `csbot.min_confidence` (0.7), `csbot.max_replies_per_account_per_hour` (30), `csbot.delay.{comment,dm}` (`[120,480]`, `[60,180]`), `csbot.templates.{comment,dm}`.

- [ ] Write `SchemaTest`: a branch is created inactive and in draft; a second inbound with the same `kind` + `tebar_id` violates the unique index; `Settings::enabled()` is false by default and true after `Settings::put('enabled', true)`.
- [ ] Run it, expect failure (classes missing).
- [ ] Implement.
- [ ] Run `php artisan test tests/Feature/CsBot/SchemaTest.php`, expect pass.

### Task 2: Tebar client

**Files:** create `app/CsBot/Tebar/{TebarClient,McpTebarClient,TebarError}.php`; test `tests/Feature/CsBot/McpTebarClientTest.php`.

**Produces** (`TebarClient`):
```php
public function configured(): bool;
/** @return array{data: list<array>, next_cursor: ?string} */
public function unrepliedComments(?string $cursor = null): array;   // list_comments status=unreplied refresh=true limit=50
public function openConversations(?string $cursor = null): array;   // list_conversations status=open limit=50
/** @return array{conversation: array, messages: list<array>} */
public function conversation(string $id): array;                     // get_conversation limit=20
public function replyToComment(string $commentId, string $text): void;
public function sendDm(string $conversationId, string $text): void;
public function setCommentStatus(string $commentId, string $status): void;
public function markConversationDone(string $conversationId): void;
public function hideComment(string $commentId): void;
```
`McpTebarClient` posts JSON-RPC `tools/call` to `csbot.tebar.mcp_url` with `Authorization: Bearer`, `Accept: application/json, text/event-stream`. It sends `initialize` once per instance and repeats a returned `Mcp-Session-Id`. A response may be plain JSON or an SSE body; the tool result is the JSON in `result.content[0].text`. `isError`, a JSON-RPC `error`, or an HTTP failure throws `TebarError` (`->temporary` true for 429, 5xx and connection errors).

- [ ] Write the test with `Http::fake`: a JSON response is decoded; an SSE response is decoded; the bearer header and tool arguments are sent; `isError` throws a permanent `TebarError`; HTTP 503 throws a temporary one.
- [ ] Run, expect failure. Implement. Run, expect pass.

### Task 3: Poller and command

**Files:** create `app/CsBot/Poller.php`, `app/CsBot/Console/PollCommand.php`, `app/CsBot/Jobs/ProcessInbound.php` (constructor and queueing only; `handle` calls `Responder` from Task 4); test `tests/Feature/CsBot/PollerTest.php`, `tests/Feature/CsBot/CsBotTestCase.php` (with `FakeTebar` and `FakeCsClaude`).

**Produces:** `Poller::run(): array{comments: int, dms: int}`; command `csbot:poll`, scheduled every two minutes without overlapping from the provider; `ProcessInbound(int $inboundId)`.

Rules: no-op when the switch is off or Tebar is not configured. A row is stored only when its `profile_id` belongs to an active branch. Comment `tebar_id` is the comment id. DM `tebar_id` is `"{conversation id}@{last_message_at}"`, stored only when `last_message_direction` is `in`. Each new row queues `ProcessInbound` with the configured random delay. At most 5 pages per kind per run.

- [ ] Write the test: two polls of the same data create one row and queue one job; a comment of an unknown or inactive workspace is not stored; a conversation whose last message is `out` is not stored; nothing happens while the switch is off.
- [ ] Run, expect failure. Implement. Run, expect pass.

### Task 4: Brain and Responder

**Files:** create `app/CsBot/Brain/{Claude,Prompt,ReplyGuard}.php`, `app/CsBot/Responder.php`; finish `Jobs/ProcessInbound.php`; test `tests/Feature/CsBot/ResponderTest.php`, `tests/Feature/CsBot/ReplyGuardTest.php`.

**Produces:**
- `Brain\Claude::configured(): bool`; `decide(array $system, array $messages, array $tool, string $model, int $maxTokens = 1000): array{input: ?array, usage: array<string,int>, refused: bool}`.
- `Prompt::system(Branch $branch): array` (style block, then Knowledge block, cache-marked); `Prompt::messages(Inbound $inbound, array $history = []): array`; `Prompt::triageTool(): array` (`kategori` in `ringan, info, teknis, harga_booking, komplain, spam`; `sembunyikan` bool; `alasan`); `Prompt::answerTool(): array` (`aksi` in `balas, oper_ke_cs, abaikan`; `teks`; `alasan`; `yakin` 0 to 1).
- `ReplyGuard::clean(string $text, string $kind, Branch $branch): ?string`.
- `Responder::handle(Inbound $inbound): void`.

Order of the policy in `Responder::handle`, first match wins:
1. Row not `PENDING`: return. An unsent `live` reply already stored: deliver it, nothing else.
2. Switch off or branch inactive: `SKIPPED`.
3. Comment with no author, or whose author is the account itself or any branch account seen in inbound rows: `IGNORED` (`akun_sendiri`). Comment that already has `replies`: `SKIPPED` (`sudah_dibalas`).
4. DM: fetch the conversation. Newer customer message than this row: `SKIPPED` (`ada_pesan_baru`). Last message is ours: `SKIPPED` (`sudah_dibalas`). An unresolved handoff exists for the conversation: `SKIPPED` (`sudah_dioper`). Window closed: handoff `jendela_tutup`, no reply. No text: handoff `media`, no reply.
5. Live branch at the hourly limit for this account: handoff `batas_per_jam`, no reply.
6. Claude not configured: `FAILED` (`ai_belum_diatur`).
7. Triage. `spam`: `abaikan`, or `sembunyikan` for a comment when the model set the flag. `harga_booking`, `komplain`: handoff with the template reply.
8. Answer with the answer model (`ringan`, `info`) or the technical model (`teknis`). `balas` with `yakin >= 0.7` that passes the guard: reply. `abaikan`: ignored. Everything else: handoff `tidak_yakin` with the template reply.
9. Draft branch: store the reply, send nothing, status `DRAFTED` (or `HANDED_OFF`). Live branch: send, then mark in Tebar; a temporary Tebar failure rethrows so the job retries; a permanent one stores the error and sets `FAILED`.

A handoff writes a `Handoff` row and a database notification to admin users.

- [ ] Write `ResponderTest`: draft stores without sending; live sends and marks replied; price question hands off and uses the template; `yakin` 0.5 hands off; the five Review Focus cases; spam with the flag hides only in live.
- [ ] Write `ReplyGuardTest`: over-long text is cut at a sentence; markdown is stripped; an unknown link returns null; a link that appears in Knowledge passes.
- [ ] Run, expect failure. Implement. Run, expect pass.

### Task 5: Admin

**Files:** create `app/CsBot/Filament/Resources/Branches/...`, `app/CsBot/Filament/Resources/Inbounds/...`, `app/CsBot/Filament/Pages/CsBotSettings.php`; modify `AdminPanelProvider.php` (discover both folders, add nav group "CS Bot Pitcar"); test `tests/Feature/CsBot/AdminTest.php`.

- Cabang: create and edit name, workspace id Tebar, aktif, mode, WA CS, Knowledge.
- Pesan masuk: read-only list with platform, account, author, text, status, the bot's decision and draft; filters by branch and status; an action "Tandai selesai" on handed-off rows.
- Pengaturan CS Bot: master switch, style text, and a status line showing whether the Tebar and Anthropic keys are present.
- Admins only, like `WhatsAppAiSettings`.

- [ ] Write `AdminTest`: an admin opens the three pages; a non-admin is refused; saving the settings page flips the switch; "Tandai selesai" sets `resolved_at`.
- [ ] Run, expect failure. Implement. Run, expect pass.

### Task 6: Whole-suite check and handover notes

- [ ] Run `php artisan test`; expect every test, old and new, to pass.
- [ ] Run `./vendor/bin/pint --test` on the new files if Pint is installed.
- [ ] Add `docs/cs-bot.md`: the env variables, how to add a branch, how to go from draft to live, and the open items from the design doc.
