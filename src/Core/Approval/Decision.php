<?php

declare(strict_types=1);

namespace AgenticDev\Core\Approval;

final class Decision
{
    public const DENY = 'deny';
    public const ASK = 'ask';

    public function __construct(
        public readonly string $decision,
        public readonly string $rule,
        public readonly string $reason,
    ) {
    }
}
