<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckRole
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();

        if (!$user || !$user->is_active) {
            abort(403, 'Account is inactive.');
        }

        $allowed = array_map('trim', explode('|', $permission));
        $granted = false;
        foreach ($allowed as $perm) {
            if ($user->hasPermission($perm)) {
                $granted = true;
                break;
            }
        }

        if (!$granted) {
            if ($request->expectsJson()) {
                return response()->json(['error' => 'Forbidden'], 403);
            }

            $message = $request->isMethodSafe()
                ? 'You do not have permission to access that page.'
                : 'You do not have permission to save changes.';

            return redirect()->back()->withInput()->with('error', $message);
        }

        return $next($request);
    }
}
