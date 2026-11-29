<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gate for the vendor portal: the user must own a vendor record and it must
 * be approved (active). Pending vendors get an explanation page instead.
 */
class EnsureVendor
{
    public function handle(Request $request, Closure $next): Response
    {
        $vendor = $request->user()?->vendor;

        if (! $vendor) {
            return redirect()->route('vendor.register');
        }

        if (! $vendor->isActive()) {
            return redirect()->route('vendor.status');
        }

        return $next($request);
    }
}
