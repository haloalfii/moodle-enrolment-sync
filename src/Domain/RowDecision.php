<?php

declare(strict_types=1);

namespace EnrolmentSync\Domain;

final readonly class RowDecision
{
    /**
     * @param array<string, string> $rawRow
     */
    public function __construct(
        public int $line,
        public Action $action,
        public Reason $reason,
        public string $message = '',
        public ?ParsedRow $parsedRow = null,
        public array $rawRow = [],
    ) {
    }

    /**
     * @return array{line: int, action: string, reason: string}
     */
    public function toContractArray(): array
    {
        return [
            'line' => $this->line,
            'action' => $this->action->value,
            'reason' => $this->reason->value,
        ];
    }

    public function isRejected(): bool
    {
        return $this->action === Action::SKIP || $this->action === Action::CONFLICT;
    }
}
