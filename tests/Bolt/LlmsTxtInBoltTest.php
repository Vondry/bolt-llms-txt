<?php

declare(strict_types=1);

namespace Tomvondracek\LlmsTxt\Tests\Bolt;

use Bolt\Configuration\Config;
use Bolt\Entity\Content;
use Bolt\Entity\User;
use Bolt\Enum\Statuses;
use Bolt\Enum\UserStatus;
use Bolt\Repository\FieldRepository;
use Carbon\Carbon;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

/**
 * Requests through Bolt's kernel: its routes, listeners, database and cache are the real ones.
 */
#[Group('bolt')]
final class LlmsTxtInBoltTest extends TestCase
{
    private static TestKernel $kernel;
    private EntityManagerInterface $entityManager;

    public static function setUpBeforeClass(): void
    {
        TestKernel::createProject();
        self::$kernel = new TestKernel('test', false);
    }

    public static function tearDownAfterClass(): void
    {
        self::$kernel->shutdown();
        TestKernel::removeProject();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
    }

    protected function setUp(): void
    {
        self::$kernel->shutdown();
        self::$kernel->boot();
        $this->entityManager = $this->service('doctrine.orm.entity_manager', EntityManagerInterface::class);
        // Bolt does this on every request.
        FieldRepository::setEntityManager($this->entityManager);
        $this->service('cache.app', AdapterInterface::class)->clear();
        $schema = new SchemaTool($this->entityManager);
        $schema->dropDatabase();
        $schema->createSchema($this->entityManager->getMetadataFactory()->getAllMetadata());
    }

    public function testServesThePublishedPages(): void
    {
        $this->page('About us');
        $this->page('Draft', Statuses::DRAFT);

        $response = $this->get();

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('text/plain; charset=UTF-8', $response->headers->get('Content-Type'));
        self::assertStringContainsString('public', (string) $response->headers->get('Cache-Control'));
        self::assertSame([], $response->headers->getCookies());
        self::assertStringContainsString('# Test site', (string) $response->getContent());
        self::assertStringContainsString('[About us](https://example.com/', (string) $response->getContent());
        self::assertStringNotContainsString('Draft', (string) $response->getContent());
    }

    public function testAnotherLanguageHasItsOwnFile(): void
    {
        $this->page('O nás', english: 'About us');
        $this->page('Jen česky', type: 'news');

        $czech = $this->text('/llms.txt');
        self::assertStringContainsString('[O nás](https://example.com/', $czech);
        self::assertStringContainsString('[Jen česky](https://example.com/', $czech);
        $english = $this->text('/en/llms.txt');
        self::assertStringContainsString('[About us](https://example.com/en/', $english);
        self::assertStringNotContainsString('česky', $english);
    }

    public function testAClosedSiteShowsNothing(): void
    {
        $this->page('About us');
        $general = $this->service(Config::class, Config::class)->get('general');
        self::assertInstanceOf(Collection::class, $general);
        $general->put('maintenance_mode', true);

        $response = $this->get();

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        self::assertStringNotContainsString('About us', (string) $response->getContent());
    }

    public function testASavedPageIsInTheNextAnswer(): void
    {
        $this->page('About us');
        $this->text('/llms.txt');
        $this->queries();
        $this->text('/llms.txt');
        self::assertSame([], $this->contentQueries(), 'the second answer is a stored copy');

        $this->page('Contact');

        self::assertStringContainsString('[Contact](', $this->text('/llms.txt'));
    }

    public function testNumberOfQueriesDoesNotGrowWithThePages(): void
    {
        $this->page('First');
        $this->queries();
        $this->text('/llms.txt');
        $few = count($this->contentQueries());

        for ($i = 0; $i < 12; ++$i) {
            $this->page('Page ' . $i);
        }
        $this->queries();
        $this->text('/llms.txt');

        self::assertGreaterThan(0, $few);
        self::assertCount($few, $this->contentQueries());
    }

    /**
     * Bolt changes the status with a plain SQL update, which nobody is told about.
     */
    #[TestWith([Statuses::TIMED, '+10 minutes', null])]
    #[TestWith([Statuses::PUBLISHED, '-1 day', '+10 minutes'])]
    public function testAnAnswerEndsWhenBoltPublishesOrDepublishesOnSchedule(string $status, string $published, ?string $depublished): void
    {
        $this->timeIs('2026-03-01 11:00:00');
        $this->page('Summer party', $status, published: $published, depublished: $depublished);

        $isListed = str_contains($this->text('/llms.txt'), 'Summer party');
        self::assertSame('601', $this->get()->headers->getCacheControlDirective('max-age'));

        // That is the first second in which Bolt has changed it.
        foreach ([
            '2026-03-01 11:10:00' => $isListed,
            '2026-03-01 11:10:01' => ! $isListed,
        ] as $time => $expected) {
            $this->timeIs($time);
            $this->service('cache.app', AdapterInterface::class)->clear();
            self::assertSame($expected, str_contains($this->text('/llms.txt'), 'Summer party'), $time);
        }
    }

