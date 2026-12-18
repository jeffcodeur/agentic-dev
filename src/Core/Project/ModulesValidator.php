<?php

declare(strict_types=1);

namespace AgenticDev\Core\Project;

use AgenticDev\Core\Security\SecurityRisk;
use AgenticDev\Core\State\StateManager;

/**
 * Contrat de MODULES.json et validateur déterministe (PHP seul, aucun modèle).
 *
 * Un agent écrit le découpage ; ce validateur décide s'il est cohérent. Contrat (schema 1) :
 *
 *   { "schema": 1, "modules": [ {
 *       "id": "catalog",                          // a-z, 0-9, « - » ; unique
 *       "title": "Catalogue produits",
 *       "goal": "Gérer les produits et leurs stocks…",
 *       "depends_on": ["accounts"],               // facultatif ; ids existants, sans cycle
 *       "files_scope": ["src/Catalog/**"],         // zones de fichiers, relatives, ancrées dans un dossier
 *       "acceptance_criteria": ["…"],              // vérifiables (≥ 15 caractères)
 *       "requirements": ["REQ-001"],               // identifiants du PRD couverts
 *       "security_sensitive": false,               // décision explicite ; SecurityRisk peut la durcir, jamais l'assouplir
 *       "workflow": "feature"                      // facultatif
 *   } ] }
 *
 * Règles croisées : tous les REQ du PRD sont couverts ; aucun REQ inconnu ; deux modules indépendants ne se partagent
 * aucun fichier ; chaque module apparaît dans MODULES.md (la version lisible ne contredit pas le JSON).
 */
final class ModulesValidator
{
    public const MAX_BYTES = 1048576;
    public const MAX_MODULES = 50;
    public const MAX_SCOPES = 20;
    public const MAX_CRITERIA = 20;
    public const MIN_CRITERION = 15;
    public const SCHEMA = 1;

    private const MODULE_KEYS = ['id', 'title', 'goal', 'depends_on', 'files_scope', 'acceptance_criteria', 'requirements', 'security_sensitive', 'workflow'];
    private const REQUIRED_KEYS = ['id', 'title', 'goal', 'files_scope', 'acceptance_criteria', 'requirements', 'security_sensitive'];

    /** @param list<string> $workflows identifiants de workflow autorisés pour un module */
    public function __construct(
        private readonly StateManager $state,
        private readonly SecurityRisk $risk,
        private readonly array $workflows = ['feature'],
    ) {
    }

    public function validate(string $missionId): ModulesReport
    {
        $json = $this->locate($missionId, 'MODULES.json');
        if ($json === null) {
            return new ModulesReport(['MODULES.json absent (ni à la racine de la mission ni dans artifacts/)']);
        }
        $size = @filesize($json);
        if ($size === false || $size > self::MAX_BYTES) {
            return new ModulesReport(['MODULES.json illisible ou trop volumineux (maximum ' . intdiv(self::MAX_BYTES, 1024) . ' Ko)']);
        }
        $raw = (string) @file_get_contents($json);
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
        if (trim($raw) === '') {
            return new ModulesReport(['MODULES.json est vide']);
        }
        try {
            $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return new ModulesReport(['MODULES.json n\'est pas du JSON valide : ' . $e->getMessage()]);
        }

        $prd = $this->locate($missionId, 'PRD.md');
        $prdRequirements = $prd === null ? null : self::requirementsIn((string) @file_get_contents($prd, false, null, 0, 2 * self::MAX_BYTES));
        $view = $this->locate($missionId, 'MODULES.md');

        return $this->validateData($data, $prdRequirements, $view === null ? null : (string) @file_get_contents($view, false, null, 0, 2 * self::MAX_BYTES));
    }

