<?php

declare(strict_types=1);

namespace Tomvondracek\LlmsTxt\Tests\Bolt;

use Bolt\Kernel;
use ComposerPackages\Types;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Bolt's own kernel on a copy of `project/`, with the extension where Composer would install it.
 */
final class TestKernel extends Kernel implements CompilerPassInterface
{
    private static ?string $directory = null;

    public static function createProject(): void
    {
        if (! class_exists(Types::class)) {
            require_once __DIR__ . '/ComposerPackages/Packages.php';
            require_once __DIR__ . '/ComposerPackages/Types.php';
        }

        // From the .env of a project; Bolt's pages need it.
        $_ENV['APP_SECRET'] ??= 'test';

        self::$directory = sys_get_temp_dir() . '/llms-txt-bolt-' . bin2hex(random_bytes(4));
        $root = dirname(__DIR__, 2);
        $files = new Filesystem();
        $files->mirror(__DIR__ . '/project', self::$directory);
        $files->mkdir([self::$directory . '/var', self::$directory . '/vendor/tomvondracek']);
        $files->symlink($root . '/vendor/bolt', self::$directory . '/vendor/bolt');
        $files->symlink($root, self::$directory . '/vendor/tomvondracek/bolt-llms-txt');

        // Bolt writes services_bolt.yaml while it compiles the container, and reads it the next time.
        $kernel = new self('test', false);
        $kernel->boot();
        $kernel->shutdown();
        $files->remove($kernel->getCacheDir());

        // What `extensions:configure` copies.
        $files->copy($root . '/config/routes.yaml', self::$directory . '/config/routes/extension_bolt-llms-txt.yaml');
        $files->copy($root . '/config/services.yaml', self::$directory . '/config/packages/extension_bolt-llms-txt.yaml');
    }

    public static function removeProject(): void
    {
        if (self::$directory !== null) {
            // Removes the links, not what they point to.
            (new Filesystem())->remove(self::$directory);
        }
    }

    public function getProjectDir(): string
    {
        return self::$directory ?? __DIR__ . '/project';
    }

    public function process(ContainerBuilder $container): void
    {
        $container->setDefinition('clock', (new Definition(MockClock::class))->setPublic(true));
        $container->getAlias(ClockInterface::class)
            ->setPublic(true);
    }
}
