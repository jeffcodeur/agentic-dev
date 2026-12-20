<?php

declare(strict_types=1);

namespace AgenticDev\Core\State;

use AgenticDev\Core\Tasks\TaskManager;
use AgenticDev\Project;
use AgenticDev\Support\Clock;
use AgenticDev\Support\Fs;
use AgenticDev\Support\Json;
use AgenticDev\Support\Redactor;

/** Persistance des missions dans `.agentic/missions/<id>/` : continuité entre sessions. */
final class StateManager
{
    private const ID_PATTERN = '/^[a-z0-9][a-z0-9-]{3,80}$/';

    public function __construct(private readonly Project $project)
    {
    }

    public static function newId(string $description, ?\DateTimeImmutable $now = null): string
    {
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $description);
        $slug = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9]+/', '-', $ascii === false ? '' : $ascii), '-'));
        $slug = trim(substr($slug, 0, 40), '-');

        return $now->format('Ymd-His') . '-' . ($slug === '' ? 'mission' : $slug) . '-' . bin2hex(random_bytes(2));
    }

    public function assertValidId(string $id): void
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new \InvalidArgumentException("Identifiant de mission invalide : « {$id} ».");
        }
    }

    public function missionPath(string $id, string $file = ''): string
    {
        $this->assertValidId($id);

        return $this->project->stateDir('missions/' . $id . ($file === '' ? '' : '/' . $file));
    }

    public function exists(string $id): bool
    {
        try {
            return is_file($this->missionPath($id, 'state.json'));
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    public function create(MissionState $state, TaskManager $tasks, string $brief): void
    {
        if ($this->exists($state->id)) {
            throw new \RuntimeException("La mission {$state->id} existe déjà.");
        }
        Fs::write($this->missionPath($state->id, 'brief.md'), $brief);
        Fs::write($this->missionPath($state->id, 'decisions.md'), "# Décisions — {$state->id}\n\n");
        foreach (['reports', 'artifacts', 'handoff'] as $dir) {
            Fs::write($this->missionPath($state->id, $dir . '/.gitkeep'), '');
        }
        $this->save($state, $tasks);
    }

    public function save(MissionState $state, TaskManager $tasks): void
    {
        Fs::write($this->missionPath($state->id, 'tasks.json'), Json::encode($tasks->toArray()));
        Fs::write($this->missionPath($state->id, 'state.json'), Json::encode($state->toArray()));
        $this->renderProjectState();
    }

    public function load(string $id): MissionState
    {
        $file = $this->missionPath($id, 'state.json');
        $data = Json::readFile($file);
        if ($data === []) {
            throw new \OutOfBoundsException("Mission introuvable : {$id}");
        }

        return MissionState::fromArray($data);
    }

    public function tasks(string $id, int $maxCorrectionCycles): TaskManager
    {
        return TaskManager::fromArray(Json::readFile($this->missionPath($id, 'tasks.json')), $maxCorrectionCycles);
    }

    /** @return list<MissionState> plus récentes d'abord */
    public function all(): array
    {
        $missions = [];
        foreach (glob($this->project->stateDir('missions') . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $id = basename($dir);
            if (preg_match(self::ID_PATTERN, $id) === 1 && $this->exists($id)) {
                $missions[] = $this->load($id);
            }
        }
        usort($missions, static fn (MissionState $a, MissionState $b): int => strcmp($b->createdAt . $b->id, $a->createdAt . $a->id));

        return $missions;
    }

    public function latestActive(): ?MissionState
    {
        foreach ($this->all() as $mission) {
            if ($mission->status !== MissionState::COMPLETED) {
                return $mission;
            }
        }

        return null;
    }

    public function appendDecision(string $id, string $text): void
    {
        $file = $this->missionPath($id, 'decisions.md');
        $existing = Fs::read($file) ?? "# Décisions — {$id}\n\n";
        Fs::write($file, rtrim($existing) . "\n\n- " . Clock::now() . ' — ' . Redactor::redact(trim($text)) . "\n");
    }

    public function renderProjectState(): void
    {
        $lines = ['# État du projet (Agentic Dev)', '', 'Généré automatiquement : ne pas modifier à la main.', ''];
        $missions = $this->all();
        if ($missions === []) {
            $lines[] = 'Aucune mission.';
        }
        foreach ($missions as $m) {
            $lines[] = "## {$m->id}";
            $lines[] = "- Workflow : {$m->workflow} — statut : **{$m->status}**";
            $lines[] = '- Description : ' . str_replace("\n", ' ', mb_substr($m->description, 0, 160));
            $lines[] = '- Prochaine action : ' . ($m->nextAction === '' ? '—' : $m->nextAction);
            if ($m->blockers !== []) {
                $lines[] = '- Blocages : ' . implode(' ; ', $m->blockers);
            }
            $lines[] = '';
        }
        Fs::write($this->project->stateDir('PROJECT_STATE.md'), implode("\n", $lines) . "\n");
    }
}
