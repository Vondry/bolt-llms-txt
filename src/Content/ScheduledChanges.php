<?php

declare(strict_types=1);

namespace Tomvondracek\LlmsTxt\Content;

use Bolt\Entity\Content;
use Bolt\Enum\Statuses;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

/**
 * When Bolt next publishes or depublishes a record on schedule. It does so with a plain SQL update at
 * the start of a request (TimedPublishSubscriber), so no listener can drop the stored copy then.
 */
final readonly class ScheduledChanges
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * The timestamp from which a request shows the change, or null when nothing is scheduled.
     */
    public function next(DateTimeInterface $now): ?int
    {
        $times = array_filter([
            $this->first('publishedAt', Statuses::TIMED, $now),
            $this->first('depublishedAt', Statuses::PUBLISHED, $now),
        ], is_int(...));

        // Bolt changes what is before the current second, so not yet in that second itself.
        return $times === [] ? null : min($times) + 1;
    }

    private function first(string $field, string $status, DateTimeInterface $now): ?int
    {
        $first = $this->entityManager->createQueryBuilder()
            ->select(sprintf('MIN(content.%s)', $field))
            ->from(Content::class, 'content')
            ->where('content.status = :status')
            ->andWhere(sprintf('content.%s >= :now', $field))
            ->setParameter('status', $status)
            ->setParameter('now', DateTimeImmutable::createFromInterface($now)->setTimezone(new DateTimeZone('UTC')), Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->getSingleScalarResult();

        // Bolt stores all dates in UTC.
        return is_string($first) ? (new DateTimeImmutable($first, new DateTimeZone('UTC')))->getTimestamp() : null;
    }
}
