<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\RechargeController;
use App\Models\Recharge;
use Illuminate\Console\Command;

/**
 * Pending/unknown recharge ka status A1Topup se check karke settle karta hai.
 * Isse app band ho tab bhi ANB ka hisaab theek ho jata hai:
 *  success -> ANB katta hai, failed -> kuch nahi.
 */
class SyncPendingRecharges extends Command
{
    protected $signature = 'recharge:sync-pending {--limit=50} {--older-than=1}';

    protected $description = 'Pending recharge ka status A1Topup se check karke final karta hai';

    public function handle(RechargeController $recharge): int
    {
        $rows = Recharge::query()
            ->whereIn('status', ['processing', 'unknown'])
            ->where('created_at', '<=', now()->subMinutes((int) $this->option('older-than')))
            ->orderBy('id')
            ->limit((int) $this->option('limit'))
            ->get();

        if ($rows->isEmpty()) {
            $this->info('No pending recharge to sync.');

            return self::SUCCESS;
        }

        foreach ($rows as $row) {
            $status = $recharge->syncWithProvider($row);
            $this->line("{$row->order_id}: {$status}");
        }

        return self::SUCCESS;
    }
}
