- PHPStan: `Pam\Native\Async\Thenable` is generic (`@template-covariant T`,
  the fulfilled value's type), so a typed callback such as
  `$client->get('/me')->then(fn (Response $r) => ...)` no longer fails
  `argument.type` at level 5 and above. `PendingResponse` is a
  `Thenable<Response>`, `text()` a `Thenable<string>`, `json()` a
  `Thenable<mixed>`; `Promise` is `Promise<T>` with typed `resolved()`,
  `from()`, `all()` and `value()`. `then()`, `catch()` and `finally()` return
  `Thenable<mixed>`, and rejections stay `Throwable` (narrow with
  `instanceof`). PHPDoc only: no runtime change. `T` defaults to `mixed`, so
  code that names a bare `Thenable` or `Promise` gets no new
  `missingType.generics` report. Plugins can now declare
  `@return Thenable<string>` and similar on their APIs.
