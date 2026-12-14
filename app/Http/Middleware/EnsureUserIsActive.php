<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Akun yang dinonaktifkan langsung keluar dari sesi yang sedang berjalan
 * (termasuk "ingat saya") dan tidak bisa memakai token API/MCP.
 */
class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || $user->is_active !== false) {
            return $next($request);
        }

        if ($request->expectsJson() || $request->is('mcp/*')) {
            return response()->json(['message' => 'Akun nonaktif.'], 403);
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->withErrors(['email' => 'Akun ini nonaktif. Hubungi admin.']);
    }
}
