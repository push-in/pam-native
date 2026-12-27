<?php

declare(strict_types=1);

use Pam\Native\Async\Promise;
use Pam\Native\Async\PromiseState;
use Pam\Native\Async\Thenable;
use Pam\Native\Http\Http;
use Pam\Native\Http\HttpClient;
use Pam\Native\Http\HttpError;
use Pam\Native\Http\HttpResponse;
use Pam\Native\Http\PendingResponse;
use Pam\Native\Http\Request;
use Pam\Native\Http\Response;
use Pam\Native\Internal\Runtime;
use Pam\Native\Internal\Wire;
use Pam\Native\ModuleResultStatus;

$assert = require __DIR__.'/arch_v2_bootstrap.php';

// --- Promise
$log = [];
$promise = new Promise();
$chained = $promise->then(static fn (int $value): int => $value * 2)->then(static function (int $value) use (&$log): void { $log[] = $value; });
$promise->resolve(21);
$assert($log === [42] && $chained->state() === PromiseState::Fulfilled, 'then() chains run when the promise resolves.');
$caught = null;
Promise::rejected(new RuntimeException('boom'))->then(static fn () => 'skipped')->catch(static function (Throwable $e) use (&$caught): string { $caught = $e->getMessage(); return 'recovered'; });
$assert($caught === 'boom', 'catch() receives rejections that skipped then().');
$adopted = null;
Promise::resolved(1)->then(static fn () => Promise::resolved('inner'))->then(static function ($v) use (&$adopted): void { $adopted = $v; });
$assert($adopted === 'inner', 'A returned Thenable is adopted.');
$all = null;
Promise::all(['a' => Promise::resolved(1), 'b' => 2])->then(static function (array $v) use (&$all): void { $all = $v; });
$assert($all === ['a' => 1, 'b' => 2], 'Promise::all() collects values by key.');
$cancelled = new Promise();
$ran = false;
$cancelled->then(static function () use (&$ran): void { $ran = true; });
$cancelled->cancel();
$cancelled->resolve('late');
$assert(!$ran && $cancelled->state() === PromiseState::Cancelled, 'Cancelled promises ignore late results.');
$finally = 0;
Promise::resolved(1)->finally(static function () use (&$finally): void { $finally++; });
$assert($finally === 1, 'finally() runs on settle.');

// --- Request is immutable
$request = new Request('GET', 'https://api.example.test/feed', ['Accept' => 'application/json']);
$tokened = $request->withToken('abc')->withHeader('X-Trace', '1')->withQuery(['cursor' => 'c1', 'skip' => null, 'flag' => true]);
$assert(
    $request->header('authorization') === null && $tokened->header('Authorization') === 'Bearer abc'
        && $tokened->fullUrl() === 'https://api.example.test/feed?cursor=c1&flag=1'
        && $tokened->withoutHeader('x-trace')->header('X-Trace') === null
        && $tokened->withJson(['a' => 1])->body === '{"a":1}' && $tokened->withJson([])->header('content-type') === 'application/json',
    'Request with*() must return copies.',
);

// --- Client with a fake transport
$sent = [];
$finish = [];
$transport = static function (Request $r, Closure $done) use (&$sent, &$finish): ?Closure {
    $sent[] = $r;
    $finish[] = $done;

    return null;
};
$token = 'first';
$errors = [];
$client = Http::create('https://api.example.test/v1/', headers: ['X-App' => 'pam'], timeout: 5_000, retry: 2, retryDelay: 0)
    ->withTransport($transport)
    ->onRequest(static function (Request $r) use (&$token): Request { return $r->withToken($token); })
    ->onRequest(static fn (Request $r) => null)
    ->onResponse(static fn (Response $r) => $r->status === 200 ? $r->withBody(str_replace('old', 'new', $r->body)) : null)
    ->onError(static function (HttpError $e) use (&$errors, &$token) {
        $errors[] = $e->status;
        if ($e->status === 401 && $e->request->context('retried') === null) {
            $token = 'refreshed';
            return $e->request->withContext('retried', true);
        }
        return null;
    });
