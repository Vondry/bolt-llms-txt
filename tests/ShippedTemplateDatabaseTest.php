<?php

declare(strict_types=1);

namespace Tomvondracek\LlmsTxt\Tests;

use Bolt\Canonical;
use Bolt\Doctrine\Version;
use Bolt\Entity\Content;
use Bolt\Repository\ContentRepository;
use Bolt\Storage\ContentQueryParser;
use Bolt\Storage\Directive\DirectiveHandler;
use Bolt\Storage\Directive\EarliestDirectiveHandler;
use Bolt\Storage\Directive\GetQueryDirective;
use Bolt\Storage\Directive\LatestDirectiveHandler;
use Bolt\Storage\Directive\LimitDirective;
use Bolt\Storage\Directive\OrderDirective;
use Bolt\Storage\Directive\PageDirective;
use Bolt\Storage\Directive\PrintQueryDirective;
use Bolt\Storage\Directive\RandomDirectiveHandler;
use Bolt\Storage\Directive\ReturnMultipleDirective;
use Bolt\Storage\Directive\ReturnSingleDirective;
use Bolt\Storage\FieldQueryUtils;
use Bolt\Storage\FrontendQueryScope;
use Bolt\Storage\Query;
use Bolt\Storage\QueryParameterParser;
use Bolt\Storage\SelectQuery;
use Bolt\Twig\ContentExtension;
use Bolt\Twig\Notifications;
use Bolt\Twig\SetcontentExtension;
use Bolt\Utils\LocaleHelper;
use Doctrine\ORM\Query\Expr;
use Doctrine\Persistence\ManagerRegistry;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Tomvondracek\LlmsTxt\LlmsTxtResponse;
use Tomvondracek\LlmsTxt\SiteUrl;
use Tomvondracek\LlmsTxt\Tests\Fixtures\Configs;
use Tomvondracek\LlmsTxt\Tests\Fixtures\Database;
use Tomvondracek\LlmsTxt\Tests\Fixtures\Requests;
use Tomvondracek\LlmsTxt\Twig\HtmlToTextExtension;
use Tomvondracek\LlmsTxt\Twig\RecordsExtension;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;

/**
 * The shipped template with real records: Bolt's own query, entities and Doctrine listeners on
 * SQLite. Only what needs a running Bolt is a stub (links and titles).
 */
final class ShippedTemplateDatabaseTest extends TestCase
{
    private Database $database;
    private Environment $twig;

    /** @var list<string> */
    private array $titleFields = ['title'];

    /** The most records that Doctrine had at the same time when a link was made. */
    private int $held = 0;

