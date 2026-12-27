<?php

declare(strict_types=1);

namespace Tomvondracek\LlmsTxt\Content;

use Bolt\Entity\Content;
use Doctrine\ORM\EntityManagerInterface;
use Iterator;
use OutOfBoundsException;
use Pagerfanta\Adapter\AdapterInterface;

/**
 * Goes through a long list of records and loads a part at a time. Doctrine keeps everything it has
 * loaded until the end of the request, so a part is taken away from it before the next one is loaded.
 * A record that comes again later is another object then.
 *
 * @implements Iterator<int, Content>
 */
final class RecordsInParts implements Iterator
{
    /**
     * Records in one part: few enough for the memory, and two queries for each part.
     */
    public const SIZE = 100;

    /** @var int<0, max> */
    private int $position = 0;

    /** @var int<0, max> Where the part starts. */
    private int $start = 0;

    /** @var list<Content> */
    private array $part = [];

    /** @var array<array-key, object> The records that were loaded before the part, by their id. */
    private array $before = [];

    /**
     * @param AdapterInterface<Content> $adapter
     */
    public function __construct(
        private readonly AdapterInterface $adapter,
        private readonly int $length,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function current(): Content
    {
        return $this->part[$this->position - $this->start] ?? throw new OutOfBoundsException('There is no record at this position.');
    }

    public function key(): int
    {
        return $this->position;
    }

    public function next(): void
    {
        ++$this->position;
        if (! $this->valid()) {
            $this->load();
        }
    }

    public function valid(): bool
    {
        return isset($this->part[$this->position - $this->start]);
    }

    public function rewind(): void
    {
        $this->position = 0;
        $this->load();
    }

    /**
     * Loads the part that starts at the current position.
     */
    private function load(): void
    {
        foreach ($this->part as $record) {
            // What the site had loaded itself stays.
            if (! isset($this->before[$record->getId()])) {
                $this->detach($record);
            }
        }

        $this->start = $this->position;
        $this->before = $this->entityManager->getUnitOfWork()
            ->getIdentityMap()[Content::class] ?? [];
        $this->part = [];
        foreach ($this->adapter->getSlice($this->start, max(0, min(self::SIZE, $this->length - $this->start))) as $record) {
            $this->part[] = $record;
        }
    }

    private function detach(Content $record): void
    {
        foreach ($record->getRawFields() as $field) {
            foreach ($field->getTranslations() as $translation) {
                $this->entityManager->detach($translation);
            }
            $this->entityManager->detach($field);
        }
        $this->entityManager->detach($record);
    }
}
