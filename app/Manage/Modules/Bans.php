<?php

namespace App\Manage\Modules;

use App\Manage\Module;
use App\Models\BannedBowler;
use App\Models\Player;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class Bans extends Module
{
    public function key(): string { return 'bans'; }
    public function model(): string { return BannedBowler::class; }
    public function permissions(): array { return ['create' => 'bans.manage', 'edit' => 'bans.manage', 'delete' => 'bans.manage']; }
    public function with(): array { return ['player:id,name,photo']; }

    public function rules(?Model $model, User $user): array
    {
        return [
            'player_id'    => ['required', 'integer', 'exists:players,id'],
            'reason'       => ['required', 'string', 'max:1000'],
            'banned_from'  => ['required', 'date'],
            'banned_until' => ['nullable', 'date', 'after:banned_from'],
            'notes'        => ['nullable', 'string', 'max:2000'],
            'is_active'    => ['sometimes', 'boolean'],
        ];
    }

    public function filter(Builder $query, Request $request): void
    {
        $query->when($request->has('active'), fn ($q) => $q->where('is_active', $request->boolean('active')))->latest('banned_from');
    }

    public function prepare(array $data, ?Model $model, User $user): array
    {
        return $model ? $data : $data + ['is_active' => true, 'issued_by' => $user->id];
    }

    public function saved(Model $model, array $data, User $user, bool $created): void
    {
        self::syncPlayer((int) $model->player_id);
        if (! $created && $model->wasChanged('player_id')) {
            self::syncPlayer((int) $model->getOriginal('player_id'));
        }
    }

    public function deleting(Model $model): void
    {
        $playerId = (int) $model->player_id;
        // Recompute the player's bowling status once the ban row is gone.
        \Illuminate\Support\Facades\DB::afterCommit(fn () => self::syncPlayer($playerId));
    }

    public static function syncPlayer(int $playerId): void
    {
        $banned = BannedBowler::where('player_id', $playerId)->where('is_active', true)->exists();
        $player = Player::find($playerId);

        if ($player && ($banned || $player->bowling_action_status === 'banned')) {
            $player->update(['bowling_action_status' => $banned ? 'banned' : 'legal']);
        }
    }
}
