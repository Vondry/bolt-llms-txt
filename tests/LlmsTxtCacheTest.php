<?php

declare(strict_types=1);

namespace Tomvondracek\LlmsTxt\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Tomvondracek\LlmsTxt\LlmsTxtCache;

final class LlmsTxtCacheTest extends TestCase
{
    private ArrayAdapter $pool;
    private LlmsTxtCache $cache;
    private int $renders = 0;

    protected function setUp(): void
    {
        $this->pool = new ArrayAdapter();
        $this->cache = new LlmsTxtCache(new TagAwareAdapter($this->pool));
    }

    public function testRendersOncePerKey(): void
    {
        self::assertSame('body 1', $this->cache->get(['a'], 1000, $this->render(...))['body']);
        self::assertSame('body 1', $this->cache->get(['a'], 1000, $this->render(...))['body']);
        self::assertSame('body 2', $this->cache->get(['b'], 1000, $this->render(...))['body'], 'another key, another entry');
        self::assertSame(2, $this->renders);
    }

    public function testEntryExpiresWhenTheRenderingSays(): void
    {
        $this->cache->get(['a'], 1000, $this->render(...));

        $expiries = (new ReflectionProperty(ArrayAdapter::class, 'expiries'))->getValue($this->pool);
        self::assertIsArray($expiries);
        $bodyExpiries = array_filter($expiries, static fn (mixed $expiry): bool => $expiry !== PHP_INT_MAX);
        self::assertCount(1, $bodyExpiries, 'the body expires, the tag version does not');
        self::assertEqualsWithDelta(microtime(true) + 600, reset($bodyExpiries), 5);
    }

    public function testInvalidateDropsAllEntries(): void
    {
        $this->cache->get(['a'], 1000, $this->render(...));
        $this->cache->get(['b'], 1000, $this->render(...));

        $this->cache->invalidate();

        self::assertSame('body 3', $this->cache->get(['a'], 1000, $this->render(...))['body']);
        self::assertSame('body 4', $this->cache->get(['b'], 1000, $this->render(...))['body']);
    }

    /**
     * @return array{body: string, until: int}
     */
    private function render(): array
    {
        return [
            'body' => 'body ' . ++$this->renders,
            'until' => 1600,
        ];
    }

    public function testAnotherAddressReplacesTheCopyInItsPlace(): void
    {
        self::assertSame('body 1', $this->cache->get(['a'], 1000, $this->render(...), 'one')['body']);
        self::assertSame('body 2', $this->cache->get(['a'], 1000, $this->render(...), 'two')['body']);
        self::assertSame('body 2', $this->cache->get(['a'], 1000, $this->render(...), 'two')['body']);
        self::assertSame('body 3', $this->cache->get(['a'], 1000, $this->render(...), 'one')['body']);
    }

    /**
     * Two addresses ask for the same place at the same time, and the other one is always first.
     */
    public function testTheCopyOfAnotherAddressIsNeverGivenAway(): void
    {
        $pool = self::createStub(TagAwareCacheInterface::class);
        $pool->method('get')
            ->willReturn([
                'body' => 'for the other one',
                'until' => 1600,
                'address' => 'other',
            ]);

        self::assertSame('body 1', (new LlmsTxtCache($pool))->get(['a'], 1000, $this->render(...), 'mine')['body']);
    }

    public function testANewAddressTakesThePlaceOfTheOldest(): void
    {
        for ($i = 0; $i < 20; ++$i) {
            self::assertSame($i, $this->cache->addOrigin("https://host-{$i}.test", 60));
        }

        $origins = $this->cache->origins();
        self::assertSame(range(12, 19), array_keys($origins));
        self::assertSame('https://host-19.test', $origins[19]);
    }

    /**
     * An editor saves while the file is rendered: the change is not in the result, so it must not be
     * kept as if it were.
     */
    public function testAResultThatIsOutdatedWhenItIsReadyIsNotKept(): void
    {
        $this->cache->get(['a'], 1000, function (): array {
            $this->cache->invalidate();

            return [
                'body' => 'outdated',
                'until' => 1600,
            ];
        });

        self::assertSame('body 1', $this->cache->get(['a'], 1000, $this->render(...))['body']);
    }
}
