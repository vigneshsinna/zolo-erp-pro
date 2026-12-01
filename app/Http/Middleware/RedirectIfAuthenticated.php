<?php

namespace App\Http\Middleware;

use App\Providers\RouteServiceProvider;
use Closure;
use Illuminate\Support\Facades\Auth;

class RedirectIfAuthenticated
{
    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @param  string|null  $guard
     * @return mixed
     */
    public function handle($request, Closure $next, $guard = null)
    {
        if (Auth::guard($guard)->check()) {
            $user = Auth::guard($guard)->user();
            if ($user && ($user->is_deleted ?? false)) {
                Auth::guard($guard)->logout();
                if ($request->hasSession()) {
                    $request->session()->invalidate();
                    $request->session()->regenerateToken();
                }
                return $next($request);
            }
            if ($user && !$user->is_active) {
                return redirect('/home');
            }
            if (\App\Services\Platform\MenuSwitches::isDeveloper($user)) {
                return redirect()->route('developer.index');
            }
            return redirect('/dashboard');
        }

        return $next($request);
    }
}
