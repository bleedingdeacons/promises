<?php

declare(strict_types=1);

namespace Promises\Http;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Scribe\HasLogger;
use Promises\Mcp\JsonRpc;
use Promises\Mcp\Server;
use Promises\Mcp\ToolRegistry;
use Warden\FailureThrottle;
use Warden\OncePerRequest;
use Warden\PresentedKey;
use Warden\KeySet\KeyRecord;
use Warden\KeySet\KeySet;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server as WpRest;

/**
 * The transport: one REST route carrying MCP's Streamable HTTP.
 *
 * MCP 2026-07-28 is stateless, so this is a plain request/response endpoint —
 * no session id to issue or validate, no SSE stream to hold open, nothing
 * kept between calls. That is the whole reason an MCP server can live inside
 * WordPress at all: under the previous revisions a server had to remember an
 * initialize handshake across requests, and PHP has nowhere to put that
 * without inventing a session store.
 *
 * GET on the endpoint is not implemented. Under Streamable HTTP a GET opens
 * the server-to-client notification stream, and this server never initiates
 * anything — there are no subscriptions, no progress notifications and no
 * tool-list changes to push. Clients are told so with 405 rather than left
 * holding a connection that will never carry a message.
 */
class McpController
{
    use HasLogger;

    public const REST_NAMESPACE = 'promises/v1';

    /** Names this endpoint's buckets in Warden's failure throttle. */
    public const THROTTLE_NAME = 'promises_mcp';

    /**
     * The permission_callback for every route here: judge(), once per request.
     *
     * WordPress calls a route's permission_callback again after dispatch —
     * rest_send_allow_header() asks every handler on the matched route, with
     * the same request, to build the Allow header. /mcp has two handlers, so
     * each request was authenticated three times: three Argon2id verifies,
     * and three "rejected" warnings for one bad key. Warden's OncePerRequest
     * answers the repeats from the first verdict.
     */
    private OncePerRequest $permission;

    /**
     * Failed attempts one address may make before it is refused unverified,
     * or null when the loaded Warden predates FailureThrottle (1.1).
     */
    private ?FailureThrottle $throttle;

    public function __construct(
        private Server $server,
        private KeySet $keys,
        private ToolRegistry $tools,
        ?FailureThrottle $throttle = null
    ) {
        $this->permission = new OncePerRequest(fn (WP_REST_Request $request): bool|WP_Error => $this->judge($request));

        // One copy of Warden loads per request, and it may be an older one
        // shipped by another plugin in the suite — but a class that copy
        // lacks is still found in Promises' own vendor/, so this guard only
        // matters if every copy on the site is older.
        $this->throttle = $throttle ?? (class_exists(FailureThrottle::class) ? new FailureThrottle(self::THROTTLE_NAME) : null);
    }

    public function registerRoutes(): void
    {
        register_rest_route(self::REST_NAMESPACE, '/mcp', [
            [
                'methods' => WpRest::CREATABLE,
                'callback' => [$this, 'handle'],
                'permission_callback' => [$this, 'authenticate'],
            ],
            [
                // Declared rather than left to WordPress's own 404, so the
                // failure names the reason instead of implying the endpoint is
                // missing and sending someone to check their URL.
                'methods' => WpRest::READABLE,
                'callback' => [$this, 'streamNotSupported'],
                'permission_callback' => [$this, 'authenticate'],
            ],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/health', [
            'methods' => WpRest::READABLE,
            'callback' => [$this, 'health'],
            'permission_callback' => [$this, 'authenticate'],
        ]);

        // Corrects the Allow header on /mcp; see correctAllowHeader(). Runs
        // after WordPress's own rest_send_allow_header(), which sits on this
        // filter at the default priority 10.
        add_filter('rest_post_dispatch', [$this, 'correctAllowHeader'], 20, 3);

        // Every response under promises/v1 is no-store; see noStore().
        add_filter('rest_post_dispatch', [$this, 'noStore'], 20, 3);

        // A throttled refusal says when to come back; see retryAfter().
        add_filter('rest_post_dispatch', [$this, 'retryAfter'], 20, 3);
    }

    /**
     * Add Retry-After to a 429 under promises/v1.
     *
     * The verdict is cached by OncePerRequest and WordPress turns the
     * WP_Error into this response, so the status is the signal: only the
     * throttle refuses with 429 here.
     *
     * @param mixed $response
     * @param mixed $server
     * @return mixed
     */
    public function retryAfter($response, $server, WP_REST_Request $request)
    {
        if (!$response instanceof WP_REST_Response || $response->get_status() !== 429 || $this->throttle === null) {
            return $response;
        }

        if (!$this->isOwnRoute($request)) {
            return $response;
        }

        $response->header('Retry-After', (string) $this->throttle->retryAfter());

        return $response;
    }

