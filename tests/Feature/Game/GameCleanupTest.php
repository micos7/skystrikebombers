<?php

use App\Data\PlayerIdentity;
use App\Enums\GameMode;
use App\Enums\GameStatus;
use App\Game\GameEngine;
use App\Models\Game;
use App\Models\User;

it('allows the host to cancel a waiting mission', function (): void {
    $host = User::factory()->create();
    $engine = app(GameEngine::class);

    $game = $engine->createGame(new PlayerIdentity(user: $host, guest: null), GameMode::Classic);

    $this->actingAs($host)
        ->delete(route('games.cancel', $game))
        ->assertRedirect(route('home'));

    expect($game->fresh()->status)->toBe(GameStatus::Abandoned)
        ->and($game->fresh()->finished_at)->not->toBeNull();
});

it('returns the cancelled mission state to JSON clients', function (): void {
    $host = User::factory()->create();
    $engine = app(GameEngine::class);

    $game = $engine->createGame(new PlayerIdentity(user: $host, guest: null), GameMode::Classic);

    $this->actingAs($host)
        ->deleteJson(route('games.cancel', $game))
        ->assertSuccessful()
        ->assertJsonPath('status', GameStatus::Abandoned->value);
});

it('rejects cancellation by non-participants or after the mission starts', function (): void {
    $host = User::factory()->create();
    $challenger = User::factory()->create();
    $other = User::factory()->create();
    $engine = app(GameEngine::class);

    $waiting = $engine->createGame(new PlayerIdentity(user: $host, guest: null), GameMode::Classic);

    $this->actingAs($other)
        ->deleteJson(route('games.cancel', $waiting))
        ->assertStatus(422);

    $started = $engine->createGame(new PlayerIdentity(user: $host, guest: null), GameMode::Classic);
    $engine->joinGame($started, new PlayerIdentity(user: $challenger, guest: null));

    $this->actingAs($host)
        ->deleteJson(route('games.cancel', $started))
        ->assertStatus(422);

    expect($waiting->fresh()->status)->toBe(GameStatus::Waiting)
        ->and($started->fresh()->status)->toBe(GameStatus::Placing);
});

it('abandons stale missions in every unfinished phase', function (): void {
    $this->travelTo(now()->subHours(4));

    $waiting = Game::factory()->create(['status' => GameStatus::Waiting]);
    $placing = Game::factory()->create(['status' => GameStatus::Placing]);
    $playing = Game::factory()->create(['status' => GameStatus::Playing]);

    $this->travelBack();

    $fresh = Game::factory()->create(['status' => GameStatus::Waiting]);

    $this->artisan('games:prune')->assertSuccessful();

    expect($waiting->fresh()->status)->toBe(GameStatus::Abandoned)
        ->and($placing->fresh()->status)->toBe(GameStatus::Abandoned)
        ->and($playing->fresh()->status)->toBe(GameStatus::Abandoned)
        ->and($fresh->fresh()->status)->toBe(GameStatus::Waiting)
        ->and($waiting->fresh()->finished_at)->not->toBeNull();
});

it('deletes missions past the retention window but keeps recent ones', function (): void {
    $this->travelTo(now()->subDays(31));

    $oldFinished = Game::factory()->create([
        'status' => GameStatus::Finished,
        'winner_slot' => 1,
        'finished_at' => now(),
    ]);
    $oldAbandoned = Game::factory()->create([
        'status' => GameStatus::Abandoned,
        'finished_at' => now(),
    ]);

    $this->travelBack();

    $recentFinished = Game::factory()->create([
        'status' => GameStatus::Finished,
        'winner_slot' => 1,
        'finished_at' => now(),
    ]);

    $this->artisan('games:prune')->assertSuccessful();

    expect(Game::query()->whereKey($oldFinished->getKey())->exists())->toBeFalse()
        ->and(Game::query()->whereKey($oldAbandoned->getKey())->exists())->toBeFalse()
        ->and(Game::query()->whereKey($recentFinished->getKey())->exists())->toBeTrue();
});
