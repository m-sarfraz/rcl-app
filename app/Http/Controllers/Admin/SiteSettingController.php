<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SiteSetting;
use Illuminate\Http\Request;

class SiteSettingController extends Controller
{
    public function meeting()
    {
        $content = SiteSetting::get('meeting_content', '');
        return view('admin.settings.meeting', compact('content'));
    }

    public function saveMeeting(Request $request)
    {
        $request->validate(['content' => 'nullable|string|max:5000']);
        SiteSetting::set('meeting_content', strip_tags((string) $request->input('content', ''), '<b><i><br><p><ul><ol><li><strong><em>'));
        return back()->with('success', 'Meeting notice updated successfully.');
    }
}
