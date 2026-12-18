<?php

declare(strict_types=1);

namespace AgenticDev\Core\Project;

use AgenticDev\Core\State\StateManager;
use AgenticDev\Support\Clock;
use AgenticDev\Support\Fs;
use AgenticDev\Support\Json;

/**
 * Écrit le cahier des charges dans `.agentic/missions/<id>/spec/` :
 *  - SPEC.md : le texte nettoyé (secrets masqués), source de vérité de la phase d'analyse seulement ;
 *  - OUTLINE.md : plan (titres + lignes) pour lire une section sans relire tout le fichier ;
 *  - meta.json : taille, empreinte, date, nom du fichier source.
 * Ajoute au brief les règles de lecture par phase : chaque agent part des livrables précédents.
 */
final class SpecStore
{
    private const MAX_OUTLINE = 200;

    public function __construct(private readonly StateManager $state)
    {
    }

    public function store(string $missionId, ProjectSpec $spec): void
    {
        $this->state->assertValidId($missionId);
        Fs::write($this->state->missionPath($missionId, 'spec/SPEC.md'), $spec->text);
        Fs::write($this->state->missionPath($missionId, 'spec/OUTLINE.md'), $this->outline($spec));
        Fs::write($this->state->missionPath($missionId, 'spec/meta.json'), Json::encode([
            'source' => $spec->source,
            'bytes' => $spec->bytes,
            'words' => $spec->words,
            'lines' => $spec->lines,
            'sha256' => hash('sha256', $spec->text),
            'secrets_masked' => $spec->secretsMasked,
            'stored_at' => Clock::now(),
        ]));
        $brief = Fs::read($this->state->missionPath($missionId, 'brief.md')) ?? '';
        Fs::write($this->state->missionPath($missionId, 'brief.md'), rtrim($brief) . "\n\n" . $this->briefSection($spec) . "\n" . ModulesContract::briefSection());
        $this->state->appendDecision($missionId, sprintf(
            'Cahier des charges enregistré (%s, %d mots, %d lignes)%s.',
            $spec->source,
            $spec->words,
            $spec->lines,
            $spec->secretsMasked ? ' ; des secrets probables ont été masqués' : '',
        ));
    }

    private function outline(ProjectSpec $spec): string
    {
        $lines = ['# Plan du cahier des charges', '', "Fichier : `spec/SPEC.md` ({$spec->lines} lignes). Lisez une section en visant sa plage de lignes.", ''];
        $headings = $spec->headings();
        if ($headings === []) {
            $lines[] = 'Aucun titre détecté : lisez le fichier par blocs de 200 lignes.';
        }
        foreach (array_slice($headings, 0, self::MAX_OUTLINE) as $h) {
            $lines[] = sprintf('%s- L%d — %s', str_repeat('  ', $h['level'] - 1), $h['line'], $h['title']);
        }
        if (count($headings) > self::MAX_OUTLINE) {
            $lines[] = sprintf('… %d titres supplémentaires non listés.', count($headings) - self::MAX_OUTLINE);
        }

        return implode("\n", $lines) . "\n";
    }

    private function briefSection(ProjectSpec $spec): string
    {
        return implode("\n", [
            '## Cahier des charges',
            '',
            sprintf('Stocké dans `spec/SPEC.md` (%d mots, %d lignes) ; plan dans `spec/OUTLINE.md`. Ne jamais modifier SPEC.md.', $spec->words, $spec->lines),
            '',
            '## Règles de lecture (économie de tokens)',
            '',
            '| Phase | Lit | Ne relit pas |',
            '|---|---|---|',
            '| analysis | `spec/SPEC.md` en entier (une seule fois) | — |',
            '| architecture | `PRD.md`, `BUSINESS_RULES.md`, `OPEN_QUESTIONS.md` | `SPEC.md` (sauf la section citée par la traçabilité du PRD, via `spec/OUTLINE.md`) |',
            '| modules | `ARCHITECTURE.md`, `PRD.md` | `SPEC.md` |',
            '| final | `MODULES.md` et les rapports | `SPEC.md` |',
            '',
            'Chaque exigence du PRD porte un identifiant (`REQ-001`…) et renvoie à sa section du cahier des charges : les phases suivantes citent ces identifiants au lieu de relire la source.',
        ]) . "\n";
    }
}
