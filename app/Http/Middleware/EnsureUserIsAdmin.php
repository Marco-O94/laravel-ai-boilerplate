<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsAdmin
{
    /**
     * Send who is not an administrator to the site: everyone lands on the panel after signing in.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        return $request->user()?->is_admin === true ? $next($request) : redirect()->route('home');
    }
}
