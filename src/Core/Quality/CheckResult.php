<?php

declare(strict_types=1);

namespace AgenticDev\Core\Quality;

final class CheckResult
{
    public const PASS = 'pass';
    public const FAIL = 'fail';
    public const SKIPPED = 'skipped';

    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly string $status,
        public readonly ?int $exitCode,
        public readonly string $output = '',
        public readonly string $note = '',
    ) {
    }
}
