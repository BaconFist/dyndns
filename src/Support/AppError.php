<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\Support;

use Exception;

/**
 * Structured application error inspired by rustc diagnostics:
 * clear message + actionable help suggestions.
 *
 * Note: property is named errorCode because Exception already owns $code.
 */
final class AppError extends Exception
{
    /**
     * @param array<string, string> $context
     * @param list<string> $help
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $context = [],
        public readonly array $help = [],
        public readonly int $status = 400,
    ) {
        parent::__construct($message, $status);
    }

    /**
     * @param array<string, string|int|float> $context
     * @param list<string> $help
     */
    public static function create(
        string $code,
        string $messageTemplate,
        array $context = [],
        array $help = [],
        int $status = 400,
    ): self {
        $message = $messageTemplate;
        foreach ($context as $key => $value) {
            $message = str_replace('{' . $key . '}', (string) $value, $message);
        }

        /** @var array<string, string> $stringContext */
        $stringContext = array_map(static fn ($v) => (string) $v, $context);

        return new self($code, $message, $stringContext, $help, $status);
    }

    /**
     * @return array{code:string,message:string,help:list<string>,context:array<string,string>}
     */
    public function toArray(): array
    {
        return [
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
            'help' => $this->help,
            'context' => $this->context,
        ];
    }
}
