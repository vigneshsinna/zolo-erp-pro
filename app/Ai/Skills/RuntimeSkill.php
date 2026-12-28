<?php

declare(strict_types=1);

namespace App\Ai\Skills;

/**
 * Validated, code-governed runtime skill definition derived from config/ai_runtime_skills.php.
 */
final readonly class RuntimeSkill
{
    /**
     * @param list<string> $operations
     * @param list<string> $candidateKeys
     */
    public function __construct(
        public string $id,
        public int $version,
        public string $owner,
        public array $operations,
        public array $candidateKeys,
        public string $instructions,
        public string $fallback,
        public bool $requiresNewBinding = false,
        public ?string $requiredProfile = null,
    ) {}
}
