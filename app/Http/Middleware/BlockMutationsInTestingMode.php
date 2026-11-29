<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class BlockMutationsInTestingMode
{
    private const MESSAGE = 'Aita testing mode ase, tumi purchase korar por aigula delete edit shob kisu korte parbe.';

    public function handle(Request $request, Closure $next): Response
    {
        if (! testing_mode()) {
            return $next($request);
        }

        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $next($request);
        }

        // Logout and courier status refresh must stay available.
        if ($request->routeIs('admin.logout', 'admin.courier.sync-status', 'admin.orders.fraud-badges', 'admin.orders.check-fraud')) {
            return $next($request);
        }

        if ($request->header('X-Inertia')) {
            return back()
                ->withErrors(['testing_mode' => self::MESSAGE])
                ->with('error', self::MESSAGE);
        }

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['message' => self::MESSAGE], 403);
        }

        return back()->withErrors(['testing_mode' => self::MESSAGE]);
    }
}
