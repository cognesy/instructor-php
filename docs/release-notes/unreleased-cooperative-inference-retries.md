# Cooperative inference retry delays

`InferenceRuntime::withRetryDelay(CanDelayRetries)` returns a cloned runtime whose
inferences use the supplied delay implementation for retry backoff. This lets a
fiber host suspend its current task instead of blocking the worker. The existing
`CanDelayRetries` interface takes milliseconds; an Amp implementation can delegate
to `Amp\delay($milliseconds / 1000)`.

The default remains synchronous. Retry policies, attempt limits and zero-delay
behavior are unchanged. `PendingInference` accepts an optional trailing
`retryDelay` argument for direct construction. No Amp dependency is introduced.

This change covers inference retry backoff only. HTTP middleware and embedding
retry delays remain tracked as instructor-4mxj and instructor-0q70. Cancellation
of an in-progress delay depends on the supplied implementation; this change does
not add cancellation propagation to the delay contract.
