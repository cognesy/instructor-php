---
title: SubQ Decisions Backend
description: Answer typed System One questions with SubQ Snap decision models.
---

<!-- markdownlint-disable MD013 -->

The `subq` driver connects Polyglot Decision to SubQ's hosted
[Decisions API](https://docs.subq.ai/markdown/endpoints/decisions-api.md)
(`POST https://api.subq.ai/v1/systemone`). It speaks the System One protocol: a
state plus a map of typed `noul`, `choice`, and `score` questions in, one
probability distribution per question out.

| Model | Request limit | Notes |
| --- | --- | --- |
| `subq-snap-1.3` | 393,216 tokens | Pinned version; the preset default |
| `subq-snap-latest` | 393,216 tokens | Alias that SubQ can move to a newer version |

Pin `subq-snap-1.3` when stable answers and limits matter. The
[model catalog](../internals/model-catalog) records the reviewed limits and prices.

## Configure the driver

Set a SubQ API key:

```dotenv
SUBQ_API_KEY=your-key
```

Then select the bundled preset:

```php
use Cognesy\Polyglot\Decision\Decision;

$decision = Decision::using('subq');
```

The `subq` name is also an inference preset for SubQ's Savant chat models. The
two are separate: `Decision::using('subq')` reads `config/sdm`, and
`Inference::using('subq')` reads `config/llm`.

## Protocol notes

- All three primitives are native. Score questions accept up to 10 levels.
- The adapter checks probability sums and probability-weighted scores with a
  0.001 tolerance and rejects a response that fails the check.

HTTP 401 maps to an authentication error, 402 and 403 to access errors, 429 to
rate limits (with `Retry-After`), 408 and 5xx to retriable transient errors, and
other 4xx responses to invalid requests.
