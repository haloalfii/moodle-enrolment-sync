<?php

declare(strict_types=1);

namespace EnrolmentSync\Domain;

enum Role: string
{
    case STUDENT = 'student';
    case TEACHER = 'teacher';
    case ASSISTANT = 'assistant';

    public function toCode(): int
    {
        return match ($this) {
            self::STUDENT => 1,
            self::TEACHER => 2,
            self::ASSISTANT => 3,
        };
    }
}
