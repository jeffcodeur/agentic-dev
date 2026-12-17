<?php

declare(strict_types=1);

namespace AgenticDev\Core\Workflow;

final class Phase
{
    /**
     * @param list<string> $dependsOn
     * @param list<string> $deliverables
     */
    public function __construct(
        public readonly string $id,
        public readonly string $agent,
        public readonly string $title,
        public readonly array $dependsOn = [],
        public readonly ?string $when = null,
        public readonly array $deliverables = [],
        public readonly string $gate = '',
        /** @var list<string> preuves exigées pour clôturer : « checks » (contrôles qualité verts et frais), « deliverables » (rapports .md présents) */
        public readonly array $requires = [],
    ) {
    }
}
