<?php

declare(strict_types=1);

namespace EnrolmentSync\Domain;

enum Status: string
{
    case ACTIVE = 'active';
    case SUSPENDED = 'suspended';
}
