<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A delivery boy can only call the few endpoints the delivery screens use. Everything else is refused
 * by default, so a new screen or endpoint is never open to a delivery login by accident.
 * (Owners and other users are not limited here.)
 */
class EnsureRoleAccess
{
    /** [HTTP method, path pattern (after "api/")]. */
    private const DELIVERY_MAY = [
        ['GET', 'settings'],
        ['GET', 'customers'],
        ['GET', 'customers/\d+'],
        ['POST', 'jar-transactions'],
        ['POST', 'payments'],
        ['GET', 'jars/summary'],
        ['GET', 'routes'],
        ['GET', 'routes/(morning|evening)'],
        ['POST', 'routes/(morning|evening)/start'],
        ['POST', 'routes/(morning|evening)/stops'],
        ['PATCH', 'route-stops/\d+'],
        ['GET', 'invoices/peek'],
        ['POST', 'invoices'],
        ['GET', 'delivery/summary'],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->isDelivery() && ! self::deliveryMay($request)) {
            return response()->json(['message' => __('हे या लॉगिनसाठी उपलब्ध नाही.'), 'code' => 'role_forbidden'], 403);
        }

        return $next($request);
    }

    public static function deliveryMay(Request $request): bool
    {
        $path = trim(preg_replace('#^api/#', '', $request->path()), '/');
        foreach (self::DELIVERY_MAY as [$method, $pattern]) {
            if ($request->isMethod($method) && preg_match('#^'.$pattern.'$#', $path)) {
                return true;
            }
        }

        return false;
    }
}
