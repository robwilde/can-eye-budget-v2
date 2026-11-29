<?php

declare(strict_types=1);

namespace App\Enums;

use Carbon\CarbonImmutable;

/**
 * Which first dates a new plan may have. A plan typed into the modal or sent to the API starts after
 * today; a bill declared from its first due date may start today; a plan found in past charges keeps the
 * date of the first charge.
 */
enum PlanStartPolicy: string
{
    case AfterToday = 'after-today';
    case TodayOrLater = 'today-or-later';
    case Anchored = 'anchored';

    /** The first allowed start, or null when any date is allowed. */
    public function earliest(CarbonImmutable $today): ?CarbonImmutable
    {
        return match ($this) {
            self::AfterToday => $today->startOfDay()->addDay(),
            self::TodayOrLater => $today->startOfDay(),
            self::Anchored => null,
        };
    }

    public function refusal(): ?PlanRefusal
    {
        return match ($this) {
            self::AfterToday => PlanRefusal::StartNotAfterToday,
            self::TodayOrLater => PlanRefusal::StartInPast,
            self::Anchored => null,
        };
    }
}
