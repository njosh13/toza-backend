<?php

declare(strict_types=1);

namespace App\Enums;

/** Engagement letter lifecycle (api-contract section 10). */
enum EngagementLetterStatus: string
{
    case Draft = 'draft';
    case Issued = 'issued';
    case Signed = 'signed';

    /** @return list<string> */
    public function allowedActions(): array
    {
        return match ($this) {
            self::Draft => ['edit', 'delete', 'issue'],
            self::Issued => ['sign'],
            self::Signed => [],
        };
    }

    public function allows(string $action): bool
    {
        return in_array($action, $this->allowedActions(), true);
    }

    /** How far along: the matter shows the most advanced of its letters. */
    public function rank(): int
    {
        return match ($this) {
            self::Draft => 1,
            self::Issued => 2,
            self::Signed => 3,
        };
    }
}
