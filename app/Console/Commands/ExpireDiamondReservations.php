<?php

namespace App\Console\Commands;

use App\Models\Diamond;
use App\Models\DiamondReservationLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ExpireDiamondReservations extends Command
{
    protected $signature = 'diamonds:expire-reservations';

    protected $description = 'Release expired Memo and Hold diamond reservations.';

    public function handle(): int
    {
        $now = now();
        $released = 0;

        Diamond::query()
            ->whereIn('lock_status', ['memo', 'hold'])
            ->whereNotNull('lock_expires_at')
            ->where('lock_expires_at', '<=', $now)
            ->orderBy('id')
            ->chunkById(100, function ($diamonds) use ($now, &$released) {
                foreach ($diamonds as $candidate) {
                    $didRelease = DB::transaction(function () use ($candidate, $now) {
                        $diamond = Diamond::query()->lockForUpdate()->find($candidate->id);

                        if (! $diamond || ! in_array($diamond->lock_status, ['memo', 'hold'], true)
                            || ! $diamond->lock_expires_at || $diamond->lock_expires_at->gt($now)) {
                            return false;
                        }

                        DiamondReservationLog::query()
                            ->where('diamond_id', $diamond->id)
                            ->whereNull('unlocked_at')
                            ->latest('id')
                            ->first()
                            ?->update(['unlocked_at' => $now, 'unlock_reason' => 'expired']);

                        DiamondReservationLog::create([
                            'diamond_id' => $diamond->id,
                            'user_id' => $diamond->locked_by_user_id,
                            'action' => 'expired',
                            'status' => 'available',
                            'locked_at' => $diamond->locked_at,
                            'expires_at' => $diamond->lock_expires_at,
                            'unlocked_at' => $now,
                            'unlock_reason' => 'expired',
                        ]);

                        $diamond->update([
                            'status' => 'available',
                            'lock_status' => null,
                            'locked_by_user_id' => null,
                            'locked_at' => null,
                            'lock_expires_at' => null,
                        ]);

                        return true;
                    }, 3);

                    $released += $didRelease ? 1 : 0;
                }
            });

        $this->info("Released {$released} expired reservation(s).");

        return self::SUCCESS;
    }
}
