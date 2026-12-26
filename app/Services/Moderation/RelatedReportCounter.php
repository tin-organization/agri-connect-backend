<?php

namespace App\Services\Moderation;

use App\Models\Report;
use Illuminate\Support\Collection;

/**
 * Adds `related_count` (how many reports exist for the same target) to each report in a list,
 * in one grouped query (BE-5.6.1; reused by the admin stats recent reports, BE-9.2).
 */
class RelatedReportCounter
{
    /** @param Collection<int, Report> $reports */
    public function attach(Collection $reports): void
    {
        if ($reports->isEmpty()) {
            return;
        }

        $counts = Report::query()
            ->selectRaw('reportable_type, reportable_id, COUNT(*) as total')
            ->where(function ($query) use ($reports) {
                foreach ($reports as $report) {
                    $query->orWhere(function ($pair) use ($report) {
                        $pair->where('reportable_type', $report->reportable_type)
                            ->where('reportable_id', $report->reportable_id);
                    });
                }
            })
            ->groupBy('reportable_type', 'reportable_id')
            ->get()
            ->mapWithKeys(fn ($row) => [
                $row->reportable_type.':'.$row->reportable_id => (int) $row->total,
            ]);

        foreach ($reports as $report) {
            $report->setAttribute('related_count', $counts[$report->reportable_type.':'.$report->reportable_id] ?? 0);
        }
    }
}
