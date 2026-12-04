# Overview

This project contains integrations with additional tools used by Instructor examples or experimental components.

Examples:
 - web scraping via a number of web scraping drivers,
 - dev-friendly operations on a PHP codebase,
 - Git access API,
 - etc.

## Web scraping

Set `fallbackScrapers` on `ScraperConfig` to try additional providers in order.
Set `cacheTtlSeconds` to a positive number to cache nonblank responses in memory
for one scraper instance. Reuse that scraper or `Webpage` instance for cache hits.
Entries are scoped by URL and scalar options. Requests with complex options
go directly to the providers.

Pass a caller-owned `ScrapeUsage` to `ScraperConfig` to collect provider attempts,
reported credits or tokens, and local cache hits. Read the totals with
`providers()` and `cacheHits()`. Each provider reports its own units.
`unknownCostAttempts` counts attempts that had no usable billing measurement.
