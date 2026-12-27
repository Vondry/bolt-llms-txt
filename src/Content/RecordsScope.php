<?php

declare(strict_types=1);

namespace Tomvondracek\LlmsTxt\Content;

use Bolt\Storage\FrontendQueryScope;
use Bolt\Storage\QueryInterface;
use Bolt\Storage\QueryScopeInterface;
use Doctrine\ORM\EntityManagerInterface;

/**
 * What `{% setcontent %}` selects, published records in the order of the ContentType, but with their
 * fields in the same query. Otherwise Bolt loads the fields of every record, and the translations of
 * every field, with a query of their own.
 */
final class RecordsScope implements QueryScopeInterface
{
    public const NAME = 'llms_txt';

    private ?EntityManagerInterface $entityManager = null;

    public function __construct(
        private readonly FrontendQueryScope $frontend,
        private readonly bool $inParts = false,
    ) {
    }

    /**
     * The one that loads the records, or null before the query.
     */
    public function entityManager(): ?EntityManagerInterface
    {
        return $this->entityManager;
    }

    public function onQueryExecute(QueryInterface $query): void
    {
        $this->frontend->onQueryExecute($query);

        $queryBuilder = $query->getQueryBuilder();
        $this->entityManager = $queryBuilder->getEntityManager();

        // Bolt's paginator selects the ids first, so the limit still counts records, not rows.
        $queryBuilder
            ->addSelect('llms_txt_field', 'llms_txt_translation')
            ->leftJoin('content.fields', 'llms_txt_field')
            ->leftJoin('llms_txt_field.translations', 'llms_txt_translation');

        if ($this->inParts) {
            // Records with the same date need an order too, so that each is in exactly one part.
            $queryBuilder->addOrderBy('content.id');
        }
    }
}
