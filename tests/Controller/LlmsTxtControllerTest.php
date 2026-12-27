<?php

declare(strict_types=1);

namespace Tomvondracek\LlmsTxt\Tests\Controller;

use Bolt\Canonical;
use Bolt\Configuration\Config;
use Closure;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBag;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Translation\Loader\ArrayLoader as TranslationArrayLoader;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Component\Translation\Translator;
use Tomvondracek\LlmsTxt\Content\ScheduledChanges;
use Tomvondracek\LlmsTxt\Controller\LlmsTxtController;
use Tomvondracek\LlmsTxt\LlmsTxtCache;
use Tomvondracek\LlmsTxt\LlmsTxtConfigLoader;
use Tomvondracek\LlmsTxt\SiteUrl;
use Tomvondracek\LlmsTxt\Tests\Fixtures\MemoryLogger;
use Tomvondracek\LlmsTxt\Tests\Fixtures\Requests;
use Twig\Environment;
use Twig\Error\LoaderError;
use Twig\Error\RuntimeError;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\Loader\LoaderInterface;
use Twig\TwigFunction;

final class LlmsTxtControllerTest extends TestCase
{
    private string $dir;
    private Translator $translator;

    /** @var array<string, mixed> what Bolt's Config::get() returns */
    private array $boltConfig = [
        'general/timezone' => 'Europe/Prague',
    ];

    /** @var list<string> */
    private array $locales = ['cs', 'en'];

    private ?string $canonicalHomepage = null;
    private MockClock $clock;
    private bool $debug = false;
    private LlmsTxtCache $cache;
    private ArrayAdapter $pool;
    private MemoryLogger $logger;

    /** @var list<string> */
    private array $granted = [];

    private ?Closure $onRender = null;
    private ?Closure $onCanonical = null;

    /** The next `published_at` or `depublished_at` in the database, in UTC. */
    private ?string $scheduled = null;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/llms-txt-controller-' . bin2hex(random_bytes(4));
        mkdir($this->dir);

        $this->translator = new Translator('cs');
        $this->translator->addLoader('array', new TranslationArrayLoader());
        $this->translator->addResource('array', [
            'hello' => 'Ahoj',
        ], 'cs');
        $this->translator->addResource('array', [
            'hello' => 'Hello',
        ], 'en');

        $this->clock = new MockClock('2026-03-01 12:00:00', 'UTC');
        $this->pool = new ArrayAdapter();
        $this->cache = new LlmsTxtCache(new TagAwareAdapter($this->pool));
        $this->logger = new MemoryLogger();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testRendersTheThemeTemplate(): void
    {
        $response = $this->invoke([
            'llms.txt.twig' => "# {{ 'hello'|trans }}\n\n\n\n> {{ locale }} {{ today }} {{ now.format('H:i e') }} {{ baseUrl }}",
            '@llms-txt/llms.txt.twig' => '# Shipped',
        ]);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame("# Ahoj\n\n> cs 2026-03-01 13:00 Europe/Prague https://example.com\n", $response->getContent(), 'normalized, in the default locale and the site timezone');
        self::assertSame('text/plain; charset=UTF-8', $response->headers->get('Content-Type'));
        self::assertTrue($response->headers->hasCacheControlDirective('public'));
        self::assertSame('3600', $response->headers->getCacheControlDirective('max-age'));
        self::assertNotNull($response->getEtag());
    }

    public function testTodayIsTheDateInTheSiteTimezone(): void
    {
        $this->clock = new MockClock('2026-01-01 23:30:00', 'UTC');

        $response = $this->invoke([
            'llms.txt.twig' => '{{ today }}',
        ]);

        self::assertSame("2026-01-02\n", $response->getContent());
    }

    public function testTimezoneDefaultsToUtc(): void
    {
        $this->boltConfig = [];

        $response = $this->invoke([
            'llms.txt.twig' => "{{ now.format('e') }}",
        ]);

        self::assertSame("UTC\n", $response->getContent());
    }

    public function testInvalidTimezoneIsAConfigurationError(): void
    {
        $this->boltConfig = [
            'general/timezone' => 'Europe/Kuřim',
        ];

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The timezone "Europe/Kuřim" (`general/timezone` in config/bolt/config.yaml) is not valid.');

        $this->invoke([
            'llms.txt.twig' => '# Site',
        ]);
    }

