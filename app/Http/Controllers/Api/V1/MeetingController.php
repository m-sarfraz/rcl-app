<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Meeting;
use App\Support\ApiResponse;
use App\Support\RichText;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Public list and detail of VCC meetings. */
class MeetingController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $page = Meeting::published()->with('edition:id,name')
            ->orderByRaw("CASE WHEN status = 'scheduled' AND meeting_at >= ? THEN 0 ELSE 1 END", [now()->startOfDay()])
            ->orderByDesc('meeting_at')
            ->paginate(20);

        return ApiResponse::success(
            collect($page->items())->map(fn (Meeting $m) => $this->row($m))->all(),
            null, 200,
            ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()]
        );
    }

    public function show(int $id): JsonResponse
    {
        $m = Meeting::published()->with('edition:id,name')->findOrFail($id);

        return ApiResponse::success($this->row($m) + [
            'attendees'   => $m->attendees,
            'agenda_html' => RichText::clean($m->agenda_html),
        ]);
    }

    private function row(Meeting $m): array
    {
        return [
            'id'          => $m->id,
            'title'       => $m->title,
            'meeting_at'  => $m->meeting_at?->toIso8601String(),
            'host'        => $m->host,
            'venue'       => $m->venue,
            'chaired_by'  => $m->chaired_by,
            'status'      => $m->status,
            'is_upcoming' => $m->status === 'scheduled' && $m->meeting_at?->isFuture(),
            'edition'     => $m->edition?->only(['id', 'name']),
            'preview'     => RichText::text($m->agenda_html),
        ];
    }
}
