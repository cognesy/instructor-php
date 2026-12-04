<?php declare(strict_types=1);

namespace Cognesy\Auxiliary\Web\Scrapers;

use Cognesy\Auxiliary\Web\Contracts\CanGetUrlContent;
use Exception;
use LogicException;

final readonly class FallbackScraper implements CanGetUrlContent
{
    /** @var list<CanGetUrlContent> */
    private array $scrapers;

    public function __construct(CanGetUrlContent $primary, CanGetUrlContent ...$fallbacks) {
        $this->scrapers = [$primary, ...array_values($fallbacks)];
    }

    #[\Override]
    public function getContent(string $url, array $options = []): string {
        $lastFailure = null;
        foreach ($this->scrapers as $scraper) {
            try {
                $content = $scraper->getContent($url, $options);
            } catch (LogicException $failure) {
                throw $failure;
            } catch (Exception $failure) {
                $lastFailure = $failure;
                continue;
            }

            if (trim($content) !== '') {
                return $content;
            }
        }

        if ($lastFailure !== null) {
            throw $lastFailure;
        }
        return '';
    }
}
