<?php

declare(strict_types=1);

namespace AgenticDev\Core\Budget;

use AgenticDev\Support\Clock;
use AgenticDev\Support\Fs;

/**
 * Applique des politiques de consommation locales et tient un registre d'activité.
 * Il ne lit AUCUN quota, jeton ni facture chez un fournisseur (aucune API officielle utilisable ici).
 */
final class BudgetManager
{
    public function __construct(
        public readonly BudgetPolicy $policy,
        private readonly ?string $ledgerPath = null,
    ) {
    }

    public function modelFor(string $provider, string $tier): string
    {
        return $this->policy->models[$provider][$tier]
            ?? $this->policy->models[$provider][$this->policy->defaultTier]
            ?? 'inherit';
    }

    public function isPremiumModel(string $model): bool
    {
        foreach ($this->policy->premiumPatterns as $pattern) {
            if ($pattern !== '' && stripos($model, $pattern) !== false) {
                return true;
            }
        }
        foreach ($this->policy->models as $tiers) {
            if (isset($tiers['premium']) && $tiers['premium'] !== 'inherit' && strcasecmp($tiers['premium'], $model) === 0) {
                return true;
            }
        }

        return false;
    }

    /** @return array{allowed: bool, reason: string} */
    public function checkModel(string $model, string $justification = ''): array
    {
        if (!$this->isPremiumModel($model)) {
            return ['allowed' => true, 'reason' => ''];
        }
        if ($this->policy->requireModelJustification && preg_match('/^.{15,}$/su', trim($justification)) !== 1) {
            return ['allowed' => false, 'reason' => "Le modèle « {$model} » est haut de gamme : une justification (≥ 15 caractères) est requise."];
        }

        return ['allowed' => true, 'reason' => ''];
    }

    public function canStartDeveloper(int $developersInProgress): bool
    {
        return $developersInProgress < $this->policy->maxParallelDevelopers;
    }

    /** Nombre maximal de retours QA/Review vers le développeur, par mission, avant escalade humaine. */
    /** Vrai si le projet préfère deux développeurs (backend + frontend) au développeur full stack par défaut. */
    public function splitDevelopers(): bool
    {
        return $this->policy->splitDevelopers;
    }

    public function rejectionLimit(): int
    {
        return $this->policy->maxRejectionCycles;
    }

    public function correctionLimit(): int
    {
        return $this->policy->maxCorrectionCycles;
    }

    public function record(string $mission, string $agent, string $tier, string $note = ''): void
    {
        if ($this->ledgerPath === null) {
            return;
        }
        $line = json_encode([
            'at' => Clock::now(),
            'mission' => $mission,
            'agent' => $agent,
            'tier' => $tier,
            'note' => mb_substr($note, 0, 200),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        $dir = dirname($this->ledgerPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($this->ledgerPath, $line, FILE_APPEND | LOCK_EX);
    }

    /** @return list<array<string, mixed>> */
    public function events(?string $mission = null): array
    {
        $raw = $this->ledgerPath === null ? null : Fs::read($this->ledgerPath);
        $events = [];
        foreach (explode("\n", (string) $raw) as $line) {
            $decoded = $line === '' ? null : json_decode($line, true);
            if (is_array($decoded) && ($mission === null || ($decoded['mission'] ?? null) === $mission)) {
                $events[] = $decoded;
            }
        }

        return $events;
    }

    /** @return array{total: int, by_agent: array<string, int>, soft_limit: int, over_soft_limit: bool, notice: string} */
    public function report(?string $mission = null): array
    {
        $byAgent = [];
        foreach ($this->events($mission) as $e) {
            $agent = (string) ($e['agent'] ?? 'unknown');
            $byAgent[$agent] = ($byAgent[$agent] ?? 0) + 1;
        }
        ksort($byAgent);
        $total = array_sum($byAgent);

        return [
            'total' => $total,
            'by_agent' => $byAgent,
            'soft_limit' => $this->policy->softDelegationLimit,
            'over_soft_limit' => $this->policy->softDelegationLimit > 0 && $total > $this->policy->softDelegationLimit,
            'notice' => "Activité locale d'orchestration uniquement : ce n'est ni un relevé de jetons ni de coût. Consultez les tableaux de bord de vos fournisseurs.",
        ];
    }

    /** Supprime les entrées plus anciennes que la rétention ; retourne le nombre d'entrées retirées. */
    public function prune(?\DateTimeImmutable $now = null): int
    {
        if ($this->ledgerPath === null || $this->policy->logRetentionDays <= 0 || !is_file($this->ledgerPath)) {
            return 0;
        }
        $limit = ($now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify("-{$this->policy->logRetentionDays} days");
        $kept = [];
        $removed = 0;
        foreach (explode("\n", (string) Fs::read($this->ledgerPath)) as $line) {
            if ($line === '') {
                continue;
            }
            $d = json_decode($line, true);
            $at = is_array($d) && isset($d['at']) ? date_create_immutable((string) $d['at']) : false;
            if ($at !== false && $at < $limit) {
                ++$removed;
                continue;
            }
            $kept[] = $line;
        }
        Fs::write($this->ledgerPath, $kept === [] ? '' : implode("\n", $kept) . "\n");

        return $removed;
    }
}
