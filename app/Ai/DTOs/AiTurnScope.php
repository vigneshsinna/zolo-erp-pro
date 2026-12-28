<?php

declare(strict_types=1);

namespace App\Ai\DTOs;

use InvalidArgumentException;

/**
 * Immutable server-owned turn operation scope propagated through agent tools
 * into capability discovery, dispatch, and preparation entry points.
 * Models can never widen or replace this scope.
 */
final readonly class AiTurnScope
{
    public const VALID_OPERATIONS = ['read', 'prepare', 'status'];
    public const FORBIDDEN_OPERATIONS = ['approve', 'execute', 'post', 'send', 'reverse', 'delete'];

    /** @var list<string> */
    public array $allowedOperations;

    /**
     * @param list<string> $allowedOperations
     */
    public function __construct(
        public string $channel,
        array $allowedOperations,
        public bool $readOnly = false,
        public ?string $taskState = null,
        public ?string $skillId = null,
    ) {
        $normalized = [];
        foreach ($allowedOperations as $operation) {
            $op = strtolower(trim((string) $operation));
            if (in_array($op, self::FORBIDDEN_OPERATIONS, true)) {
                throw new InvalidArgumentException("Operation [{$op}] is never permitted in an AI turn scope.");
            }
            if (in_array($op, self::VALID_OPERATIONS, true)) {
                $normalized[] = $op;
            }
        }

        if ($this->readOnly) {
            $normalized = array_values(array_intersect($normalized, ['read']));
        }

        $this->allowedOperations = array_values(array_unique($normalized));
    }

    public static function readOnly(
        string $channel = 'sdk',
        ?string $taskState = null,
        ?string $skillId = null,
    ): self {
        return new self(
            channel: $channel,
            allowedOperations: ['read'],
            readOnly: true,
            taskState: $taskState,
            skillId: $skillId,
        );
    }

    public static function sdkDefault(
        bool $readOnly = false,
        ?string $taskState = null,
        ?string $skillId = null,
    ): self {
        return new self(
            channel: 'sdk',
            allowedOperations: $readOnly ? ['read'] : ['read', 'prepare'],
            readOnly: $readOnly,
            taskState: $taskState,
            skillId: $skillId,
        );
    }

    public function allowsOperation(string $operation): bool
    {
        $op = strtolower(trim($operation));
        if (in_array($op, self::FORBIDDEN_OPERATIONS, true)) {
            return false;
        }
        if ($this->readOnly) {
            return $op === 'read' && in_array('read', $this->allowedOperations, true);
        }

        return in_array($op, $this->allowedOperations, true);
    }

    /**
     * Strictly monotonic narrowing: never widens operations or clears readOnly.
     */
    public function intersect(self $other): self
    {
        $readOnly = $this->readOnly || $other->readOnly;
        $ops = array_values(array_intersect($this->allowedOperations, $other->allowedOperations));

        return new self(
            channel: $this->channel !== '' ? $this->channel : $other->channel,
            allowedOperations: $ops,
            readOnly: $readOnly,
            taskState: $other->taskState ?? $this->taskState,
            skillId: $other->skillId ?? $this->skillId,
        );
    }
}
