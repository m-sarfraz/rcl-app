<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\PollResource;
use App\Models\Poll;
use App\Models\PollOption;
use App\Models\PollVote;
use App\Support\ApiResponse;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PollController extends Controller
{
    /**
     * Cast a vote — signed-in users only, one vote per account per poll.
     * A unique index (poll_id, user_id) backs the check, so two taps racing
     * each other still produce exactly one vote.
     */
    public function vote(Request $request, Poll $poll): JsonResponse
    {
        $validated = $request->validate([
            'option_id' => 'required|integer',
        ]);

        if (! $poll->is_active || ($poll->ends_at && $poll->ends_at->isPast())) {
            return ApiResponse::error(__('polls.closed'), 422, [], 'poll_closed');
        }

        $option = PollOption::where('poll_id', $poll->id)->find($validated['option_id']);

        if (! $option) {
            return ApiResponse::error(__('polls.invalid_option'), 422, [], 'invalid_option');
        }

        $user = $request->user();

        if ($already = PollVote::where('poll_id', $poll->id)->where('user_id', $user->id)->first()) {
            return $this->alreadyVoted($already->poll_option_id);
        }

        try {
            PollVote::create([
                'poll_id'        => $poll->id,
                'poll_option_id' => $option->id,
                'user_id'        => $user->id,
                'ip_address'     => $request->ip(),
            ]);
        } catch (QueryException) {
            $existing = PollVote::where('poll_id', $poll->id)->where('user_id', $user->id)->value('poll_option_id');

            return $this->alreadyVoted($existing);
        }

        return ApiResponse::success($this->present($poll, $option->id), __('polls.recorded'));
    }

    public function show(Request $request, Poll $poll): JsonResponse
    {
        $mine = ($user = $request->user('sanctum'))
            ? PollVote::where('poll_id', $poll->id)->where('user_id', $user->id)->value('poll_option_id')
            : null;

        return ApiResponse::success($this->present($poll, $mine));
    }

    private function present(Poll $poll, ?int $myOptionId): array
    {
        $poll->load(['options' => fn ($q) => $q->withCount('votes')->orderBy('display_order')]);

        return array_merge((new PollResource($poll))->resolve(), ['my_option_id' => $myOptionId]);
    }

    private function alreadyVoted(?int $optionId): JsonResponse
    {
        return ApiResponse::error(__('polls.already_voted'), 409, ['voted_option_id' => [$optionId]], 'already_voted');
    }
}
