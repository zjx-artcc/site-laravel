<?php

namespace App\Jobs;

use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class SyncVatsimSessions implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $from, public string $to) {}

    public function handle(): void
    {
        $cursor = Carbon::parse($this->from)->utc()->startOfMonth();
        $end = Carbon::parse($this->to)->utc()->startOfMonth();

        $members = User::query()
            ->where('rostered', true)
            ->select('id')
            ->orderBy('id');
        $memberCount = (clone $members)->count();
        $queued = 0;
        $pageDelay = $this->pageDelay();

        while ($cursor->lessThanOrEqualTo($end)) {
            $year = $cursor->year;
            $month = $cursor->month;

            $members->eachById(function (User $user) use (&$queued, $year, $month, $pageDelay): void {
                SyncVatsimMemberSessions::dispatch($user->id, $year, $month)
                    ->delay(now()->addSeconds($queued * $pageDelay));
                $queued++;
            });

            $cursor->addMonthNoOverflow();
        }

        Log::debug('Queued VATSIM member statistics syncs', [
            'from' => $this->from,
            'to' => $this->to,
            'member_count' => $memberCount,
            'job_count' => $queued,
            'page_delay_seconds' => $pageDelay,
        ]);
    }

    private function pageDelay(): int
    {
        return (int) ceil(60 / max(1, config('app.vatsim_stats_sync_rate_limit')));
    }
}
