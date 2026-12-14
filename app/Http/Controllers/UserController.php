<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;

class UserController extends Controller
{
    public function login()
    {
        if (Auth::check()) {
            return Redirect::to($this->homeForRole((int) (Auth::user()->role_id ?? 2)));
        }

        if (request()->expectsJson() && request()->header('X-Login-Form') === '1') {
            return response()->json(['token' => csrf_token()])->header('Cache-Control', 'private, no-store');
        }

        return response()->view('login.login', ['type' => 'admin'])
            ->header('Cache-Control', 'private, no-store');
    }

    public function postLogin(Request $request)
    {
        $credentials = $request->only('username', 'password');
        $validator = Validator::make($credentials, [
            'username' => 'required|email',
            'password' => 'required|string',
        ]);

        if (!$validator->passes()) {
            return Redirect::back()->withErrors($validator)->withInput();
        }

        $user = User::where('email', trim($credentials['username']))->first();
        $passwordHash = $user?->password_hash ?? $user?->password;

        if (
            !$user ||
            $user->status !== 'active' ||
            (int) $user->is_active !== 1 ||
            !$passwordHash ||
            !Hash::check($credentials['password'], $passwordHash)
        ) {
            return Redirect::back()
                ->with('failure', 'Invalid email or password')
                ->withInput($request->only('username'));
        }

        // Browser tabs may not log in unless a super admin allows it; the installed app always may.
        $insideApp = $request->boolean('app_mode');
        $browserAllowed = (int) $user->role_id === 1
            || ($user->getAttribute('browser_login_allowed') !== null && (int) $user->browser_login_allowed === 1);
        if (!$insideApp && !$browserAllowed) {
            return Redirect::back()
                ->with('failure', 'Login from the browser is not allowed. Install the Bill IQ app from this page and log in there.')
                ->withInput($request->only('username'));
        }

        Auth::login($user, $request->boolean('remember'));
        $request->session()->regenerate();

        $loginUpdate = collect([
            'last_login_at' => now(),
            'last_login_ip' => $request->ip(),
            'failed_login_attempts' => 0,
        ])->only(DB::getSchemaBuilder()->getColumnListing('users'))->all();

        if ($loginUpdate) {
            DB::table('users')->where('id', $user->id)->update($loginUpdate);
        }

        Session::put('access_rights', []);

        return Redirect::intended($this->homeForRole((int) ($user->role_id ?? 2)));
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // The login page is a normal page, not an Inertia page. For a click inside the app, ask
        // the browser to leave with a full page load, or the login screen opens inside a pop-up.
        if ($request->header('X-Inertia')) {
            return Inertia::location(url('/'));
        }

        return Redirect::to('/');
    }

    public function profile()
    {
        return Inertia::render('Profile/Edit', [
            'page' => 'profile',
            'title' => 'Profile',
            'role_id' => (int) (Auth::user()->role_id ?? 2),
        ]);
    }

    private function homeForRole(int $roleId): string
    {
        if (\App\Support\DepartmentRole::is($roleId)) {
            return \App\Support\DepartmentRole::home($roleId);
        }

        return match ($roleId) {
            1 => '/app/platform',
            3 => '/app/staff/workspace',
            default => '/app',
        };
    }
}
