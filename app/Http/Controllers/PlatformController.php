<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;

/** Super Admin's own view: every company on the platform, its users and plan - not one business's data. */
class PlatformController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);

        $companies = DB::table('companies')->orderByDesc('id')->get();
        $access = DB::table('company_user_access')
            ->join('users', 'users.id', '=', 'company_user_access.user_id')
            ->select('company_user_access.company_id', 'users.id as user_id', 'users.name', 'users.email', 'users.role_id', 'company_user_access.access_role', 'company_user_access.status')
            ->get()->groupBy('company_id');
        $subs = Schema::hasTable('business_subscriptions')
            ? DB::table('business_subscriptions')
                ->leftJoin('subscription_plans', 'subscription_plans.id', '=', 'business_subscriptions.subscription_plan_id')
                ->select('business_subscriptions.*', 'subscription_plans.name as plan_name')
                ->orderByDesc('business_subscriptions.id')->get()->groupBy('business_id')
            : collect();
        $invoices = Schema::hasTable('sales_vouchers')
            ? DB::table('sales_vouchers')->select('business_id', DB::raw('count(*) as c'), DB::raw('max(created_at) as last_at'))->groupBy('business_id')->get()->keyBy('business_id')
            : collect();

        $rows = $companies->map(function ($c) use ($access, $subs, $invoices) {
            $team = $access->get($c->id, collect());
            $owner = $team->first(fn ($u) => $u->access_role === 'owner') ?? $team->first();
            $sub = $subs->get($c->id)?->first();
            $inv = $invoices->get($c->id);
            return [
                'id' => $c->id,
                'name' => $c->name,
                'gstin' => $c->gstin,
                'phone' => $c->phone,
                'email' => $c->email,
                'created_at' => $c->created_at,
                'owner' => $owner ? ['name' => $owner->name, 'email' => $owner->email] : null,
                'users' => $team->count(),
                'plan' => $sub->plan_name ?? null,
                'plan_status' => $sub->status ?? 'no plan',
                'plan_ends' => $sub->ends_at ?? ($sub->trial_ends_at ?? null),
                'invoices' => (int) ($inv->c ?? 0),
                'last_invoice_at' => $inv->last_at ?? null,
            ];
        })->values();

        $monthStart = now()->startOfMonth()->toDateTimeString();
        return Inertia::render('Platform/Index', [
            'page' => 'platform',
            'title' => 'Platform',
            'stats' => [
                'companies' => $companies->count(),
                'users' => DB::table('users')->count(),
                'active_users' => DB::table('users')->where('is_active', 1)->count(),
                'new_companies_month' => $companies->filter(fn ($c) => $c->created_at && $c->created_at >= $monthStart)->count(),
                'invoices' => (int) $invoices->sum('c'),
            ],
            'companies' => $rows,
        ]);
    }
}
