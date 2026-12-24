<?php

declare(strict_types=1);

namespace Tomvondracek\LlmsTxt;

use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * Keeps rendered llms.txt bodies in the app cache, so a request doesn't render the
 * template and query the database again while nothing has changed.
 *
 * An entry lives as long as browsers and proxies may cache the response
 * (`max_age`), so the server is never staler than a shared cache already may be.
 * {@see EventListener\ContentChangeListener} drops all
 * entries as soon as content changes.
 */
final readonly class LlmsTxtCache
{
    public const TAG = 'llms_txt';

    /**
     * Origins (`scheme://host`) whose copies are stored while `general/canonical` is not set:
     * enough for http and https, with and without www. Anyone can send a made-up Host header, and
     * each would add another copy.
     */
    public const MAX_ORIGINS = 8;

    private const MARKER = 'llms_txt.marker';
    private const ORIGINS = 'llms_txt.origins';

    public function __construct(
        private TagAwareCacheInterface $cache,
    ) {
    }

    /**
     * The cached body for `$key`, or the result of `$render`, kept for `$ttl`
     * seconds, with the time it was rendered. Concurrent misses render once (the
     * cache contracts lock).
     *
     * @param array<array-key, mixed> $key everything the body depends on
     * @param int $now the current timestamp
     * @param callable(): string $render
     *
     * @return array{body: string, renderedAt: int}
     */
    public function get(array $key, int $ttl, int $now, callable $render): array
    {
        $generate = static fn (): array => [
            'body' => $render(),
            'renderedAt' => $now,
        ];

        if ($ttl < 1) {
            return $generate();
        }

        return $this->cache->get(
            'llms_txt.copy.' . hash('xxh128', serialize($key)),
            function (ItemInterface $item, bool &$save) use ($ttl, $generate): array {
                $item->expiresAfter($ttl);
                $item->tag(self::TAG);

                // The tag gets its version when the entry is saved, so a change during the rendering
                // would not be noticed: the entry would be outdated but valid.
                $marker = $this->marker();
                $copy = $generate();
                $save = $this->marker() === $marker;

                return $copy;
            }
        );
    }

    /**
     * The origins whose copies are stored while `general/canonical` is not set.
     *
     * @return list<string>
     */
    public function origins(): array
    {
        return $this->cache->get(self::ORIGINS, static fn (): array => []);
    }

    public function addOrigin(string $origin, int $ttl): void
    {
        $origins = [...$this->origins(), $origin];

        // INF: store it again, although there is a value.
        $this->cache->get(self::ORIGINS, static function (ItemInterface $item) use ($origins, $ttl): array {
            $item->expiresAfter($ttl);

            return $origins;
        }, INF);
    }

    public function invalidate(): void
    {
        $this->cache->delete(self::MARKER);
        $this->cache->invalidateTags([self::TAG]);
    }

    private function marker(): string
    {
        return $this->cache->get(self::MARKER, static fn (): string => bin2hex(random_bytes(8)));
    }
}
