<?php

namespace App\Console\Commands;

use App\Enums\GameStatus;
use App\Game\GameEngine;
use App\Models\Game;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('games:resolve-timeouts')]
#[Description('Resolve turns whose countdown has expired, as a safety net for absent clients.')]
class ResolveTurnTimeouts extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(GameEngine $engine): int
    {
        Game::query()
            ->where('status', GameStatus::Playing)
            ->whereNotNull('turn_started_at')
            ->where('turn_started_at', '<=', now()->subSeconds(25))
            ->eachById(static function (Game $game) use ($engine): void {
                $engine->resolveExpiredTurn($game);
            });

        $this->info('Turn timeout sweep complete.');

        return self::SUCCESS;
    }
}
