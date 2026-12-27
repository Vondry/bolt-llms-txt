<?php

declare(strict_types=1);

namespace Tomvondracek\LlmsTxt\Controller;

use Bolt\Configuration\Config;
use Bolt\Extension\ExtensionController;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use Illuminate\Support\Collection;
use LogicException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBagInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Translation\LocaleSwitcher;
use Tomvondracek\LlmsTxt\Content\ScheduledChanges;
use Tomvondracek\LlmsTxt\LlmsTxtCache;
use Tomvondracek\LlmsTxt\LlmsTxtConfig;
use Tomvondracek\LlmsTxt\LlmsTxtConfigLoader;
use Tomvondracek\LlmsTxt\LlmsTxtResponse;
use Tomvondracek\LlmsTxt\SiteUrl;
use Twig\Environment;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;

/**
 * Serves /llms.txt (https://llmstxt.org), rendered from live CMS content by a
 * Twig template of the theme.
 *
 * The same controller can serve more files: a project route that points here can
 * set `template`, `locale` and `max_age` in its `defaults`, e.g. for /llms-full.txt.
 *
 * Every dependency is a service, so Bolt's generated config/services_bolt.yaml
 * (autowiring without the project's binds) registers the controller as it is.
 * Not in Bolt's frontend zone, so Bolt's widgets don't inject HTML into the text.
 */
final class LlmsTxtController extends ExtensionController
{
    public const ROUTE = 'llms_txt';

    /**
     * Generic template shipped with the extension, used while the theme has no
     * template of the default name.
     */
    public const SHIPPED_TEMPLATE = '@llms-txt/llms.txt.twig';

    /**
     * Request attribute that marks a request as served here, for
     * {@see \Tomvondracek\LlmsTxt\EventSubscriber\LlmsTxtResponseSubscriber}.
     */
    public const REQUEST_ATTRIBUTE = '_llms_txt';

    public function __construct(
        Config $config,
        private readonly Environment $twig,
        private readonly LlmsTxtConfigLoader $configLoader,
        private readonly LocaleSwitcher $localeSwitcher,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly ContainerBagInterface $parameters,
        private readonly SiteUrl $siteUrl,
        private readonly ClockInterface $clock,
        private readonly LlmsTxtCache $cache,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
        private readonly LoggerInterface $logger,
        private readonly ScheduledChanges $scheduledChanges,
    ) {
        parent::__construct($config);
    }

