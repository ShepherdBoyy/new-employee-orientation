<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Support\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    private const MAX_FAILURES_PER_ACCOUNT = 5;
    private const ACCOUNT_WINDOW_SECONDS = 60;
    private const MAX_FAILURES_PER_IP = 20;
    private const IP_WINDOW_SECONDS = 300;

    public function showLogin(): Response
    {
        return Inertia::render("Auth/Login");
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            "email" => ["required", "email"],
            "password" => ["required"]
        ]);

        $accountKey = "login:" . Str::lower($credentials["email"]) . "|" . $request->ip();
        $ipKey = "login-ip:" . $request->ip();

        foreach ([[$accountKey, self::MAX_FAILURES_PER_ACCOUNT], [$ipKey, self::MAX_FAILURES_PER_IP]] as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $seconds = RateLimiter::availableIn($key);

                return back()->withErrors([
                    "email" => "Too many login attempts. Please try again in {$seconds} " . Str::plural("second", $seconds)
                ]);
            }
        }

        if (!Auth::attempt($credentials, $request->boolean("remember"))) {
            RateLimiter::hit($accountKey, self::ACCOUNT_WINDOW_SECONDS);
            RateLimiter::hit($ipKey, self::IP_WINDOW_SECONDS);

            AuditLogger::record(
                "login_failed",
                "Failed login attempt for {$credentials['email']}"
            );

            // Logged only at the moment the limit is reached, so someone hammering
            // the form cannot flood the audit trail.
            if (RateLimiter::attempts($accountKey) === self::MAX_FAILURES_PER_ACCOUNT) {
                AuditLogger::record(
                    "login_locked",
                    "Login temporarily blocked for {$credentials['email']} after repeated failed attempts"
                );
            }

            if (RateLimiter::attempts($ipKey) === self::MAX_FAILURES_PER_IP) {
                AuditLogger::record(
                    "login_locked",
                    "Login temporarily blocked for IP address {$request->ip()} after repeated failed attempts"
                );
            }

            return back()->withErrors([
                "email" => "The provided credentials do not match our records"
            ]);
        }

        RateLimiter::clear($accountKey);

        $request->session()->regenerate();

        AuditLogger::record("logged_in", Auth::user()->name . " logged in", Auth::user());

        return $this->redirectByRole(Auth::user()->role);
    }

    public function logout(Request $request): RedirectResponse
    {
        $user = Auth::user();

        AuditLogger::record("logged_out", $user->name . " logged out", $user);

        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route("login");
    }

    private function redirectByRole(string $role): RedirectResponse
    {
        return match ($role) {
            "admin" => redirect()->route("admin.companies.index"),
            "employee" => redirect()->route("employee.welcome"),
            default => redirect()->route("login")
        };
    }
}