    public function testWhatIsScheduledForLaterOrIsOverDoesNotShortenIt(): void
    {
        $this->timeIs('2026-03-01 11:00:00');
        $this->page('Next week', Statuses::TIMED, published: '+1 week');
        $this->page('A draft', Statuses::DRAFT, published: '+10 minutes');
        $this->page('Closed', Statuses::HELD, depublished: '+10 minutes');

        self::assertSame('3600', $this->get()->headers->getCacheControlDirective('max-age'));
    }

    /**
     * Anyone can send a made-up port, and Symfony's `trusted_hosts` doesn't look at it. The same goes for
     * a made-up host, and for another spelling of a front controller in the path.
     */
    #[TestWith(['port'])]
    #[TestWith(['host'])]
    #[TestWith(['spelling'])]
    public function testMadeUpAddressesDoNotFillTheDisk(string $what): void
    {
        $this->page('About us');
        $this->text('/llms.txt');
        $before = $this->storedFiles();

        for ($i = 1; $i <= 30; ++$i) {
            $response = match ($what) {
                'port' => $this->get(origin: "https://example.com:{$i}"),
                'host' => $this->get(origin: "https://host-{$i}.test"),
                default => $this->get(self::spelling('/index.php', $i) . '/llms.txt', self::script('/index.php')),
            };
            self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        }

        self::assertLessThanOrEqual($before + 10, $this->storedFiles());
        $this->queries();
        $this->text('/llms.txt');
        self::assertSame([], $this->contentQueries(), 'the real address keeps its copy');
    }

    /**
     * With a front controller in the path, the router writes it into every link. Bolt's cache of links
     * then has the homepage without it, but not the page that was just saved.
     */
    public function testLinksOfAnotherBaseUrlAreNotStoredForEveryone(): void
    {
        $this->cacheLinks(60);
        $this->page('About us');
        $this->text('/llms.txt', self::script('/index.php'));
        $this->page('Contact');

        self::assertMatchesRegularExpression(self::link('Contact', '/index.php'), $this->text('/index.php/llms.txt', self::script('/index.php')));

        // Bolt forgets the links after a minute.
        $this->cacheLinks(0);
        self::assertMatchesRegularExpression(self::link('Contact', ''), $this->text('/llms.txt', self::script('/index.php')));
    }

    /**
     * Bolt keeps links for a minute, whether the front controller was in the path or not. Whoever comes
     * first decides what the others get, and the file would keep it for `max_age`.
     */
    #[TestWith(['/index.php/llms.txt'])]
    #[TestWith(['/index.php/page/about-us'], 'any page of the site')]
    public function testLinksThatBoltHasStoredAreNotInTheFile(string $path): void
    {
        $this->cacheLinks(60);
        $this->page('Home');
        $this->page('About us', slug: 'about-us');
        $first = $this->get($path, self::script('/index.php'));
        self::assertSame(Response::HTTP_OK, $first->getStatusCode());
        self::assertMatchesRegularExpression('~https://example\.com/index\.php/(?:[a-z]{2}/)?page/about-us~', (string) $first->getContent());

        $text = $this->text('/llms.txt', self::script('/index.php'));

        self::assertMatchesRegularExpression(self::link('About us', ''), $text);
        self::assertStringNotContainsString('index.php', $text);
        self::assertSame($text, $this->text('/llms.txt', self::script('/index.php')), 'the stored copy');
        self::assertSame(60, $this->service(Config::class, Config::class)->get('general/caching/canonical'));
    }

    /**
     * In a subfolder, and without URL rewriting.
     */
    #[TestWith(['/site', '/site/index.php'])]
    #[TestWith(['/index.php', '/index.php'])]
    #[TestWith(['/site/index.php', '/site/index.php'])]
    public function testAnotherBaseUrlIsInTheLinksAndStoredToo(string $baseUrl, string $script): void
    {
        $this->page('Home');
        $this->page('About us');

        $first = $this->text($baseUrl . '/llms.txt', self::script($script));
        self::assertMatchesRegularExpression(self::link('About us', $baseUrl), $first);
        $this->queries();
        self::assertSame($first, $this->text($baseUrl . '/llms.txt', self::script($script)));
        self::assertSame([], $this->contentQueries(), 'the second answer is a stored copy');
    }

