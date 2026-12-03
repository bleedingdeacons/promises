<?php

declare(strict_types=1);

namespace Promises\Tests\Http;

use BleedingDeacons\WpMocks\WpState;
use Promises\Auth\ApiKey;
use Promises\Http\McpController;
use Promises\Mcp\JsonRpc;
use Promises\Mcp\Server;
use Promises\Mcp\ToolRegistry;
use Promises\Settings\Settings;
use Warden\FailureThrottle;
use Warden\KeyFormat;
use Warden\SingleKey\KeyLifetime;
use Warden\SingleKey\SingleKey;
use Warden\SingleKey\SingleKeyStorage;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/*
 * The transport: routing, authentication and the HTTP-level decisions.
 *
 * One generated key is shared across the file — Argon2id costs about a tenth
 * of a second per call, and every test here needs a valid credential.
 */

function mcpController(): McpController
{
    $registry = new ToolRegistry();

    return new McpController(
        new Server($registry),
        ApiKey::forSettings(new Settings()),
        $registry
    );
}

/**
 * A request carrying a valid key, and the settings row that makes it one.
 */
function authorisedMcpRequest(string $body = '', string $header = 'authorization'): WP_REST_Request
{
    static $key = '';
    static $hash = '';

    if ($key === '') {
        $settings = new Settings();
        $key = ApiKey::forSettings($settings)->generate();
        $hash = $settings->keyHash();
    } else {
        // Re-seed the option row WpState::reset() just cleared, without
        // paying for another hash.
        (new Settings())->storeKey($hash, substr($key, 0, 12), '2026-08-15 00:00:00');
    }

    $value = $header === 'authorization' ? 'Bearer ' . $key : $key;

    return new WP_REST_Request([], '/promises/v1/mcp', [$header => $value], $body);
}

it('registers the mcp and health routes', function () {
    mcpController()->registerRoutes();

    $routes = array_column(WpState::$restRoutes, 'route');

    expect($routes)->toContain('/mcp', '/health')
        ->and(WpState::$restRoutes[0]['namespace'])->toBe('promises/v1');
});

describe('authentication', function () {
    it('authenticates a bearer token', function () {
        expect(mcpController()->authenticate(authorisedMcpRequest()))->toBeTrue();
    });

    // Some hosts strip Authorization before PHP sees it, which is the whole
    // reason the second header exists.
    it('also authenticates the X-API-Key header', function () {
        expect(mcpController()->authenticate(authorisedMcpRequest('', 'x-api-key')))->toBeTrue();
    });

    it('rejects a request with no credential', function () {
        $request = new WP_REST_Request([], '/promises/v1/mcp');

        $error = mcpController()->authenticate($request);

        expect($error)->toBeInstanceOf(WP_Error::class)
            ->and($error->get_error_code())->toBe('promises_unauthorized')
            ->and($error->get_error_data())->toBe(['status' => 401]);
    });

    it('rejects a wrong key', function () {
        authorisedMcpRequest();

        $request = new WP_REST_Request([], '/promises/v1/mcp', ['authorization' => 'Bearer prm_wrong']);

        expect(mcpController()->authenticate($request))->toBeInstanceOf(WP_Error::class);
    });

    // Absent, malformed and wrong keys must be indistinguishable to the
    // caller — which of the three it was goes to the log, not the response.
    it('makes every rejection read the same to the caller', function () {
        authorisedMcpRequest();

        $controller = mcpController();

        $absent = $controller->authenticate(new WP_REST_Request([], '/mcp'));
        $malformed = $controller->authenticate(new WP_REST_Request([], '/mcp', ['authorization' => 'Basic nope']));
        $wrong = $controller->authenticate(new WP_REST_Request([], '/mcp', ['authorization' => 'Bearer prm_wrong']));

        expect($absent)->toBeInstanceOf(WP_Error::class)
            ->and($malformed)->toBeInstanceOf(WP_Error::class)
            ->and($wrong)->toBeInstanceOf(WP_Error::class)
            ->and($malformed->get_error_message())->toBe($absent->get_error_message())
            ->and($wrong->get_error_message())->toBe($absent->get_error_message());
    });

    // WordPress calls the permission_callback again from
    // rest_send_allow_header(), once per handler on the route, with the same
    // request. /mcp has two handlers, so a request was checked three times.
    it('checks a key once per request however often WordPress asks', function () {
        $storage = new CountingKeyStorage();
        $registry = new ToolRegistry();
        $controller = new McpController(new Server($registry), new SingleKey($storage, new KeyFormat('prm_')), $registry);

        $request = new WP_REST_Request([], '/promises/v1/mcp', ['authorization' => 'Bearer prm_' . str_repeat('0', 64)]);
        $results = [$controller->authenticate($request), $controller->authenticate($request), $controller->authenticate($request)];

        expect($results)->each->toBeInstanceOf(WP_Error::class)
            ->and($storage->reads)->toBe(1);
    });

    it('checks a different request afresh', function () {
        $controller = mcpController();

        expect($controller->authenticate(new WP_REST_Request([], '/mcp')))->toBeInstanceOf(WP_Error::class)
            ->and($controller->authenticate(authorisedMcpRequest()))->toBeTrue();
    });

    it('still accepts a key issued before Warden', function () {
        // What Promises' own ApiKeyManager stored: same format, same hash
        // parameters, same three fields.
        $legacy = 'prm_' . str_repeat('cd', 32);
        (new Settings())->save([
            'api_key_hash' => password_hash($legacy, PASSWORD_ARGON2ID, ['memory_cost' => 65536, 'time_cost' => 4, 'threads' => 1]),
            'api_key_prefix' => substr($legacy, 0, 12),
            'api_key_created_at' => '2026-08-15 00:00:00',
        ]);

        $request = new WP_REST_Request([], '/promises/v1/mcp', ['authorization' => 'Bearer ' . $legacy]);

        expect(mcpController()->authenticate($request))->toBeTrue();
    });
});

