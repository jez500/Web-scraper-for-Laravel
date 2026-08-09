<?php

namespace Jez500\WebScraperForLaravel;

use Closure;
use Exception;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Jez500\WebScraperForLaravel\Drivers\WebScraperDriverInterface;
use Jez500\WebScraperForLaravel\Dto\FieldExtractionDto;
use Jez500\WebScraperForLaravel\Dto\ScrapeSchemaDto;
use Jez500\WebScraperForLaravel\Exceptions\DomSelectorException;
use Jez500\WebScraperForLaravel\Schema\SchemaCompiler;
use Symfony\Component\DomCrawler\Crawler;
use ValueError;

abstract class AbstractWebScraper implements WebScraperInterface
{
    /**
     * Assumed charset for undeclared legacy bodies. Windows-1252 is a superset
     * of Latin-1 and maps every byte, so conversion can never fail or lose the
     * body.
     */
    protected const FALLBACK_CHARSET = 'Windows-1252';

    protected WebScraperDriverInterface $driver;

    protected UserAgentGenerator $userAgentGenerator;

    protected bool $useCache = true;

    protected int $cacheMinsTtl = 720;

    protected int $scraperRequestTimeout = 30;

    protected int $scraperConnectTimeout = 30;

    protected string $cacheKey = 'web_scraper:';

    protected string $body = '';

    protected ?string $url = null;

    protected array $options = [];

    protected string $cookies = '';

    protected ?string $responseContentType = null;

    protected array $errors = [];

    public function __construct()
    {
        $this->userAgentGenerator = new UserAgentGenerator;
    }

    public function setDriver(WebScraperDriverInterface $driver): self
    {
        $this->driver = $driver;

        return $this;
    }

    public function from(string $url): self
    {
        $self = clone $this;
        $self->setUrl($url);
        $self->body = '';
        $self->errors = [];
        $self->responseContentType = null;

        return $self;
    }

    /**
     * Record the response Content-Type so the declared charset can be honoured
     * when the body turns out not to be valid UTF-8.
     */
    public function setResponseContentType(?string $contentType): self
    {
        $this->responseContentType = $contentType;

        return $this;
    }

    public function buildHeaders(): array
    {
        $headers = [
            'User-Agent' => $this->userAgentGenerator->generate(),
            'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.7',
            'Accept-Language' => 'en-US,en;q=0.9',
            'Accept-Encoding' => 'gzip, deflate, br',
        ];

        if ($this->cookies) {
            $headers['Cookie'] = $this->cookies;
        }

        return $headers;
    }

    public function setOptions(array $options): self
    {
        $this->options = $options;

        return $this;
    }

    public function getOptions(): array
    {
        return $this->options;
    }

    public function setUrl(string $url): self
    {
        $this->url = $url;

        return $this;
    }

    public function getUrl(): string
    {
        return $this->url;
    }

    public function setCookies(string $cookies): self
    {
        $this->cookies = $cookies;

        return $this;
    }

    public function setUseCache(bool $useCache): self
    {
        $this->useCache = $useCache;

        return $this;
    }

    public function getUseCache(): bool
    {
        return $this->useCache;
    }

    public function setCacheMinsTtl(int $cacheMinsTtl): self
    {
        $this->cacheMinsTtl = $cacheMinsTtl;

        return $this;
    }