    protected function setUp(): void
    {
        $fields = [
            'title' => [
                'type' => 'text',
                'localize' => true,
            ],
            'slug' => [
                'type' => 'slug',
                'localize' => true,
            ],
            'internal_note' => [
                'type' => 'textarea',
                'localize' => false,
            ],
            'body' => [
                'type' => 'html',
                'localize' => true,
            ],
        ];
        $config = Configs::bolt([
            'general' => [
                'sitename' => 'Site',
                'payoff' => '',
                'localization' => [
                    'fallback_when_missing' => true,
                ],
            ],
            'taxonomies' => [],
        ], [
            'pages' => Configs::contentType('pages', $fields, ['cs', 'en'], '-publishedAt'),
            'entries' => Configs::contentType('entries', $fields, [], 'title'),
        ]);

        $registry = self::createStub(ManagerRegistry::class);
        $this->database = new Database($config, $registry, self::createStub(ContentExtension::class));

        $entityManager = $this->database->entityManager;
        $requests = Requests::stack(Request::create('https://example.com/llms.txt'));
        $this->twig = new Environment(new FilesystemLoader(dirname(__DIR__) . '/templates'), [
            'strict_variables' => true,
        ]);

        $localeHelper = self::createStub(LocaleHelper::class);
        $localeHelper->method('getCurrentLocale')
            ->willReturn(new Collection([
                'code' => 'cs',
            ]));
        $utils = new FieldQueryUtils($entityManager);
        $order = new OrderDirective($localeHelper, $this->twig, self::createStub(Notifications::class), $utils);
        $directives = new DirectiveHandler(
            new GetQueryDirective(),
            new LimitDirective(),
            $order,
            new PageDirective(),
            new PrintQueryDirective(),
            new ReturnSingleDirective(),
            new ReturnMultipleDirective(),
            new LatestDirectiveHandler(),
            new EarliestDirectiveHandler(),
            new RandomDirectiveHandler(new Version($entityManager->getConnection())),
        );
        $select = new SelectQuery(new QueryParameterParser(new Expr()), $config, $entityManager, $utils);
        $query = new Query(new ContentQueryParser($requests, new ContentRepository($registry), $config, $directives, $select));
        $scope = new FrontendQueryScope($config, $directives);
        $query->addScope('frontend', $scope);

        $this->twig->addExtension(new SetcontentExtension($query));
        $this->twig->addExtension(new HtmlToTextExtension(new SiteUrl(self::createStub(Canonical::class), $requests)));
        if (class_exists(RecordsExtension::class)) {
            $this->twig->addExtension(new RecordsExtension($query, $scope));
        }
        $this->twig->addFilter(new TwigFilter('title_fields_names', fn (): array => $this->titleFields));
        // The field that `title_format` names, or else the name of the ContentType, as Bolt does it.
        $this->twig->addFilter(new TwigFilter('title', fn (Content $record): string => $this->titleFields === [] ? 'Gallery' : (string) $record->getField('title')));
        $this->twig->addFilter(new TwigFilter('link', function (Content $record, bool $absolute = false): string {
            $this->held = max($this->held, count($this->database->entityManager->getUnitOfWork()->getIdentityMap()[Content::class] ?? []));

            return "https://example.com/{$record->getId()}";
        }));
        $this->twig->addGlobal('config', $config);
        $this->twig->addGlobal('app', [
            'request' => $requests->getCurrentRequest(),
        ]);
    }

    /**
     * In the order of the ContentType, without drafts, and without a field that only editors use.
     */
    public function testListsPublishedRecords(): void
    {
        $this->record(1, 'pages', 'Old', '2026-01-01');
        $this->record(2, 'pages', 'New', '2026-03-01');
        $this->record(3, 'pages', 'Draft', '2026-04-01', 'draft');
        $this->record(4, 'entries', 'Zebra', '2026-01-01');
        $this->record(5, 'entries', 'Ant', '2026-01-02');

        self::assertSame([
            '- [New](https://example.com/2): Text of New.',
            '- [Old](https://example.com/1): Text of Old.',
            '- [Ant](https://example.com/5): Text of Ant.',
            '- [Zebra](https://example.com/4): Text of Zebra.',
        ], $this->records('cs'));
    }

    /**
     * A `title_format` that names another field gives every record the same title. What it is called is
     * then the best text there is.
     */
    public function testATitleThatIsNotTheLinkTextIsTheExcerpt(): void
    {
        $this->titleFields = [];
        $this->record(1, 'pages', 'Summer party', '2026-01-01');

        self::assertSame(['- [Gallery](https://example.com/1): Summer party'], $this->records('cs'));
    }

    /**
     * Bolt redirects a ContentType without `locales` to the default language.
     */
    public function testAnotherLanguageListsOnlyWhatExistsInIt(): void
    {
        $this->record(1, 'pages', 'Page', '2026-01-01');
        $this->record(2, 'entries', 'Entry', '2026-01-01');

        self::assertSame(['- [Page](https://example.com/1): Text of Page.'], $this->records('en'));
        self::assertStringContainsString('- [Homepage](https://example.com/en/): ', $this->render('en'));
        self::assertStringContainsString('- [Homepage](https://example.com/): ', $this->render('cs'));
    }

    public function testNumberOfQueriesDoesNotGrowWithTheRecords(): void
    {
        for ($id = 1; $id <= 45; ++$id) {
            $this->record($id, 'pages', "Page {$id}", '2026-01-01');
        }

        $this->database->queries = [];
        self::assertCount(45, $this->records('en'));
        self::assertLessThan(10, count($this->database->queries));
    }

