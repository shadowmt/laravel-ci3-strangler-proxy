<?php

namespace App\Http\Controllers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Http;

class LegacyProxyController extends Controller
{
    // Hop-by-hop headers (RFC 7230 §6.1) plus the identity headers the front itself re-derives.
    // 'front' is the marker header the PoC convention reserves for the proxy hop.
    // host is dropped so the HTTP client sets it from the upstream URL: CodeIgniter auto-detects
    // base_url from Host, and it only strips the right URI prefix when that Host is the upstream one.
    private const REQUEST_HEADERS_TO_STRIP = [
        'host',
        'content-length',
        'accept-encoding',
        'connection',
        'transfer-encoding',
        'upgrade',
        'keep-alive',
        'front',
        // Incoming forwarding headers are removed so the chain below is rebuilt from this hop
        // instead of being trusted/replicated verbatim from a client-supplied value.
        'x-forwarded-host',
        'x-forwarded-proto',
        'x-forwarded-for',
    ];

    // Response headers that must not be replayed: hop-by-hop ones, and the two length/encoding
    // descriptors, because the HTTP client transparently decodes a compressed upstream body and
    // the framework recomputes Content-Length from the body it actually sends.
    private const RESPONSE_HEADERS_TO_STRIP = [
        'connection',
        'keep-alive',
        'transfer-encoding',
        'upgrade',
        'content-encoding',
        'content-length',
    ];

    public function forward(Request $request, string $any = ''): HttpResponse
    {
        // Resolved once: the signature is taken over the path the backend actually receives, so the
        // value signed and the value forwarded cannot drift apart.
        $upstreamPath = $this->upstreamPath($any);

        try {
            $upstream = Http::withHeaders($this->upstreamRequestHeaders($request, $upstreamPath))
                // A proxy replays redirects to the client instead of following them itself,
                // and upstream 4xx/5xx must be forwarded rather than turned into an exception.
                ->withOptions(['allow_redirects' => false, 'http_errors' => false])
                ->timeout(30)
                ->send($request->method(), $this->targetUrl($upstreamPath, $request), $this->upstreamBodyOption($request));
        } catch (ConnectionException $exception) {
            report($exception);

            return response('The legacy application is unreachable.', 502);
        }

        return response($upstream->body(), $upstream->status())
            ->withHeaders($this->upstreamResponseHeaders($upstream));
    }

    /**
     * /legacy/<path> is mounted at the root of the legacy app, so the prefix is stripped before
     * forwarding. Forwarding "/legacy/" as-is would make CodeIgniter route a "legacy" controller
     * and answer 404 instead of its own front page.
     */
    private function targetUrl(string $path, Request $request): string
    {
        // Read straight from the environment: compose injects the same values as real env vars and
        // the PoC image never runs config:cache, so no config file indirection is needed in P0.
        $base = rtrim((string) env('LEGACY_CI3_URL', 'http://legacy-ci3:80'), '/');
        $query = $request->getQueryString();

        return $base.$path.($query === null || $query === '' ? '' : '?'.$query);
    }

    /**
     * The path the backend receives, query string excluded: /legacy/orders -> /orders.
     *
     * This is the exact string the signature is taken over, and it is deliberately the *stripped*
     * path -- Proxy_auth on the backend recomputes it from $_SERVER['REQUEST_URI'] and therefore
     * never needs to know that a /legacy mount prefix exists. Signing the prefixed path would make
     * the backend's recomputation depend on front-end routing details.
     */
    private function upstreamPath(string $any): string
    {
        return '/'.ltrim($any, '/');
    }