    public function getCacheMinsTtl(): int
    {
        return $this->cacheMinsTtl;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function setBody(string $body): self
    {
        $this->body = $body;

        return $this;
    }

    public function getRequestTimeout(): int
    {
        return $this->scraperRequestTimeout;
    }

    public function setRequestTimeout(int $scraperRequestTimeout): self
    {
        $this->scraperRequestTimeout = $scraperRequestTimeout;

        return $this;
    }

    public function getConnectTimeout(): int
    {
        return $this->scraperConnectTimeout;
    }

    public function setConnectTimeout(int $scraperConnectTimeout): self
    {
        $this->scraperConnectTimeout = $scraperConnectTimeout;

        return $this;
    }

    public function getRequest(): PendingRequest
    {
        return Http::connectTimeout($this->getConnectTimeout())
            ->timeout($this->getRequestTimeout());
    }

    public function get(): self
    {
        if (! isset($this->driver)) {
            throw new Exception('No WebScraper driver has been configured.');
        }

        $this->responseContentType = null;

        $request = fn () => $this->sanitizeUtf8Body($this->driver->fetch($this));

        $body = $this->useCache === true
            ? Cache::remember(
                $this->getCacheKey($this->url),
                now()->addMinutes($this->cacheMinsTtl),
                $request
            )
            : $request();

        // Sanitize again for cache hits written before this fix. Bodies that are
        // already valid UTF-8 short-circuit, so this costs one encoding check.
        $this->body = $this->sanitizeUtf8Body((string) $body);

        return $this;
    }

    /**
     * Ensure response bodies are valid UTF-8 before caching or DOM parsing.
     *
     * The declared charset wins: the response Content-Type first, then the
     * markup's own meta declaration. Guessing only happens when nothing is
     * declared, and never discards the body.
     */
    protected function sanitizeUtf8Body(string $body): string
    {
        if ($body === '' || mb_check_encoding($body, 'UTF-8')) {
            return $body;
        }

        foreach ([$this->responseContentType, $body] as $source) {
            $charset = $this->parseDeclaredCharset((string) $source);

            if ($charset !== null) {
                return $this->convertFromCharset($body, $charset);
            }
        }

        // Nothing declared. A body that is predominantly well-formed UTF-8 has
        // picked up stray legacy bytes; anything else reads as single-byte.
        return $this->looksLikeUtf8($body)
            ? $this->repairStrayLegacyBytes($body)
            : $this->convertFromCharset($body, self::FALLBACK_CHARSET);
    }

    /**
     * Extract a usable charset from a Content-Type header or a meta declaration.
     *
     * A UTF-8 declaration is ignored: the body has already failed UTF-8
     * validation, so the declaration is known to be wrong.
     */
    protected function parseDeclaredCharset(string $source): ?string
    {
        if (! preg_match('/charset\s*=\s*["\']?\s*([a-zA-Z0-9_:.\-]+)/i', $source, $matches)) {
            return null;
        }

        $charset = $matches[1];

        if (preg_match('/^utf-?8$/i', $charset) || ! $this->isSupportedCharset($charset)) {
            return null;
        }

        return $charset;
    }

    protected function isSupportedCharset(string $charset): bool
    {
        try {
            return mb_convert_encoding('', 'UTF-8', $charset) !== false;
        } catch (ValueError) {
            return false;
        }
    }

    /**
     * Decode the whole body from a single-byte charset and correct the now-stale
     * charset declaration, which Symfony's Crawler would otherwise decode with.
     */
    protected function convertFromCharset(string $body, string $charset): string
    {
        $converted = mb_convert_encoding($body, 'UTF-8', $charset);

        if (! is_string($converted) || ! mb_check_encoding($converted, 'UTF-8')) {
            return $this->repairStrayLegacyBytes($body);
        }

        return preg_replace(
            '/(<meta[^>]*?charset\s*=\s*["\']?\s*)[a-zA-Z0-9_:.\-]+/i',
            '${1}utf-8',
            $converted
        ) ?? $converted;
    }

    /**
     * True when well-formed multi-byte sequences outnumber the broken bytes.
     */
    protected function looksLikeUtf8(string $body): bool
    {
        $valid = 0;
        $invalid = 0;

        for ($i = 0, $length = strlen($body); $i < $length; $i++) {
            $width = $this->utf8SequenceWidth(ord($body[$i]));

            if ($width === 1) {
                continue;
            }

            if ($width > 1 && mb_check_encoding(substr($body, $i, $width), 'UTF-8')) {
                $valid++;
                $i += $width - 1;

                continue;
            }

            $invalid++;
        }

        return $valid > 0 && $invalid <= $valid;
    }

    /**
     * Re-encode only the bytes that break UTF-8, leaving valid sequences alone.
     * Stray bytes are mapped through Windows-1252 rather than dropped.
     */
    protected function repairStrayLegacyBytes(string $body): string
    {
        $repaired = '';

        for ($i = 0, $length = strlen($body); $i < $length; $i++) {
            $width = $this->utf8SequenceWidth(ord($body[$i]));

            if ($width > 1 && mb_check_encoding($sequence = substr($body, $i, $width), 'UTF-8')) {
                $repaired .= $sequence;
                $i += $width - 1;

                continue;
            }

            $repaired .= $width === 1
                ? $body[$i]
                : mb_convert_encoding($body[$i], 'UTF-8', self::FALLBACK_CHARSET);
        }

        return $repaired;
    }

    /**
     * Byte length of the UTF-8 sequence this lead byte starts, 1 for ASCII and
     * 0 for a byte that cannot begin one.
     */
    protected function utf8SequenceWidth(int $byte): int
    {
        return match (true) {
            $byte < 0x80 => 1,
            $byte >= 0xC2 && $byte <= 0xDF => 2,
            $byte >= 0xE0 && $byte <= 0xEF => 3,
            $byte >= 0xF0 && $byte <= 0xF4 => 4,
            default => 0,
        };
    }

    public function getDom(): Crawler
    {
        return new Crawler($this->body);
    }

    public function getSelector(string $selector, string|Closure $nodeContent = 'text', array $nodeContentArgs = []): Collection
    {
        if (! $nodeContent instanceof Closure && ! in_array($nodeContent, ['text', 'html', 'attr'])) {
            throw new Exception('Invalid node content type');
        }

        try {
            $items = $this->getDom()
                ->filter($this->escapeSelector($selector))
                ->each(function (Crawler $node) use ($nodeContent, $nodeContentArgs) {
                    return $nodeContent instanceof Closure
                        ? $nodeContent($node)
                        : call_user_func_array([$node, $nodeContent], $nodeContentArgs);
                });
        } catch (Exception $e) {
            throw new DomSelectorException($e->getMessage());
        }

        return collect($items);
    }

    public function getXpath(string $xpath, string|Closure $nodeContent = 'text', array $nodeContentArgs = []): Collection
    {
        if (! $nodeContent instanceof Closure && ! in_array($nodeContent, ['text', 'html', 'attr'])) {
            throw new Exception('Invalid node content type');
        }

        try {
            $items = $this->getDom()
                ->filterXPath($xpath)
                ->each(function (Crawler $node) use ($nodeContent, $nodeContentArgs) {
                    return $nodeContent instanceof Closure
                        ? $nodeContent($node)
                        : call_user_func_array([$node, $nodeContent], $nodeContentArgs);
                });
        } catch (\InvalidArgumentException $e) {
            throw new DomSelectorException('Invalid XPath expression: '.$e->getMessage());
        } catch (Exception $e) {
            throw new DomSelectorException('Error processing XPath result: '.$e->getMessage());
        }

        return collect($items);
    }

    public function getJson(string $path): Collection
    {
        $json = json_decode($this->body, true);

        if (is_null($json)) {
            return collect();
        }

        $value = data_get($json, $path, []);

        return collect(Arr::wrap($value));
    }

    public function getRegex(string $regex): Collection
    {
        preg_match_all($regex, $this->body, $matches);

        return collect($matches[1] ?? []);
    }

    public function getSchemaOrg(): Collection
    {
        return $this->getSelector('script[type="application/ld+json"]')
            ->map(fn ($json) => json_decode($json, true))
            ->filter()
            ->values();
    }

    public function fromDto(FieldExtractionDto|ScrapeSchemaDto|array|string $schema): Collection
    {
        return (new SchemaCompiler($this))->compile($schema);
    }

    /**
     * Escape selector for Crawler, this will probably need more refinement
     * over time.
     */
    protected function escapeSelector(string $selector): string
    {
        $selector = str_replace(':', '\:', $selector);

        return $selector;
    }

    protected function getCacheKey(string $url): string
    {
        $driverKey = isset($this->driver)
            ? class_basename($this->driver)
            : class_basename($this);

        return $this->cacheKey.$driverKey.':'.md5($url);
    }

    public function getErrors(): array
    {
        return $this->errors;
    }

    public function addError(array $error): self
    {
        $this->errors[] = $error;

        return $this;
    }
}
