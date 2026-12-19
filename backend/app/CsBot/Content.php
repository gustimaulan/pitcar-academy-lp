<?php

namespace App\CsBot;

use App\CsBot\Models\Branch;
use App\CsBot\Tebar\TebarClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The branch's own recent posts, read from Tebar and kept for a few minutes.
 * Two uses: a person picks captions to draft Knowledge and promo items from,
 * and the bot learns what a reel or post shared in a DM says.
 */
class Content
{
    /** Tebar lists an account's own posts, also those made in the app, on these platforms only. */
    private const PLATFORMS = ['instagram', 'tiktok', 'threads'];

    private const PER_ACCOUNT = 30;

    private const MINUTES = 10;

    public function __construct(private TebarClient $tebar) {}

    /**
     * Newest first, across the branch's accounts.
     *
     * @return list<array{account: ?string, platform: ?string, permalink: ?string, text: string, media: ?string, thumbnail: ?string, published_at: ?string}>
     *
     * @throws Tebar\TebarError when Tebar cannot be read and nothing is kept from before
     */
    public function recent(Branch $branch, bool $fresh = false): array
    {
        $key = 'csbot:posts:'.$branch->id;

        if ($fresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, now()->addMinutes(self::MINUTES), fn () => $this->read($branch));
    }

    /**
     * The branch's post a link points at, or null: a customer may share anyone's reel.
     *
     * @return ?array<string, mixed>
     */
    public function find(Branch $branch, ?string $url): ?array
    {
        $wanted = self::key($url);

        if ($wanted === null) {
            return null;
        }

        try {
            $posts = $this->recent($branch);
        } catch (\Throwable) {
            return null;
        }

        foreach ($posts as $post) {
            if (self::key($post['permalink']) === $wanted) {
                return $post;
            }
        }

        return null;
    }

    /**
     * What the messages carry or answer: a shared reel or post, or a story. Each with the
     * caption when it is one of the branch's own posts.
     *
     * @param  list<array<string, mixed>>  $messages
     * @return list<array{type: string, url: ?string, text: ?string}>
     */
    public function sharedIn(Branch $branch, array $messages): array
    {
        $shared = [];

        foreach ($messages as $message) {
            $item = self::shared($message);

            if ($item !== null) {
                $shared[] = $item + ['text' => filled($item['url']) ? ($this->find($branch, $item['url'])['text'] ?? null) : null];
            }
        }

        return $shared;
    }

    /**
     * @param  array<string, mixed>  $message  one message as Tebar's get_conversation returns it
     * @return ?array{type: string, url: ?string}
     */
    public static function shared(array $message): ?array
    {
        $story = (array) ($message['story'] ?? []);

        if ($story !== []) {
            return ['type' => 'story', 'url' => is_string($story['url'] ?? null) ? $story['url'] : null];
        }

        foreach ((array) ($message['attachments'] ?? []) as $attachment) {
            $url = $attachment['url'] ?? null;

            if (is_string($url) && preg_match('~^https://(www\.)?(instagram|facebook|tiktok|threads)\.(com|net)/~', $url)) {
                return ['type' => str_contains((string) ($attachment['type'] ?? ''), 'reel') ? 'reel' : 'post', 'url' => $url];
            }
        }

        return null;
    }

    /** What makes two links the same post: Instagram's shortcode, else host and path. */
    private static function key(?string $url): ?string
    {
        if (blank($url)) {
            return null;
        }

        if (preg_match('~instagram\.com/(?:[^/]+/)?(?:p|reel|reels|tv)/([A-Za-z0-9_-]+)~', (string) $url, $m)) {
            return 'ig:'.$m[1];
        }

        $parts = parse_url((string) $url);

        return isset($parts['host'], $parts['path']) ? strtolower(preg_replace('/^www\./', '', $parts['host'])).rtrim($parts['path'], '/') : null;
    }

    /** @return list<array<string, mixed>> */
    private function read(Branch $branch): array
    {
        $tebar = $this->tebar->forProfile($branch->tebar_profile_id);
        $posts = [];

        foreach ($tebar->accounts() as $account) {
            // An account of another workspace must never lend its posts to this branch (same check as the poller).
            $known = $branch->tebar_profile_uuid ?: (Str::isUuid((string) $branch->tebar_profile_id) ? $branch->tebar_profile_id : null);
            $foreign = $known !== null && filled($account['profile_id'] ?? null) && strcasecmp((string) $known, (string) $account['profile_id']) !== 0;

            if ($foreign || empty($account['id']) || ! in_array($account['platform'] ?? null, self::PLATFORMS, true) || ($account['status'] ?? 'active') !== 'active') {
                continue;
            }

            foreach ($tebar->posts((string) $account['id'], self::PER_ACCOUNT) as $post) {
                if (! empty($post['deleted_on_platform']) || blank($post['permalink'] ?? null)) {
                    continue;
                }

                $posts[] = [
                    'account' => $account['username'] ?? null,
                    'platform' => $account['platform'],
                    'permalink' => $post['permalink'],
                    'text' => str((string) ($post['text'] ?? ''))->limit(2200)->toString(),
                    'media' => $post['media']['type'] ?? null,
                    'thumbnail' => $post['media']['thumbnail_url'] ?? null,
                    'published_at' => $post['published_at'] ?? null,
                ];
            }
        }

        usort($posts, fn (array $a, array $b) => strcmp((string) $b['published_at'], (string) $a['published_at']));

        return $posts;
    }
}
