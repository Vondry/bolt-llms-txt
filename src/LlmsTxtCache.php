<?php

declare(strict_types=1);

namespace Tomvondracek\LlmsTxt;

use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * Keeps rendered llms.txt bodies in the app cache, so a request doesn't render the
 * template and query the database again while nothing has changed.
 *
 * An entry lives as long as browsers and proxies may cache the response (at most
 * `max_age`), so the server is never staler than a shared cache already may be.
 * {@see EventListener\ContentChangeListener} drops all
 * entries as soon as content changes.
 */
final readonly class LlmsTxtCache
{
    public const TAG = 'llms_txt';

    /**
     * How many addresses other than the canonical one have a copy of each file at the same time:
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
     * The cached copy for `$key`, or the result of `$render`, kept until the timestamp
     * it gives as `until`. Concurrent misses render once (the cache contracts lock).
     *
     * @param array<array-key, mixed> $key the file, and the place of its copy
     * @param int $now the current timestamp
     * @param callable(): array{body: string, until: int} $render
     * @param string $address whose copy it is; the copy of another address in the same place is replaced
     *
     * @return array{body: string, until: int}
     */
    public function get(array $key, int $now, callable $render, string $address = ''): array
    {
        $name = 'llms_txt.copy.' . hash('xxh128', serialize($key));
        $store = function (ItemInterface $item, bool &$save) use ($now, $render, $address): array {
            $item->tag(self::TAG);

            // The tag gets its version when the entry is saved, so a change during the rendering
            // would not be noticed: the entry would be outdated but valid.
            $marker = $this->marker();
            $copy = $render();
            $item->expiresAfter($copy['until'] - $now);
            $save = $this->marker() === $marker;

            return [
                'body' => $copy['body'],
                'until' => $copy['until'],
                'address' => $address,
            ];
        };

        $copy = $this->cache->get($name, $store);
        if ($copy['address'] !== $address) {
            $this->cache->delete($name);
            $copy = $this->cache->get($name, $store);
        }

        // Another address can be faster than this one. Its copy may name its host.
        return $copy['address'] === $address ? $copy : $render();
    }

    /**
     * The addresses that have a copy, without the canonical one. The oldest comes first; the keys go
     * on counting when it makes room for a new one.
     *
     * @return array<int, string>
     */
    public function origins(): array
    {
        return $this->cache->get(self::ORIGINS, static fn (): array => []);
    }

    /**
     * Adds an address in place of the oldest one, so nobody can keep the site's own address out.
     *
     * @return int its key in {@see self::origins()}
     */
    public function addOrigin(string $origin, int $ttl): int
    {
        $origins = $this->origins();
        $origins[] = $origin;
        $number = array_key_last($origins);
        $origins = array_slice($origins, -self::MAX_ORIGINS, null, true);

        // INF: store it again, although there is a value.
        $this->cache->get(self::ORIGINS, static function (ItemInterface $item) use ($origins, $ttl): array {
            $item->expiresAfter($ttl);

            return $origins;
        }, INF);

        return $number;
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
