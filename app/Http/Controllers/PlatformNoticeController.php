<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;

/** Government / GST announcements the Super Admin posts once and every business sees in Accounting. */
class PlatformNoticeController extends Controller
{
    /** Notices that are on today. Quietly empty until the table exists, so the app never breaks. */
    public function active(Request $request)
    {
        if (! Schema::hasTable('platform_notices')) {
            return response()->json(['notices' => []]);
        }
        $today = now()->toDateString();
        $rows = DB::table('platform_notices')
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('starts_on')->orWhere('starts_on', '<=', $today))
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $today))
            ->orderByDesc('id')->limit(5)
            ->get(['id', 'title', 'body', 'category', 'link', 'ends_on']);

        return response()->json(['notices' => $rows]);
    }

    public function index(Request $request)
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);
        $ready = Schema::hasTable('platform_notices');

        return Inertia::render('Platform/Notices', [
            'page' => 'platform-notices',
            'title' => 'Government Notices',
            'ready' => $ready,
            'notices' => $ready ? DB::table('platform_notices')->orderByDesc('id')->get() : [],
            'today' => now()->toDateString(),
        ]);
    }

    public function save(Request $request, ?int $id = null)
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);
        abort_unless(Schema::hasTable('platform_notices'), 422, 'Notices table is not created yet.');
        $data = $request->validate([
            'title' => ['required', 'string', 'max:180'],
            'body' => ['nullable', 'string', 'max:2000'],
            'category' => ['required', 'in:gst,tax,compliance,general'],
            'link' => ['nullable', 'url', 'max:300'],
            'starts_on' => ['nullable', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'is_active' => ['required', 'boolean'],
        ]);
        if ($id) {
            DB::table('platform_notices')->where('id', $id)->update($data + ['updated_at' => now()]);
        } else {
            DB::table('platform_notices')->insert($data + ['created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);
        }

        return back()->with('success', $id ? 'Notice updated.' : 'Notice posted.');
    }

    public function destroy(Request $request, int $id)
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);
        if (Schema::hasTable('platform_notices')) {
            DB::table('platform_notices')->where('id', $id)->delete();
        }

        return back()->with('success', 'Notice removed.');
    }
}
