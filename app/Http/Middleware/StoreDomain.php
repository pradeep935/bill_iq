<?php

namespace App\Http\Middleware;

use App\Support\StoreDomains;
use Closure;
use Illuminate\Http\Request;

/**
 * On a shop's own web address every page is the shop's page: "/cart" is served as "/store/<name>/cart". The shop's customers
 * never reach the Bill IQ login or app there. On every other address nothing changes.
 */
class StoreDomain
{
    public function handle(Request $request, Closure $next)
    {
        $slug = StoreDomains::slugFor($request->getHost());
        if (!$slug) {
            return $next($request);
        }
        $path = '/' . trim($request->path(), '/');
        // Files such as the shop's pictures and style sheets are served by the web server itself and never come here.
        $uri = '/store/' . $slug . ($path === '/' ? '' : $path);
        $query = $request->getQueryString();
        // A cookie meant for Bill IQ's own address would be refused on the shop's address, and the cart lives in the session.
        config(['session.domain' => null]);

        return $next($request->duplicate(null, null, null, null, null, array_merge($request->server->all(), ['REQUEST_URI' => $uri . ($query ? '?' . $query : '')])));
    }
}
