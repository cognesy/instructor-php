<?php declare(strict_types=1);

namespace Cognesy\Auxiliary\Web\Scrapers;

use Cognesy\Auxiliary\Web\Contracts\CanGetUrlContent;
use Cognesy\Auxiliary\Web\Data\ScrapeUsage;
use Cognesy\Config\Env;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;

class JinaReaderDriver implements CanGetUrlContent {
    private string $baseUrl;
    private string $apiKey;
    private ClientInterface $client;

    public function __construct(
        string $baseUrl = '',
        string $apiKey = '',
        ?ClientInterface $client = null,
        private readonly ?ScrapeUsage $usage = null,
    ) {
        $this->baseUrl = $baseUrl ?: (Env::get('JINA_READER_BASE_URI', '') ?: 'https://r.jina.ai/');
        $this->apiKey = $apiKey ?: (Env::get('JINAREADER_API_KEY', '') ?: Env::get('JINA_READER_API_KEY', ''));
        $this->client = $client ?? new Client();
    }

    #[\Override]
    public function getContent(string $url, array $options = []) : string {
        $headers = ['Accept' => 'text/plain', 'X-Respond-With' => 'html'];
        if ($this->apiKey !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->apiKey;
        }

        $response = null;
        try {
            $response = $this->client->request('POST', $this->baseUrl, [
                'headers' => $headers,
                'json' => ['url' => $url],
            ]);
        } catch (GuzzleException $failure) {
            if ($failure instanceof RequestException) {
                $response = $failure->getResponse();
            }
            return '';
        } finally {
            $this->usage?->recordAttempt('jinareader', 'tokens', $response?->getHeaderLine('X-Usage-Tokens'));
        }

        return (string) $response->getBody();
    }
}
