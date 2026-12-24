<?php

declare(strict_types=1);

namespace Tomvondracek\LlmsTxt\Twig;

use Bolt\Entity\Content;
use Bolt\Storage\FrontendQueryScope;
use Bolt\Storage\Query;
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
     *
     * @return iterable<Content>
     */
    public function records(string $contentType, int $limit = 50): iterable
    {
        $this->query->addScope(RecordsScope::NAME, new RecordsScope($this->frontendScope));

        // `page 1`, so `?page=` in the URL can never pick another page.
        $records = $this->query->getContentByScope(RecordsScope::NAME, $contentType, [
            'limit' => $limit,
            'page' => 1,
        ]);

        // A singleton comes as the record itself.
        return $records instanceof Content ? [$records] : $records ?? [];
    }
}
