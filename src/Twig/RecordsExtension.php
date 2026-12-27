<?php

declare(strict_types=1);

namespace Tomvondracek\LlmsTxt\Twig;

use Bolt\Entity\Content;
use Bolt\Storage\FrontendQueryScope;
use Bolt\Storage\Query;
use Tomvondracek\LlmsTxt\Content\RecordsInParts;
use Tomvondracek\LlmsTxt\Content\RecordsScope;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `llms_records('pages', 1000)`: the published records of a ContentType in its order, like
 * `{% setcontent records = 'pages' limit 1000 page 1 %}`, with a handful of queries instead of
 * several per record.
 */
final class RecordsExtension extends AbstractExtension
{
    public function __construct(
        private readonly Query $query,
        private readonly FrontendQueryScope $frontendScope,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('llms_records', $this->records(...)),
        ];
    }

    /**
     * @param int<1, max> $limit
     * @param bool $inParts for a `for` loop through a long list: loads some records at a time, and lets
     *                      them go before it loads the next ones. Not the default, because a template
     *                      may keep the records and compare them with those of another list
     *
     * @return iterable<Content>
     */
    public function records(string $contentType, int $limit = 50, bool $inParts = false): iterable
    {
        $scope = new RecordsScope($this->frontendScope, $inParts);
        $this->query->addScope(RecordsScope::NAME, $scope);

        // `page 1`, so `?page=` in the URL can never pick another page.
        $records = $this->query->getContentByScope(RecordsScope::NAME, $contentType, [
            'limit' => $limit,
            'page' => 1,
        ]);

        // A singleton comes as the record itself.
        if ($records instanceof Content) {
            return [$records];
        }

        $entityManager = $scope->entityManager();
        if (! $inParts || $records === null || $entityManager === null) {
            return $records ?? [];
        }

        return new RecordsInParts($records->getAdapter(), min($limit, $records->getNbResults()), $entityManager);
    }
}
