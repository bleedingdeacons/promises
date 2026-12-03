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
use Warden\KeySet\KeyRecord;
use Warden\KeySet\KeySet;
use Warden\KeySet\KeySetStorage;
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
        ApiKey::keysFor(new Settings()),
        $registry
    );
}

/**
 * A request carrying a valid key, and the settings row that makes it one.
 */
function authorisedMcpRequest(string $body = '', string $header = 'authorization'): WP_REST_Request
{
    static $key = '';
    static $records = [];

    if ($key === '') {
        $settings = new Settings();
        [$key] = ApiKey::keysFor($settings)->issue('Test', 0);
        $records = $settings->keyRecords();
    } else {
        // Re-seed the option row WpState::reset() just cleared, without
        // paying for another hash.
        (new Settings())->storeKeyRecords($records);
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
        $controller = new McpController(new Server($registry), new KeySet($storage, new KeyFormat('prm_')), $registry);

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

    it('still accepts the single key stored before 2.5', function () {
        $legacy = 'prm_' . str_repeat('cd', 32);
        storeLegacyPromisesKey($legacy, gmdate('Y-m-d H:i:s'));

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
        $this->throttled = new McpController(new Server($registry), ApiKey::keysFor(new Settings()), $registry, $this->throttle);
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
        $controller = new McpController(new Server($registry), new KeySet($storage, new KeyFormat('prm_')), $registry, $this->throttle);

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

// Each key has its own switch and its own auto-disable timer.
describe('per-key switches', function () {
    beforeEach(function () {
        $this->now = time();
        $this->keys = new KeySet(new Settings(), new KeyFormat('prm_'), clock: fn (): int => $this->now);
        $registry = new ToolRegistry();
        $this->controller = new McpController(new Server($registry), $this->keys, $registry);
        $this->request = fn (string $key): WP_REST_Request => new WP_REST_Request([], '/promises/v1/mcp', ['authorization' => 'Bearer ' . $key]);
    });

    it('refuses a disabled key with 401 and says so, leaving the others working', function () {
        [$laptop, $record] = $this->keys->issue('Laptop', 0);
        [$desktop] = $this->keys->issue('Desktop', 0);
        $this->keys->disable($record->id);

        $result = $this->controller->authenticate(($this->request)($laptop));

        expect($result)->toBeInstanceOf(WP_Error::class)
            ->and($result->get_error_code())->toBe('promises_key_disabled')
            ->and($result->get_error_data())->toBe(['status' => 401])
            ->and($result->get_error_message())->toContain('"Laptop"')
            ->and($this->controller->authenticate(($this->request)($desktop)))->toBeTrue();
    });

    it('refuses a key whose timer ran out, and says Enable restarts it', function () {
        [$key] = $this->keys->issue('Short', HOUR_IN_SECONDS);
        $this->now += HOUR_IN_SECONDS;

        $result = $this->controller->authenticate(($this->request)($key));

        expect($result->get_error_code())->toBe('promises_key_timed_out')
            ->and($result->get_error_message())->toContain('Press Enable');
    });

    it('accepts the key again once enabled, for a full period', function () {
        [$key, $record] = $this->keys->issue('Short', HOUR_IN_SECONDS);
        $this->now += 2 * HOUR_IN_SECONDS;
        $this->keys->enable($record->id);
        $this->now += HOUR_IN_SECONDS - 1;

        expect($this->controller->authenticate(($this->request)($key)))->toBeTrue();
    });

    it('gives a wrong key the ordinary refusal', function () {
        [, $record] = $this->keys->issue('Laptop', 0);
        $this->keys->disable($record->id);

        $result = $this->controller->authenticate(($this->request)('prm_' . str_repeat('0', 64)));

        expect($result->get_error_code())->toBe('promises_unauthorized');
    });

    it('notes when a key was last used', function () {
        [$key, $record] = $this->keys->issue('Laptop', 0);

        $this->controller->authenticate(($this->request)($key));

        expect($this->keys->get($record->id)?->lastUsedAt)->not->toBe('');
    });
});

describe('the keys, through Warden', function () {
    it('keeps only hashes in the settings row, and leaves the switches alone', function () {
        $settings = new Settings();
        $settings->save(['allow_rota_writes' => true]);
        [$key, $record] = ApiKey::keysFor($settings)->issue('Laptop', 0);

        expect($key)->toMatch('/\Aprm_[0-9a-f]{64}\z/')
            ->and(json_encode(WpState::$options[PROMISES_OPTION_KEY]))->not->toContain(substr($key, 12))
            ->and($settings->keyRecords()[0]['hash'])->toStartWith('$argon2id$')
            ->and($settings->allowRotaWrites())->toBeTrue();

        ApiKey::keysFor($settings)->revoke($record->id);

        expect($settings->keyRecords())->toBe([])
            ->and($settings->allowRotaWrites())->toBeTrue();
    });

    it('moves the key stored before 2.5 into the list once, with a fresh timer', function () {
        $legacy = 'prm_' . str_repeat('ef', 32);
        storeLegacyPromisesKey($legacy, gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS));

        $keys = ApiKey::keysFor(new Settings());
        ApiKey::keysFor(new Settings());
        $record = $keys->all()[0];

        expect($keys->all())->toHaveCount(1)
            ->and($record->label)->toBe(Settings::LEGACY_KEY_LABEL)
            ->and($record->autoDisableAfter)->toBe(90 * DAY_IN_SECONDS)
            ->and($record->isActive(time()))->toBeTrue()
            ->and((new Settings())->allowRotaWrites())->toBeTrue()
            ->and(WpState::$options[PROMISES_OPTION_KEY])->not->toHaveKey('api_key_hash')
            ->and(WpState::$options[PROMISES_OPTION_KEY])->not->toHaveKey('key_lifetime_months');
    });

    it('brings over a key the old lifetime had expired, disabled', function () {
        storeLegacyPromisesKey('prm_' . str_repeat('ef', 32), '2026-01-01 00:00:00');

        expect(ApiKey::keysFor(new Settings())->all()[0]->status(time()))->toBe(KeyRecord::STATUS_DISABLED);
    });

    // Live ran 2.2, which never expired keys: an old key there must keep
    // working. Only a row 2.3 saved carries key_lifetime_months.
    it('keeps an old key enabled when the site never enforced a lifetime', function () {
        storeLegacyPromisesKey('prm_' . str_repeat('ef', 32), '2026-01-01 00:00:00');
        unset(WpState::$options[PROMISES_OPTION_KEY]['key_lifetime_months']);

        expect(ApiKey::keysFor(new Settings())->all()[0]->isActive(time()))->toBeTrue();
    });

    it('carries a "never" lifetime over as no timer', function () {
        storeLegacyPromisesKey('prm_' . str_repeat('ef', 32), '2026-01-01 00:00:00', 0);

        $record = ApiKey::keysFor(new Settings())->all()[0];

        expect($record->autoDisableAfter)->toBe(0)
            ->and($record->isActive(time()))->toBeTrue();
    });
});

/**
 * The single key Promises stored before 2.5, in the fields it used, with the
 * rota switch on so the migration can be seen to keep it.
 */
function storeLegacyPromisesKey(string $key, string $createdAt, int $months = 3): void
{
    WpState::$options[PROMISES_OPTION_KEY] = [
        'api_key_hash' => password_hash($key, PASSWORD_ARGON2ID, ['memory_cost' => 65536, 'time_cost' => 4, 'threads' => 1]),
        'api_key_prefix' => substr($key, 0, 12),
        'api_key_created_at' => $createdAt,
        'key_lifetime_months' => $months,
        'mask_pii' => true,
        'allow_rota_writes' => true,
    ];
}

/**
 * Key storage that counts reads of the records — one per check of a
 * key-shaped string — and holds no keys, so every check fails.
 */
class CountingKeyStorage implements KeySetStorage
{
    public int $reads = 0;

    public function keyRecords(): array
    {
        $this->reads++;

        return [];
    }

    public function storeKeyRecords(array $records): void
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
