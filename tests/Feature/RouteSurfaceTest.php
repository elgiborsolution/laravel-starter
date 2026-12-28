<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** STANDARDS 1: no route without auth unless it is login/webhook/callback (which must verify signatures). */
class RouteSurfaceTest extends TestCase
{
    private const PUBLIC_ALLOW = [
        '#^(up|/)$#', '#^storage/#', '#^oauth/#',                       // framework / passport
        '#^api/login(/two-factor)?$#',                                    // laravel-auth
        '#^api/activate(/resend)?$#',                                     // laravel-auth 3.2 activation code (throttled)
        '#^(api/bni/\{tenantId\}/snap/|bni/(qris|va)/)#',                 // BNI callbacks + b2b token
        '#^bri/(\{tenant\}/)?(snap|qris)/#',                              // BRI callbacks + b2b token
        '#^whatsapp/webhook$#', '#^gosend/webhook$#',                     // webhooks
        '#^laravel-email/(webhook/sendgrid|t/\{token\}|u/\{token\})$#',   // sendgrid webhook, tracking/unsubscribe tokens
    ];

    public function test_every_public_route_is_allow_listed(): void
    {
        $unexpected = [];
        foreach (Route::getRoutes() as $r) {
            $mw = implode(',', $r->gatherMiddleware());
            if (preg_match('/(^|,)(auth(:|,|$)|Illuminate\\\\Auth\\\\Middleware\\\\Authenticate)/', $mw)) {
                continue;
            }
            $uri = $r->uri();
            foreach (self::PUBLIC_ALLOW as $re) {
                if (preg_match($re, $uri)) {
                    continue 2;
                }
            }
            $unexpected[] = implode('|', $r->methods()).' '.$uri;
        }
        $this->assertSame([], $unexpected, 'routes reachable without authentication');
    }

    public function test_unsigned_webhooks_are_rejected(): void
    {
        foreach (['whatsapp/webhook', 'gosend/webhook', 'laravel-email/webhook/sendgrid', 'bni/qris/callback', 'bri/qris/notify'] as $uri) {
            $s = $this->postJson($uri, ['x' => 1])->status();
            $this->assertContains($s, [400, 401, 403, 404, 422], "$uri accepted an unsigned request (HTTP $s)");
        }
    }
}