// Twenty failed key checks from one address within fifteen minutes, and the
// address is refused unverified until those minutes are up. Built here with a
// budget of two so the block is reached quickly.
describe('failure throttle', function () {
    beforeEach(function () {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
        $this->throttle = new FailureThrottle(McpController::THROTTLE_NAME, 2);
        $registry = new ToolRegistry();
        $this->throttled = new McpController(new Server($registry), ApiKey::forSettings(new Settings()), $registry, $this->throttle);
        $this->wrong = new WP_REST_Request([], '/promises/v1/mcp', ['authorization' => 'Bearer prm_wrong']);
    });

    afterEach(function () {
        unset($_SERVER['REMOTE_ADDR']);
    });

    it('builds a throttle of its own when none is given', function () {
        mcpController()->authenticate($this->wrong);

        expect((new FailureThrottle(McpController::THROTTLE_NAME))->failures('203.0.113.7'))->toBe(1);
    });

    it('counts each refused request once, however often WordPress asks', function () {
        $this->throttled->authenticate($this->wrong);
        $this->throttled->authenticate($this->wrong);

        expect($this->throttle->failures('203.0.113.7'))->toBe(1);
    });

    it('refuses an address with 429 once its budget is spent, even with the right key', function () {
        $good = authorisedMcpRequest();
        $this->throttled->authenticate(new WP_REST_Request([], '/promises/v1/mcp', ['authorization' => 'Bearer prm_wrong']));
        $this->throttled->authenticate(new WP_REST_Request([], '/promises/v1/mcp'));

        $result = $this->throttled->authenticate($good);

        expect($result)->toBeInstanceOf(WP_Error::class)
            ->and($result->get_error_code())->toBe('promises_too_many_attempts')
            ->and($result->get_error_data())->toBe(['status' => 429])
            ->and($this->throttle->failures('203.0.113.7'))->toBe(2);
    });

    // The point of refusing unverified: a blocked address spends no Argon2id.
    it('does not verify a key from a blocked address', function () {
        $storage = new CountingKeyStorage();
        $registry = new ToolRegistry();
        $controller = new McpController(new Server($registry), new SingleKey($storage, new KeyFormat('prm_')), $registry, $this->throttle);

        foreach (range(1, 3) as $ignored) {
            $controller->authenticate(new WP_REST_Request([], '/promises/v1/mcp', ['authorization' => 'Bearer prm_' . str_repeat('0', 64)]));
        }

        expect($storage->reads)->toBe(2);
    });

    it('leaves other addresses alone', function () {
        $good = authorisedMcpRequest();
        $this->throttled->authenticate(new WP_REST_Request([], '/promises/v1/mcp'));
        $this->throttled->authenticate(new WP_REST_Request([], '/promises/v1/mcp'));

        $_SERVER['REMOTE_ADDR'] = '203.0.113.8';

        expect($this->throttled->authenticate($good))->toBeTrue();
    });

    it('does not count a request that succeeds', function () {
        $this->throttled->authenticate(authorisedMcpRequest());

        expect($this->throttle->failures('203.0.113.7'))->toBe(0);
    });

    it('adds Retry-After to its own 429s only', function () {
        $refused = $this->throttled->retryAfter(new WP_REST_Response(null, 429), null, new WP_REST_Request([], '/promises/v1/health'));
        $other = $this->throttled->retryAfter(new WP_REST_Response(null, 429), null, new WP_REST_Request([], '/other/v1/thing'));
        $unauthorised = $this->throttled->retryAfter(new WP_REST_Response(null, 401), null, new WP_REST_Request([], '/promises/v1/mcp'));

        expect((int) ($refused->get_headers()['Retry-After'] ?? 0))->toBeGreaterThan(0)->toBeLessThanOrEqual(FailureThrottle::DEFAULT_WINDOW_SECONDS)
            ->and($other->get_headers())->not->toHaveKey('Retry-After')
            ->and($unauthorised->get_headers())->not->toHaveKey('Retry-After');
    });

    it('is hooked on rest_post_dispatch', function () {
        $controller = mcpController();
        $controller->registerRoutes();

        expect(has_filter('rest_post_dispatch', [$controller, 'retryAfter']))->not->toBeFalse();
    });
});