    /**
     * With all records in memory at once, a long list ends at PHP's memory limit. That is the case for
     * most sites that copy this template.
     */
    public function testTheTemplateInTheReadmeDoesNotHoldAllRecords(): void
    {
        self::assertSame(1, preg_match('/^```twig\n(\{#-.+?)^```$/ms', (string) file_get_contents(dirname(__DIR__) . '/README.md'), $match));
        $this->manyRecords();

        $text = $this->twig->createTemplate($match[1])
            ->render();

        self::assertSame(250, mb_substr_count($text, "\n- [Page "));
        self::assertStringContainsString("\n- [Page 101](https://example.com/101): ", $text);
        self::assertLessThanOrEqual(100, $this->held, 'records that Doctrine holds at the same time');
        self::assertLessThan(15, count($this->database->queries));
    }

    /**
     * The same records in the same order, also where one part ends and the next one starts.
     */
    public function testAListInPartsIsTheSameList(): void
    {
        $this->manyRecords();
        $template = '{% for page in list %}{{ loop.index }} {{ page.title }} {{ page|link }}, {% endfor %}';

        $whole = $this->twig->createTemplate("{% set list = llms_records('pages', 230) %}{$template}")->render();
        self::assertSame(230, $this->held);
        self::assertStringStartsWith('1 Page 101 ', $whole);

        $this->database->entityManager->clear();
        $this->held = 0;
        self::assertSame($whole . $whole, $this->twig->createTemplate("{% set list = llms_records('pages', 230, in_parts: true) %}{$template}{$template}")->render(), 'it can be read twice');
        self::assertSame(100, $this->held);
    }

    /**
     * What the site itself works with stays as it is.
     */
    public function testARecordThatWasThereBeforeAListInPartsStaysManaged(): void
    {
        $this->manyRecords();
        $entityManager = $this->database->entityManager;
        $ofTheSite = $entityManager->find(Content::class, 5);
        self::assertInstanceOf(Content::class, $ofTheSite);

        $this->twig->createTemplate("{% for page in llms_records('pages', 250, in_parts: true) %}{{ page.title }}{% endfor %}")->render();

        self::assertTrue($entityManager->contains($ofTheSite));
        foreach ($ofTheSite->getRawFields() as $field) {
            self::assertIsObject($field);
            self::assertTrue($entityManager->contains($field));
        }
        self::assertCount(1, $entityManager->getUnitOfWork()->getIdentityMap()[Content::class] ?? []);
    }

    /**
     * 250, many of them with the same date.
     */
    private function manyRecords(): void
    {
        for ($id = 1; $id <= 250; ++$id) {
            $this->record($id, 'pages', "Page {$id}", $id <= 100 ? '2026-01-01' : '2026-02-01');
        }
        $this->database->entityManager->clear();
        $this->database->queries = [];
        $this->held = 0;
    }

    /**
     * @return list<string>
     */
    private function records(string $locale): array
    {
        return array_values(array_filter(
            explode("\n", $this->render($locale)),
            static fn (string $line): bool => str_starts_with($line, '- [') && ! str_starts_with($line, '- [Homepage]')
        ));
    }

    private function render(string $locale): string
    {
        $this->database->entityManager->clear();

        return LlmsTxtResponse::normalize($this->twig->render('llms.txt.twig', [
            'baseUrl' => 'https://example.com',
            'homepageUrl' => 'https://example.com/' . ($locale === 'cs' ? '' : $locale . '/'),
            'locale' => $locale,
            'defaultLocale' => 'cs',
        ]));
    }

    private function record(int $id, string $contentType, string $title, string $publishedAt, string $status = 'published'): void
    {
        $this->database->record($id, $contentType, $status, publishedAt: $publishedAt . ' 00:00:00');
        foreach ([
            'title' => ['text', $title],
            'slug' => ['slug', mb_strtolower($title)],
            'internal_note' => ['textarea', 'Call the owner on 123 456'],
            'body' => ['html', "<p>Text of {$title}.</p>"],
        ] as $name => [$type, $value]) {
            $this->database->field($id, $type, $name, [
                'cs' => [$value],
                'en' => [$value],
            ]);
        }
    }
}
