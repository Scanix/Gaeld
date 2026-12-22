<?php

namespace App\Domains\Accounting\Exceptions;

use DomainException;

class VatPeriodLockedException extends DomainException
{
    public function __construct(public readonly string $date, bool $review = false)
    {
        parent::__construct(__($review ? 'app.vat_period_review' : 'app.vat_period_locked'));
    }
}
