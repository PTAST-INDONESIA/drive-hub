<?php

namespace App\Http\Middleware;

use App\InstallationConfig;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureApplicationNotInstalled
{
    public const string REOPEN_SESSION_KEY = 'drivehub.setup_wizard_reopen';

    public function __construct(public InstallationConfig $installation) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->installation->isInstalled() || self::hasValidReopenSession($request)) {
            return $next($request);
        }

        if ($request->is('api/*') || $request->expectsJson()) {
            return response()->json([
                'message' => 'Setup awal sudah selesai dan terkunci permanen.',
            ], 404)->header('Cache-Control', 'no-store, private');
        }

        return redirect()->route('login');
    }

    public static function hasValidReopenSession(Request $request): bool
    {
        $user = $request->user();

        if ($user === null || $user->role !== 'it' || ! $user->is_active) {
            return false;
        }

        if (! $request->hasSession()) {
            return false;
        }

        $marker = $request->session()->get(self::REOPEN_SESSION_KEY);

        if (! is_array($marker)) {
            return false;
        }

        $userId = (int) ($marker['user_id'] ?? 0);
        $expiresAt = (int) ($marker['expires_at'] ?? 0);

        if ($userId !== (int) $user->id || $expiresAt <= now('UTC')->timestamp) {
            $request->session()->forget(self::REOPEN_SESSION_KEY);

            return false;
        }

        return true;
    }
}