// A key lives three months unless the lifetime is changed on the settings
// screen.
describe('key lifetime', function () {
    beforeEach(function () {
        $this->lifetimeAt = function (int $offsetSeconds, int $months = 3): McpController {
            $registry = new ToolRegistry();

            return new McpController(
                new Server($registry),
                ApiKey::forSettings(new Settings()),
                $registry,
                null,
                new KeyLifetime($months, static fn (): int => time() + $offsetSeconds)
            );
        };
    });

    it('accepts a key inside its lifetime', function () {
        $request = authorisedMcpRequest();
        // The shared key is stamped 2026-08-15; make it newly issued.
        (new Settings())->save(['api_key_created_at' => gmdate('Y-m-d H:i:s')]);

        expect(($this->lifetimeAt)(80 * DAY_IN_SECONDS)->authenticate($request))->toBeTrue();
    });

    it('refuses an expired key with 401 and tells its holder why', function () {
        $request = authorisedMcpRequest();
        // The shared key's stored creation time is fixed; push the clock
        // far enough past it that three months have certainly gone.
        $result = ($this->lifetimeAt)(10 * 365 * DAY_IN_SECONDS)->authenticate($request);

        expect($result)->toBeInstanceOf(WP_Error::class)
            ->and($result->get_error_code())->toBe('promises_key_expired')
            ->and($result->get_error_data())->toBe(['status' => 401])
            ->and($result->get_error_message())->toContain('expired on');
    });

    it('gives a wrong key the ordinary refusal even after expiry', function () {
        authorisedMcpRequest();

        $result = ($this->lifetimeAt)(10 * 365 * DAY_IN_SECONDS)->authenticate(
            new WP_REST_Request([], '/promises/v1/mcp', ['authorization' => 'Bearer prm_' . str_repeat('0', 64)])
        );

        expect($result->get_error_code())->toBe('promises_unauthorized');
    });

    it('never expires a key when the lifetime is never', function () {
        $request = authorisedMcpRequest();

        expect(($this->lifetimeAt)(10 * 365 * DAY_IN_SECONDS, 0)->authenticate($request))->toBeTrue();
    });

    it('defaults to three months and builds the lifetime from the setting', function () {
        $settings = new Settings();

        expect($settings->keyLifetimeMonths())->toBe(3)
            ->and(ApiKey::lifetime($settings)?->months)->toBe(3);

        $settings->save(['key_lifetime_months' => 12]);

        expect(ApiKey::lifetime($settings)?->months)->toBe(12);
    });

    it('reads anything but an offered lifetime as the default', function (mixed $value, int $months) {
        expect(Settings::lifetimeChoice($value))->toBe($months);
    })->with([
        'one month' => ['1', 1],
        'never' => ['0', 0],
        'not offered' => ['7', 3],
        'junk' => ['forever', 3],
        'missing' => [null, 3],
    ]);
});

