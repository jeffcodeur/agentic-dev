<?php

declare(strict_types=1);

namespace AgenticDev\Core\Budget;

final class BudgetPolicy
{
    /**
     * @param array<string, array<string, string>> $models  provider => tier => nom de modèle
     * @param list<string>                         $premiumPatterns
     */
    public function __construct(
        public readonly string $defaultTier,
        public readonly array $models,
        public readonly array $premiumPatterns,
        public readonly bool $requireModelJustification,
        public readonly int $maxParallelDevelopers,
        public readonly int $maxCorrectionCycles,
        public readonly int $maxRejectionCycles,
        public readonly int $softDelegationLimit,
        public readonly int $logRetentionDays,
        public readonly bool $splitDevelopers = false,
        public readonly int $maxHandoffBytes = 3000,
        public readonly int $maxDesignBytes = 8000,
    ) {
    }

    /**
     * @param array<string, mixed> $defaults
     * @param array<string, mixed> $override valeurs du projet (.agentic/config.json → budget)
     */
    public static function fromArrays(array $defaults, array $override = []): self
    {
        $merged = array_replace_recursive($defaults, $override);
        if (isset($override['default_model']) && is_string($override['default_model']) && $override['default_model'] !== '') {
            $merged['models']['claude']['standard'] = $override['default_model'];
        }
        $int = static fn (string $k, int $d): int => max(0, (int) ($merged[$k] ?? $d));

        return new self(
            defaultTier: (string) ($merged['default_tier'] ?? 'standard'),
            models: (array) ($merged['models'] ?? []),
            premiumPatterns: array_values(array_map('strval', (array) ($merged['premium_patterns'] ?? ['opus']))),
            requireModelJustification: (bool) ($merged['require_model_justification'] ?? true),
            maxParallelDevelopers: max(1, $int('max_parallel_developers', 2)),
            maxCorrectionCycles: max(1, $int('max_correction_cycles', 3)),
            maxRejectionCycles: max(1, $int('max_rejection_cycles', 2)),
            softDelegationLimit: $int('soft_delegation_limit', 6),
            logRetentionDays: $int('log_retention_days', 30),
            splitDevelopers: (bool) ($merged['split_developers'] ?? false),
            maxHandoffBytes: $int('max_handoff_bytes', 3000),
            maxDesignBytes: $int('max_design_bytes', 8000),
        );
    }
}
