<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ActivityLogController extends Controller
{
    public function index(Request $request): View
    {
        $userId = $request->integer('user');
        $type   = (string) $request->query('type', '');
        $action = (string) $request->query('action', '');

        $logs = ActivityLog::with('user:id,name')
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->when($type !== '', fn ($q) => $q->where('subject_type', $type))
            ->when($action !== '', fn ($q) => $q->where('action', $action))
            ->latest('id')
            ->paginate(50)->withQueryString();

        return view('admin.activity.index', [
            'logs'    => $logs,
            'users'   => User::whereIn('id', ActivityLog::query()->select('user_id')->distinct())->orderBy('name')->get(['id', 'name']),
            'types'   => ActivityLog::query()->whereNotNull('subject_type')->distinct()->orderBy('subject_type')->pluck('subject_type'),
            'actions' => ActivityLog::query()->distinct()->orderBy('action')->pluck('action'),
            'filters' => compact('userId', 'type', 'action'),
        ]);
    }
}