describe('the key, through Warden', function () {
    it('keeps the key in the same three fields of the settings row', function () {
        $settings = new Settings();
        $key = ApiKey::forSettings($settings)->generate();

        expect($key)->toMatch('/\Aprm_[0-9a-f]{64}\z/')
            ->and($settings->apiKeyHash())->toStartWith('$argon2id$')
            ->and($settings->apiKeyPrefix())->toBe(substr($key, 0, 12))
            ->and($settings->hasApiKey())->toBeTrue();
    });

    it('clears all three on revoke and leaves the switches alone', function () {
        $settings = new Settings();
        $settings->save(['allow_rota_writes' => true]);
        $key = ApiKey::forSettings($settings);
        $key->generate();
        $key->revoke();

        expect($settings->hasApiKey())->toBeFalse()
            ->and($settings->apiKeyPrefix())->toBe('')
            ->and($settings->apiKeyCreatedAt())->toBe('')
            ->and($settings->allowRotaWrites())->toBeTrue();
    });
});

/**
 * Key storage that counts reads of the hash — one per check of a key-shaped
 * string — and holds no key, so every check fails.
 */
class CountingKeyStorage implements SingleKeyStorage
{
    public int $reads = 0;

    public function keyHash(): string
    {
        $this->reads++;

        return '';
    }

    public function keyDisplayPrefix(): string
    {
        return '';
    }

    public function keyCreatedAt(): string
    {
        return '';
    }

    public function storeKey(string $hash, string $displayPrefix, string $createdAt): void
    {
    }

    public function clearKey(): void
    {
    }
}

describe('handle', function () {
    it('dispatches a request and answers with HTTP 200', function () {
        $body = json_encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'ping']);

        $response = mcpController()->handle(authorisedMcpRequest($body));

        expect($response->get_status())->toBe(200)
            ->and($response->get_data()['id'])->toBe(7);
    });

    // A JSON-RPC error still leaves with HTTP 200: the transport delivered the
    // message, and the failure is described inside it.
    it('still returns HTTP 200 for a protocol error', function () {
        $body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'nope']);

        $response = mcpController()->handle(authorisedMcpRequest($body));

        expect($response->get_status())->toBe(200)
            ->and($response->get_data()['error']['code'])->toBe(JsonRpc::METHOD_NOT_FOUND);
    });

    it('turns a malformed body into a parse error', function () {
        $response = mcpController()->handle(authorisedMcpRequest('{not json'));

        expect($response->get_data()['error']['code'])->toBe(JsonRpc::PARSE_ERROR);
    });

    // A notification gets 202 and no body — there is nothing to return and the
    // client is not waiting.
    it('acknowledges a notification with 202 and no body', function () {
        $body = json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);

        $response = mcpController()->handle(authorisedMcpRequest($body));

        expect($response->get_status())->toBe(202)
            ->and($response->get_data())->toBeNull();
    });

    // MCP removed JSON-RPC batching in 2025-06-18 and has not restored it, so
    // an array body is refused explicitly rather than guessed at.
    it('refuses a batched request explicitly', function () {
        $body = json_encode([
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping'],
        ]);

        $response = mcpController()->handle(authorisedMcpRequest($body));

        expect($response->get_data()['error']['code'])->toBe(JsonRpc::INVALID_REQUEST)
            ->and($response->get_data()['error']['message'])->toContain('Batched');
    });
});

