<?php

declare(strict_types=1);

namespace EnrolmentSync\Domain;

use DateTimeImmutable;

final readonly class ParsedRow
{
    public function __construct(
        public int $line,
        public string $email,
        public string $firstName,
        public string $lastName,
        public string $courseCode,
        public Role $role,
        public DateTimeImmutable $startsAt,
        public DateTimeImmutable $endsAt,
        public Status $status,
        public DateTimeImmutable $sourceUpdatedAt,
    ) {
    }

    public function pairKey(): string
    {
        return $this->email . "\0" . $this->courseCode;
    }

    public function updatedAtMicros(): int
    {
        return ((int) $this->sourceUpdatedAt->format('U') * 1_000_000)
            + (int) $this->sourceUpdatedAt->format('u');
    }
}
