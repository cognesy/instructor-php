<?php declare(strict_types=1);

namespace Cognesy\Auxiliary\Web\Scrapers;

use Cognesy\Auxiliary\Web\Contracts\CanGetUrlContent;
use Cognesy\Auxiliary\Web\Data\ScrapeUsage;
use Cognesy\Config\Env;
use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Request;
use Psr\Http\Client\ClientInterface;

class ScrapFlyDriver implements CanGetUrlContent {
    private string $baseUrl;
    private string $apiKey;
    private ClientInterface $client;

    public function __construct(
        string $baseUrl = '',
        string $apiKey = '',
        ?ClientInterface $client = null,
        private readonly ?ScrapeUsage $usage = null,
    ) {
        $this->baseUrl = $baseUrl ?: Env::get('SCRAPFLY_BASE_URI');
        $this->apiKey = $apiKey ?: Env::get('SCRAPFLY_API_KEY');
        $this->client = $client ?? new Client();
    }

    #[\Override]
    public function getContent(string $url, array $options = []): string {
        $apiUrl = $this->makeUrl($url);
        $request = new Request('GET', $apiUrl);

        $response = null;
        try {
            $response = $this->client->sendRequest($request);
            $content = $response->getBody()->getContents();
            $json = json_decode($content, true);
            return $json['result']['content'];
        } catch (Exception $e) {
            throw new Exception('Error: ' . $e->getMessage());
        } finally {
            $this->usage?->recordAttempt('scrapfly', 'credits', $response?->getHeaderLine('X-Scrapfly-Api-Cost'));
        }
    }

    // INTERNAL ///////////////////////////////////////////

    private function makeUrl(string $url) : string {
        $fields = [
            'key' => $this->apiKey,
            'url' => $url,
            'render_js' => 'false',
            'asp' => 'false',
            'format' => 'raw',
        ];
        return $this->baseUrl . '?' . http_build_query($fields);
    }
}
