<?php

declare(strict_types=1);

namespace App\Domain\Calculation;

use RuntimeException;

/** The engine refused the inputs (a malformed combination, not a missing figure). The controller answers 422. */
final class CalculationException extends RuntimeException
{
    public function __construct(string $message, public readonly string $field = 'inputs', ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
