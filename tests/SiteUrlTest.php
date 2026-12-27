<?php

declare(strict_types=1);

namespace Tomvondracek\LlmsTxt\Tests;

use Bolt\Canonical;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Tomvondracek\LlmsTxt\SiteUrl;
use Tomvondracek\LlmsTxt\Tests\Fixtures\Requests;

final class SiteUrlTest extends TestCase
{
    public function testCanonicalHomepage(): void
    {
        $siteUrl = $this->siteUrl(Request::create('https://www.example.com/llms.txt'), 'https://example.com:8443/');

        self::assertSame('https://example.com:8443', $siteUrl->homepage());
        self::assertSame('https://example.com:8443', $siteUrl->origin());
    }

    public function testRequestWhenThereIsNoCanonicalUrl(): void
    {
        $request = Request::create('http://example.com/site/llms.txt', 'GET', [], [], [], [
            'SCRIPT_FILENAME' => '/var/www/site/index.php',
            'SCRIPT_NAME' => '/site/index.php',
        ]);
        $siteUrl = $this->siteUrl($request, null);

        self::assertSame('http://example.com/site', $siteUrl->homepage(), 'with the base path');
        self::assertSame('http://example.com', $siteUrl->origin(), 'site-relative links contain the base path already');
    }

    public function testNothingOutsideARequest(): void
    {
        $siteUrl = $this->siteUrl(null, 'https://example.com/');

        self::assertNull($siteUrl->homepage());
        self::assertNull($siteUrl->origin());
    }

    #[TestWith(['https://example.com', 'https://example.com/llms.txt', true])]
    #[TestWith(['https://example.com', 'http://example.com/llms.txt', true], 'behind a proxy that talks HTTP')]
    #[TestWith(['example.com', 'https://EXAMPLE.com/llms.txt', true])]
    #[TestWith(['https://žlutý.example', 'https://xn--lut-noa55d.example/llms.txt', true])]
    #[TestWith(['https://example.com:8443', 'https://example.com:8443/llms.txt', true])]
    #[TestWith(['https://example.com', 'https://example.com:8443/llms.txt', false])]
    #[TestWith(['https://example.com', 'https://www.example.com/llms.txt', false])]
    #[TestWith(['https://example.com', 'https://example.com/index.php/llms.txt', false])]
    #[TestWith(['https://example.com', 'https://example.com/%69ndex.php/llms.txt', false])]
    #[TestWith(['https://example.com', 'https://example.com/site/llms.txt', true, '/site/index.php'])]
    #[TestWith(['https://example.com', 'https://example.com/s%69te/llms.txt', false, '/site/index.php'])]
    #[TestWith(['https://example.com', 'https://example.com/index.php/llms.txt', false, '/index.php/llms.txt'], 'nginx without fastcgi_split_path_info')]
    public function testCanonicalAddress(string $canonical, string $url, bool $expected, string $script = '/index.php'): void
    {
        self::assertSame($expected, SiteUrl::isCanonical($canonical, Request::create($url, server: [
            'SCRIPT_NAME' => $script,
            'SCRIPT_FILENAME' => '/var/www' . (str_starts_with($script, '/site') ? '/site' : '') . '/index.php',
            'PHP_SELF' => '/index.php',
        ])));
    }

    private function siteUrl(?Request $request, ?string $canonicalHomepage): SiteUrl
    {
        $requestStack = Requests::stack();
        if ($request instanceof Request) {
            $requestStack->push($request);
        }

        $canonical = self::createStub(Canonical::class);
        $canonical->method('get')
            ->willReturn($canonicalHomepage);

        return new SiteUrl($canonical, $requestStack);
    }
}
