<?php

declare(strict_types=1);

namespace Pam\Native\Async;

use Closure;

/**
 * A value that settles later, like a JavaScript promise. HTTP requests return
 * one; `useResource()` loaders may return one and the resource settles when it
 * does. `cancel()` drops the pending work (its callbacks never run) and is how
 * owners such as `useResource()` release a request when their scope unmounts.
 *
 * `T` is the fulfilled value's type, so static analysis accepts a typed
 * callback: `$client->get('/me')->then(fn (Response $r) => ...)`. Callbacks
 * may return a value or another Thenable, which is adopted, so what a chain
 * produces next is `mixed`. Rejections carry any `Throwable`: narrow with
 * `instanceof` inside `catch()`.
 *
 * @template-covariant T = mixed
 */
interface Thenable
{
    /**
     * @param (Closure(T): mixed)|null $onFulfilled
     * @param (Closure(\Throwable): mixed)|null $onRejected
     * @return Thenable<mixed>
     */
    public function then(?Closure $onFulfilled = null, ?Closure $onRejected = null): Thenable;

    /**
     * @param Closure(\Throwable): mixed $onRejected
     * @return Thenable<mixed>
     */
    public function catch(Closure $onRejected): Thenable;

    /**
     * @param Closure(): void $onSettled
     * @return Thenable<mixed>
     */
    public function finally(Closure $onSettled): Thenable;

    public function cancel(): void;

    public function state(): PromiseState;
}
