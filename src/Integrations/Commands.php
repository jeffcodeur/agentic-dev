<?php

declare(strict_types=1);

namespace AgenticDev\Integrations;

/**
 * Commandes slash communes, rédigées une seule fois ; chaque intégration les adapte à son format.
 * Elles ne pilotent pas l'interface de l'outil : elles font exécuter la CLI et suivre ses instructions.
 */
final class Commands
{
    /**
     * @return array<string, array{description: string, body: string, takesArguments: bool}>
     */
    public static function all(): array
    {
        $follow = "Lis la sortie : elle indique la mission et les tâches à traiter. Pour chaque tâche, délègue à l'agent indiqué en lui transmettant les lignes « Lire » et « Écrire », "
            . 'marque son démarrage et sa fin avec `vendor/bin/agentic task <mission> <tâche> --status …`, '
            . "et ne passe à la suite qu'une fois la tâche clôturée avec un résumé vérifiable. "
            . 'Les tâches de code, de QA et de validation exigent des preuves : lance `vendor/bin/agentic verify <mission> <tâche>` avant de les clôturer. '
            . 'Si QA ou revue trouve des défauts, `vendor/bin/agentic reject <mission> <phase> --target <tâche> --reason "…"` renvoie le travail au développeur (2 retours au plus, puis décision humaine).';

        return [
            'agentic-feature' => [
                'description' => 'Démarre une mission de fonctionnalité (analyse → conception → code → QA → revue)',
                'takesArguments' => true,
                'body' => "Crée la mission avec la description fournie :\n\n`vendor/bin/agentic feature \"<description>\"`\n\n"
                    . "Petit changement (quelques fichiers, aucune règle métier ambiguë, ni schéma de base, ni authentification, droits, paiement ou données personnelles) : "
                    . "ajoute `--light --justification=\"…\"` pour sauter l'analyse et l'architecture, et dis-le à l'utilisateur. Dans le doute, garde le parcours complet.\n\n{$follow}",
            ],
            'agentic-bugfix' => [
                'description' => 'Démarre une mission de correction de bug',
                'takesArguments' => true,
                'body' => "Crée la mission avec la description du bug fournie :\n\n`vendor/bin/agentic bugfix \"<description>\"`\n\n{$follow}",
            ],
            'agentic-audit' => [
                'description' => 'Audit en lecture seule du projet (code, dépendances, sécurité, tests)',
                'takesArguments' => false,
                'body' => "Lance l'audit :\n\n`vendor/bin/agentic audit`\n\n{$follow}\nL'audit est en lecture seule : ne modifie aucun fichier du projet.",
            ],
            'agentic-resume' => [
                'description' => 'Reprend une mission interrompue sans refaire le travail terminé',
                'takesArguments' => true,
                'body' => "Reprends la mission (identifiant fourni, sinon la dernière active) :\n\n`vendor/bin/agentic resume [<mission>]`\n\nNe refais jamais une tâche déjà terminée. {$follow}",
            ],
            'agentic-status' => [
                'description' => "Affiche l'état des missions et la prochaine action",
                'takesArguments' => false,
                'body' => "Exécute `vendor/bin/agentic status` et résume l'état : missions actives, tâches bloquées, prochaine action.",
            ],
        ];
    }
}
