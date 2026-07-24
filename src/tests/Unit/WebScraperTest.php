<?php

namespace Jez500\WebScraperForLaravel\tests\Unit;

use Illuminate\Foundation\Testing\WithFaker;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Jez500\WebScraperForLaravel\AbstractWebScraper;
use Jez500\WebScraperForLaravel\Drivers\WebScraperDriverInterface;
use Jez500\WebScraperForLaravel\Enums\ScraperServicesEnum;
use Jez500\WebScraperForLaravel\Exceptions\DomSelectorException;
use Jez500\WebScraperForLaravel\Facades\WebScraper;
use Jez500\WebScraperForLaravel\WebScraper as WebScraperCore;
use Jez500\WebScraperForLaravel\WebScraperHttp;
use Jez500\WebScraperForLaravel\WebScraperInterface;
use Jez500\WebScraperForLaravel\WebScraperServiceProvider;
use Orchestra\Testbench\TestCase;
use Symfony\Component\DomCrawler\Crawler;

class WebScraperTest extends TestCase
{
    use WithFaker;

    protected string $scraperName = ScraperServicesEnum::Http->value;

    protected string $expectedClass = WebScraperHttp::class;

    protected string $mockResponseFile = 'http-response.html';

    protected function getPackageProviders($app): array
    {
        return [
            WebScraperServiceProvider::class,
        ];
    }

