# Cooperative HTTP retry backoff

`RetryMiddleware` accepts an optional `delay` callable receiving milliseconds.
Fiber hosts can supply a cooperative wait, for example a closure delegating to
`Amp\delay($milliseconds / 1000, cancellation: $token)`. The middleware does not
require Amp or Polyglot. Existing construction retains synchronous sleep.

Retry-After handling, retry limits, idempotency rules and streamed-request bypass
remain unchanged. Exceptions from the delay propagate to the caller without
another attempt, allowing a host's cancellation-aware wait to stop backoff.
The callback owns cancellation wiring; the middleware does not create a token.

Regression tests cover both retryable responses and exceptions, sibling progress,
and cancellation at the suspended wait. Tracked as `instructor-4mxj`.
