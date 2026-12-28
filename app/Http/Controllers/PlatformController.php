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
        $phoneCol = Schema::hasColumn('users', 'phone') ? 'users.phone' : DB::raw('NULL as phone');
        $browserCol = Schema::hasColumn('users', 'browser_login_allowed') ? 'users.browser_login_allowed' : DB::raw('0 as browser_login_allowed');
        $access = DB::table('company_user_access')
            ->join('users', 'users.id', '=', 'company_user_access.user_id')
            ->select('company_user_access.company_id', 'users.id as user_id', $phoneCol, 'users.name', 'users.email', 'users.role_id', 'company_user_access.access_role', 'company_user_access.status', $browserCol)
            ->get()->groupBy('company_id');
        // The Super Admin's own workspace is not a client: a company whose only logins are Super Admins is left out of every list and count.
        $companies = $companies->reject(fn ($c) => ($team = $access->get($c->id, collect()))->isNotEmpty() && $team->every(fn ($u) => (int) $u->role_id === 1))->values();
        $subs = Schema::hasTable('business_subscriptions')
            ? DB::table('business_subscriptions')
                ->leftJoin('subscription_plans', 'subscription_plans.id', '=', 'business_subscriptions.subscription_plan_id')
                ->select('business_subscriptions.*', 'subscription_plans.name as plan_name')
                ->orderByDesc('business_subscriptions.id')->get()->groupBy('business_id')
            : collect();
        $invoices = Schema::hasTable('sales_vouchers')
            ? DB::table('sales_vouchers')->select('business_id', DB::raw('count(*) as c'), DB::raw('max(created_at) as last_at'))->groupBy('business_id')->get()->keyBy('business_id')
            : collect();

        $stores = \App\Services\CompanyFeatures::ready()
            ? \App\Models\CompanyFeature::query()->where('feature', \App\Services\CompanyFeatures::ONLINE_STORE)->get()->keyBy('business_id')
            : collect();
        $links = \App\Services\CompanyFeatures::ready() ? \App\Models\OnlineStore::query()->get()->keyBy('business_id') : collect();

        $hasFollow = Schema::hasTable('platform_followups');
        $latest = $hasFollow
            ? DB::table('platform_followups')->orderByDesc('id')->get()->groupBy('company_id')
            : collect();

        $rows = $companies->map(function ($c) use ($access, $subs, $invoices, $latest, $stores, $links) {
            $store = $stores->get($c->id);
            $team = $access->get($c->id, collect());
            $owner = $team->first(fn ($u) => $u->access_role === 'owner') ?? $team->first();
            $sub = $subs->get($c->id)?->first();
            $inv = $invoices->get($c->id);
            $f = $latest->get($c->id)?->first();
            $logins = $team->filter(fn ($u) => (int) $u->role_id !== 1);
            return [
                'id' => $c->id,
                'name' => $c->name,
                'gstin' => $c->gstin,
                'phone' => $c->phone ?: ($owner->phone ?? null),
                'suspended' => $logins->isNotEmpty() && $logins->every(fn ($u) => $u->status === 'suspended'),
                'stage' => $f->stage ?? 'new',
                'last_contact' => $f->created_at ?? null,
                'last_channel' => $f->channel ?? null,
                'last_note' => $f->note ?? null,
                'next_follow_up' => $f->next_follow_up_at ?? null,
                'email' => $c->email,
                'created_at' => $c->created_at,
                'owner' => $owner ? ['name' => $owner->name, 'email' => $owner->email] : null,
                'users' => $team->filter(fn ($u) => (int) $u->role_id !== 1)->count(),
                'team' => $team->filter(fn ($u) => (int) $u->role_id !== 1)->map(fn ($u) => [
                    'id' => $u->user_id, 'name' => $u->name, 'email' => $u->email,
                    'browser_login' => (bool) $u->browser_login_allowed,
                ])->values(),
                'browser_login_ready' => Schema::hasColumn('users', 'browser_login_allowed'),
                'plan' => $sub->plan_name ?? null,
                'plan_status' => $sub->status ?? 'no plan',
                'plan_ends' => $sub->ends_at ?? ($sub->trial_ends_at ?? null),
                'days_left' => ($sub->ends_at ?? ($sub->trial_ends_at ?? null)) ? (int) now()->startOfDay()->diffInDays(\Illuminate\Support\Carbon::parse($sub->ends_at ?? $sub->trial_ends_at)->startOfDay(), false) : null,
                'invoices' => (int) ($inv->c ?? 0),
                'last_invoice_at' => $inv->last_at ?? null,
                'online_store' => [
                    'enabled' => (bool) $store?->enabled, 'live' => \App\Services\CompanyFeatures::isOn($store),
                    'expires_on' => $store?->expires_on?->toDateString(), 'products' => $store?->limits['products'] ?? null,
                    'themes' => $store?->limits['themes'] ?? array_keys(\App\Models\OnlineStore::THEMES),
                    'domain' => $store?->limits['domain'] ?? null, 'link' => $links->get($c->id)?->link(), 'published' => (bool) $links->get($c->id)?->is_published,
                ],
            ];
        })->values();

        $monthStart = now()->startOfMonth()->toDateTimeString();
        return Inertia::render('Platform/Index', [
            'page' => 'platform',
            'title' => $request->query('view') === 'crm' ? 'CRM' : 'Platform',
            'view' => $request->query('view') === 'crm' ? 'crm' : 'companies',
            'stats' => [
                'companies' => $companies->count(),
                'users' => DB::table('users')->where('role_id', '!=', 1)->count(),
                'active_users' => Schema::hasColumn('users', 'is_active') ? DB::table('users')->where('role_id', '!=', 1)->where('is_active', 1)->count() : DB::table('users')->where('role_id', '!=', 1)->count(),
                'new_companies_month' => $companies->filter(fn ($c) => $c->created_at && $c->created_at >= $monthStart)->count(),
                'invoices' => (int) $invoices->sum('c'),
            ],
            'companies' => $rows,
            'chart' => $this->signupChart($companies),
            'followups_ready' => $hasFollow,
            'plan_names' => Schema::hasTable('subscription_plans') ? DB::table('subscription_plans')->orderBy('name')->pluck('name') : [],
        ]);
    }

    public function store(Request $request)
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'gstin' => ['nullable', 'string', 'max:20'],
            'phone' => ['nullable', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:254'],
        ]);
        $year = now()->month >= 4 ? now()->year : now()->year - 1;
        DB::table('companies')->insert($data + [
            'financial_year' => $year . '-' . substr((string) ($year + 1), -2),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return back()->with('success', 'Company added.');
    }

    public function update(Request $request, int $id)
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);
        abort_unless(DB::table('companies')->where('id', $id)->exists(), 404);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'gstin' => ['nullable', 'string', 'max:20'],
            'phone' => ['nullable', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:254'],
        ]);
        DB::table('companies')->where('id', $id)->update($data + ['updated_at' => now()]);

        return back()->with('success', 'Company updated.');
    }

    /** Suspend stops every login of the company; its data stays untouched. Activate reverses it. */
    public function status(Request $request, int $id)
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);
        $data = $request->validate(['action' => ['required', 'in:suspend,activate']]);
        $suspend = $data['action'] === 'suspend';
        DB::table('company_user_access')
            ->where('company_id', $id)
            ->whereIn('user_id', DB::table('users')->where('role_id', '!=', 1)->select('id'))
            ->where('status', $suspend ? 'active' : 'suspended')
            ->update(['status' => $suspend ? 'suspended' : 'active', 'updated_at' => now()]);

        return back()->with('success', $suspend ? 'Company suspended.' : 'Company activated.');
    }

    /** Super admin lets one user log in from a normal browser tab (everyone else must use the installed app). */
    public function browserLogin(Request $request, int $id)
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);
        $data = $request->validate(['allowed' => ['required', 'boolean']]);
        abort_unless(Schema::hasColumn('users', 'browser_login_allowed'), 409, 'The browser_login_allowed column is missing. Run the SQL first.');
        abort_unless(DB::table('users')->where('id', $id)->where('role_id', '!=', 1)->exists(), 404);
        DB::table('users')->where('id', $id)->update(['browser_login_allowed' => (bool) $data['allowed']]);

        return back()->with('success', $data['allowed'] ? 'Browser login allowed for this user.' : 'This user must use the installed app.');
    }

    /** Gives a company a plan (or renews it): a new subscription row; the newest one is the current plan. */
    public function plan(Request $request, int $id)
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);
        abort_unless(DB::table('companies')->where('id', $id)->exists(), 404);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'billing_cycle' => ['required', 'in:trial,monthly,yearly'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after_or_equal:starts_at'],
            'amount' => ['nullable', 'numeric', 'min:0'],
        ]);
        $name = trim($data['name']);
        $planId = DB::table('subscription_plans')->whereRaw('lower(name) = ?', [strtolower($name)])->value('id')
            ?: DB::table('subscription_plans')->insertGetId(['name' => $name, 'created_at' => now(), 'updated_at' => now()]);
        $trial = $data['billing_cycle'] === 'trial';
        DB::table('business_subscriptions')->insert([
            'business_id' => $id,
            'subscription_plan_id' => $planId,
            'billing_cycle' => $data['billing_cycle'],
            'starts_at' => $data['starts_at'],
            'ends_at' => $data['ends_at'],
            'trial_ends_at' => $trial ? $data['ends_at'] : null,
            'status' => $trial ? 'trial' : 'active',
            'amount' => $data['amount'] ?? 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return back()->with('success', 'Plan saved.');
    }

    /** Adds days to a company's current plan or trial end date (from today if it already ended). */
    public function extend(Request $request, int $id)
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);
        abort_unless(DB::table('companies')->where('id', $id)->exists(), 404);
        $data = $request->validate(['days' => ['required', 'integer', 'min:1', 'max:3650']]);

        $sub = DB::table('business_subscriptions')->where('business_id', $id)->orderByDesc('id')->first();
        if (!$sub) {
            $planId = DB::table('subscription_plans')->whereRaw('lower(name) = ?', ['free trial'])->value('id')
                ?: DB::table('subscription_plans')->insertGetId(['name' => 'Free Trial', 'created_at' => now(), 'updated_at' => now()]);
            $end = now()->addDays($data['days'])->toDateString();
            DB::table('business_subscriptions')->insert([
                'business_id' => $id, 'subscription_plan_id' => $planId, 'billing_cycle' => 'trial',
                'starts_at' => now()->toDateString(), 'ends_at' => $end, 'trial_ends_at' => $end,
                'status' => 'trial', 'amount' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);

            return back()->with('success', 'Trial extended.');
        }

        $current = $sub->ends_at ?? $sub->trial_ends_at;
        $base = $current && $current >= now()->toDateString() ? \Illuminate\Support\Carbon::parse($current) : now();
        $end = $base->copy()->addDays($data['days'])->toDateString();
        DB::table('business_subscriptions')->where('id', $sub->id)->update([
            'ends_at' => $end,
            'trial_ends_at' => $sub->status === 'trial' ? $end : $sub->trial_ends_at,
            'status' => in_array($sub->status, ['expired', 'cancelled'], true) ? 'trial' : $sub->status,
            'updated_at' => now(),
        ]);

        return back()->with('success', 'Days added.');
    }

    public function followups(Request $request, int $id)
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);
        if (!Schema::hasTable('platform_followups')) {
            return response()->json(['rows' => []]);
        }

        return response()->json(['rows' => DB::table('platform_followups')->where('company_id', $id)->orderByDesc('id')->limit(50)->get()]);
    }

    public function followup(Request $request, int $id)
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);
        abort_unless(DB::table('companies')->where('id', $id)->exists(), 404);
        abort_unless(Schema::hasTable('platform_followups'), 422, 'Follow-up table is not created yet. Run the SQL first.');
        $data = $request->validate([
            'channel' => ['required', 'in:whatsapp,email,call,note'],
            'stage' => ['required', 'in:new,contacted,interested,demo,converted,lost'],
            'note' => ['nullable', 'string', 'max:2000'],
            'next_follow_up_at' => ['nullable', 'date'],
        ]);
        DB::table('platform_followups')->insert($data + [
            'company_id' => $id, 'created_by' => $request->user()->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return back()->with('success', 'Follow-up saved.');
    }

    /** New companies per month for the last 6 months. */
    private function signupChart($companies): array
    {
        $labels = [];
        $counts = [];
        for ($i = 5; $i >= 0; $i--) {
            $m = now()->startOfMonth()->subMonths($i);
            $labels[] = $m->format('M y');
            $counts[] = $companies->filter(fn ($c) => $c->created_at && substr((string) $c->created_at, 0, 7) === $m->format('Y-m'))->count();
        }

        return ['labels' => $labels, 'signups' => $counts];
    }

    public function plans(Request $request)
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);
        // The website's plans show up here by themselves the first time.
        \App\Services\PlanCatalog::ensure();

        $subs = DB::table('business_subscriptions')
            ->join('companies', 'companies.id', '=', 'business_subscriptions.business_id')
            ->leftJoin('subscription_plans', 'subscription_plans.id', '=', 'business_subscriptions.subscription_plan_id')
            ->select('business_subscriptions.*', 'companies.name as company', 'subscription_plans.name as plan')
            ->orderByDesc('business_subscriptions.id')->get();
        // Only the newest subscription of a company is its current one.
        $current = $subs->unique('business_id')->values();
        $today = now()->toDateString();
        $soon = now()->addDays(30)->toDateString();
        $count = fn ($plan) => $current->where('subscription_plan_id', $plan)->count();

        return Inertia::render('Platform/Plans', [
            'page' => 'platform-plans',
            'title' => 'Plans',
            'plans' => DB::table('subscription_plans')->orderBy('id')->get()->map(fn ($p) => (array) $p + ['companies' => $count($p->id)])->values(),
            'subscriptions' => $current->map(function ($r) use ($today) {
                $end = $r->ends_at ?? $r->trial_ends_at;
                return [
                    'id' => $r->id, 'company_id' => $r->business_id, 'company' => $r->company, 'plan' => $r->plan,
                    'cycle' => $r->billing_cycle, 'status' => $r->status, 'amount' => (float) $r->amount,
                    'starts_at' => $r->starts_at, 'ends_at' => $end,
                    'days_left' => $end ? (int) now()->startOfDay()->diffInDays(\Illuminate\Support\Carbon::parse($end)->startOfDay(), false) : null,
                ];
            })->values(),
            'stats' => [
                'plans' => DB::table('subscription_plans')->where('status', 'active')->count(),
                'active' => $current->where('status', 'active')->count(),
                'trials' => $current->where('status', 'trial')->count(),
                'expiring' => $current->filter(fn ($r) => ($r->ends_at ?? $r->trial_ends_at) && ($r->ends_at ?? $r->trial_ends_at) <= $soon)->count(),
            ],
        ]);
    }

    public function savePlan(Request $request, ?int $id = null)
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'monthly_price' => ['nullable', 'numeric', 'min:0'],
            'yearly_price' => ['nullable', 'numeric', 'min:0'],
            'trial_days' => ['nullable', 'integer', 'min:0'],
            'user_limit' => ['nullable', 'integer', 'min:0'],
            'branch_limit' => ['nullable', 'integer', 'min:0'],
            'warehouse_limit' => ['nullable', 'integer', 'min:0'],
            'invoice_limit' => ['nullable', 'integer', 'min:0'],
            'status' => ['required', 'in:active,inactive'],
            'quarterly_price' => ['nullable', 'numeric', 'min:0'],
        ]);
        $quarterly = $data['quarterly_price'] ?? null;
        unset($data['quarterly_price']);
        $row = collect($data)->map(fn ($v, $k) => $k === 'name' || $k === 'status' ? $v : ($v ?? 0))->all();
        if ($id) {
            $old = DB::table('subscription_plans')->where('id', $id)->first();
            abort_unless($old, 404);
            // Quarterly has no price column of its own: its price and months are kept together.
            $f = json_decode((string) $old->feature_limits, true);
            if (is_array($f) && ($f['months'] ?? 0) == 3 && $quarterly !== null) {
                $row['feature_limits'] = json_encode(['price' => (float) $quarterly, 'months' => 3]);
            }
            DB::table('subscription_plans')->where('id', $id)->update($row + ['updated_at' => now()]);
        } else {
            DB::table('subscription_plans')->insert($row + ['created_at' => now(), 'updated_at' => now()]);
        }

        return back()->with('success', 'Plan saved.');
    }
}
