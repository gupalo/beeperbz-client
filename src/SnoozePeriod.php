<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient;

enum SnoozePeriod: string
{
    case OneHour = '1h';
    case OneDay = '24h';
}
