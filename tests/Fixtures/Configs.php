<?php

declare(strict_types=1);

namespace Tomvondracek\LlmsTxt\Tests\Fixtures;

use Bolt\Collection\DeepCollection;
use Bolt\Configuration\Config;
use Bolt\Configuration\Content\ContentType;
use ReflectionClass;
use ReflectionProperty;

/**
 * Bolt's configuration without its files.
 */
final class Configs
{
    /**
     * @param array<string, mixed> $data paths like `general/sitename` resolve into it
     * @param array<string, ContentType> $contentTypes
     */
    public static function bolt(array $data, array $contentTypes): Config
    {
        $config = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Config::class, 'data'))->setValue($config, DeepCollection::deepMake($data)->merge([
            // As objects; deepMake() would make plain collections of them.
            'contenttypes' => DeepCollection::make($contentTypes),
        ]));

        return $config;
    }

    /**
     * @param array<string, array<string, mixed>> $fields
     * @param list<string> $locales
     */
    public static function contentType(string $slug, array $fields, array $locales, string $sort): ContentType
    {
        /** @var ContentType $contentType deepMake() returns static */
        $contentType = ContentType::deepMake([
            'name' => ucfirst($slug),
            'slug' => $slug,
            'singular_slug' => mb_rtrim($slug, 's'),
            'singular_name' => ucfirst($slug),
            'locales' => $locales,
            'singleton' => false,
            'viewless' => false,
            'sort' => $sort,
            'taxonomy' => [],
            'fields' => $fields,
        ]);

        return $contentType;
    }
}
