<?php

declare(strict_types=1);

namespace AgenticDev\Core\Project;

use AgenticDev\Core\Orchestration\Orchestrator;
use AgenticDev\Core\State\MissionState;
use AgenticDev\Core\State\StateManager;
use AgenticDev\Core\Tasks\Task;
use AgenticDev\Support\Clock;
use AgenticDev\Support\Fs;
use AgenticDev\Support\Json;

/**
 * Transforme le découpage validé d'une mission « project » en missions « feature » indépendantes, une par module.
 *
 * - Le validateur est relancé à chaque exécution, quel que soit l'état de la phase `modules` (même close avec dérogation).
 * - Ordre strict : une mission n'est créée que lorsque les missions de TOUTES ses dépendances sont terminées.
 *   Chaque exécution crée donc la « vague » de modules débloqués ; relancer la commande crée la suivante.
 * - Idempotent : un registre (`expansion.json` de la mission mère) et un repère dans la description
 *   (`[project:<mère>/<module>]`) empêchent tout doublon, même si le registre est perdu ou si le processus s'est arrêté en route.
 * - Aucun modèle n'est lancé : on crée des missions et leur contexte.
 */
final class ModuleExpander
{
    private const MAX_REPORTED_ERRORS = 12;

    public function __construct(
        private readonly StateManager $state,
        private readonly Orchestrator $orchestrator,
        private readonly ModulesValidator $validator,
    ) {
    }

    public static function marker(string $parent, string $module): string
    {
        return "[project:{$parent}/{$module}]";
    }

