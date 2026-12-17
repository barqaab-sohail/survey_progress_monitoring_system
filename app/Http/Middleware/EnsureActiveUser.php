<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveUser
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() && ! $request->user()->isActive()) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors(['email' => 'Your account is inactive. Contact an administrator.']);
        }

        if ($request->user()?->isManagementViewer()
            && ! $request->routeIs('mdb-workflow.operator-progress', 'mdb-workflow.data-entry-summary', 'logout')) {
            abort_unless($request->isMethodSafe() && ! $request->expectsJson(), 403);

            return redirect()->route('mdb-workflow.operator-progress');
        }

        return $next($request);
    }
}