$assert($client instanceof HttpClient, 'Http::create() returns an HttpClient.');
$feed = null;
$pending = $client->get('/feed', ['cursor' => 'x']);
$assert($pending instanceof PendingResponse && $pending instanceof Thenable, 'Requests return a Thenable PendingResponse.');
$pending->json('items')->then(static function ($items) use (&$feed): void { $feed = $items; });
$assert(
    $sent[0]->fullUrl() === 'https://api.example.test/v1/feed?cursor=x' && $sent[0]->header('authorization') === 'Bearer first'
        && $sent[0]->header('x-app') === 'pam' && $sent[0]->header('accept') === 'application/json' && $sent[0]->timeoutMs === 5_000,
    'Base URL, query, default headers, timeout and onRequest must apply.',
);
$finish[0](new HttpResponse(401, '{"message":"expired"}'));
$assert(count($sent) === 2 && $sent[1]->header('authorization') === 'Bearer refreshed' && $errors === [401], 'onError returning a Request resends it through onRequest.');
$finish[1](new HttpResponse(200, '{"items":["old"]}', headers: ['Content-Type' => 'application/json']));
$assert($feed === ['new'] && $pending->response()->status === 200 && $pending->response()->header('content-type') === 'application/json', 'onResponse runs before json().');

// Retry: idempotent requests retry on 5xx and transport failures, POST does not.
$sent = $finish = [];
$result = null;
$client->get('/flaky')->then(static function (Response $r) use (&$result): void { $result = $r->json(); });
$finish[0](new HttpResponse(503, ''));
$finish[1](new HttpResponse(0, '', 'timeout'));
$finish[2](new HttpResponse(200, '{"ok":true}'));
$assert(count($sent) === 3 && $sent[2]->attempt === 3 && $result === ['ok' => true], 'GET retries up to retry times.');
$sent = $finish = [];
$failure = null;
$client->post('/messages', ['text' => 'oi'])->catch(static function (HttpError $e) use (&$failure): void { $failure = $e; });
$assert($sent[0]->method === 'POST' && $sent[0]->body === '{"text":"oi"}' && $sent[0]->header('content-type') === 'application/json', 'post() sends JSON.');
$finish[0](new HttpResponse(500, '{"message":"down"}'));
$assert(count($sent) === 1 && $failure instanceof HttpError && $failure->isServerError() && $failure->json('message') === 'down', 'POST does not retry; HttpError carries the response.');
$sent = $finish = [];
$network = null;
$client->delete('/x')->catch(static function (HttpError $e) use (&$network): void { $network = $e; });
foreach ([0, 1, 2] as $attempt) $finish[$attempt](new HttpResponse(0, '', 'offline'));
$assert($network instanceof HttpError && $network->isNetworkError() && $network->response === null && count($sent) === 3, 'Transport failures reject with a network HttpError after the retries.');

// The status error message leaves out the query string and credentials
// (they reach logs and crash reports); $url keeps the whole URL.
$sent = $finish = [];
$leaky = null;
Http::create()->withTransport($transport)
    ->post('https://user:pass@api.example.test:8443/files/up?access_token=SECRET&X-Amz-Signature=sig#frag')
    ->catch(static function (HttpError $e) use (&$leaky): void { $leaky = $e; });
$finish[0](new HttpResponse(403, ''));
$assert(
    $leaky instanceof HttpError
        && $leaky->getMessage() === 'HTTP 403 from POST https://api.example.test:8443/files/up.'
        && $leaky->url === 'https://user:pass@api.example.test:8443/files/up?access_token=SECRET&X-Amz-Signature=sig#frag',
    'HttpError messages carry no query string or userinfo: '.($leaky?->getMessage() ?? 'no error'),
);
$sent = $finish = [];
$queried = null;
Http::create('https://api.example.test')->withTransport($transport)
    ->send((new Request('GET', '/feed'))->withQuery(['access_token' => 'SECRET']))
    ->catch(static function (HttpError $e) use (&$queried): void { $queried = $e; });
