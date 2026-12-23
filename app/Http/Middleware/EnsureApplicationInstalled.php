<?php

namespace App\Http\Middleware;

use App\InstallationConfig;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureApplicationInstalled
{
    public function __construct(public InstallationConfig $installation) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! config('drivehub.enforce_setup_gate', true)) {
            return $next($request);
        }

        if ($this->isAllowedBeforeSetup($request) || $this->installation->isInstalled()) {
            return $next($request);
        }

        if ($request->is('api/*') || $request->expectsJson()) {
            return response()->json([
                'message' => 'Aplikasi belum dikonfigurasi. Selesaikan Setup Wizard terlebih dahulu.',
                'setup_required' => true,
                'setup_url' => route('setup'),
            ], 503)->header('Cache-Control', 'no-store, private');
        }

        return redirect()->route('setup');
    }

    private function isAllowedBeforeSetup(Request $request): bool
    {
        return $request->is(
            'up',
            'setup',
            'setup/*',
            'api/v1/setup',
            'api/v1/setup/*',
            'api/v1/auth/csrf-cookie',
        );
    }
}