    public function testBaseUrlIsTheCanonicalHomepage(): void
    {
        $this->canonicalHomepage = 'https://canonical.example/';

        $response = $this->invoke([
            'llms.txt.twig' => '{{ baseUrl }}',
        ]);

        self::assertSame("https://canonical.example\n", $response->getContent());
    }

    public function testFallsBackToTheShippedTemplate(): void
    {
        $response = $this->invoke([
            '@llms-txt/llms.txt.twig' => '# Shipped',
        ]);

        self::assertSame("# Shipped\n", $response->getContent());
    }

    public function testExplicitTemplateMustExist(): void
    {
        file_put_contents($this->dir . '/tomvondracek-llmstxt.yaml', "template: static-pages/llms.txt.twig\n");

        $this->expectException(LoaderError::class);

        $this->invoke([
            '@llms-txt/llms.txt.twig' => '# Shipped',
        ]);
    }

    public function testFindsTheTemplateInTheTheme(): void
    {
        mkdir($this->dir . '/theme/templates', 0o777, true);
        file_put_contents($this->dir . '/theme/templates/llms.txt.twig', '# From the theme');
        $this->boltConfig['theme/template_directory'] = 'templates';
        // Render twice, rather than serving the second request from the cache.
        $this->debug = true;
        $filesystemLoader = new FilesystemLoader();
        $loader = new ChainLoader([
            new ArrayLoader([
                '@llms-txt/llms.txt.twig' => '# Shipped',
            ]),
            $filesystemLoader,
        ]);

        self::assertSame("# From the theme\n", $this->invoke([], null, null, $loader)->getContent());
        self::assertSame("# From the theme\n", $this->invoke([], null, null, $loader)->getContent());
        self::assertSame([$this->dir . '/theme/templates'], $filesystemLoader->getPaths(), 'added once, not on every request');
    }

    public function testConfiguredLocaleAndMaxAge(): void
    {
        file_put_contents($this->dir . '/tomvondracek-llmstxt.yaml', "locale: en\nmax_age: 60\n");
        $request = Request::create('https://example.com/llms.txt');

        $response = $this->invoke([
            'llms.txt.twig' => "# {{ 'hello'|trans }} ({{ locale }})",
        ], $request);

        self::assertSame("# Hello (en)\n", $response->getContent());
        self::assertSame('en', $request->getLocale(), 'records are loaded in the request locale');
        self::assertSame('cs', $this->translator->getLocale(), 'translator restored after rendering');
        self::assertSame('60', $response->headers->getCacheControlDirective('max-age'));
    }

    public function testRouteDefaultsOverrideTheConfig(): void
    {
        file_put_contents($this->dir . '/tomvondracek-llmstxt.yaml', "locale: cs\n");
        $request = Request::create('https://example.com/llms-full.txt');
        $request->attributes->set('_route_params', [
            'template' => 'llms-full.txt.twig',
            'locale' => 'en',
            'max_age' => 0,
        ]);

        $response = $this->invoke([
            'llms.txt.twig' => '# Short',
            'llms-full.txt.twig' => '# Full ({{ locale }})',
        ], $request);

        self::assertSame("# Full (en)\n", $response->getContent());
        self::assertSame('0', $response->headers->getCacheControlDirective('max-age'));
    }

    public function testDisabledIsNotFound(): void
    {
        file_put_contents($this->dir . '/tomvondracek-llmstxt.yaml', "enabled: false\n");

        $this->expectException(NotFoundHttpException::class);

        $this->invoke([
            'llms.txt.twig' => '# Site',
        ]);
    }

    public function testInvalidConfigIsAConfigurationError(): void
    {
        file_put_contents($this->dir . '/tomvondracek-llmstxt.yaml', "max_age: 1h\n");

        $this->expectException(InvalidArgumentException::class);

        $this->invoke([
            'llms.txt.twig' => '# Site',
        ]);
    }

    public function testMarksTheRequestForTheResponseSubscriber(): void
    {
        $request = Request::create('https://example.com/llms.txt');

        $this->invoke([
            'llms.txt.twig' => '# Site',
        ], $request);

        self::assertTrue($request->attributes->get(LlmsTxtController::REQUEST_ATTRIBUTE));
    }

