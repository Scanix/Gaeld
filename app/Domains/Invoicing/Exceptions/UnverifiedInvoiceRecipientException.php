<?php

namespace App\Domains\Invoicing\Exceptions;

final class UnverifiedInvoiceRecipientException extends InvalidInvoiceStateException
{
    public function __construct()
    {
        parent::__construct(__('app.invoice_recipient_review_required'), 409);
    }
}
