<?php

declare(strict_types=1);

namespace App\Domain\Taxation\Scanning;

use Symfony\Component\HttpKernel\Exception\HttpException;

/** A malware check run on an uploaded voucher before it is stored. */
interface VoucherScanner
{
    /**
     * @return bool true when the file is clean
     *
     * @throws HttpException 503 when the scanner is switched on but cannot be reached (fail closed)
     */
    public function isClean(string $absolutePath): bool;
}