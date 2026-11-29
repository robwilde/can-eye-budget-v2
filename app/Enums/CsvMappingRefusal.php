<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Why a column mapping cannot be imported. The screen and the API each word it for their reader.
 */
enum CsvMappingRefusal: string
{
    case NoDateColumn = 'no-date-column';

    case NoAmountColumn = 'no-amount-column';

    case BothAmountColumns = 'both-amount-columns';

    case NoTypeColumn = 'no-type-column';
}
