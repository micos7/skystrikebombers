<?php

namespace App\Console\Commands;

use App\Enums\GameStatus;
use App\Models\Game;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('games:prune
    {--stale-minutes=60 : Minutes of inactivity before waiting or deploying missions are abandoned}
    {--playing-minutes=180 : Minutes of inactivity before combat missions are abandoned}
    {--retention-days=30 : Days to retain finished or abandoned missions}')]
#[Description('Abandon stale missions and delete old finished ones.')]
class PruneStaleGames extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $staleBefore = now()->subMinutes((int) $this->option('stale-minutes'));
        $playingBefore = now()->subMinutes((int) $this->option('playing-minutes'));
        $retentionBefore = now()->subDays((int) $this->option('retention-days'));

        $abandoned = Game::query()
            ->whereIn('status', [GameStatus::Waiting->value, GameStatus::Placing->value])
            ->where('updated_at', '<', $staleBefore)
            ->update([
                'status' => GameStatus::Abandoned->value,
                'finished_at' => now(),
            ]);

        $abandoned += Game::query()
            ->where('status', GameStatus::Playing->value)
            ->where('updated_at', '<', $playingBefore)
            ->update([
                'status' => GameStatus::Abandoned->value,
                'finished_at' => now(),
            ]);

        $deleted = Game::query()
            ->whereIn('status', [GameStatus::Finished->value, GameStatus::Abandoned->value])
            ->where('finished_at', '<', $retentionBefore)
            ->delete();

        $this->info("Abandoned {$abandoned} stale mission(s) and deleted {$deleted} old mission(s).");

        return self::SUCCESS;
    }
}
