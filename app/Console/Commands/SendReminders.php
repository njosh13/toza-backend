<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Notifications\ReminderRunner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * The daily reminder job (api-contract section 13): deemed-agreement and estimate-expiry countdowns, interest nudges and
 * the no-bill nudge, for every firm. Idempotent.
 */
#[Signature('reminders:send')]
#[Description('Create the daily reminders: deemed agreement, estimate expiry, interest and unbilled completed matters')]
final class SendReminders extends Command
{
    public function handle(ReminderRunner $reminders): int
    {
        $counts = $reminders->run();

        foreach ($counts as $type => $count) {
            if ($count > 0) {
                $this->line("{$type}: {$count}");
            }
        }

        $this->info('Reminders created: '.array_sum($counts).'.');

        return self::SUCCESS;
    }
}