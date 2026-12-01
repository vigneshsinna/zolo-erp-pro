<?php

namespace App\Http\Middleware;

use Closure;
use Auth;

class Active
{
    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @return mixed
     */
    /**
     * Allow only active, non-deleted users onto authenticated workspace routes.
     */
    public function handle($request, Closure $next)
    {
        if ($blocked = static::redirectInactiveOrDeleted($request)) {
            return $blocked;
        }

        return $next($request);
    }

    /**
     * Enforce active non-deleted status, returning a web redirect or JSON 403 when blocked.
     */
    public static function redirectInactiveOrDeleted($request, $guard = null)
    {
        $auth = Auth::guard($guard);
        $user = $guard ? $auth->user() : ($request->user() ?? $auth->user());
        if ($user && $user->isActive() && !($user->is_deleted ?? false)) {
            return null;
        }

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json(['message' => 'Active user required for company access.'], 403);
        }

        if ($user && ($user->is_deleted ?? false)) {
            $auth->logout();
            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            return redirect()->route('login')->with('error', __('db.Username And Password Are Wrong.'));
        }

        return redirect('/home');
    }
}
