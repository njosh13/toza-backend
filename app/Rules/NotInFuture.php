<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\OrderCalendar;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** A business date (`Y-m-d`) that is not after today in Nairobi. */
final class NotInFuture implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && OrderCalendar::make()->isFuture($value)) {
            $fail('The :attribute must not be in the future.');
        }
    }
}
