<?php

namespace App\CsBot\Desk;

use App\CsBot\Models\Branch;
use App\CsBot\Models\Inbound;
use App\CsBot\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DeskController
{
    public function __construct(private Desk $desk) {}

    public function settings(): JsonResponse
    {
        return response()->json([
            'enabled' => Settings::enabled(),
            'style' => Settings::style(),
            'style_is_default' => Settings::style() === Settings::DEFAULT_STYLE,
        ]);
    }

    /** An empty style goes back to the built-in one. */
    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'style' => ['sometimes', 'nullable', 'string', 'max:12000'],
        ]);

        if (array_key_exists('enabled', $data)) {
            Settings::put('enabled', $data['enabled'] ? '1' : '0');
        }

        if (array_key_exists('style', $data)) {
            Settings::put('style', filled($data['style']) ? trim($data['style']) : null);
        }

        return $this->settings();
    }

    public function branches(Request $request): JsonResponse
    {
        $scope = $this->scope($request);

        return response()->json(['branches' => Branch::query()
            ->when($scope !== null, fn ($q) => $q->whereIn('slug', $scope))
            ->orderBy('name')->get()->map(fn (Branch $b) => $this->desk->branch($b))->all()]);
    }

    public function updateBranch(Request $request, string $slug): JsonResponse
    {
        $data = $request->validate([
            'is_active' => ['sometimes', 'boolean'],
            'mode' => ['sometimes', Rule::in([Branch::DRAFT, Branch::LIVE])],
            'knowledge' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'cs_whatsapp' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^[0-9+ ]*$/'],
        ]);
        $branch = $this->branchOf($request, $slug);
        $branch->update($data);

        return response()->json($this->desk->branch($branch));
    }

    /** The whole published set replaces the last one: an item taken down in Sokasistem is gone here too. */
    public function knowledge(Request $request, string $slug): JsonResponse
    {
        $data = $request->validate([
            'items' => ['present', 'array', 'max:300'],
            'items.*.kind' => ['required', Rule::in(['promo', 'knowledge'])],
            'items.*.name' => ['required', 'string', 'max:300'],
            'items.*.content' => ['required', 'string', 'max:6000'],
            'items.*.price' => ['nullable', 'string', 'max:300'],
            'items.*.start' => ['nullable', 'date_format:Y-m-d'],
            'items.*.end' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $branch = $this->branchOf($request, $slug);
        $branch->update(['shared_knowledge' => array_values($data['items']), 'shared_knowledge_at' => now()]);

        return response()->json($this->desk->branch($branch));
    }

    public function inbox(Request $request): JsonResponse
    {
        $data = $request->validate([
            'tab' => ['nullable', Rule::in(Desk::TABS)],
            'kind' => ['nullable', Rule::in([Inbound::COMMENT, Inbound::DM])],
            'q' => ['nullable', 'string', 'max:100'],
            'before' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        return response()->json($this->desk->inbox(
            $this->scope($request), $data['tab'] ?? 'perlu', $data['kind'] ?? null, $data['q'] ?? null,
            isset($data['before']) ? (int) $data['before'] : null, (int) ($data['limit'] ?? 30),
        ));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return $this->guarded(fn () => $this->desk->detail($this->scope($request), $id));
    }

    public function reply(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'text' => ['required', 'string', 'max:2200'],
            'actor' => ['required', 'string', 'max:120'],
            'request_id' => ['nullable', 'string', 'max:64'],
        ]);

        return $this->guarded(fn () => $this->desk->reply($this->scope($request), $id, $data['text'], $data['actor'], $data['request_id'] ?? null));
    }

    public function resolve(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['actor' => ['required', 'string', 'max:120']]);

        return $this->guarded(fn () => $this->desk->resolve($this->scope($request), $id, $data['actor']));
    }

    private function guarded(callable $do): JsonResponse
    {
        try {
            return response()->json($do());
        } catch (DeskError $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], $e->status);
        }
    }

    /**
     * The branches the caller may see: "*" for all of them, or slugs separated by commas.
     * It is required, so a caller that forgets it sees nothing instead of everything.
     *
     * @return list<string>|null
     */
    private function scope(Request $request): ?array
    {
        $scope = trim((string) $request->input('scope'));

        if ($scope === '*') {
            return null;
        }

        return array_values(array_filter(array_map('trim', explode(',', $scope))));
    }

    private function branchOf(Request $request, string $slug): Branch
    {
        $scope = $this->scope($request);
        abort_if($scope !== null && ! in_array($slug, $scope, true), 404);

        return Branch::where('slug', $slug)->firstOrFail();
    }
}
