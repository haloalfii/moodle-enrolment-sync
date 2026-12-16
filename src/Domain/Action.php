<?php

declare(strict_types=1);

namespace EnrolmentSync\Domain;

enum Action: string
{
    case CREATE = 'create';
    case UPDATE = 'update';
    case UNCHANGED = 'unchanged';
    case SKIP = 'skip';
    case CONFLICT = 'conflict';
}
