# Cooperative embedding retry delays

`EmbeddingsRuntime::withRetryDelay(CanDelayRetries)` returns a cloned runtime using
the supplied retry wait. `PendingEmbeddings` also accepts an optional trailing
`retryDelay` argument. Existing construction keeps the synchronous default.
This matches inference retry injection and introduces no Amp dependency.

A host adapter can use Amp delay and capture its cancellation token. Exceptions
from that wait propagate without another retry. The host owns cancellation wiring.
Retry policies and response memoization are unchanged. Tracked as `instructor-0q70`.