    /**
     * Whatever a template does with the list of `setcontent` works with `llms_records()` too, with Bolt's
     * own filters as well.
     */
    public function testAListWorksLikeTheOneOfSetcontent(): void
    {
        for ($i = 1; $i <= 130; ++$i) {
            $this->page("Page {$i}");
        }
        $twig = $this->twig();
        $uses = [
            '{{ list|length }} {{ list is empty ? "empty" : "not empty" }} {{ list is iterable ? "iterable" }}',
            '{{ list|first.title }} {{ list|last.title }} {{ (list|slice(0))[7].title }}',
            '{% for page in list %}{{ loop.index }}/{{ loop.length }}{{ loop.last ? "!" }} {{ page.title }}, {% endfor %}',
            '{{ list|slice(98, 5)|map(page => page.title)|join(", ") }} {{ list|slice(-3)|map(page => page.title)|join(", ") }}',
            '{% set some = list|filter(page => page.id > 99) %}{{ some|length }}{% for page in some %} {{ page.title }}{% endfor %} {{ some|length }}',
            '{{ list|sort((a, b) => b.id <=> a.id)|map(page => page.id)|join(" ") }}',
            '{{ list|reverse|map(page => page.id)|join(" ") }} {{ list|batch(50)|length }} {{ list|reduce((sum, page) => sum + page.id, 0) }}',
            '{{ [1]|merge(list)|length }} {{ list|merge(list)|length }} {{ list|shuffle|length }}',
            '{{ list|order("title")|map(page => page.title)|join(", ") }}',
            '{{ list|json_encode|length }}',
            // The same record is the same object, in this list and in another one.
            '{% set some = [] %}{% for page in list|filter(page => page.id < 50) %}{% set some = some|merge([page]) %}{% endfor %}{% for page in list %}{% if page not in some %}{{ page.id }} {% endif %}{% endfor %}',
            '{% setcontent some = "pages" limit 60 page 1 %}{% for page in list %}{% if page not in some %}{{ page.id }} {% endif %}{% endfor %}',
        ];

        foreach ($uses as $use) {
            $expected = $twig->createTemplate("{% setcontent list = 'pages' limit 120 page 1 %}{$use}")
                ->render();
            $this->entityManager->clear();

            self::assertNotSame('', mb_trim($expected), $use);
            self::assertSame($expected, $twig->createTemplate("{% set list = llms_records('pages', 120) %}{$use}")->render(), $use);
            $this->entityManager->clear();
        }
    }

    /**
     * Everything that is read from a record, also after its part is over.
     */
    public function testALoopInPartsReadsTheSameAsSetcontent(): void
    {
        for ($i = 1; $i <= 130; ++$i) {
            $this->page("Stránka {$i}", english: "Page {$i}");
        }
        $twig = $this->twig();
        $loop = '{% for page in list %}{{ loop.index }} {{ page|title|markdown_label }} {{ page.title|html_to_text(9) }} {{ page|link(true) }} {{ page.author.displayName }} {{ page.taxonomies|length }} {{ page|related|length }}, {% endfor %}{{ page.title|default }}';

        $expected = $twig->createTemplate("{% setcontent list = 'pages' limit 120 page 1 %}{$loop}")
            ->render();
        $this->entityManager->clear();

        self::assertStringContainsString('120 ', $expected);
        self::assertSame($expected, $twig->createTemplate("{% set list = llms_records('pages', 120, in_parts: true) %}{$loop}")->render());
        self::assertCount(0, $this->entityManager->getUnitOfWork()->getIdentityMap()[Content::class] ?? []);
    }

    /**
     * Bolt's Twig, as it is during a request in the default language.
     */
    private function twig(): Environment
    {
        // Bolt prepares its entities at the start of a request.
        $this->text('/llms.txt');
        $this->entityManager->clear();
        $request = Request::create('https://example.com/llms.txt');
        $request->setDefaultLocale('cs');
        $this->service('request_stack', RequestStack::class)
            ->push($request);

        return $this->service('twig', Environment::class);
    }

    /**
     * @param array<string, string> $server
     */
    private function get(string $path = '/llms.txt', array $server = [], string $origin = 'https://example.com'): Response
    {
        return self::$kernel->handle(Request::create($origin . $path, server: $server));
    }