    /**
     * @return array{
     *     created: list<array{module: string, mission: string}>,
     *     existing: list<array{module: string, mission: string, status: string}>,
     *     waiting: list<array{module: string, waits: list<string>}>,
     *     warnings: list<string>
     * }
     *
     * @throws \DomainException si l'expansion est refusée (phase non terminée, découpage invalide, expansion déjà en cours)
     */
    public function expand(string $parentId): array
    {
        $parent = $this->state->load($parentId);
        if ($parent->workflow !== 'project') {
            throw new \DomainException("La mission {$parentId} n'est pas une mission de projet (workflow « {$parent->workflow} »).");
        }
        if ($this->orchestrator->tasks($parentId)->get('modules')->status !== Task::DONE) {
            throw new \DomainException("La phase « modules » de {$parentId} n'est pas terminée : relisez MODULES.md puis clôturez-la avant d'étendre le projet en missions.");
        }

        $lock = @fopen($this->state->missionPath($parentId, 'expansion.lock'), 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new \DomainException("Une expansion de {$parentId} est déjà en cours.");
        }
        try {
            return $this->run($parent);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array{created: list<array{module: string, mission: string}>, existing: list<array{module: string, mission: string, status: string}>, waiting: list<array{module: string, waits: list<string>}>, warnings: list<string>} */
    private function run(MissionState $parent): array
    {
        // Toujours revalider : la phase a pu être close avec une dérogation, ou MODULES.json modifié depuis.
        $report = $this->validator->validate($parent->id);
        if (!$report->ok()) {
            $shown = array_slice($report->errors, 0, self::MAX_REPORTED_ERRORS);
            $more = count($report->errors) - count($shown);

            throw new \DomainException("MODULES.json n'est pas valide, aucune mission créée :\n- " . implode("\n- ", $shown) . ($more > 0 ? "\n- … et {$more} autre(s) erreur(s)" : ''));
        }

        $modules = [];
        foreach ($report->modules as $module) {
            $modules[$module['id']] = $module;
        }
        $ledger = $this->readLedger($parent->id);
        $result = ['created' => [], 'existing' => [], 'waiting' => [], 'warnings' => []];
        $missionOf = [];

        foreach ($report->order as $id) {
            $module = $modules[$id];
            $fingerprint = self::fingerprint($module);
            $missionId = $this->knownMission($parent->id, $id, $ledger);
            if ($missionId !== null) {
                $missionOf[$id] = $missionId;
                $entry = $ledger['modules'][$id] ?? null;
                if ($entry === null) { // registre perdu : la mission existait, on la ré-adopte
                    $ledger['modules'][$id] = ['mission' => $missionId, 'fingerprint' => $fingerprint, 'created_at' => Clock::now()];
                    $this->writeLedger($parent->id, $ledger);
                } elseif (($entry['fingerprint'] ?? '') !== $fingerprint) {
                    $result['warnings'][] = "Module « {$id} » modifié depuis la création de sa mission {$missionId} : la mission n'est pas mise à jour.";
                }
                $this->attachContext($parent->id, $missionId, $module, $this->dependencyMissions($module, $missionOf));
                $result['existing'][] = ['module' => $id, 'mission' => $missionId, 'status' => $this->state->load($missionId)->status];
                continue;
            }
            if (isset($ledger['modules'][$id])) {
                $result['warnings'][] = "Module « {$id} » : la mission {$ledger['modules'][$id]['mission']} a disparu du disque ; elle n'est pas recréée (supprimez l'entrée de expansion.json pour la recréer).";
                $result['waiting'][] = ['module' => $id, 'waits' => ['mission introuvable']];
                continue;
            }
            $waits = array_values(array_filter($module['depends_on'], fn (string $dep): bool => !isset($missionOf[$dep]) || $this->state->load($missionOf[$dep])->status !== MissionState::COMPLETED));
            if ($waits !== []) {
                $result['waiting'][] = ['module' => $id, 'waits' => $waits];
                continue;
            }

            $missionId = $this->create($parent, $module);
            $missionOf[$id] = $missionId;
            $ledger['modules'][$id] = ['mission' => $missionId, 'fingerprint' => $fingerprint, 'created_at' => Clock::now()];
            $this->writeLedger($parent->id, $ledger); // tout de suite : une interruption ne doit pas perdre le lien
            $this->attachContext($parent->id, $missionId, $module, $this->dependencyMissions($module, $missionOf));
            $this->state->appendDecision($parent->id, "Module « {$id} » : mission {$missionId} créée.");
            $result['created'][] = ['module' => $id, 'mission' => $missionId];
        }
        foreach (array_diff(array_keys($ledger['modules']), array_keys($modules)) as $removed) {
            $result['warnings'][] = "Module « {$removed} » absent de MODULES.json mais sa mission {$ledger['modules'][$removed]['mission']} existe : elle reste en place.";
        }

        return $result;
    }

    /** @param array<string, mixed> $module */
    private function create(MissionState $parent, array $module): string
    {
        $description = sprintf('Module « %s » %s — %s', $module['title'], self::marker($parent->id, $module['id']), $module['goal']);
        $flags = [];
        if ($module['security']['effective']) {
            $flags['security_sensitive'] = true; // jamais `false` : le drapeau issu de la description ne doit pas être écrasé
        }

        return $this->orchestrator->start('feature', $description, [
            'light' => true,
            'justification' => "Analyse et architecture réalisées au niveau du projet (mission {$parent->id}, module {$module['id']}).",
            'flags' => $flags,
        ])->id;
    }

    /**
     * Mission déjà créée pour ce module : d'abord le registre, sinon le repère de la description (reprise après interruption).
     *
     * @param array{modules: array<string, array<string, string>>} $ledger
     */
    private function knownMission(string $parent, string $module, array $ledger): ?string
    {
        $recorded = $ledger['modules'][$module]['mission'] ?? null;
        if (is_string($recorded) && $this->state->exists($recorded)) {
            return $recorded;
        }
        if ($recorded !== null) {
            return null;
        }
        $marker = self::marker($parent, $module);
        foreach ($this->state->all() as $mission) {
            if ($mission->workflow === 'feature' && str_contains($mission->description, $marker)) {
                return $mission->id;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed>  $module
     * @param array<string, string> $missionOf
     *
     * @return array<string, string> module → mission, pour les dépendances connues
     */
    private function dependencyMissions(array $module, array $missionOf): array
    {
        return array_intersect_key($missionOf, array_flip($module['depends_on']));
    }

    /**
     * Écrit module.json et la section « Contexte projet » du brief ; sans effet si c'est déjà fait.
     *
     * @param array<string, mixed>  $module
     * @param array<string, string> $dependencies
     */
    private function attachContext(string $parent, string $mission, array $module, array $dependencies): void
    {
        $brief = Fs::read($this->state->missionPath($mission, 'brief.md')) ?? '';
        if (str_contains($brief, '## Contexte projet (module')) {
            return;
        }
        Fs::write($this->state->missionPath($mission, 'module.json'), Json::encode(['parent' => $parent, 'module' => $module, 'dependencies' => $dependencies, 'created_at' => Clock::now()]));
        $base = ".agentic/missions/{$parent}";
        $lines = [
            "## Contexte projet (module « {$module['id']} »)",
            '',
            "Mission mère : `{$parent}` (workflow project). Détail du module : `module.json` dans ce dossier.",
            "Analyse et architecture sont faites au niveau du projet : partez de `{$base}/ARCHITECTURE.md` et des exigences ci-dessous dans `{$base}/PRD.md` ; ne relisez pas le cahier des charges.",
            '',
            "**Objectif** : {$module['goal']}",
            '',
            '**Exigences couvertes** : ' . implode(', ', $module['requirements']),
            '',
            "**Critères d'acceptation** :",
            ...array_map(static fn (string $c): string => "- {$c}", $module['acceptance_criteria']),
            '',
            '**Zone de fichiers prévue** (indicative, non contraignante) :',
            ...array_map(static fn (string $p): string => "- `{$p}`", $module['files_scope']),
            '',
            '**Dépendances** : ' . ($dependencies === [] ? 'aucune' : implode(', ', array_map(static fn (string $m, string $mission): string => "{$m} (mission `{$mission}`, terminée)", array_keys($dependencies), $dependencies))),
            '',
            sprintf('**Sécurité** : déclaré %s, effectif %s (verdict %s).', $module['security']['declared'] ? 'sensible' : 'non sensible', $module['security']['effective'] ? 'sensible' : 'non sensible', $module['security']['verdict']),
        ];
        Fs::write($this->state->missionPath($mission, 'brief.md'), rtrim($brief) . "\n\n" . implode("\n", $lines) . "\n");
        $this->state->appendDecision($mission, "Mission issue du module « {$module['id']} » du projet {$parent}.");
    }

    /** @param array<string, mixed> $module */
    private static function fingerprint(array $module): string
    {
        return hash('sha256', json_encode([$module['id'], $module['title'], $module['goal'], $module['depends_on'], $module['files_scope'], $module['acceptance_criteria'], $module['requirements'], $module['security']['declared'], $module['workflow']], JSON_THROW_ON_ERROR));
    }

    /** @return array{modules: array<string, array<string, string>>} */
    private function readLedger(string $parent): array
    {
        $data = Json::readFile($this->state->missionPath($parent, 'expansion.json'));
        $modules = is_array($data['modules'] ?? null) ? $data['modules'] : [];

        return ['modules' => array_filter($modules, static fn (mixed $e): bool => is_array($e) && is_string($e['mission'] ?? null))];
    }

    /** @param array{modules: array<string, array<string, string>>} $ledger */
    private function writeLedger(string $parent, array $ledger): void
    {
        Fs::write($this->state->missionPath($parent, 'expansion.json'), Json::encode(['schema' => 1] + $ledger));
    }
}
