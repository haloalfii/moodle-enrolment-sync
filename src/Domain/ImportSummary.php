<?php

declare(strict_types=1);

namespace EnrolmentSync\Domain;

final class ImportSummary
{
    public int $totalRows = 0;
    public int $created = 0;
    public int $updated = 0;
    public int $unchanged = 0;
    public int $skipped = 0;
    public int $conflict = 0;
    public float $durationMs = 0.0;

    public function record(Action $action): void
    {
        $this->totalRows++;
        match ($action) {
            Action::CREATE => $this->created++,
            Action::UPDATE => $this->updated++,
            Action::UNCHANGED => $this->unchanged++,
            Action::SKIP => $this->skipped++,
            Action::CONFLICT => $this->conflict++,
        };
    }

    /**
     * @return array{
     *     total_rows: int,
     *     create: int,
     *     update: int,
     *     unchanged: int,
     *     skip: int,
     *     conflict: int,
     *     duration_ms: float
     * }
     */
    public function toArray(): array
    {
        return [
            'total_rows' => $this->totalRows,
            'create' => $this->created,
            'update' => $this->updated,
            'unchanged' => $this->unchanged,
            'skip' => $this->skipped,
            'conflict' => $this->conflict,
            'duration_ms' => round($this->durationMs, 2),
        ];
    }
}
