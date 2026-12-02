<?php

namespace App\Services\Analytics;

use App\Models\Lead;
use App\Support\TrafficSource;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** Offline-training leads that came in over a range of days, and where they stand. */
class LeadReport
{
    public function __construct(public readonly CarbonImmutable $from, public readonly CarbonImmutable $to) {}

    public static function for(OnlineReport $report): self
    {
        return new self($report->from, $report->to);
    }

    public function summary(int $limit = 20): array
    {
        $ownHost = TrafficSource::host(config('lms.frontend_url'));
        $leads = Lead::query()
            ->whereBetween('created_at', [$this->from->utc(), $this->to->utc()])
            ->with('consultant:id,name')
            ->latest()
            ->get();

        $count = fn (Collection $by) => $by->map->count()->sortDesc()->all();

        return [
            'leads' => $leads->count(),
            'converted' => $leads->whereNotNull('converted_at')->count(),
            'average_score' => $leads->isEmpty() ? null : round($leads->avg('score'), 1),
            'by_status' => $count($leads->groupBy('status')),
            'by_qualification' => $count($leads->groupBy('qualification')),
            'by_program' => $count($leads->groupBy('program_interest')),
            'by_source' => $count($leads->groupBy(fn (Lead $l) => TrafficSource::label(TrafficSource::classify([
                'utm_source' => $l->utm_source,
                'referrer' => $l->referrer,
                'fbclid' => filled($l->fbc) ? 'x' : null,
            ], $ownHost)))),
            'by_utm_campaign' => $count($leads->groupBy(fn (Lead $l) => $l->utm_campaign ?: '(tanpa utm)')),
            'by_landing_page' => $count($leads->groupBy(fn (Lead $l) => FunnelReport::path($l->landing_page))),
            'by_cta' => $count($leads->groupBy('source_cta')),
            'by_domicile' => collect($count($leads->groupBy(fn (Lead $l) => mb_convert_case(trim((string) $l->domicile), MB_CASE_TITLE))))->take(10)->all(),
            'by_consultant' => $count($leads->groupBy(fn (Lead $l) => $l->consultant?->name ?? '(belum dibagi)')),
            'recent' => $leads->take($limit)->map(fn (Lead $l) => [
                'name' => $l->name,
                'whatsapp' => $l->whatsapp_number,
                'domicile' => $l->domicile,
                'program' => $l->program_interest,
                'goal' => $l->goal,
                'timeline' => $l->timeline,
                'investment_readiness' => $l->investment_readiness,
                'score' => $l->score,
                'qualification' => $l->qualification,
                'status' => $l->status,
                'consultant' => $l->consultant?->name,
                'utm_campaign' => $l->utm_campaign,
                'at' => $l->created_at?->setTimezone(config('app.display_timezone'))->format('Y-m-d H:i'),
            ])->values()->all(),
        ];
    }
}