    protected function getEnvironmentSetUp($app)
    {
        // perform environment setup
    }

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $this->setupMocks();
    }

    public function test_can_set_url()
    {
        $scraper = $this->getScraper();
        $scraper->setUrl('https://example.com');
        $this->assertEquals('https://example.com', $scraper->getUrl());
    }

    public function test_can_set_cookies()
    {
        $scraper = $this->getScraper();
        $cookies = 'cookie1=value1; cookie2=value2';
        $scraper->setCookies($cookies);
        $headers = $scraper->buildHeaders();
        $this->assertArrayHasKey('Cookie', $headers);
        $this->assertSame($cookies, $headers['Cookie']);
    }

    public function test_can_set_use_cache()
    {
        $scraper = $this->getScraper();
        $scraper->setUseCache(false);
        $this->assertFalse($scraper->getUseCache());
    }

    public function test_can_set_cache_ttl()
    {
        $scraper = $this->getScraper();
        $scraper->setCacheMinsTtl(60);
        $this->assertEquals(60, $scraper->getCacheMinsTtl());
    }

    public function test_can_build_headers()
    {
        $scraper = $this->getScraper();
        $headers = $scraper->buildHeaders();
        $this->assertArrayHasKey('User-Agent', $headers);
        $this->assertArrayHasKey('Accept', $headers);
        $this->assertArrayHasKey('Accept-Language', $headers);
        $this->assertArrayHasKey('Accept-Encoding', $headers);
    }

    public function test_can_get_body()
    {
        $body = $this->getScraper()->from('https://example.com/')->get()->getBody();
        $this->assertSame($this->getMockResponse(), $body);
    }

    public function test_sanitizes_windows_1252_body_to_utf8()
    {
        // 0x94 is a curly quote in Windows-1252 and invalid UTF-8.
        $legacy = "<html><head><title>Quote</title></head><body>smart\x94quote</body></html>";

        Http::fake([
            'legacy.example/*' => Http::response($legacy),
        ]);

        $body = WebScraper::driver('http')
            ->setUseCache(false)
            ->from('https://legacy.example/')
            ->get()
            ->getBody();

        $this->assertTrue(mb_check_encoding($body, 'UTF-8'));
        $this->assertStringNotContainsString("\x94", $body);
        $this->assertStringContainsString('smart', $body);
        $this->assertStringContainsString('quote', $body);
        $this->assertStringContainsString("\u{201D}", $body);
    }

    public function test_sanitizes_legacy_bodies_seeded_in_cache()
    {
        $legacy = "<html><body>smart\x94quote</body></html>";
        $url = 'https://legacy-cache.example/';

        $scraper = WebScraper::driver('http')->setUseCache(true)->from($url);

        $method = new \ReflectionMethod($scraper, 'getCacheKey');
        $method->setAccessible(true);
        Cache::put($method->invoke($scraper, $url), $legacy, now()->addMinutes(60));

        $body = $scraper->get()->getBody();

        $this->assertTrue(mb_check_encoding($body, 'UTF-8'));
        $this->assertStringContainsString("\u{201D}", $body);
        $this->assertStringNotContainsString("\x94", $body);
    }

    public function test_repairs_mixed_utf8_without_windows_1252_redecode()
    {
        // Valid UTF-8 euro sign + one invalid byte. Must not re-decode as 1252.
        $mixed = "Price €10\x94";

        Http::fake([
            'mixed.example/*' => Http::response($mixed),
        ]);

        $body = WebScraper::driver('http')
            ->setUseCache(false)
            ->from('https://mixed.example/')
            ->get()
            ->getBody();

        $this->assertTrue(mb_check_encoding($body, 'UTF-8'));
        $this->assertStringContainsString('€', $body);
        $this->assertStringContainsString('Price', $body);
        $this->assertStringNotContainsString("\x94", $body);
    }

    public function test_can_get_dom()
    {
        $crawler = $this->getScraper()->from('https://example.com/')->get()->getDom();
        $this->assertInstanceOf(Crawler::class, $crawler);
    }

    public function test_can_get_selector()
    {
        $result = $this->getScraper()->from('https://example.com/')->get()->getSelector('title');
        $this->assertInstanceOf(Collection::class, $result);
        $this->assertSame('Example Domain', $result->first());
    }

    public function test_can_get_selector_via_callback()
    {
        $result = $this->getScraper()->from('https://example.com/')
            ->get()
            ->getSelector('title', fn (Crawler $node) => $node->text());

        $this->assertInstanceOf(Collection::class, $result);
        $this->assertSame('Example Domain', $result->first());
    }

    public function test_can_get_regex()
    {
        $result = $this->getScraper()->from('https://example.com/')
            ->get()
            ->getRegex('~<title>(.*)</title>~');

        $this->assertInstanceOf(Collection::class, $result);
        $this->assertSame('Example Domain', $result->first());
    }

    public function test_can_get_xpath()
    {
        $scrape = $this->getScraper()->from('https://example.com/')->get();
        $result = $scrape->getXpath('//title');
        $this->assertInstanceOf(Collection::class, $result);
        $this->assertSame('Example Domain', $result->first());

        $resultH1 = $scrape->getXpath('//h1');
        $this->assertInstanceOf(Collection::class, $resultH1);
        $this->assertSame('Example Domain', $resultH1->first());
    }

    public function test_can_get_xpath_via_callback()
    {
        $result = $this->getScraper()->from('https://example.com/')
            ->get()
            ->getXpath('//title', fn (Crawler $node) => $node->text());

        $this->assertInstanceOf(Collection::class, $result);
        $this->assertSame('Example Domain', $result->first());
    }

    public function test_can_get_xpath_attribute()
    {
        $result = $this->getScraper()->from('https://example.com/')
            ->get()
            ->getXpath('//a', 'attr', ['href']); // Get href attribute

        $this->assertInstanceOf(Collection::class, $result);
        $this->assertSame('https://www.iana.org/domains/example', $result->first());
    }

    public function test_get_xpath_throws_exception_for_invalid_expression()
    {
        $this->expectException(DomSelectorException::class);
        // Adjust to expect the actual substring from the underlying DOMXPath error
        $this->expectExceptionMessageMatches('/Invalid expression/i');

        $this->getScraper()->from('https://example.com/')
            ->get()
            ->getXpath('//invalid['); // Malformed XPath
    }

    public function test_can_get_multiple_nodes_with_xpath()
    {
        // Correct XPath to select the existing paragraphs
        $result = $this->getScraper()->from('https://example.com/')
            ->get()
            ->getXpath('//p');

        $this->assertInstanceOf(Collection::class, $result);
        $this->assertCount(2, $result);
        // Assert against the actual content from http-response.html
        $this->assertStringContainsString('This domain is for use in illustrative examples', $result->get(0));
        $this->assertStringContainsString('More information...', $result->get(1));
    }

    public function test_can_get_and_set_timeouts()
    {
        $scraper = $this->getScraper();

        $scraper->setConnectTimeout(11);
        $scraper->setRequestTimeout(12);

        $this->assertSame(11, $scraper->getConnectTimeout());
        $this->assertSame(12, $scraper->getRequestTimeout());
    }

    public function test_can_resolve_http_via_driver()
    {
        $expectedBody = file_get_contents(__DIR__.'/../Mocks/http-response.html');

        Http::fake([
            'example.com/*' => Http::response($expectedBody),
        ]);

        $scraper = WebScraper::driver('http')
            ->setUseCache(false)
            ->from('https://example.com/')
            ->get();

        $this->assertInstanceOf(WebScraperHttp::class, $scraper);
        $this->assertSame($expectedBody, $scraper->getBody());
    }

    public function test_can_register_a_custom_driver()
    {
        WebScraper::extend('proxy-driver', function () {
            return new class implements WebScraperDriverInterface
            {
                public function fetch(AbstractWebScraper $scraper): string
                {
                    return '<html><head><title>Proxy Title</title></head><body>proxy</body></html>';
                }
            };
        });

        $scraper = WebScraper::driver('proxy-driver')
            ->from('https://example.com/')
            ->get();

        $this->assertInstanceOf(WebScraperCore::class, $scraper);
        $this->assertSame('Proxy Title', $scraper->getSelector('title')->first());
    }

    protected function getScraper(): WebScraperInterface
    {
        return WebScraper::make($this->scraperName)->setUseCache(false);
    }

    protected function getMockResponse(): string
    {
        return file_get_contents(__DIR__.'/../Mocks/'.$this->mockResponseFile);
    }

    protected function setupMocks(): void
    {
        Http::fake([
            'example.com/*' => Http::response($this->getMockResponse()),
        ]);
    }
}