    private function isOwnRoute(WP_REST_Request $request): bool
    {
        return str_starts_with(ltrim($request->get_route(), '/'), self::REST_NAMESPACE . '/');
    }

    /**
     * Mark every response under promises/v1 `Cache-Control: no-store, private`.
     *
     * Every route here is authenticated by an API key header, which shared
     * caches do not recognise, and WordPress only sends REST no-cache headers
     * to logged-in WordPress users. So nothing told a proxy not to keep these.
     * On the test site SiteGround's proxy cache stored an authenticated
     * `GET /promises/v1/health` and then served it, `X-Proxy-Cache: HIT`, to a
     * request carrying no key at all. Health only lists tool names, but the
     * hole is the route shape, not the payload: any authenticated GET added
     * here later would have leaked the same way.
     *
     * Refusals too — a 401 is cheap to recompute and must never be served in
     * place of a later, authorised answer. Sentinel's Monitor routes and
     * Integrity send the same header for the same reason.
     *
     * @param mixed $response
     * @param mixed $server
     * @return mixed
     */
    public function noStore($response, $server, WP_REST_Request $request)
    {
        if (!$response instanceof WP_REST_Response) {
            return $response;
        }

        if ($this->isOwnRoute($request)) {
            $response->header('Cache-Control', 'no-cache, no-store, must-revalidate, max-age=0, private');
        }

        return $response;
    }

    /**
     * Force `Allow: POST` on /mcp.
     *
     * WordPress builds the Allow header itself, in rest_send_allow_header(),
     * from every method registered against the matched route — and it does so
     * on rest_post_dispatch, after the callback has returned. So the
     * `Allow: POST` set while building the 405 response never survives: the
     * live endpoint answered `Allow: POST, GET`, telling a client doing method
     * discovery that GET was available and then refusing it with 405.
     *
     * GET stays registered deliberately. MCP says a server that does not
     * support the notification stream should answer 405, and dropping the
     * route would make WordPress answer 404 instead — which reads as "wrong
     * URL" and sends someone off checking their configuration. So the handler
     * stays and the header is corrected here instead.
     *
     * Only /mcp is touched. /health is a genuine GET and its header is right.
     *
     * @param mixed $response
     * @param mixed $server
     * @return mixed
     */
    public function correctAllowHeader($response, $server, WP_REST_Request $request)
    {
        // WP_REST_Response, not its WP_HTTP_Response parent. Every route here
        // returns the former — including a rejected one, since WordPress turns
        // the WP_Error from the permission callback into a WP_REST_Response
        // before this filter runs — so nothing is lost by the narrower check.
        //
        // It also has to be the narrower one to be testable at all:
        // bleedingdeacons/wp-mocks declares WP_REST_Response standalone, where
        // real WordPress has it extend WP_HTTP_Response. A guard naming the
        // parent passes in production and silently returns early under test,
        // which is exactly how the first attempt at this fix looked broken.
        if (!$response instanceof WP_REST_Response) {
            return $response;
        }

        if ($request->get_route() === '/' . self::REST_NAMESPACE . '/mcp') {
            // Third argument defaults to replacing, which is what is wanted:
            // WordPress has already written its own value by this point.
            $response->header('Allow', 'POST');
        }

        return $response;
    }

    /**
     * Bearer token or X-API-Key, checked against the stored hash — once per
     * request, however often WordPress asks.
     */
    public function authenticate(WP_REST_Request $request): bool|WP_Error
    {
        return ($this->permission)($request);
    }

    private function judge(WP_REST_Request $request): bool|WP_Error
    {
        $ip = self::clientIp();

        // Checked before the key, so a blocked address costs nothing: no
        // Argon2id verify, and no warning per attempt — the block itself was
        // logged once, when it began.
        if ($this->throttle !== null && $this->throttle->isBlocked($ip)) {
            return new WP_Error(
                'promises_too_many_attempts',
                'Too many failed attempts from this address. Try again later.',
                ['status' => 429]
            );
        }

        $presented = PresentedKey::fromRequest($request);

        $record = $this->keys->verify($presented);

        if ($record !== null) {
            $status = $record->status($this->keys->now());

            if ($status === KeyRecord::STATUS_ACTIVE) {
                $this->keys->touch($record);

                return true;
            }

            // Checked after verifying, so a key that is off costs the same as
            // one that is on, and only its holder learns that it is off. The
            // holder is told, because "press Enable" is the whole fix.
            $timedOut = $status === KeyRecord::STATUS_TIMED_OUT;
            $this->fail($request, $ip, $timedOut ? 'key disabled automatically' : 'key disabled', $record);

            return new WP_Error(
                $timedOut ? 'promises_key_timed_out' : 'promises_key_disabled',
                $timedOut
                    ? sprintf(
                        'This API key ("%s") disabled itself at %s UTC, when its auto-disable period ran out. Press Enable for it on Promises → Settings to restart its timer.',
                        $record->label,
                        $record->disablesAt
                    )
                    : sprintf(
                        'This API key ("%s") is disabled. Enable it on Promises → Settings.',
                        $record->label
                    ),
                ['status' => 401]
            );
        }

        // One message for every failure — absent, malformed and wrong keys
        // are indistinguishable to the caller. Which of the three it was goes
        // to the log, where it is useful for an admin debugging their own
        // client and useless to anyone else.
        $this->fail($request, $ip, $presented === '' ? 'no credential presented' : 'key did not match');

        return new WP_Error(
            'promises_unauthorized',
            'A valid API key is required. Send it as "Authorization: Bearer <key>" or in the X-API-Key header.',
            ['status' => 401]
        );
    }

