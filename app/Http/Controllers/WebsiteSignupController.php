<?php

namespace App\Http\Controllers;

use App\Services\WebsiteSignupService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/** Called by the marketing website (server to server), never by the browser. */
class WebsiteSignupController extends Controller
{
    public function store(Request $request, WebsiteSignupService $signup)
    {
        $key = (string) config('services.website_signup.key');
        // No key set means the website signup is switched off.
        abort_if($key === '', 404);
        abort_unless(hash_equals($key, (string) $request->header('X-Signup-Key')), 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'mobile' => ['required', 'string', 'regex:/^[6-9]\d{9}$/'],
            'email' => ['required', 'email:rfc', 'max:254'],
            // The plan card the visitor clicked "Start free trial" on. Empty = plain free trial.
            'plan' => ['nullable', 'in:monthly,quarterly,yearly'],
        ], [
            'mobile.regex' => 'Enter a 10 digit mobile number.',
        ]);

        try {
            $result = $signup->register(trim($data['name']), $data['mobile'], $data['email'], $data['plan'] ?? null);
        } catch (\Throwable $e) {
            Log::error('Website signup failed: ' . $e->getMessage());
            return response()->json(['message' => 'We could not create the account or send the email. Please try again in a minute.'], 502);
        }

        if ($result === null) {
            return response()->json(['message' => 'This email already has a Bill IQ account. Please log in, or use a different email.', 'exists' => true], 409);
        }

        return response()->json(['message' => 'Account created. The login details are on their way to your email.'], 201);
    }

    /** Prices for the marketing website, set by the Super Admin under Plans. Public: the website shows them anyway. */
    public function plans()
    {
        return response()->json(\App\Services\PlanCatalog::websitePrices())->header('Cache-Control', 'public, max-age=60');
    }
}
