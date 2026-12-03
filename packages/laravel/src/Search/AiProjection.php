<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio\Search;

use Illuminate\Support\Facades\DB;

/** Bounded current-version AI projection, separate from user and Spatie tags. */
final class AiProjection
{
    public function forEntries(iterable $entries): array
    {
        if (config('media-studio.intelligence.enabled') !== true) {
            return [];
        }
        $ids = [];
        foreach ($entries as $entry) {
            $ids[] = $entry->id;
        }
        if ($ids === []) {
            return [];
        }
        if (count($ids) > 120) {
            throw new \InvalidArgumentException('AI projection batches cannot exceed 120 entries.');
        }
        $latest = DB::table('fms_image_analyses as candidate')->select('candidate.id')
            ->whereColumn('candidate.entry_id', 'e.id')->whereColumn('candidate.version_id', 'e.current_version_id')
            ->orderByDesc('candidate.created_at')->orderByDesc('candidate.id')->limit(1);
        $entriesWithAnalysis = DB::table('fms_entries as e')->whereIn('e.id', $ids)->whereNull('e.trashed_at')
            ->select('e.id')->selectSub($latest, 'analysis_id');
        $analyses = DB::table('fms_image_analyses as a')->joinSub($entriesWithAnalysis, 'latest', 'latest.analysis_id', '=', 'a.id')
            ->get(['a.id', 'a.description', 'latest.id as entry_id']);
        if ($analyses->isEmpty()) {
            return [];
        }
        $labels = DB::table('fms_ai_labels')->whereIn('analysis_id', $analyses->pluck('id'))->where('review_state', '!=', 'rejected')
            ->orderBy('id')->get(['analysis_id', 'name'])->groupBy('analysis_id');
        $result = [];
        foreach ($analyses as $analysis) {
            $names = $labels->get($analysis->id)?->pluck('name')->all() ?? [];
            $text = trim($analysis->description.' '.implode(' ', $names));
            $result[$analysis->entry_id] = ['text' => $text, 'hash' => hash('sha256', $analysis->id.':'.$text)];
        }

        return $result;
    }
}
