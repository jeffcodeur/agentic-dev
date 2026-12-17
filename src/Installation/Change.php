<?php

declare(strict_types=1);

namespace AgenticDev\Installation;

final class Change
{
    public const CREATE = 'create';
    public const UPDATE = 'update';
    public const UNCHANGED = 'unchanged';
    public const KEEP = 'keep';
    public const CONFLICT = 'conflict';
    public const OVERWRITE = 'overwrite';
    public const REMOVE = 'remove';

    public function __construct(
        public readonly string $path,
        public readonly string $mode,
        public readonly string $action,
        public readonly string $detail = '',
    ) {
    }
}