    public function testLoggedInUserGetsAPrivateResponse(): void
    {
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('editor', null), 'main'));

        $response = $this->invoke([
            'llms.txt.twig' => '# Site',
        ], null, $tokenStorage);

        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertFalse($response->headers->hasCacheControlDirective('public'));
    }

    public function testRevalidationWithTheSameEtagIsNotModified(): void
    {
        $templates = [
            'llms.txt.twig' => '# Site',
        ];
        $etag = (string) $this->invoke($templates)->getEtag();
        $request = Request::create('https://example.com/llms.txt');
        $request->headers->set('If-None-Match', $etag);

        $response = $this->invoke($templates, $request);

        self::assertSame(Response::HTTP_NOT_MODIFIED, $response->getStatusCode());
        self::assertSame('', $response->getContent());
    }

    public function testHeadRequestHasHeadersButNoBody(): void
    {
        $request = Request::create('https://example.com/llms.txt', Request::METHOD_HEAD);

        $response = $this->invoke([
            'llms.txt.twig' => '# Site',
        ], $request)->prepare($request);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('', $response->getContent());
        self::assertNotNull($response->getEtag());
    }

    public function testUnknownLocaleIsAConfigurationError(): void
    {
        file_put_contents($this->dir . '/tomvondracek-llmstxt.yaml', "locale: de\n");

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The llms.txt locale "de" is not one of the site\'s locales (cs, en).');

        $this->invoke([
            'llms.txt.twig' => '# Site',
        ]);
    }

    public function testSiteLocalesAreTrimmed(): void
    {
        // `app_locales: "cs| en"` in the project's .env
        $this->locales = ['cs', ' en'];
        file_put_contents($this->dir . '/tomvondracek-llmstxt.yaml', "locale: en\n");

        $response = $this->invoke([
            'llms.txt.twig' => '{{ locale }}',
        ]);

        self::assertSame("en\n", $response->getContent());
    }

    public function testServesTheCachedRenderingUntilContentChanges(): void
    {
        self::assertSame("# One\n", $this->invoke([
            'llms.txt.twig' => '# One',
        ])->getContent());
        self::assertSame("# One\n", $this->invoke([
            'llms.txt.twig' => '# Two',
        ])->getContent(), 'from the cache');

        $this->cache->invalidate();

        self::assertSame("# Two\n", $this->invoke([
            'llms.txt.twig' => '# Two',
        ])->getContent());
    }

    public function testCachedRenderingKeepsItsEtag(): void
    {
        $first = $this->invoke([
            'llms.txt.twig' => '# One',
        ]);
        $request = Request::create('https://example.com/llms.txt');
        $request->headers->set('If-None-Match', (string) $first->getEtag());

        $second = $this->invoke([
            'llms.txt.twig' => '# Two',
        ], $request);

        self::assertSame(Response::HTTP_NOT_MODIFIED, $second->getStatusCode());
    }

    public function testLoggedInUserGetsAFreshRenderingThatIsNotCached(): void
    {
        $this->invoke([
            'llms.txt.twig' => '# Anonymous',
        ]);
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('editor', null), 'main'));

        self::assertSame("# Editor\n", $this->invoke([
            'llms.txt.twig' => '# Editor',
        ], null, $tokenStorage)->getContent());
        self::assertSame("# Anonymous\n", $this->invoke([
            'llms.txt.twig' => '# Next',
        ])->getContent());
    }

    public function testDebugModeAlwaysRenders(): void
    {
        $this->debug = true;

        $this->invoke([
            'llms.txt.twig' => '# One',
        ]);

        self::assertSame("# Two\n", $this->invoke([
            'llms.txt.twig' => '# Two',
        ])->getContent());
    }

    public function testMaxAgeZeroAlwaysRenders(): void
    {
        file_put_contents($this->dir . '/tomvondracek-llmstxt.yaml', "max_age: 0\n");

        $this->invoke([
            'llms.txt.twig' => '# One',
        ]);

        self::assertSame("# Two\n", $this->invoke([
            'llms.txt.twig' => '# Two',
        ])->getContent());
    }

    public function testHostLocaleAndTemplateHaveTheirOwnEntries(): void
    {
        $templates = [
            'llms.txt.twig' => '{{ app_host }} {{ locale }} {{ today }}',
            'llms-full.txt.twig' => 'full',
        ];
        $this->invoke($templates);

        $otherHost = Request::create('https://other.example/llms.txt');
        self::assertSame("other.example cs 2026-03-01\n", $this->invoke($templates, $otherHost)->getContent());

        $otherLocale = Request::create('https://example.com/llms.txt');
        $otherLocale->attributes->set('_route_params', [
            'locale' => 'en',
        ]);
        self::assertSame("example.com en 2026-03-01\n", $this->invoke($templates, $otherLocale)->getContent());

        $otherTemplate = Request::create('https://example.com/llms-full.txt');
        $otherTemplate->attributes->set('_route_params', [
            'template' => 'llms-full.txt.twig',
        ]);
        self::assertSame("full\n", $this->invoke($templates, $otherTemplate)->getContent());
    }

    /**
     * @param array<string, string> $templates
     */
    private function invoke(array $templates, ?Request $request = null, ?TokenStorage $tokenStorage = null, ?LoaderInterface $loader = null): Response
    {
        $request ??= Request::create('https://example.com/llms.txt');

        $twig = new Environment($loader ?? new ArrayLoader($templates));
        $twig->addExtension(new TranslationExtension($this->translator));
        $twig->addGlobal('app_host', $request->getHost());
        $twig->addFunction(new TwigFunction('rendered', function (): string {
            $this->onRender?->__invoke();

            return '';
        }));

        $boltConfig = self::createStub(Config::class);
        $boltConfig->method('getPath')
            ->willReturnCallback(fn (string $name): string => $name === 'theme' ? $this->dir . '/theme' : $this->dir);
        $boltConfig->method('get')
            ->willReturnCallback(fn (string $path): mixed => $this->boltConfig[$path] ?? null);

        $canonical = self::createStub(Canonical::class);
        $canonical->method('get')
            ->willReturnCallback(function (?string $route = null, array $params = []): ?string {
                $this->onCanonical?->__invoke();

                return $route === 'homepage_locale'
                    ? 'homepage_locale ' . (is_string($params['_locale'] ?? null) ? $params['_locale'] : '')
                    : $this->canonicalHomepage;
            });
        $authorization = self::createStub(AuthorizationCheckerInterface::class);
        $authorization->method('isGranted')
            ->willReturnCallback(fn (string $attribute): bool => in_array($attribute, $this->granted, true));
        $requestStack = Requests::stack($request);

        $parameters = new ContainerBag(new Container(new ParameterBag([
            'locale' => 'cs',
            'locales_array' => $this->locales,
            'kernel.debug' => $this->debug,
        ])));

        $controller = new LlmsTxtController(
            $boltConfig,
            $twig,
            new LlmsTxtConfigLoader($boltConfig),
            new LocaleSwitcher('cs', [$this->translator]),
            $tokenStorage ?? new TokenStorage(),
            $parameters,
            new SiteUrl($canonical, $requestStack),
            $this->clock,
            $this->cache,
            $authorization,
            $this->logger,
            new ScheduledChanges($this->entityManager()),
        );

        return $controller($request);
    }

    /**
     * Answers every query with `$this->scheduled`.
     */
    private function entityManager(): EntityManagerInterface
    {
        $query = self::createStub(Query::class);
        foreach (['setParameters', 'setFirstResult', 'setMaxResults'] as $method) {
            $query->method($method)
                ->willReturnSelf();
        }
        $query->method('getSingleScalarResult')
            ->willReturn($this->scheduled);
        $entityManager = self::createStub(EntityManagerInterface::class);
        $entityManager->method('createQuery')
            ->willReturn($query);
        $entityManager->method('createQueryBuilder')
            ->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder($entityManager));

        return $entityManager;
    }

    /**
     * Bolt's own check covers only its frontend zone, which this controller is not in.
     */
    public function testASiteInMaintenanceModeShowsNothing(): void
    {
        $templates = [
            'llms.txt.twig' => '# Secret launch',
        ];
        $this->invoke($templates);
        $this->boltConfig['general/maintenance_mode'] = true;

        try {
            $this->invoke($templates);
            self::fail('No exception, although there is a cached copy.');
        } catch (HttpException $exception) {
            self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $exception->getStatusCode());
        }

        $this->granted = ['maintenance-mode'];
        self::assertSame("# Secret launch\n", $this->invoke($templates)->getContent());
    }

    /**
     * Anyone can send a made-up Host header or port, and each copy would stay on the disk.
     */
    public function testTheCanonicalHostHasItsOwnPlace(): void
    {
        $this->canonicalHomepage = 'https://example.com/';
        $this->boltConfig['general/canonical'] = 'https://example.com';

        self::assertSame(1, $this->renderings(['example.com', 'example.com']));
        self::assertSame(100, $this->renderings(self::madeUpHosts('example.com')));
        self::assertSame(0, $this->renderings(['example.com']), 'no other host can take its place');
        self::assertLessThanOrEqual(10, $this->copies());
        self::assertSame([], $this->logger->messages);
    }

    public function testWithoutACanonicalHostOnlyAFewAreStored(): void
    {
        $this->renderings(self::madeUpHosts('example.com'));

        self::assertGreaterThanOrEqual(2, $this->copies(), 'www and non-www');
        self::assertLessThanOrEqual(10, $this->copies());
        self::assertStringContainsString('general/canonical', implode("\n", $this->logger->messages));
        self::assertLessThanOrEqual(8, count($this->logger->messages), 'the log does not fill up either');
    }

    /**
     * Otherwise every visitor would wait for a rendering until the places are free again.
     */
    public function testAStrangerCannotKeepTheRealHostOut(): void
    {
        $this->renderings(self::madeUpHosts('example.com'));

        self::assertSame(1, $this->renderings(['example.com', 'example.com', 'example.com']));
    }

    /**
     * For example `www.example.com`, or the address of a local copy of the site.
     */
    #[TestWith(['https://example.com', 'www.example.com'])]
    #[TestWith(['https://example.com', 'localhost:8000'])]
    #[TestWith(['https://example.com:8443', 'example.com:8443'])]
    #[TestWith([null, 'localhost:8000'])]
    public function testEveryRealAddressIsStored(?string $canonical, string $host): void
    {
        $this->canonicalHomepage = $canonical;
        $this->boltConfig['general/canonical'] = $canonical;

        self::assertSame(1, $this->renderings([$host, $host]));
    }

    /**
     * A copy may name its host, so no other host may get it.
     */
    public function testEveryHostGetsItsOwnCopy(): void
    {
        $templates = [
            'llms.txt.twig' => '{{ app_host }}',
        ];
        foreach ([...range(1, 20), ...range(1, 20)] as $i) {
            self::assertSame("host-{$i}.test\n", $this->invoke($templates, Request::create("https://host-{$i}.test/llms.txt"))->getContent());
        }
    }

    /**
     * 50 made-up hosts, and 50 made-up ports of a real one.
     *
     * @return list<string>
     */
    private static function madeUpHosts(string $real): array
    {
        return [
            ...array_map(static fn (int $i): string => "host-{$i}.test", range(1, 50)),
            ...array_map(static fn (int $i): string => "{$real}:{$i}", range(1, 50)),
        ];
    }

    /**
     * The pool also has the tags of each copy, under the same hash.
     */
    private function copies(): int
    {
        return count(array_unique(array_map(
            static fn (int|string $key): string => mb_substr((string) $key, -32),
            self::bodies(array_keys($this->pool->getValues()))
        )));
    }

    /**
     * Otherwise a visitor could see content of twice that age.
     */
    public function testMaxAgeIsWhatIsLeftOfTheCopy(): void
    {
        $templates = [
            'llms.txt.twig' => '# Site',
        ];
        self::assertSame('3600', $this->invoke($templates)->headers->getCacheControlDirective('max-age'));

        $this->clock->modify('+10 minutes');
        self::assertSame('3000', $this->invoke($templates)->headers->getCacheControlDirective('max-age'));
    }

    /**
     * `today` is in the text, so a copy ends with the day. The next one takes its place: with a key
     * per day, the old ones would pile up on the disk.
     */
    public function testACopyEndsAtMidnightAndIsReplaced(): void
    {
        $templates = [
            'llms.txt.twig' => '{{ today }}',
        ];
        // 23:50 in Prague.
        $this->clock = new MockClock('2026-03-01 22:50:00', 'UTC');
        $this->invoke($templates);
        $expiries = array_filter($this->expiries(), static fn (mixed $expiry): bool => $expiry !== PHP_INT_MAX);
        self::assertNotEmpty($expiries);
        self::assertEqualsWithDelta(microtime(true) + 600, min($expiries), 5);
        $keys = array_keys($this->pool->getValues());

        $this->clock->modify('+20 minutes');
        // The pool has its own idea of the time.
        $this->pool->clear();
        self::assertSame("2026-03-02\n", $this->invoke($templates)->getContent());
        self::assertSame(self::bodies($keys), self::bodies(array_keys($this->pool->getValues())));
    }

    /**
     * Bolt publishes on schedule with a plain SQL update, so nothing drops the copy at that moment.
     */
    public function testACopyEndsWithTheNextScheduledPublication(): void
    {
        $this->scheduled = '2026-03-01 12:05:00';

        $response = $this->invoke([
            'llms.txt.twig' => '# Site',
        ]);

        self::assertSame('301', $response->headers->getCacheControlDirective('max-age'));
        $expiries = array_filter($this->expiries(), static fn (mixed $expiry): bool => $expiry !== PHP_INT_MAX);
        self::assertNotEmpty($expiries);
        self::assertEqualsWithDelta(microtime(true) + 301, min($expiries), 5);
    }

    public function testTheTemplateKnowsTheDefaultLocaleAndTheHomepageOfItsLanguage(): void
    {
        $this->boltConfig['general/canonical'] = 'https://example.com';
        $request = Request::create('https://example.com/llms.txt');
        $request->attributes->set('_route_params', [
            'locale' => 'en',
        ]);

        self::assertSame("cs homepage_locale en\n", $this->invoke([
            'llms.txt.twig' => '{{ defaultLocale }} {{ homepageUrl }}',
        ], $request)->getContent());
    }

    /**
     * Its keys don't have the base URL, so its links can be those of another request.
     */
    #[TestWith([60])]
    #[TestWith(['60'])]
    #[TestWith(['a minute'])]
    public function testBoltsCacheOfLinksIsNotUsedForTheFile(int|string $seconds): void
    {
        $before = [
            'related_options' => 3600,
            'canonical' => $seconds,
            'formatter' => 60,
        ];
        $caching = new Collection($before);
        $this->boltConfig['general/caching'] = $caching;
        $during = [];
        $this->onCanonical = static function () use ($caching, &$during): void {
            $during['links of the controller'] = $caching->get('canonical');
        };
        $this->onRender = function () use ($caching, &$during): void {
            $during['template'] = $caching->get('canonical');
            // The template can include another file.
            $this->onRender = null;
            $this->invoke([
                'llms.txt.twig' => '# Other',
            ], Request::create('https://other.example/llms.txt'));
            $during['template, after another file'] = $caching->get('canonical');
        };

        $this->invoke([
            'llms.txt.twig' => '# Site {{ rendered() }}',
        ]);

        self::assertSame([
            'links of the controller' => null,
            'template' => null,
            'template, after another file' => null,
        ], $during);
        self::assertSame($before, $caching->all());

        $this->cache->invalidate();
        $this->onRender = static fn (): never => throw new LogicException('The template is broken.');
        try {
            $this->invoke([
                'llms.txt.twig' => '{{ rendered() }}',
            ]);
            self::fail('No exception.');
        } catch (RuntimeError) {
            self::assertSame($before, $caching->all());
        }
    }

    /**
     * Without the setting, or when it is not what Bolt 6 has, Bolt stores no links.
     */
    public function testWithoutASettingForLinksNothingIsTouched(): void
    {
        foreach ([null, false, 'no', [], [
            'canonical' => 60,
        ], new Collection(), new Collection([
            'canonical' => null,
        ])] as $setting) {
            $this->boltConfig['general/caching'] = $setting;
            $before = $setting instanceof Collection ? $setting->all() : $setting;
            $this->cache->invalidate();

            self::assertSame("# Site\n", $this->invoke([
                'llms.txt.twig' => '# Site',
            ])->getContent());
            self::assertSame($before, $setting instanceof Collection ? $setting->all() : $setting);
        }
    }

    /**
     * @param list<string> $hosts
     */
    private function renderings(array $hosts): int
    {
        $count = 0;
        foreach ($hosts as $host) {
            $twig = [
                'llms.txt.twig' => '{{ rendered() }}',
            ];
            $this->onRender = static function () use (&$count): void {
                ++$count;
            };
            $this->invoke($twig, Request::create("https://{$host}/llms.txt"));
        }

        return $count;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function expiries(): array
    {
        $expiries = (new ReflectionProperty(ArrayAdapter::class, 'expiries'))->getValue($this->pool);
        self::assertIsArray($expiries);

        return $expiries;
    }

    /**
     * @param list<array-key> $keys
     *
     * @return list<array-key>
     */
    private static function bodies(array $keys): array
    {
        $bodies = array_values(array_filter($keys, static fn (int|string $key): bool => preg_match('/[0-9a-f]{32}/', (string) $key) === 1));
        sort($bodies);

        return $bodies;
    }
}
