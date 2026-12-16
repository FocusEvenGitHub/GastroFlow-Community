<?php

declare(strict_types=1);

namespace App;

/**
 * A payment that breaks one of spec 092's rules. $errorCode is the API code
 * OrderController answers with (INVALID_PAYMENT, PAYMENT_REQUIRED or
 * FISCAL_DISABLED); the message is user-facing Portuguese, shown as-is.
 */
final class InvalidPaymentException extends \DomainException
{
    public function __construct(string $message, public readonly string $errorCode = 'INVALID_PAYMENT')
    {
        parent::__construct($message);
    }
}