    /**
     * Log a refusal and count it against the address.
     *
     * The block is logged once, on the failure that starts it; the refusals
     * after it are not logged at all.
     */
    private function fail(WP_REST_Request $request, string $ip, string $reason, ?KeyRecord $key = null): void
    {
        $context = [
            'reason' => $reason,
            'route' => $request->get_route(),
            'ip' => $ip !== '' ? $ip : 'unknown',
        ];

        if ($key !== null) {
            $context['key'] = $key->displayPrefix;
            $context['key_label'] = $key->label;
        }

        self::logWarning('MCP request rejected', $context);

        if ($this->throttle !== null && $this->throttle->penalise($ip)) {
            self::logWarning('MCP client blocked after repeated failures', $context + [
                'failures' => $this->throttle->maxFailures,
                'retry_after' => $this->throttle->retryAfter(),
            ]);
        }
    }

    /**
     * The client's address: REMOTE_ADDR only, through Warden where it can.
     */
    private static function clientIp(): string
    {
        if (class_exists(FailureThrottle::class)) {
            return FailureThrottle::clientIp();
        }

        $address = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash((string) $_SERVER['REMOTE_ADDR'])) : '';

        return filter_var($address, FILTER_VALIDATE_IP) !== false ? $address : '';
    }

    /**
     * Handle one MCP request.
     */
    public function handle(WP_REST_Request $request): WP_REST_Response
    {
        $body = $request->get_body();

        $payload = json_decode($body, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return $this->respond(
                JsonRpc::error(null, JsonRpc::PARSE_ERROR, 'Request body is not valid JSON: ' . json_last_error_msg())
            );
        }

        // A JSON array here is a JSON-RPC batch. MCP removed batching in
        // 2025-06-18 and has not brought it back, so rather than invent
        // semantics for it, say plainly that it is not supported — a client
        // that gets this can fall back to sending the requests one at a time.
        if (is_array($payload) && array_is_list($payload)) {
            return $this->respond(
                JsonRpc::error(null, JsonRpc::INVALID_REQUEST, 'Batched requests are not supported. Send one request per call.')
            );
        }

        $response = $this->server->handle($payload);

        // A notification. There is nothing to return and the client is not
        // waiting for anything, so acknowledge receipt and send no body.
        if ($response === null) {
            return new WP_REST_Response(null, 202);
        }

        return $this->respond($response);
    }

    /**
     * GET on /mcp — the server-to-client stream, which this server has no use
     * for.
     */
    public function streamNotSupported(): WP_REST_Response
    {
        $response = new WP_REST_Response([
            'code' => 'promises_stream_not_supported',
            'message' => 'This server does not open a notification stream: it sends nothing a client has not asked for. POST JSON-RPC requests to this same URL instead.',
            'data' => ['status' => 405],
        ], 405);

        // The Allow header is not set here. WordPress overwrites it on
        // rest_post_dispatch regardless of what this returns, so setting it
        // would only look like it worked — see correctAllowHeader().
        return $response;
    }

    /**
     * A liveness check that also answers the two questions an admin actually
     * has when a client will not connect: is the key working, and is the tool
     * set what I expected?
     *
     * Behind the same auth as everything else — the tool names describe the
     * shape of the intergroup's data and are not for anonymous callers.
     */
    public function health(): WP_REST_Response
    {
        return new WP_REST_Response([
            'status' => 'ok',
            'server' => 'promises',
            'version' => PROMISES_VERSION,
            'protocolVersion' => PROMISES_MCP_PROTOCOL_VERSION,
            'tools' => array_keys($this->tools->all()),
        ], 200);
    }

    /**
     * A JSON-RPC response always leaves with HTTP 200.
     *
     * Even the error envelopes: the transport delivered the message
     * successfully, and the failure is described inside it. Mapping JSON-RPC
     * error codes onto HTTP status codes would make clients guess which layer
     * a failure came from.
     *
     * @param array<string, mixed> $payload
     */
    private function respond(array $payload): WP_REST_Response
    {
        return new WP_REST_Response($payload, 200);
    }
}
