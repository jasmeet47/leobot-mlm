<?php

namespace App\Console\Commands;

use App\Jobs\ProcessCopyTradingOperation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class RecoverCopyTrading extends Command
{
    protected $signature = 'copy-trading:recover {--limit=100 : Maximum recoverable outbox records}';

    protected $description = 'Requeue interrupted copy-trading outbox records; never enable trading or bypass gates';

    public function handle(): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        if (! $limit) {
            $this->error('Limit must be 1–1000.');

            return self::FAILURE;
        }
        $ids = DB::table('copy_operations')->whereIn('status', ['queued', 'uncertain'])->where('updated_at', '<', now()->subMinutes(2))->orderBy('id')->limit($limit)->pluck('id');
        foreach ($ids as $id) {
            ProcessCopyTradingOperation::dispatch((int) $id);
        }
        $this->info('Copy recovery queued '.count($ids).' operations; execution gates still apply.');

        return self::SUCCESS;
    }
}