    /**
     * @param list<string>|null $prdRequirements identifiants REQ du PRD ; null = PRD introuvable
     * @param string|null       $humanView       contenu de MODULES.md ; null = non vérifié
     */
    public function validateData(mixed $data, ?array $prdRequirements, ?string $humanView = null): ModulesReport
    {
        $errors = [];
        $warnings = [];
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            return new ModulesReport(['racine : objet attendu, {"schema": 1, "modules": [ … ]}']);
        }
        foreach (array_diff(array_keys($data), ['schema', 'modules']) as $unknown) {
            $errors[] = 'racine : clé inconnue « ' . self::show($unknown) . ' » (schema, modules)';
        }
        if (($data['schema'] ?? null) !== self::SCHEMA) {
            $errors[] = 'racine : "schema" doit valoir ' . self::SCHEMA;
        }
        $list = $data['modules'] ?? null;
        if (!is_array($list) || !array_is_list($list) || $list === []) {
            return new ModulesReport([...$errors, 'racine : "modules" doit être une liste non vide']);
        }
        if (count($list) > self::MAX_MODULES) {
            return new ModulesReport([...$errors, sprintf('%d modules : maximum %d (regroupez ou découpez le projet en plusieurs missions)', count($list), self::MAX_MODULES)]);
        }

