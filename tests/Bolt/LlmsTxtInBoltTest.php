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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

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

    private function get(string $path = '/llms.txt'): Response
    {
        return self::$kernel->handle(Request::create('https://example.com' . $path));
    }

    private function text(string $path): string
    {
        $response = $this->get($path);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), mb_substr(strip_tags((string) $response->getContent()), 0, 500));

        return (string) $response->getContent();
    }

    private function page(string $title, string $status = Statuses::PUBLISHED, ?string $english = null, string $published = '-1 day', ?string $depublished = null, string $type = 'pages'): void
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
        $page->setFieldValue('slug', 'page-' . bin2hex(random_bytes(3)));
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
