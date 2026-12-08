<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Estimate\EstimateWorkflow;
use Illuminate\Console\Command;

/** Daily (Nairobi): sent estimates whose valid_until has passed become expired. Safe to run twice. */
final class ExpireEstimates extends Command
{
    protected $signature = 'estimates:expire';

    protected $description = 'Mark sent estimates whose validity has passed as expired';

    public function handle(EstimateWorkflow $workflow): int
    {
        $this->info("Expired {$workflow->expireDue()} estimate(s).");

        return self::SUCCESS;
    }
}