        $modules = [];
        $seen = [];
        foreach ($list as $index => $raw) {
            $label = 'module #' . ($index + 1);
            if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
                $errors[] = "{$label} : objet attendu";
                continue;
            }
            $id = $raw['id'] ?? null;
            if (is_string($id) && preg_match('/^[a-z][a-z0-9-]{1,40}$/', $id) === 1) {
                $label = "module « {$id} »";
                if (isset($seen[$id])) {
                    $errors[] = "{$label} : identifiant en double";
                    continue;
                }
                $seen[$id] = true;
            } else {
                $errors[] = "{$label} : \"id\" invalide (a-z, 0-9 et « - », 2 à 41 caractères, commence par une lettre)";
                $id = null;
            }
            $module = $this->module($label, $raw, $errors);
            if ($module !== null && $id !== null) {
                $modules[$id] = ['id' => $id] + $module;
            }
        }

        $known = array_keys($seen);
        foreach ($modules as $id => $m) {
            foreach ($m['depends_on'] as $dep) {
                if ($dep === $id) {
                    $errors[] = "module « {$id} » : dépend de lui-même";
                } elseif (!isset($seen[$dep])) {
                    $errors[] = "module « {$id} » : dépendance inconnue « {$dep} »";
                }
            }
        }
        $order = $this->order($modules, $errors);

        $this->requirements($modules, $prdRequirements, $errors);
        $this->overlaps($modules, $order !== [], $errors);
        if ($humanView !== null) {
            foreach ($known as $id) {
                if (!str_contains($humanView, $id)) {
                    $errors[] = "MODULES.md ne mentionne pas le module « {$id} » : la version lisible doit refléter MODULES.json";
                }
            }
        }

        $out = [];
        foreach ($modules as $id => $m) {
            $out[] = $this->withSecurity($m, $warnings);
        }

        return new ModulesReport($errors, $warnings, $errors === [] ? $out : [], $errors === [] ? $order : []);
    }

    /** @return list<string> identifiants REQ-xxx distincts, triés */
    public static function requirementsIn(string $text): array
    {
        preg_match_all('/\bREQ-\d{1,4}\b/', $text, $m);
        $ids = array_values(array_unique($m[0]));
        sort($ids, SORT_NATURAL);

        return $ids;
    }

    /**
     * @param array<mixed> $raw
     * @param list<string> $errors
     *
     * @return array{title: string, goal: string, depends_on: list<string>, files_scope: list<string>, acceptance_criteria: list<string>, requirements: list<string>, security_sensitive: bool, workflow: string}|null
     */
    private function module(string $label, array $raw, array &$errors): ?array
    {
        $before = count($errors);
        foreach (array_diff(array_keys($raw), self::MODULE_KEYS) as $unknown) {
            $errors[] = "{$label} : clé inconnue « " . self::show($unknown) . ' » (' . implode(', ', self::MODULE_KEYS) . ')';
        }
        foreach (self::REQUIRED_KEYS as $key) {
            if (!array_key_exists($key, $raw)) {
                $errors[] = "{$label} : \"{$key}\" manquant";
            }
        }
        $title = self::text($raw['title'] ?? null, 3, 120);
        $goal = self::text($raw['goal'] ?? null, 10, 500);
        if (array_key_exists('title', $raw) && $title === null) {
            $errors[] = "{$label} : \"title\" doit être un texte de 3 à 120 caractères";
        }
        if (array_key_exists('goal', $raw) && $goal === null) {
            $errors[] = "{$label} : \"goal\" doit être un texte de 10 à 500 caractères";
        }
        if (array_key_exists('security_sensitive', $raw) && !is_bool($raw['security_sensitive'])) {
            $errors[] = "{$label} : \"security_sensitive\" doit être true ou false (décision explicite)";
        }
        $workflow = $raw['workflow'] ?? 'feature';
        if (!is_string($workflow) || !in_array($workflow, $this->workflows, true)) {
            $errors[] = "{$label} : \"workflow\" doit être l'un de : " . implode(', ', $this->workflows);
            $workflow = 'feature';
        }
        $depends = $this->strings($label, 'depends_on', $raw['depends_on'] ?? [], $errors, 0, 50, '/^[a-z][a-z0-9-]{1,40}$/');
        $scope = $this->strings($label, 'files_scope', $raw['files_scope'] ?? null, $errors, 1, self::MAX_SCOPES);
        foreach ($scope as $pattern) {
            $problem = self::scopeProblem($pattern);
            if ($problem !== null) {
                $errors[] = "{$label} : files_scope « " . self::show($pattern) . " » {$problem}";
            }
        }
        $criteria = $this->strings($label, 'acceptance_criteria', $raw['acceptance_criteria'] ?? null, $errors, 1, self::MAX_CRITERIA);
        foreach ($criteria as $criterion) {
            $length = mb_strlen(trim($criterion));
            if ($length < self::MIN_CRITERION || $length > 300) {
                $errors[] = "{$label} : critère d'acceptation « " . mb_substr(self::show($criterion), 0, 40) . ' » : ' . self::MIN_CRITERION . ' à 300 caractères, vérifiable';
            }
        }
        if (count(array_unique(array_map(static fn (string $c): string => mb_strtolower(trim($c)), $criteria))) !== count($criteria)) {
            $errors[] = "{$label} : critères d'acceptation en double";
        }
        $reqs = $this->strings($label, 'requirements', $raw['requirements'] ?? null, $errors, 1, 100, '/^REQ-\d{1,4}$/');

        if (count($errors) > $before || $title === null || $goal === null) {
            return null;
        }

        return [
            'title' => $title,
            'goal' => $goal,
            'depends_on' => $depends,
            'files_scope' => array_map(static fn (string $p): string => (string) preg_replace('#^(\./)+#', '', $p), $scope),
            'acceptance_criteria' => array_map('trim', $criteria),
            'requirements' => $reqs,
            'security_sensitive' => (bool) $raw['security_sensitive'],
            'workflow' => $workflow,
        ];
    }

    /**
     * Liste de chaînes sans doublon, entre $min et $max éléments, chacune conforme à $pattern si fourni.
     *
     * @param list<string> $errors
     *
     * @return list<string>
     */
    private function strings(string $label, string $key, mixed $value, array &$errors, int $min, int $max, ?string $pattern = null): array
    {
        if ($value === null) {
            return []; // « manquant » déjà signalé par module()
        }
        if (!is_array($value) || !array_is_list($value)) {
            $errors[] = "{$label} : \"{$key}\" doit être une liste de textes";

            return [];
        }
        if (count($value) < $min || count($value) > $max) {
            $errors[] = "{$label} : \"{$key}\" doit contenir entre {$min} et {$max} éléments";
        }
        $out = [];
        foreach ($value as $item) {
            if (!is_string($item) || trim($item) === '' || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $item) === 1) {
                $errors[] = "{$label} : \"{$key}\" ne contient que des textes non vides";
                continue;
            }
            if ($pattern !== null && preg_match($pattern, $item) !== 1) {
                $errors[] = "{$label} : \"{$key}\" : valeur « " . self::show($item) . ' » invalide';
                continue;
            }
            if (in_array($item, $out, true)) {
                $errors[] = "{$label} : \"{$key}\" : « " . self::show($item) . ' » en double';
                continue;
            }
            $out[] = $item;
        }

        return $out;
    }

    /**
     * @param array<string, array<string, mixed>> $modules
     * @param list<string>                        $errors
     *
     * @return list<string> ordre topologique (stable) ; vide si un cycle empêche de l'établir
     */
    private function order(array $modules, array &$errors): array
    {
        $deps = [];
        foreach ($modules as $id => $m) {
            $deps[$id] = array_values(array_filter($m['depends_on'], static fn (string $d): bool => $d !== $id && isset($modules[$d])));
        }
        $order = [];
        $remaining = $deps;
        while ($remaining !== []) {
            $progress = false;
            foreach ($remaining as $id => $needs) {
                if (array_diff($needs, $order) === []) {
                    $order[] = $id;
                    unset($remaining[$id]);
                    $progress = true;
                }
            }
            if (!$progress) {
                $blocking = static fn (string $id): ?string => array_values(array_diff($remaining[$id], $order))[0] ?? null;
                $path = [(string) array_key_first($remaining)];
                for ($next = $blocking($path[0]); $next !== null && !in_array($next, $path, true); $next = $blocking($next)) {
                    $path[] = $next;
                }
                $cycle = array_slice($path, (int) array_search($next, $path, true));
                $errors[] = 'dépendances circulaires : ' . implode(' → ', [...$cycle, (string) $next]);

                return [];
            }
        }

        return $order;
    }

    /**
     * @param array<string, array<string, mixed>> $modules
     * @param list<string>|null                   $prd
     * @param list<string>                        $errors
     */
    private function requirements(array $modules, ?array $prd, array &$errors): void
    {
        if ($prd === null) {
            $errors[] = 'PRD.md introuvable : impossible de vérifier la couverture des exigences';

            return;
        }
        if ($prd === []) {
            $errors[] = 'PRD.md ne définit aucun identifiant REQ-xxx : numérotez les exigences (REQ-001…) avant de découper';

            return;
        }
        $covered = [];
        foreach ($modules as $id => $m) {
            foreach ($m['requirements'] as $req) {
                $covered[$req] = true;
                if (!in_array($req, $prd, true)) {
                    $errors[] = "module « {$id} » : {$req} n'existe pas dans PRD.md";
                }
            }
        }
        $missing = array_values(array_filter($prd, static fn (string $r): bool => !isset($covered[$r])));
        if ($missing !== []) {
            $errors[] = 'exigences du PRD couvertes par aucun module : ' . implode(', ', array_slice($missing, 0, 20)) . (count($missing) > 20 ? ', …' : '');
        }
    }

    /**
     * Deux modules sans lien de dépendance (même indirect) ne doivent pas modifier les mêmes fichiers.
     *
     * @param array<string, array<string, mixed>> $modules
     * @param list<string>                        $errors
     */
    private function overlaps(array $modules, bool $acyclic, array &$errors): void
    {
        $ancestors = [];
        foreach ($modules as $id => $_) {
            $ancestors[$id] = $acyclic ? $this->closure($id, $modules) : [];
        }
        $ids = array_keys($modules);
        foreach ($ids as $i => $a) {
            foreach (array_slice($ids, $i + 1) as $b) {
                if ($acyclic && (in_array($b, $ancestors[$a], true) || in_array($a, $ancestors[$b], true))) {
                    continue; // exécutés l'un après l'autre : partager des fichiers est possible
                }
                foreach ($modules[$a]['files_scope'] as $sa) {
                    foreach ($modules[$b]['files_scope'] as $sb) {
                        if (self::scopesOverlap($sa, $sb)) {
                            $errors[] = "modules « {$a} » et « {$b} » indépendants mais leurs zones se chevauchent (« {$sa} » / « {$sb} ») : déclarez une dépendance ou séparez les zones";
                            continue 3;
                        }
                    }
                }
            }
        }
    }

    /**
     * @param array<string, array<string, mixed>> $modules
     *
     * @return list<string>
     */
    private function closure(string $id, array $modules): array
    {
        $all = [];
        $stack = $modules[$id]['depends_on'];
        while ($stack !== []) {
            $dep = array_pop($stack);
            if (isset($modules[$dep]) && !in_array($dep, $all, true)) {
                $all[] = $dep;
                array_push($stack, ...$modules[$dep]['depends_on']);
            }
        }

        return $all;
    }

    /**
     * Le drapeau effectif ne peut que durcir la décision de l'agent : `security_sensitive=false` ne contourne pas SecurityRisk.
     *
     * @param array<string, mixed> $m
     * @param list<string>         $warnings
     *
     * @return array<string, mixed>
     */
    private function withSecurity(array $m, array &$warnings): array
    {
        $assessment = $this->risk->assess(
            ['titre' => $m['title'], 'objectif' => $m['goal'], 'critères' => implode("\n", $m['acceptance_criteria'])],
            array_map(static fn (string $p): string => str_replace(['*', '?'], '', $p), $m['files_scope']),
        );
        $effective = $m['security_sensitive'] || $assessment->demandsSecurity();
        if (!$m['security_sensitive'] && $assessment->demandsSecurity()) {
            $warnings[] = sprintf('module « %s » déclaré non sensible, traité comme sensible (%s) : %s', $m['id'], $assessment->level, $assessment->reasons[0] ?? 'raison non précisée');
        }
        $m['security'] = ['declared' => $m['security_sensitive'], 'effective' => $effective, 'verdict' => $assessment->level, 'reasons' => $assessment->reasons];
        unset($m['security_sensitive']);

        return $m;
    }

    /** @return string|null problème de la zone, ou null si elle est acceptable */
    public static function scopeProblem(string $pattern): ?string
    {
        if (mb_strlen($pattern) > 200) {
            return 'est trop longue';
        }
        $path = (string) preg_replace('#^(\./)+#', '', $pattern);
        if (preg_match('#^[A-Za-z0-9_.\-/*?@+]+$#', $path) !== 1) {
            return 'contient des caractères non autorisés (lettres, chiffres, _ . - / * ?)';
        }
        if (str_starts_with($path, '/')) {
            return 'doit être relative au projet';
        }
        $segments = explode('/', rtrim($path, '/'));
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return 'contient un segment vide, « . » ou « .. »';
            }
        }
        if (strpbrk($segments[0], '*?') !== false) {
            return 'doit commencer par un dossier ou un fichier précis (pas de joker en premier segment)';
        }

        return null;
    }

    /** Vrai si un même chemin peut satisfaire les deux zones (le plus court est supposé pouvoir être un dossier). */
    public static function scopesOverlap(string $a, string $b): bool
    {
        $sa = explode('/', rtrim((string) preg_replace('#^(\./)+#', '', $a), '/'));
        $sb = explode('/', rtrim((string) preg_replace('#^(\./)+#', '', $b), '/'));
        for ($i = 0, $n = min(count($sa), count($sb)); $i < $n; ++$i) {
            if ($sa[$i] === '**' || $sb[$i] === '**') {
                return true;
            }
            if ($sa[$i] !== $sb[$i] && !fnmatch($sa[$i], $sb[$i]) && !fnmatch($sb[$i], $sa[$i])) {
                return false;
            }
        }

        return true;
    }

    private static function text(mixed $value, int $min, int $max): ?string
    {
        if (!is_string($value) || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value) === 1) {
            return null;
        }
        $length = mb_strlen(trim($value));

        return $length >= $min && $length <= $max ? trim($value) : null;
    }

    private static function show(mixed $value): string
    {
        return mb_substr(is_scalar($value) ? (string) preg_replace('/[\x00-\x1F]+/', ' ', (string) $value) : gettype($value), 0, 60);
    }

    private function locate(string $missionId, string $file): ?string
    {
        foreach ([$file, 'artifacts/' . $file] as $relative) {
            $path = $this->state->missionPath($missionId, $relative);
            if (is_file($path) && !is_link($path)) {
                return $path;
            }
        }

        return null;
    }
}
