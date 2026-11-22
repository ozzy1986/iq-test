<?php

declare(strict_types=1);

namespace Iq\Test;

enum SessionStatus: string
{
    case Started = 'started';
    case Finished = 'finished';
}
