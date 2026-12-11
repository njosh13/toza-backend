<?php

declare(strict_types=1);

namespace App\Domain\Taxation\Scanning;

/** The default: no scanner configured. Type and size are still checked from the bytes. */
final class NullScanner implements VoucherScanner
{
    public function isClean(string $absolutePath): bool
    {
        return true;
    }
}