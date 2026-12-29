<?php declare(strict_types=1);

use Cognesy\Auxiliary\Web\Config\ScraperConfig;
use Cognesy\Auxiliary\Web\Webpage;

it('opts in through Webpage config and scopes cached responses to the scraper', function () {
    $file = tempnam(sys_get_temp_dir(), 'cached-scraper-');
    assert($file !== false);
    try {
        file_put_contents($file, '<title>Original</title>');
        $config = ScraperConfig::fromArray(['cacheTtlSeconds' => 60]);
        $cached = Webpage::withScraper(config: $config);
        $uncached = Webpage::withScraper();
        $cached->get($file);
        $uncached->get($file);
        file_put_contents($file, '<title>Updated</title>');

        expect($cached->get($file)->title())->toBe('Original')
            ->and($uncached->get($file)->title())->toBe('Updated')
            ->and(Webpage::fromUrl($file, config: $config)->title())->toBe('Updated');
    } finally {
        unlink($file);
    }
});
