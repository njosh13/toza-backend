<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Billing\BillWorkflow;
use Illuminate\Console\Command;

/** Rule 6, daily: issued bills past their deemed-agreed date become agreed (basis deemed). */
final class DeemBillsAgreed extends Command
{
    protected $signature = 'bills:deem-agreed';

    protected $description = 'Mark issued bills that were not disputed as agreed once their deemed-agreement date has passed';

    public function handle(BillWorkflow $bills): int
    {
        $this->info("Deemed agreed: {$bills->deemAgreedDue()}");

        return self::SUCCESS;
    }
}