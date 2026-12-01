<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** HTTP basic auth for /admin using ADMIN_USER / ADMIN_PASSWORD. */
class AdminBasicAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $password = config('assistant.admin_password');
        abort_if(empty($password), 404);

        $userOk = hash_equals((string) config('assistant.admin_user'), (string) $request->getUser());
        $passOk = hash_equals((string) $password, (string) $request->getPassword());

        if (! $userOk || ! $passOk) {
            return response('Authentication required', 401, ['WWW-Authenticate' => 'Basic realm="Admin"']);
        }

        return $next($request);
    }
}
