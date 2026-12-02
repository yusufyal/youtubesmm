<?php

namespace App\Console\Commands;

use App\Services\RetapaysService;
use Illuminate\Console\Command;

class RetapaysCheck extends Command
{
    protected $signature = 'retapays:check {--limit=50}';

    protected $description = 'Poll open Retapays checkouts and apply their status';

    public function handle(RetapaysService $retapays): int
    {
        $counts = $retapays->syncOpen((int) $this->option('limit'));

        if ($counts === []) {
            $this->info('No open Retapays payments to check.');

            return self::SUCCESS;
        }

        foreach ($counts as $status => $count) {
            $this->line("{$status}: {$count}");
        }

        return self::SUCCESS;
    }
}
