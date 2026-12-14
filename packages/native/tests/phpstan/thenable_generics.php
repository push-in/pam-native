<?php

declare(strict_types=1);

/*
 * Static-analysis contract for Thenable<T>, analysed by
 * phpstan-singularity.neon in CI and never executed. Typed callbacks on a
 * Thenable of a known type must pass; a callback for the wrong type must
 * still be reported. Each expected report is pinned by an inline ignore of
 * argument.type; with reportUnmatchedIgnoredErrors, an ignore that no longer
 * matches an error fails the run, so losing the template fails CI too.
 */

namespace Pam\Native\Tests\PhpStan;

use Pam\Native\Async\Promise;
use Pam\Native\Async\Thenable;
use Pam\Native\Http\Http;
use Pam\Native\Http\HttpError;
use Pam\Native\Http\Response;
use Throwable;

function responses(): void
{
    $client = Http::create('https://api.example.com');

    $client->get('/me')->then(fn (Response $response): int => $response->status);
    $client->post('/notes', ['title' => 'a'])->then(fn (Response $response): string => $response->body);
    $client->get('/me')->text()->then(fn (string $body): int => strlen($body));
    $client->get('/me')->json()->then(fn (mixed $json): bool => is_array($json));
    $client->get('/me')->finally(static function (): void {});
    $client->get('/me')->catch(
        fn (Throwable $error): ?int => $error instanceof HttpError ? $error->response?->status : null,
    );

    $status = $client->get('/me')->response()->status;
    takesInt($status);

    // @phpstan-ignore argument.type
    $client->get('/me')->then(fn (int $status): int => $status);
    // @phpstan-ignore argument.type
    $client->get('/me')->text()->then(fn (int $length): int => $length);
    // Rejections are any Throwable: a typed catch() is not accepted.
    // @phpstan-ignore argument.type
    $client->get('/me')->catch(fn (HttpError $error): null => null);
}

/** @param Thenable<string> $registration */
function pluginResult(Thenable $registration): void
{
    $registration->then(fn (string $json): int => strlen($json));
    // @phpstan-ignore argument.type
    $registration->then(fn (int $json): int => $json);
}

function promises(): void
{
    Promise::resolved('ready')->then(fn (string $value): string => strtoupper($value));
    Promise::from(42)->then(fn (int $value): int => $value + 1);
    Promise::from(Promise::resolved('nested'))->then(fn (string $value): int => strlen($value));
    Promise::all([Promise::resolved(1), 2])->then(fn (array $values): int => count($values));
    takesInt(Promise::resolved(7)->value());

    // @phpstan-ignore argument.type
    Promise::resolved('ready')->then(fn (int $value): int => $value);
}

/**
 * Covariance: a Thenable of a subtype is a Thenable of its supertype.
 *
 * @param Thenable<int> $count
 */
function covariant(Thenable $count): void
{
    $client = Http::create('https://api.example.com');
    acceptsObjects($client->get('/me'));
    acceptsObjects(Promise::rejected(new \RuntimeException('no')));
    acceptsAnything($count);
    // @phpstan-ignore argument.type
    acceptsObjects($count);
}

/** @param Thenable<object> $thenable */
function acceptsObjects(Thenable $thenable): void
{
}

/** @param Thenable<mixed> $thenable */
function acceptsAnything(Thenable $thenable): void
{
}

function takesInt(int $value): void
{
}

/** T defaults to mixed: a bare Thenable or Promise is not a missing generic type. */
function bare(Thenable $thenable, Promise $promise): Thenable
{
    $thenable->then(fn (mixed $value): mixed => $value);

    return $promise;
}
