<?php

use App\Data\PlayerIdentity;
use App\Enums\GameMode;
use App\Enums\GameStatus;
use App\Enums\MissileType;
use App\Events\Game\GameFinished;
use App\Events\Game\TurnTimedOut;
use App\Game\GameEngine;
use App\Game\PlaneGeometry;
use App\Models\Game;
use App\Models\GuestPlayer;
use App\Models\User;
use Illuminate\Support\Facades\Event;

/**
 * @return array{0: Game, 1: array<int, PlayerIdentity>}
 */
function startTimeoutTestGame(GameEngine $engine, PlaneGeometry $geometry, ?int $turnTimerSeconds = 25): array
{
    $identities = [
        1 => new PlayerIdentity(user: null, guest: GuestPlayer::factory()->create()),
        2 => new PlayerIdentity(user: null, guest: GuestPlayer::factory()->create()),
    ];

    $game = $engine->createGame($identities[1], GameMode::Blitz, [
        'turn_timer_seconds' => $turnTimerSeconds,
    ]);

    $engine->joinGame($game, $identities[2]);
    $engine->placeFleet($game, $identities[1], $geometry->generateRandomFleet(GameMode::Blitz, 10));
    $started = $engine->placeFleet($game, $identities[2], $geometry->generateRandomFleet(GameMode::Blitz, 10));

    return [$started, $identities];
}

it('skips the turn when the turn timer expires', function (): void {
    Event::fake();

    $engine = app(GameEngine::class);
    [$game] = startTimeoutTestGame($engine, app(PlaneGeometry::class));

    $timedOutSlot = $game->current_turn_slot;

    $this->travel(26)->seconds();

    $resolved = $engine->resolveExpiredTurn($game);

    expect($resolved->status)->toBe(GameStatus::Playing)
        ->and($resolved->current_turn_slot)->toBe($timedOutSlot === 1 ? 2 : 1)
        ->and($resolved->players->firstWhere('slot', $timedOutSlot)->turn_timeouts)->toBe(1);

    Event::assertDispatched(
        TurnTimedOut::class,
        fn (TurnTimedOut $event): bool => $event->player->slot === $timedOutSlot
            && $event->forfeited === false
    );
});

it('forfeits a player after a second timeout without firing', function (): void {
    Event::fake();

    $engine = app(GameEngine::class);
    [$game, $players] = startTimeoutTestGame($engine, app(PlaneGeometry::class));

    $timedOutSlot = $game->current_turn_slot;
    $opponent = $players[$timedOutSlot === 1 ? 2 : 1];

    $this->travel(26)->seconds();
    $engine->resolveExpiredTurn($game);
    $engine->fireShot($game->fresh(), $opponent, MissileType::Standard, 0, 0);

    $this->travel(26)->seconds();
    $resolved = $engine->resolveExpiredTurn($game->fresh());

    expect($resolved->status)->toBe(GameStatus::Finished)
        ->and($resolved->winner_slot)->toBe($timedOutSlot === 1 ? 2 : 1)
        ->and($resolved->players->firstWhere('slot', $timedOutSlot)->turn_timeouts)->toBe(2);

    Event::assertDispatched(
        TurnTimedOut::class,
        fn (TurnTimedOut $event): bool => $event->player->slot === $timedOutSlot
            && $event->forfeited === true
    );
    Event::assertDispatched(GameFinished::class);
});

it('resets timeout strikes when the player fires', function (): void {
    Event::fake();

    $engine = app(GameEngine::class);
    [$game, $players] = startTimeoutTestGame($engine, app(PlaneGeometry::class));

    $timedOutSlot = $game->current_turn_slot;
    $timedOutPlayer = $players[$timedOutSlot];
    $opponent = $players[$timedOutSlot === 1 ? 2 : 1];

    $this->travel(26)->seconds();
    $engine->resolveExpiredTurn($game);

    $engine->fireShot($game->fresh(), $opponent, MissileType::Standard, 0, 0);
    $engine->fireShot($game->fresh(), $timedOutPlayer, MissileType::Standard, 0, 1);

    expect($game->fresh()->players->firstWhere('slot', $timedOutSlot)->turn_timeouts)->toBe(0);
});

it('does not resolve a turn before the timer expires', function (): void {
    Event::fake();

    $engine = app(GameEngine::class);
    [$game] = startTimeoutTestGame($engine, app(PlaneGeometry::class));

    $currentSlot = $game->current_turn_slot;

    $this->travel(10)->seconds();

    $resolved = $engine->resolveExpiredTurn($game);

    expect($resolved->current_turn_slot)->toBe($currentSlot)
        ->and($resolved->players->firstWhere('slot', $currentSlot)->turn_timeouts)->toBe(0);

    Event::assertNotDispatched(TurnTimedOut::class);
});

it('does not enforce timeouts on games without a turn timer', function (): void {
    Event::fake();

    $engine = app(GameEngine::class);
    [$game] = startTimeoutTestGame($engine, app(PlaneGeometry::class), turnTimerSeconds: null);

    $currentSlot = $game->current_turn_slot;

    $this->travel(10)->minutes();

    $resolved = $engine->resolveExpiredTurn($game);

    expect($resolved->status)->toBe(GameStatus::Playing)
        ->and($resolved->current_turn_slot)->toBe($currentSlot)
        ->and($resolved->players->firstWhere('slot', $currentSlot)->turn_timeouts)->toBe(0);
});

it('resolves expired turns when the game state is polled', function (): void {
    Event::fake();

    $engine = app(GameEngine::class);
    $geometry = app(PlaneGeometry::class);

    $host = User::factory()->create();
    $challenger = User::factory()->create();

    $hostIdentity = new PlayerIdentity(user: $host, guest: null);
    $challengerIdentity = new PlayerIdentity(user: $challenger, guest: null);

    $game = $engine->createGame($hostIdentity, GameMode::Blitz, ['turn_timer_seconds' => 25]);
    $engine->joinGame($game, $challengerIdentity);
    $engine->placeFleet($game, $hostIdentity, $geometry->generateRandomFleet(GameMode::Blitz, 10));
    $started = $engine->placeFleet($game, $challengerIdentity, $geometry->generateRandomFleet(GameMode::Blitz, 10));

    $currentSlot = $started->current_turn_slot;

    $this->travel(26)->seconds();

    $this->actingAs($host)
        ->getJson(route('games.state', $started))
        ->assertSuccessful();

    expect($started->fresh()->current_turn_slot)->toBe($currentSlot === 1 ? 2 : 1);
});

it('resolves expired turns from the scheduled sweep', function (): void {
    Event::fake();

    $engine = app(GameEngine::class);
    [$game] = startTimeoutTestGame($engine, app(PlaneGeometry::class));

    $currentSlot = $game->current_turn_slot;

    $this->travel(26)->seconds();

    $this->artisan('games:resolve-timeouts')->assertSuccessful();

    expect($game->fresh()->current_turn_slot)->toBe($currentSlot === 1 ? 2 : 1);
});
