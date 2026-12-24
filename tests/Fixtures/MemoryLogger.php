<?php

declare(strict_types=1);

namespace Tomvondracek\LlmsTxt\Tests\Fixtures;

use Psr\Log\AbstractLogger;
use Stringable;

/**
 * Keeps what is logged.
 */
final class MemoryLogger extends AbstractLogger
{
    /** @var list<string> */
    public array $messages = [];

    /** @var list<string> the messages with their context filled in */
    public array $texts = [];

    /**
     * @param array<array-key, mixed> $context
     */
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $placeholders = [];
        foreach ($context as $key => $value) {
            if (is_scalar($value)) {
                $placeholders['{' . $key . '}'] = (string) $value;
            }
        }

        $this->messages[] = (string) $message;
        $this->texts[] = strtr((string) $message, $placeholders);
    }
}
