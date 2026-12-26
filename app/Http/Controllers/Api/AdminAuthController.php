<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\TelegramService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

class AdminAuthController extends Controller
{
    public function register(Request $request)
    {
        $isFirstUser = User::count() === 0;
        if (! $isFirstUser && ! config('claw.allow_registration', true)) {
            return response()->json([
                'message' => 'Registration is disabled on this instance.',
            ], 403);
        }

        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'unique:users,email'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
            'accepted_terms' => ['nullable'],
        ], [
            'email.unique' => 'Unable to register with this email address. If you already have an account, please sign in.',
        ]);

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'role' => $isFirstUser ? 'admin' : 'user',
            'subscription_plan' => 'free',
            'terms_accepted_at' => now(),
        ]);

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        // Telegram bildirimi — hesap açıldı ve oturum kuruldu; bildirim hatası kaydı ASLA düşürmez
        // (\Throwable: TypeError gibi Error'lar da yakalanır).
        try {
            (new TelegramService())->notifyNewUser($user->name, $user->email);
        } catch (\Throwable $e) {
            Log::warning('Yeni üye bildirimi gönderilemedi: '.$e->getMessage());
        }

        return response()->json(['user' => $user, 'features' => $this->features()]);
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);

        if (Auth::guard('web')->attempt($credentials)) {
            $request->session()->regenerate();
            return response()->json(['user' => Auth::user(), 'features' => $this->features()]);
        }

        return response()->json(['message' => 'The provided credentials do not match our records.'], 401);
    }

    public function logout(Request $request)
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return response()->json(['message' => 'Logged out']);
    }

    public function user(Request $request)
    {
        $user = Auth::guard('web')->user();
        if (!$user) {
            return response()->json(['user' => null], 401);
        }

        return response()->json([
            'user' => $user,
            'has_subscription' => $user->hasActiveSubscription(),
            'features' => $this->features(),
        ]);
    }

    /** Panel features controlled by server configuration flags. */
    private function features(): array
    {
        return [
            'schedules' => (bool) config('zamanli.enabled'),
            'ai' => (bool) config('mcp_ai.enabled'),
            'self_hosted' => (bool) config('claw.self_hosted', true),
            'allow_registration' => (bool) config('claw.allow_registration', true),
        ];
    }
}
