<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use EnrolmentSync\Http\ApiRouter;

(new ApiRouter())->dispatch();
