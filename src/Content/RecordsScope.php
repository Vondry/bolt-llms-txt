<?php

declare(strict_types=1);

namespace Tomvondracek\LlmsTxt\Content;

use Bolt\Storage\FrontendQueryScope;
use Bolt\Storage\QueryInterface;
use Bolt\Storage\QueryScopeInterface;

/**
 * What `{% setcontent %}` selects, published records in the order of the ContentType, but with their
 * fields in the same query. Otherwise Bolt loads the fields of every record, and the translations of
 * every field, with a query of their own.
 */
final readonly class RecordsScope implements QueryScopeInterface
{
    public const NAME = 'llms_txt';

    public function __construct(
        private FrontendQueryScope $frontend,
    ) {
    }

    public function onQueryExecute(QueryInterface $query): void
    {
        $this->frontend->onQueryExecute($query);

        // Bolt's paginator selects the ids first, so the limit still counts records, not rows.
        $query->getQueryBuilder()
            ->addSelect('llms_txt_field', 'llms_txt_translation')
            ->leftJoin('content.fields', 'llms_txt_field')
            ->leftJoin('llms_txt_field.translations', 'llms_txt_translation');
    }
}