$finish[0](new HttpResponse(401, ''));
$assert(
    $queried instanceof HttpError && !str_contains($queried->getMessage(), 'SECRET')
        && str_ends_with($queried->url, '/feed?access_token=SECRET'),
    'withQuery() parameters stay out of the message and in $url: '.($queried?->getMessage() ?? 'no error'),
);
foreach ([
    'https://api.example.test/a/b' => 'https://api.example.test/a/b',
    'http://[::1]:8080/x?y=1' => 'http://[::1]:8080/x',
    'https://u@host.test' => 'https://host.test',
    '/relative/path?token=1' => '/relative/path',
    '/users/@me:x' => '/users/@me:x',
    'users/1?token=1' => 'users/1',
    '' => '',
    'http://us:er@pa@ss@host.test:x/p' => '[malformed URL]',
    ' https://u:SECRET@host.test/p' => '[malformed URL]',
    "\nhttps://u:SECRET@host.test/p" => '[malformed URL]',
    'https:/u:SECRET@host.test/p' => '[malformed URL]',
    'https:u:SECRET@host.test/p' => '[malformed URL]',
    'https:\\\\u:SECRET@host.test/p' => '[malformed URL]',
    'https://u:SEC/SECRET@host.test/p' => '[malformed URL]',
    '///u:SECRET@host.test/p' => '[malformed URL]',
    '/\\u:SECRET@host.test/p' => '[malformed URL]',
    'u:SECRET@host.test/p' => '[malformed URL]',
    'SECRET@host.test/p' => '[malformed URL]',
] as $input => $expected) {
    $assert(HttpError::redactUrl($input) === $expected, "redactUrl({$input}) = ".HttpError::redactUrl($input));
}

// Recovery with a Response, and cancel().
$recovered = null;
$sent = $finish = [];
Http::create('https://api.example.test')->withTransport($transport)
    ->onError(static fn (HttpError $e) => new Response(200, [], '{"cached":true}', $e->request))
    ->get('/offline')->json()->then(static function ($v) use (&$recovered): void { $recovered = $v; });
$finish[0](new HttpResponse(0, '', 'offline'));
$assert($recovered === ['cached' => true], 'onError may recover with a Response.');
$sent = $finish = [];
$late = false;
$cancellable = Http::create()->withTransport($transport)->get('https://api.example.test/slow');
$cancellable->then(static function () use (&$late): void { $late = true; });
$cancellable->cancel();
$finish[0](new HttpResponse(200, '{}'));
$assert(!$late && $cancellable->state() === PromiseState::Cancelled, 'cancel() drops the response (useResource cancels on unmount).');

// --- Real transport: the native Http module, multipart and upload with progress
$GLOBALS['pamArchV2NativeCalls'] = [];
// Standalone the bootstrap records native calls; under run.php TestDiagnostics does.
$lastNativeCall = static function (): array {
    if (class_exists('TestDiagnostics', false) && TestDiagnostics::$moduleCall !== null) {
        $call = TestDiagnostics::$moduleCall;
        return [$call['requestId'], $call['module'], $call['method'], $call['payload']];
    }
    return end($GLOBALS['pamArchV2NativeCalls']);
};
$native = Http::create('https://api.example.test', timeout: 9_000)->onRequest(static fn (Request $r) => $r->withToken('t'));
$body = null;
$native->patch('/me', ['name' => 'Ana'])->json()->then(static function ($v) use (&$body): void { $body = $v; });
[$requestId, $module, $method, $payload] = $lastNativeCall();
$decoded = Wire::decodeMap($payload);
$headers = json_decode((string) $decoded['headers'], true);
$assert($module === 'http' && $method === 'request' && $decoded['method'] === 'PATCH' && $decoded['url'] === 'https://api.example.test/me'
    && $decoded['timeoutMs'] === 9_000 && $headers['Authorization'] === 'Bearer t' && $decoded['body'] === '{"name":"Ana"}', 'The client uses the native http module.');
Runtime::dispatchModuleResult($requestId, ModuleResultStatus::Success->value, Wire::map(['statusCode' => 200, 'body' => '{"name":"Ana"}']));
$assert($body === ['name' => 'Ana'], 'Native results settle the PendingResponse.');
$progress = [];
$native->multipart('/upload', static fn ($form) => $form->field('caption', 'oi')->file('media', 'uploads/a.jpg', 'image/jpeg'), static function ($p) use (&$progress): void { $progress[] = $p; });
[, $module, $method, $payload] = $lastNativeCall();
$decoded = Wire::decodeMap($payload);
$assert($module === 'http' && $method === 'transferStart' && $decoded['kind'] === 1 && $decoded['method'] === 'POST'
    && json_decode((string) $decoded['headers'], true)['Authorization'] === 'Bearer t'
    && count(json_decode((string) $decoded['parts'], true)) === 2, 'multipart() keeps the native transfer with interceptors applied.');
