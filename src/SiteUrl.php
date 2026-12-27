<?php

declare(strict_types=1);

namespace Tomvondracek\LlmsTxt;

use Bolt\Canonical;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The site's address as `|link(true)` writes it: the host from `general/canonical`
 * when set, otherwise the request's. Shared by the controller (`baseUrl`) and the
 * Twig filters (site-relative links), so one file never mixes hosts.
 */
final readonly class SiteUrl
{
    public function __construct(
        private Canonical $canonical,
        private RequestStack $requestStack,
    ) {
    }

    /**
     * The homepage URL without a trailing slash, or null outside a request.
     */
    public function homepage(): ?string
    {
        $request = $this->requestStack->getCurrentRequest();
        if ($request === null) {
            return null;
        }

        $homepage = $this->canonical->get('homepage') ?? $request->getSchemeAndHttpHost() . $request->getBasePath();

        return mb_rtrim($homepage, '/');
    }

    /**
     * The homepage in one of the site's languages: `https://example.com/`, or
     * `https://example.com/en/`.
     */
    public function homepageIn(string $locale): ?string
    {
        return $this->canonical->get('homepage_locale', [
            '_locale' => $locale,
        ]);
    }

    /**
     * `scheme://host[:port]` of the homepage, which site-relative links (`/about`)
     * are resolved against; they already contain the base path.
     */
    public function origin(): ?string
    {
        $parts = parse_url($this->homepage() ?? '');
        if (! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /**
     * Whether a request is for the address in `general/canonical`: its host, on a port that is the
     * default or in the setting, without a front controller in the path. The scheme can be another
     * one, because a proxy may talk plain HTTP to the site.
     */
    public static function isCanonical(string $canonical, Request $request): bool
    {
        // Bolt takes a host without a scheme too.
        $url = str_starts_with($canonical, 'http') ? $canonical : 'http://' . $canonical;
        $baseUrl = $request->getBaseUrl();

        return self::isSameHost($url, $request->getHost())
            && in_array((int) $request->getPort(), [80, 443, parse_url($url, PHP_URL_PORT)], true)
            // The base path is the base URL without the front controller. Symfony gives both as the
            // client has spelled them, so `/s%69te` could be any of many names for `/site`.
            && $baseUrl === $request->getBasePath()
            && ! str_contains($baseUrl, '%');
    }

    /**
     * Whether a URL is on this host. `general/canonical` can have a host with accents,
     * a request has it in Punycode.
     */
    public static function isSameHost(?string $url, string $host): bool
    {
        $urlHost = parse_url($url ?? '', PHP_URL_HOST);
        if (! is_string($urlHost)) {
            return false;
        }

        $ascii = function_exists('idn_to_ascii') ? idn_to_ascii($urlHost) : false;

        return strcasecmp($ascii === false ? $urlHost : $ascii, $host) === 0;
    }
}