    /**
     * Matches the link of a page, with or without a language in its URL.
     */
    private static function link(string $title, string $baseUrl): string
    {
        return '~\[' . $title . '\]\(https://example\.com' . preg_quote($baseUrl, '~') . '/(?:[a-z]{2}/)?page/~';
    }

    /**
     * What the web server says about the front controller.
     *
     * @return array<string, string>
     */
    private static function script(string $name): array
    {
        return [
            'SCRIPT_NAME' => $name,
            'SCRIPT_FILENAME' => '/var/www' . $name,
        ];
    }

    /**
     * The same path with some of its characters encoded.
     */
    private static function spelling(string $path, int $which): string
    {
        $spelling = '';
        foreach (mb_str_split($path) as $i => $character) {
            $spelling .= $i > 0 && ($which >> ($i - 1)) % 2 === 1 ? '%' . bin2hex($character) : $character;
        }

        return $spelling;
    }

    private function storedFiles(): int
    {
        return iterator_count((new Finder())->files()->in(self::$kernel->getCacheDir() . '/pools'));
    }

    /**
     * `caching/canonical`, which is on in a new Bolt project.
     */
    private function cacheLinks(int $seconds): void
    {
        $caching = $this->service(Config::class, Config::class)->get('general/caching');
        self::assertInstanceOf(Collection::class, $caching);
        $caching->put('canonical', $seconds);
    }

    /**
     * @param array<string, string> $server
     */
    private function text(string $path, array $server = []): string
    {
        $response = $this->get($path, $server);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), mb_substr(strip_tags((string) $response->getContent()), 0, 500));

        return (string) $response->getContent();
    }

    private function page(string $title, string $status = Statuses::PUBLISHED, ?string $english = null, string $published = '-1 day', ?string $depublished = null, string $type = 'pages', ?string $slug = null): void
    {
        $definition = $this->service(Config::class, Config::class)
            ->getContentType($type);
        self::assertNotNull($definition);
        $author = $this->entityManager->getRepository(User::class)
            ->findOneBy([
                'username' => 'editor',
            ]) ?? $this->author();

        $page = new Content($definition);
        $page->setAuthor($author);
        $page->setStatus($status);
        $page->setPublishedAt($this->date($published));
        $page->setDepublishedAt($depublished === null ? null : $this->date($depublished));
        $page->setFieldValue('title', $title);
        $page->setFieldValue('slug', $slug ?? 'page-' . bin2hex(random_bytes(3)));
        if ($english !== null) {
            $page->getField('title')
                ->setLocale('en')
                ->setValue($english);
        }
        $this->entityManager->persist($page);
        $this->entityManager->flush();
        // As in the next request.
        $this->entityManager->clear();
    }

    private function author(): User
    {
        $author = new User();
        $author->setUsername('editor');
        $author->setDisplayName('Editor');
        $author->setEmail('editor@example.org');
        $author->setPassword('x');
        $author->setRoles(['ROLE_EDITOR']);
        $author->setStatus(UserStatus::ENABLED);
        $author->setLocale('cs');
        $this->entityManager->persist($author);

        return $author;
    }

    private function date(string $modifier): DateTime
    {
        return DateTime::createFromInterface($this->clock()->now()->modify($modifier));
    }

    /**
     * For the extension and for Bolt's scheduler.
     */
    private function timeIs(string $time): void
    {
        $this->clock()
            ->modify($time);
        Carbon::setTestNow($this->clock()->now());
    }

    private function clock(): MockClock
    {
        return $this->service('clock', MockClock::class);
    }

    /**
     * The statements since the last call.
     *
     * @return list<string>
     */
    private function queries(): array
    {
        $holder = $this->service('doctrine.debug_data_holder', DebugDataHolder::class);
        $queries = [];
        foreach ((array) ($holder->getData()['default'] ?? []) as $query) {
            if (is_array($query) && is_string($query['sql'] ?? null)) {
                $queries[] = $query['sql'];
            }
        }
        $holder->reset();

        return $queries;
    }

    /**
     * Without what Bolt itself asks on every request.
     *
     * @return list<string>
     */
    private function contentQueries(): array
    {
        return array_values(array_filter($this->queries(), static fn (string $sql): bool => str_starts_with($sql, 'SELECT') && str_contains($sql, 'bolt_content ')));
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $id, string $class): object
    {
        $container = self::$kernel->getContainer()
            ->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);
        $service = $container->get($id);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
