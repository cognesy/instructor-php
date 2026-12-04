<?php declare(strict_types=1);

namespace Cognesy\Auxiliary\Web\Scrapers;

use Cognesy\Auxiliary\Web\Contracts\CanGetUrlContent;
use Cognesy\Auxiliary\Web\Data\ScrapeUsage;
use Cognesy\Config\Env;
use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;

class FirecrawlDriver implements CanGetUrlContent
{
    private const string DEFAULT_ENDPOINT = 'https://api.firecrawl.dev/v2/scrape';

    private string $baseUrl;
    private string $apiKey;
    private ClientInterface $client;

    public function __construct(
        string $baseUrl = '',
        string $apiKey = '',
        ?ClientInterface $client = null,
        private readonly ?ScrapeUsage $usage = null,
    ) {
        $this->baseUrl = $baseUrl ?: (Env::get('FIRECRAWL_BASE_URI', '') ?: self::DEFAULT_ENDPOINT);
        $this->apiKey = $apiKey ?: Env::get('FIRECRAWL_API_KEY', '');
        $this->client = $client ?? new Client();
    }

    #[\Override]
    public function getContent(string $url, array $options = []): string {
        $body = [
            'url' => $url,
            'formats' => ['html', 'markdown'],
            'onlyMainContent' => true,
            'timeout' => 30000,
        ];
        if (isset($options['render_js'])) {
            $body['waitFor'] = $options['render_js'] ? 1000 : 0;
        }
        $requestBody = [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->apiKey,
                'Content-Type' => 'application/json; charset=utf-8',
                'Accept' => 'application/json',
            ],
            'json' => $body,
        ];
        $credits = null;
        try {
            $response = $this->client->request('POST', $this->baseUrl, $requestBody);
            $content = $response->getBody()->getContents();
            $json = json_decode($content, true);
            $data = is_array($json) ? ($json['data'] ?? null) : null;
            $metadata = is_array($data) ? ($data['metadata'] ?? null) : null;
            if (is_array($metadata)) {
                $credits = $metadata['creditsUsed'] ?? null;
            }
            return $json['data']['html'];
        } catch (Exception $e) {
            throw new Exception('Error: ' . $e->getMessage());
        } finally {
            $this->usage?->recordAttempt('firecrawl', 'credits', $credits);
        }
    }
}
