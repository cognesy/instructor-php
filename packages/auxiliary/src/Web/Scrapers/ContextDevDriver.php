<?php declare(strict_types=1);

namespace Cognesy\Auxiliary\Web\Scrapers;

use Cognesy\Auxiliary\Web\Contracts\CanGetUrlContent;
use Cognesy\Auxiliary\Web\Data\ScrapeUsage;
use Cognesy\Config\Env;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class ContextDevDriver implements CanGetUrlContent
{
    private const string DEFAULT_ENDPOINT = 'https://api.context.dev/v1/web/scrape';
    private const int API_DEADLINE_MS = 30_000;
    /** Outlasts the API deadline: scrapes that finish after the client gives up are still charged. */
    private const int CLIENT_TIMEOUT_SECONDS = 35;

    private string $baseUrl;
    private string $apiKey;
    private ClientInterface $client;

    public function __construct(
        string $baseUrl = '',
        string $apiKey = '',
        ?ClientInterface $client = null,
        private readonly ?ScrapeUsage $usage = null,
    ) {
        $this->baseUrl = $baseUrl ?: (Env::get('CONTEXT_DEV_BASE_URI', '') ?: self::DEFAULT_ENDPOINT);
        $this->apiKey = $apiKey ?: Env::get('CONTEXT_DEV_API_KEY', '');
        $this->client = $client ?? new Client();
    }

    #[\Override]
    public function getContent(string $url, array $options = []): string {
        if (trim($this->apiKey) === '') {
            throw new InvalidArgumentException('Context API key is required.');
        }
        $credits = null;
        try {
            $response = $this->client->request('POST', $this->baseUrl, [
                'headers' => ['Authorization' => 'Bearer ' . $this->apiKey, 'Accept' => 'application/json'],
                'json' => [
                    'url' => $url,
                    'formats' => ['html' => true],
                    'timeoutOpts' => ['milliseconds' => self::API_DEADLINE_MS],
                ],
                'timeout' => self::CLIENT_TIMEOUT_SECONDS,
                'allow_redirects' => false,
                'http_errors' => false,
            ]);
            if ($response->getStatusCode() !== 200) {
                throw new RuntimeException('Context scrape request failed.');
            }
            $json = json_decode($response->getBody()->getContents(), true, flags: JSON_THROW_ON_ERROR);
            $credits = $json['key_metadata']['credits_consumed'] ?? null;
            $html = $json['html'] ?? null;
            if (!is_array($html) || ($html['requested'] ?? false) !== true || ($html['success'] ?? false) !== true || !is_string($html['data'] ?? null)) {
                throw new RuntimeException('Context scrape request failed.');
            }
            return $html['data'];
        } catch (Throwable) {
            throw new RuntimeException('Context scrape request failed.');
        } finally {
            $this->usage?->recordAttempt('context', 'credits', $credits);
        }
    }
}
