<?php

declare(strict_types=1);

namespace App\Domain\Reporting;

use App\Support\OrderCalendar;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** The `from` and `to` of a dashboard or report: 1 January of this year to today, in Nairobi days (api-contract section 17). */
final readonly class Period
{
    public function __construct(public string $from, public string $to) {}

    public static function from(Request $request): self
    {
        $data = Validator::make($request->query(), [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ])->validate();

        $calendar = OrderCalendar::make();
        $today = $calendar->todayString();

        $from = $data['from'] ?? $calendar->today()->format('Y').'-01-01';
        $to = $data['to'] ?? $today;

        if ($from > $to) {
            throw ValidationException::withMessages(['from' => ['The from date must not be after the to date.']]);
        }

        return new self($from, $to);
    }

    /** @return list<string> every calendar month from `from`'s to `to`'s, as YYYY-MM */
    public function months(): array
    {
        $months = [];
        [$y, $m] = array_map('intval', explode('-', substr($this->from, 0, 7)));
        [$ey, $em] = array_map('intval', explode('-', substr($this->to, 0, 7)));

        while ($y < $ey || ($y === $ey && $m <= $em)) {
            $months[] = sprintf('%04d-%02d', $y, $m);
            $m++;
            if ($m > 12) {
                $m = 1;
                $y++;
            }
        }

        return $months;
    }

    /** @return array{from: string, to: string} */
    public function toArray(): array
    {
        return ['from' => $this->from, 'to' => $this->to];
    }
}
