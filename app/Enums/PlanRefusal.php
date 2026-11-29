<?php

declare(strict_types=1);

namespace App\Enums;

use Symfony\Component\HttpFoundation\Response;

/**
 * Why a plan write was refused. The writer decides; each caller picks the field or toast it shows
 * the message on, and the API turns the status into its response code.
 */
enum PlanRefusal: string
{
    case Duplicate = 'duplicate';
    case PayCycleIncome = 'pay-cycle-income';
    case RecurringOff = 'recurring-off';
    case UntrackedAccount = 'untracked-account';
    case HiddenCategory = 'hidden-category';
    case StartNotAfterToday = 'start-not-after-today';
    case StartInPast = 'start-in-past';

    public function message(): string
    {
        return match ($this) {
            self::Duplicate => __('A plan like this already exists.'),
            self::PayCycleIncome => __('Pay cycle income is managed elsewhere'),
            self::RecurringOff => __('Recurring is switched off. Switch it on in Settings → Recurring.'),
            self::UntrackedAccount => __('Pick one of your tracked accounts.'),
            self::HiddenCategory => __('Pick a category that is not hidden.'),
            self::StartNotAfterToday => __('Planned transactions start after today.'),
            self::StartInPast => __('The first due date cannot be in the past.'),
        };
    }

    /** The message for a screen that accepts a detected series, which has no account or category picker. */
    public function suggestionMessage(): string
    {
        return match ($this) {
            self::UntrackedAccount => __('That series is on an account you do not track.'),
            self::Duplicate => __('You already have a plan for this series.'),
            default => $this->message(),
        };
    }

    public function status(): int
    {
        return match ($this) {
            self::Duplicate => Response::HTTP_CONFLICT,
            self::PayCycleIncome => Response::HTTP_FORBIDDEN,
            self::RecurringOff => Response::HTTP_NOT_FOUND,
            self::UntrackedAccount, self::HiddenCategory, self::StartNotAfterToday, self::StartInPast => Response::HTTP_UNPROCESSABLE_ENTITY,
        };
    }
}