    #[Route('/llms.txt', name: self::ROUTE, methods: [Request::METHOD_GET, Request::METHOD_HEAD])]
    public function __invoke(Request $request): Response
    {
        $routeParams = $request->attributes->get('_route_params');
        $config = $this->configLoader->load()
            ->withRouteDefaults(is_array($routeParams) ? $routeParams : []);

        if (! $config->enabled) {
            throw $this->createNotFoundException('llms.txt is disabled.');
        }

        $this->denyDuringMaintenance();
        $request->attributes->set(self::REQUEST_ATTRIBUTE, true);

        $locale = $this->locale($config);

        // Set the locale here rather than with a `_locale` route default: Bolt's
        // LocaleSubscriber stores a routed `_locale` in the session, and the
        // response would no longer be cacheable. Records pick up the request locale
        // when they are loaded, which has not happened yet at this point.
        $request->setLocale($locale);

        // "Today" in the site's timezone (config/bolt/config.yaml), not PHP's default.
        $now = $this->clock->now()
            ->setTimezone($this->timezone());

        $templates = $this->templates($config);
        $context = [
            'today' => $now->format('Y-m-d'),
            'now' => $now,
            ...$this->withoutStoredLinks(fn (): array => [
                'baseUrl' => $this->siteUrl->homepage() ?? $request->getSchemeAndHttpHost() . $request->getBasePath(),
                'homepageUrl' => $this->siteUrl->homepageIn($locale),
            ]),
            'locale' => $locale,
            'defaultLocale' => $this->parameters->get('locale'),
        ];

        // The translator (`__()`, `|trans`) and the Intl filters follow the
        // request's original locale; switch them for the rendering only.
        $render = fn (): array => [
            'body' => $this->localeSwitcher->runWithLocale(
                $locale,
                fn (): string => $this->withoutStoredLinks(fn (): string => $this->renderTemplate($templates, $context))
            ),
            'until' => $this->validUntil($now, $config->maxAge),
        ];

        // Templates must not depend on who is viewing; should one do so anyway, a
        // logged-in user's copy must not end up in a shared cache.
        $shared = $this->tokenStorage->getToken()?->getUser() === null;

        // Logged-in users (editors checking their changes) and debug mode (template
        // changes) always get a fresh rendering.
        $isCached = $shared && $this->parameters->get('kernel.debug') !== true;

        $copy = $isCached && $config->maxAge > 0
            ? $this->cache->get(
                [$templates, $locale, $this->place($request, $config->maxAge)],
                $now->getTimestamp(),
                $render,
                // All that the links depend on. The router writes the base URL into them, which has
                // the front controller when it is in the path.
                $context['baseUrl'] . ' ' . $request->getSchemeAndHttpHost() . $request->getBaseUrl(),
            )
            : $render();

        // What is left of the copy: a proxy must not add its whole `max_age` to the copy's age.
        return LlmsTxtResponse::create($copy['body'], max(0, $copy['until'] - $now->getTimestamp()), $request, $shared);
    }

    /**
     * Until when a file that is rendered now is right: for `max_age`, but not past midnight, because
     * `today` can be in the text, nor past the next publication that is scheduled in Bolt.
     *
     * The day is not part of the cache key: the copy of the next day takes the place of the old one
     * instead of adding a file.
     */
    private function validUntil(DateTimeImmutable $now, int $maxAge): int
    {
        if ($maxAge === 0) {
            return $now->getTimestamp();
        }

        return min(
            $now->getTimestamp() + $maxAge,
            $now->modify('tomorrow')
                ->getTimestamp(),
            $this->scheduledChanges->next($now) ?? PHP_INT_MAX,
        );
    }

    /**
     * Bolt's MaintenanceModeSubscriber answers for the controllers in its frontend
     * zone only. This file would tell what is on a closed site.
     */
    private function denyDuringMaintenance(): void
    {
        // Any value that is not empty, as in MaintenanceModeSubscriber.
        $isInMaintenance = (bool) $this->boltConfig->get('general/maintenance_mode');
        if ($isInMaintenance && ! $this->authorizationChecker->isGranted('maintenance-mode')) {
            throw new HttpException(Response::HTTP_SERVICE_UNAVAILABLE, 'Service Unavailable (Maintenance Mode)');
        }
    }

    /**
     * Where the copy for the address of this request is stored. Anyone can send a made-up host or port,
     * or spell the path to the front controller in another way, and each would leave another file
     * behind. The address can't be left out instead: a template may print it. So the canonical address
     * has a place that no other one gets, and all others share a few.
     */
    private function place(Request $request, int $ttl): string
    {
        $origin = $request->getSchemeAndHttpHost();
        $canonical = $this->boltConfig->get('general/canonical');
        $hasCanonical = is_string($canonical) && $canonical !== '';
        if ($hasCanonical && SiteUrl::isCanonical($canonical, $request)) {
            return $origin;
        }

        $address = $origin . $request->getBaseUrl();
        $number = array_search($address, $this->cache->origins(), true);
        if ($number === false) {
            $number = $this->cache->addOrigin($address, $ttl);

            // Not for every made-up host.
            if (! $hasCanonical && $number < LlmsTxtCache::MAX_ORIGINS) {
                $this->logger->warning('llms.txt: the links start with {origin}, the host of the request, because `general/canonical` in config/bolt/config.yaml is not set. Set it with its scheme, like `https://example.com`.', [
                    'origin' => $origin,
                ]);
            }
        }

        return (string) ($number % LlmsTxtCache::MAX_ORIGINS);
    }