$native->upload('https://storage.example.test/signed', 'uploads/a.jpg', ['Content-Type' => 'image/jpeg'], static function (): void {});
[, , $method, $payload] = $lastNativeCall();
$decoded = Wire::decodeMap($payload);
$assert($method === 'transferStart' && $decoded['kind'] === 2 && $decoded['method'] === 'PUT', 'upload() with progress uses the native transfer.');

echo "Architecture v2 HTTP tests passed.\n";

// maxResponseBytes: 1 MiB by default, per client and per request, at most 16 MiB.
$limited = [];
$limitTransport = static function (Request $r, Closure $done) use (&$limited): ?Closure {
    $limited[] = $r->maxResponseBytes;

    return null;
};
$big = Http::create('https://store.example.test', maxResponseBytes: 2 * 1024 * 1024)->withTransport($limitTransport);
$big->get('/page');
$big->withMaxResponseBytes(4 * 1024 * 1024)->get('/bigger');
Http::create()->withTransport($limitTransport)->send((new Request('GET', 'https://a.example.test'))->withMaxResponseBytes(3_000_000));
Http::create()->withTransport($limitTransport)->get('https://a.example.test/default');
$assert($limited === [2_097_152, 4_194_304, 3_000_000, 1_048_576], 'maxResponseBytes must follow the client, its copies and the request.');
$limitRefused = false;
try {
    Http::create(maxResponseBytes: 32 * 1024 * 1024);
} catch (InvalidArgumentException) {
    $limitRefused = true;
}
$assert($limitRefused, 'maxResponseBytes above 16 MiB must be refused.');
$spilled = sys_get_temp_dir().'/pam-http-'.bin2hex(random_bytes(6)).'.pamhttp';
file_put_contents($spilled, str_repeat('a', 1_200_000));
$spilledResponse = \Pam\Native\Http\HttpResponse::fromNative(['statusCode' => 200, 'body' => '', 'bodyFile' => $spilled, 'headers' => '{}']);
$assert(
    strlen($spilledResponse->body) === 1_200_000 && !is_file($spilled),
    'A body the host spilled to a private file must be read once and removed.',
);
echo "ARCH_V2_HTTP_LIMIT_OK client request bounds spill\n";

// --- PendingResponse::cancel() aborts the native request (its cancel key) and drops the callback.
$cancelCalls = [];
\Pam\Native\Internal\Runtime::setModuleTransport(new class ($cancelCalls) implements \Pam\Native\Modules\NativeModuleTransport {
    public function __construct(private array &$calls) {}
    public function invoke(int $requestId, string $module, string $method, string $payload, Closure $complete): void
    {
        $this->calls[] = [$method, \Pam\Native\Internal\Wire::decodeMap($payload), $complete];
    }
});
$settled = false;
$pending = Http::create()->get('https://a.example.test/slow');
$pending->then(static function () use (&$settled): void { $settled = true; });
$requested = $cancelCalls[0] ?? null;
$pending->cancel();
$cancel = $cancelCalls[1] ?? null;
$assert(
    $requested !== null && $requested[0] === 'request' && $cancel !== null && $cancel[0] === 'cancel'
        && ($cancel[1]['cancelKey'] ?? null) === ($requested[1]['cancelKey'] ?? 'missing'),
    'Cancelling a pending request must cancel its native call by cancel key.',
);
($requested[2])(\Pam\Native\ModuleResultStatus::Success, \Pam\Native\Internal\Wire::map(['statusCode' => 200, 'body' => 'late', 'headers' => '{}']));
$assert(!$settled, 'A cancelled request must never settle, even when its result arrives late.');
\Pam\Native\Internal\Runtime::setModuleTransport(null);
echo "ARCH_V2_HTTP_CANCEL_OK\n";