describe('GET and the Allow header', function () {
    it('answers GET on the endpoint with 405', function () {
        $response = mcpController()->streamNotSupported();

        expect($response->get_status())->toBe(405);
    });

    // The Allow header is corrected on rest_post_dispatch, not in the handler.
    //
    // This is the assertion that was missing when the live endpoint answered
    // `Allow: POST, GET`: the old test called streamNotSupported() directly and
    // saw the header it had just set, never reaching the point where
    // WordPress's own rest_send_allow_header() rebuilds it from the route's
    // registered methods and hands GET back to the client.
    it('corrects the Allow header on mcp to POST only', function () {
        $response = new WP_REST_Response(null, 405);
        // What WordPress will have written by the time the filter runs.
        $response->header('Allow', 'POST, GET');

        $corrected = mcpController()->correctAllowHeader(
            $response,
            null,
            new WP_REST_Request([], '/promises/v1/mcp')
        );

        expect($corrected->get_headers()['Allow'])->toBe('POST');
    });

    // /health is a genuine GET, so its header must be left alone.
    it('leaves the Allow header on other routes alone', function () {
        $response = new WP_REST_Response(null, 200);
        $response->header('Allow', 'GET');

        $corrected = mcpController()->correctAllowHeader(
            $response,
            null,
            new WP_REST_Request([], '/promises/v1/health')
        );

        expect($corrected->get_headers()['Allow'])->toBe('GET');
    });

    // rest_post_dispatch can carry a WP_Error rather than a response — a
    // rejected request, for instance — and a filter that assumed otherwise
    // would fatal on the auth-failure path.
    it('passes through anything that is not a response', function () {
        $error = new WP_Error('nope', 'nope');

        expect(mcpController()->correctAllowHeader($error, null, new WP_REST_Request([], '/promises/v1/mcp')))
            ->toBe($error);
    });
});

// SiteGround's proxy cache stored an authenticated GET /health on the test
// site and served it to a request with no key. Nothing here may be cached.
describe('no-store', function () {
    it('marks every promises/v1 response, refusals included, as never to be cached', function (string $route, int $status) {
        $response = mcpController()->noStore(new WP_REST_Response(null, $status), null, new WP_REST_Request([], $route));

        expect($response->get_headers()['Cache-Control'] ?? '')
            ->toContain('no-store')
            ->toContain('private');
    })->with([
        'health' => ['/promises/v1/health', 200],
        'mcp' => ['/promises/v1/mcp', 200],
        'a refusal' => ['/promises/v1/health', 401],
        'the 405 on GET' => ['/promises/v1/mcp', 405],
    ]);

    it('leaves other plugins\' routes alone', function (string $route) {
        $response = mcpController()->noStore(new WP_REST_Response(), null, new WP_REST_Request([], $route));

        expect($response->get_headers())->not->toHaveKey('Cache-Control');
    })->with(['/wp/v2/posts', '/promises-other/v1/x', '/integrity/v1/groups']);

    it('passes through anything that is not a response', function () {
        $error = new WP_Error('nope', 'nope');

        expect(mcpController()->noStore($error, null, new WP_REST_Request([], '/promises/v1/health')))->toBe($error);
    });

    it('is hooked on rest_post_dispatch', function () {
        $controller = mcpController();
        $controller->registerRoutes();

        expect(has_filter('rest_post_dispatch', [$controller, 'noStore']))->not->toBeFalse();
    });
});

it('reports the protocol version and tool names on health', function () {
    $data = mcpController()->health()->get_data();

    expect($data['status'])->toBe('ok')
        ->and($data['protocolVersion'])->toBe(PROMISES_MCP_PROTOCOL_VERSION)
        ->and($data['tools'])->toBe([]);
});
