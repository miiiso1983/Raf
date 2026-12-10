<?php

namespace App\Modules\FieldOps\Services;

/** Time-driven field transitions: no-shows, auto-approval, lapsed corrections, expired extension offers, task completion. */
class FieldSweeper
{
    public function __construct(private Work $work, private Extensions $extensions) {}

    public function run(): array
    {
        return ['no_shows' => $this->work->sweepNoShows()]
            + $this->work->sweepReviews()
            + ['extensions_expired' => $this->extensions->expire(), 'tasks_completed' => $this->work->sweepCompletion()];
    }
}
