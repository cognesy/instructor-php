---
title: Basal Backend
description: Connect Decision to a self-hosted Basal server for typed decisions in Polish and English.
---

<!-- markdownlint-disable MD013 -->

The `basal` driver connects Polyglot Decision to a self-hosted
[Basal](https://github.com/rkinas/basal) server. Basal is an open-source engine
and a family of open models (Apache-2.0) for typed decisions in Polish and
English. It speaks the System One protocol and answers `noul`, `choice`, and
`score` questions natively.

The driver was added after Polyglot 2.15.0, so it needs a later version. PHP does
not start Basal, download model weights, or choose a device.

## Run the server

Install `basal-engine` in its own Python environment and start a model. The
package named `basal` on PyPI is an unrelated project. On an Apple Silicon Mac:

```bash
pip install "basal-engine[mlx]"
basal-serve --model Remek/basal-3.0-mini-MLX-8bit --mode mlx --mlx-forward metal --name basal-3.0-mini
```

See the [Basal quick start](https://github.com/rkinas/basal#quick-start) for
NVIDIA GPUs, Docker, and CPU servers.

## Configure the driver

Set the server address and, if the server runs with `--api-keys`, a key:

```dotenv
BASAL_API_URL=http://127.0.0.1:8000
BASAL_API_KEY=
```

Then select the bundled preset:

```php
use Cognesy\Polyglot\Decision\Decision;

$decision = Decision::using('basal');
```

The preset posts to `/v1/systemone` and requests `basal-3.0-mini`.

## Models

A Basal server answers with the one model it was started with and ignores the
requested model name. Read `DecisionResponse::model()` to see which model
answered. The bundled catalog has a record for each of these models:

| Family | Models |
| --- | --- |
| basal-3.0 | `basal-3.0-mini`, `basal-3.0-max` |
| basal-omni-2.0 | `basal-omni-2.0-nano`, `basal-omni-2.0-mini`, `basal-omni-2.0-max` |
| basal-cortex-1.0, 12B | `basal-cortex-1.0-max`, `basal-cortex-1.0-max-compact`, `basal-cortex-1.0-edge` |
| basal-cortex-1.0, 26B | `basal-cortex-1.0-expert`, `basal-cortex-1.0-expert-compact`, `basal-cortex-1.0-expert-edge` |
| basal-cortex-1.0, 31B | `basal-cortex-1.0-ultra`, `basal-cortex-1.0-ultra-compact`, `basal-cortex-1.0-ultra-edge` |

Other Basal models work without a record.

## Long input is shortened by default

When a prompt is longer than the server's context, Basal removes the middle of
the state and still answers. Start the server with `--context-overflow refuse`
to get an invalid-request error instead. `GET /v1/capabilities` reports the
context length in `limits.context_tokens`.

## Protocol notes

- Choice questions accept 2 to 255 options, and Score questions 2 to 255 levels.
- Score levels must be text. Basal returns every level description as text, so
  the driver rejects structured levels before sending.
- `Authorization` is omitted when `BASAL_API_KEY` is empty.
- The `x-request-id` response header becomes the provider request ID.
- Basal adds fields that System One does not define, such as `probabilities` on
  a Noul answer. They remain available on `DecisionResponse::responseData()`.
- Basal's own question types (`multi`, `act`, `tool`, `rank`) and its image and
  audio input are not exposed by the Decision API.

HTTP 401 and 403 map to authentication errors, 429 to rate limits, 408 and 5xx
(including the 503 sent by an overloaded server) to retriable transient errors,
and other 4xx responses to invalid requests.

## Live smoke

```bash
POLYGLOT_BASAL_LIVE=1 vendor/bin/pest packages/polyglot/tests/Integration/BasalLiveTest.php
```

The test runs one mixed Noul, Choice, and Score decision and needs a running
server at `BASAL_API_URL`.
