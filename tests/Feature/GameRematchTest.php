<?php

use App\Data\PlayerIdentity;
use App\Enums\GameMode;
use App\Enums\GameStatus;
use App\Game\GameEngine;
use App\Models\Game;
use App\Models\User;

beforeEach(function (): void {
    $this->requester = User::factory()->create();
    $this->opponent = User::factory()->create();
    $this->outsider = User::factory()->create();

    $this->requesterIdentity = new PlayerIdentity(user: $this->requester, guest: null);
    $this->opponentIdentity = new PlayerIdentity(user: $this->opponent, guest: null);

    $engine = app(GameEngine::class);
    $this->game = $engine->createGame($this->requesterIdentity, GameMode::Classic);
    $engine->joinGame($this->game, $this->opponentIdentity);
    $this->game->update(['status' => GameStatus::Finished]);
});

it('allows the opponent to decline a pending rematch and request again later', function (): void {
    $engine = app(GameEngine::class);
    $engine->requestRematch($this->game, $this->requesterIdentity);

    $response = $this->actingAs($this->opponent)
        ->postJson(route('games.rematch.decline', $this->game));

    $response->assertOk()
        ->assertJsonPath('viewer.rematch_declined', true)
        ->assertJsonPath('players.0.rematch_requested', false)
        ->assertJsonPath('players.1.rematch_declined', true);

    $engine->requestRematch($this->game, $this->requesterIdentity);

    expect($this->game->fresh()->players->firstWhere('slot', 2)->rematch_declined)->toBeFalse();
});

it('rejects rematch declines without a pending opponent request or from a nonparticipant', function (): void {
    $this->actingAs($this->outsider)
        ->postJson(route('games.rematch.decline', $this->game))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'You are not a participant in this mission.');

    $this->actingAs($this->opponent)
        ->postJson(route('games.rematch.decline', $this->game))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'There is no rematch request to decline.');

    expect($this->game->fresh()->players->every(fn ($player): bool => ! $player->rematch_declined))->toBeTrue();
});

it('rejects declining after a rematch has already been accepted', function (): void {
    $engine = app(GameEngine::class);
    $engine->requestRematch($this->game, $this->requesterIdentity);
    $rematch = $engine->requestRematch($this->game, $this->opponentIdentity);

    expect($rematch)->toBeInstanceOf(Game::class);

    $this->actingAs($this->requester)
        ->postJson(route('games.rematch.decline', $this->game))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'A rematch has already been accepted.');
});