    /**
     * @return array<string, string|array<int, string>>
     */
    private function upstreamRequestHeaders(Request $request, string $upstreamPath): array
    {
        $headers = [];

        foreach ($request->headers->all() as $name => $values) {
            $name = strtolower($name);

            if ($this->shouldStripRequestHeader($name)) {
                continue;
            }

            $headers[$name] = count($values) === 1 ? $values[0] : implode(', ', $values);
        }

        $clientChain = $request->header('X-Forwarded-For');

        // Operator-declared, never client-derived. getHttpHost() reflects the client-supplied Host
        // header, and legacy-ci3-app/forwarded_host.php adopts x-forwarded-host into
        // $_SERVER['HTTP_HOST'] (CI3 has no native support), so a spoofed Host would otherwise reach
        // every base_url()/site_url() the legacy page emits. The backend can trust this header only
        // because REQUEST_HEADERS_TO_STRIP drops the client's own x-forwarded-host, which makes this
        // front its sole writer. host[:port]: the port must survive, or base_url() hands out
        // http://localhost/ instead of the http://localhost:<FRONT_HTTP_PORT>/ this PoC is served on.
        // Unset/empty falls back to localhost:$FRONT_HTTP_PORT (compose passes it through, 1 level only).
        $headers['x-forwarded-host'] = (string) (env('PROXY_PUBLIC_HOST') ?: 'localhost:'.env('FRONT_HTTP_PORT', '8000'));
        $headers['x-forwarded-proto'] = $request->getScheme();
        $headers['x-forwarded-for'] = $clientChain === null
            ? (string) $request->ip()
            : $clientChain.', '.$request->ip();

        // Added only after sanitisation, so the values below are the front's own and the client has
        // no way to have contributed to them (see the x-proxy- entry in shouldStripRequestHeader()).
        return $headers + $this->identityHeaders($request, $upstreamPath);
    }

    private function shouldStripRequestHeader(string $name): bool
    {
        // 'x-proxy-' is stripped so a client cannot spoof the identity headers this front signs:
        // the backend trusts exactly those names, so an unsanitised pass-through would hand out
        // admin access to anyone who set X-Proxy-Role: admin.
        return in_array($name, self::REQUEST_HEADERS_TO_STRIP, true)
            || str_starts_with($name, 'proxy-')
            || str_starts_with($name, 'x-proxy-');
    }

    /**
     * Assert the logged-in identity to the legacy app, in a form it can verify without sharing a
     * session store or a secret-less trust of the Host header.
     *
     * The signature covers every field the backend acts on, including the method and the path being
     * requested: a signature minted for GET /orders cannot be replayed as POST /orders or used
     * against a different screen, and changing any header below invalidates it. The timestamp bounds
     * the lifetime of a captured signature (Proxy_auth rejects anything older than 60s).
     *
     * @return array<string, string>
     */
    private function identityHeaders(Request $request, string $upstreamPath): array
    {
        $userId = (string) $request->session()->get('user_id');
        $role = (string) $request->session()->get('role');
        $timestamp = (string) time();

        $payload = implode('|', [$userId, $role, $timestamp, $request->method(), $upstreamPath]);

        return [
            'x-proxy-user-id' => $userId,
            'x-proxy-role' => $role,
            'x-proxy-timestamp' => $timestamp,
            'x-proxy-signature' => hash_hmac('sha256', $payload, $this->sharedSecret()),
        ];
    }

    private function sharedSecret(): string
    {
        // Shared with the backend through compose (same value in both services' environment).
        // The default exists only so the PoC runs out of the box; .env.example calls it change-me.
        return (string) env('PROXY_SHARED_SECRET', 'poc-super-secret-change-me');
    }

    /**
     * @return array<string, mixed>
     */
    private function upstreamBodyOption(Request $request): array
    {
        // Raw byte passthrough: never re-serialise the payload through Laravel's request layer,
        // so a legacy form POST/PUT keeps the exact body and content type the browser sent.
        if (in_array($request->method(), ['GET', 'HEAD'], true)) {
            return [];
        }

        return ['body' => $request->getContent()];
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function upstreamResponseHeaders(Response $upstream): array
    {
        $headers = [];

        foreach ($upstream->headers() as $name => $values) {
            if (in_array(strtolower($name), self::RESPONSE_HEADERS_TO_STRIP, true)) {
                continue;
            }

            // Values are handed to the Symfony header bag as an array on purpose: a header bag
            // emits one header line per element, which is the only correct way to replay several
            // Set-Cookie headers. Flattening them with implode() would yield a single broken cookie.
            $headers[$name] = array_values($values);
        }

        return $headers;
    }
}