    /**
     * The configured locale, or the site's default one; one of the site's locales.
     */
    private function locale(LlmsTxtConfig $config): string
    {
        $default = $this->parameters->get('locale');
        // Kernel::setBoltParameters() splits `app_locales` on `|` without trimming.
        $locales = [];
        foreach ((array) $this->parameters->get('locales_array') as $siteLocale) {
            if (is_string($siteLocale)) {
                $locales[] = mb_trim($siteLocale);
            }
        }
        $locale = $config->locale ?? (is_string($default) ? $default : '');

        if (! in_array($locale, $locales, true)) {
            throw new LogicException(sprintf(
                'The llms.txt locale "%s" is not one of the site\'s locales (%s). Check `locale` in config/extensions/%s.yaml and in the route defaults.',
                $locale,
                implode(', ', $locales),
                LlmsTxtConfigLoader::CONFIG_BASENAME
            ));
        }

        return $locale;
    }

    private function timezone(): DateTimeZone
    {
        $timezone = $this->boltConfig->get('general/timezone');
        if (! is_string($timezone) || $timezone === '') {
            return new DateTimeZone('UTC');
        }

        try {
            return new DateTimeZone($timezone);
        } catch (Exception $exception) {
            throw new LogicException(sprintf('The timezone "%s" (`general/timezone` in config/bolt/config.yaml) is not valid.', $timezone), 0, $exception);
        }
    }

    /**
     * Runs `$callback` while Bolt makes every link anew. It can store links for a minute
     * (`caching/canonical` in config/bolt/config.yaml), but whether the front controller was in the path
     * is not in its keys: a visit to `/index.php/page/about` would decide which links are in this file,
     * and the file is kept for much longer.
     *
     * The setting is changed in the memory of this process only, and is back before anything else runs.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    private function withoutStoredLinks(callable $callback): mixed
    {
        $caching = $this->boltConfig->get('general/caching');
        $seconds = $caching instanceof Collection ? $caching->get('canonical') : null;
        if (! $caching instanceof Collection || $seconds === null) {
            return $callback();
        }

        $caching->put('canonical', null);
        try {
            return $callback();
        } finally {
            $caching->put('canonical', $seconds);
        }
    }

    /**
     * Renders the first template that exists, looked up in the theme first, the
     * way Bolt's TwigAwareController::renderTemplate() does.
     *
     * @param list<string> $templates
     * @param array<string, mixed> $context
     */
    private function renderTemplate(array $templates, array $context): string
    {
        $themePath = $this->boltConfig->getPath('theme');
        $templateDirectory = $this->boltConfig->get('theme/template_directory');
        if (is_string($templateDirectory) && $templateDirectory !== '') {
            $themePath .= DIRECTORY_SEPARATOR . $templateDirectory;
        }

        $loader = $this->twig->getLoader();
        foreach ($loader instanceof ChainLoader ? $loader->getLoaders() : [$loader] as $filesystemLoader) {
            // Once per process: long-running runtimes keep the loader between requests.
            if ($filesystemLoader instanceof FilesystemLoader && ! in_array($themePath, $filesystemLoader->getPaths(), true)) {
                $filesystemLoader->prependPath($themePath);
            }
        }

        return $this->twig->resolveTemplate($templates)
            ->render($context);
    }

    /**
     * The configured template; for the default name, falling back to the shipped
     * one. A template the project names explicitly must exist.
     *
     * @return list<string>
     */
    private function templates(LlmsTxtConfig $config): array
    {
        return $config->template === LlmsTxtConfig::DEFAULT_TEMPLATE
            ? [$config->template, self::SHIPPED_TEMPLATE]
            : [$config->template];
    }
}
