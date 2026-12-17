<?php

declare(strict_types=1);

namespace AgenticDev\Hooks;

use AgenticDev\Core\Approval\ApprovalManager;
use AgenticDev\Core\Budget\BudgetManager;

/**
 * Hook PreToolUse de Claude Code : défense supplémentaire, PAS un bac à sable.
 * Un agent peut contourner une regex (autre binaire, encodage…) ; la vraie protection reste
 * la configuration de permissions de l'outil et la revue humaine.
 */
final class PreToolGuard
{
    public function __construct(
        private readonly ApprovalManager $approvals,
        private readonly BudgetManager $budget,
        private readonly string $projectRoot,
    ) {
    }

    /**
     * @param array<string, mixed> $event charge utile JSON du hook
     *
     * @return array<string, mixed>|null réponse à émettre, ou null pour laisser passer
     */
    public function evaluate(array $event): ?array
    {
        $tool = (string) ($event['tool_name'] ?? '');
        $input = (array) ($event['tool_input'] ?? []);

        $decision = null;
        if ($tool === 'Bash') {
            $decision = $this->approvals->classifyCommand((string) ($input['command'] ?? ''));
        } elseif (in_array($tool, ['Write', 'Edit', 'MultiEdit', 'NotebookEdit'], true)) {
            $path = (string) ($input['file_path'] ?? $input['notebook_path'] ?? '');
            $decision = $this->approvals->classifyPath($this->relative($path));
        } elseif (in_array($tool, ['Read'], true)) {
            // En lecture, seuls les secrets d'environnement sont protégés (CI et config restent lisibles).
            $read = $this->approvals->classifyPath($this->relative((string) ($input['file_path'] ?? '')));
            $decision = $read !== null && $read->rule === 'env-files' ? $read : null;
        } elseif ($tool === 'Task' || $tool === 'Agent') {
            return $this->checkDelegation($input);
        }

        if ($decision === null) {
            return null;
        }

        return $this->response($decision->decision, "[{$decision->rule}] {$decision->reason}");
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>|null
     */
    private function checkDelegation(array $input): ?array
    {
        $model = (string) ($input['model'] ?? '');
        if ($model === '') {
            return null;
        }
        // Seule la ligne « MODEL-JUSTIFICATION: <raison> » vaut justification, pas le reste du prompt.
        $justification = preg_match('/MODEL-JUSTIFICATION:\s*(.+)/u', (string) ($input['prompt'] ?? ''), $m) === 1 ? trim($m[1]) : '';
        $check = $this->budget->checkModel($model, $justification);
        if ($check['allowed']) {
            return null;
        }

        return $this->response('ask', $check['reason'] . ' Ajoutez « MODEL-JUSTIFICATION: <raison> » au prompt.');
    }

    /** @return array<string, mixed> */
    private function response(string $decision, string $reason): array
    {
        return [
            'hookSpecificOutput' => [
                'hookEventName' => 'PreToolUse',
                'permissionDecision' => $decision,
                'permissionDecisionReason' => $reason,
            ],
        ];
    }

    private function relative(string $path): string
    {
        if ($path === '') {
            return '';
        }
        $root = rtrim($this->projectRoot, '/');
        // macOS : /var et /private/var désignent le même dossier ; on accepte les deux écritures.
        $roots = [$root, str_starts_with($root, '/private/') ? substr($root, 8) : '/private' . $root];
        foreach ($roots as $r) {
            if (str_starts_with($path, $r . '/')) {
                return substr($path, strlen($r) + 1);
            }
        }

        return $path;
    }
}
