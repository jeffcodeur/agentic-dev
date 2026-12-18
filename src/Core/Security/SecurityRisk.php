<?php

declare(strict_types=1);

namespace AgenticDev\Core\Security;

use AgenticDev\Core\Approval\ApprovalManager;

/**
 * Évaluateur unique du risque de sécurité : même vocabulaire pour une description de mission, des livrables texte
 * (analyse, architecture, plan…) et des chemins de fichiers. Déterministe, sans appel de modèle.
 *
 * Règle centrale : l'absence d'information n'est jamais une absence de risque.
 * - un terme à risque dans un texte → `required`, sauf s'il est explicitement écarté (« pas de paiement », section
 *   « hors périmètre ») : la mention est alors seulement tracée ;
 * - un terme à risque dans une phrase incertaine (« éventuellement », « à définir », « ? ») → `unknown` ;
 * - des chemins impossibles à déterminer (`null`), ou aucune information du tout → `unknown` ;
 * - un chemin sensible (règles du projet et des adaptateurs, infrastructure, catégories de risque) → `required`.
 *
 * Limite assumée : une mention affirmative (« le projet utilise déjà Stripe ») reste `required` ; mieux vaut un faux
 * positif qu'un faux négatif. L'évaluation lexicale ne remplace pas la revue du Security Engineer.
 */
final class SecurityRisk
{
    /** Catégories de risque, communes aux textes et aux chemins. Motifs insensibles à la casse, bornés par des mots. */
    private const CATEGORIES = [
        'authentification' => '(?:auth(?:entification|entication|entifi\w*|enticat\w*|n)?|login|log-in|sign[- ]?in|connexion(?!s? (?:à|a|au|aux) (?:la |le |l\'|une |un |des )?(?:base|bdd|db|mysql|mariadb|postgres\w*|sqlite|redis|mongo\w*))|se connecter|sso|oauth\d?|openid|saml|jwt|2fa|mfa|otp|mot de passe|mots de passe|mdp|passwords?|passw\w*|identifiants?|credentials?|session fixation|session hijack\w*|sessions? (?:utilisateurs?|authentifi\w*|id|cookies?|tokens?|expir\w*)|(?:gestion|expiration) (?:de la |des |de )?sessions?|cookies?|tokens?|jetons?|api[- ]?keys?|cl[ée]s? d\'api)',
        'autorisation' => '(?:permissions?|droits? d\'acc[èe]s|autoris\w+|authoris\w+|authoriz\w*|authz|r[ôo]les?|rbac|acl|polic(?:y|ies)|politiques? d\'acc[èe]s|voters?|tenants?|multi-?tenants?|ownership|idor|admin\w*)',
        'paiement' => '(?:paiements?|payments?|payer|paypal|stripe|adyen|mollie|checkout|carte (?:bancaire|de cr[ée]dit)|credit card|iban|virements?|facturation|billing|invoices?|factures?|transactions? (?:financi[èe]res?|bancaires?)|financial transactions?|wallets?|portefeuilles?|remboursements?|refunds?|abonnements?|subscriptions?|paie|salaires?)',
        'fichiers' => '(?:uploads?|upload\w+|t[ée]l[ée]vers\w+|t[ée]l[ée]chargements?|downloads?|pi[èe]ces? jointes?|attachments?|multipart|fichiers? (?:envoy|d[ée]pos|import|upload|joint)\w*|(?:envoi|d[ée]p[ôo]t|import) de fichiers?)',
        'données personnelles' => '(?:donn[ée]es? (?:personnelles?|sensibles?|de sant[ée])|informations? personnelles?|personal data|pii|rgpd|gdpr|privacy|vie priv[ée]e|kyc|health (?:data|records?)|m[ée]dical\w*|e-?mails?|courriels?|t[ée]l[ée]phones?|phone|sms|date de naissance|passeports?|biom[ée]tri\w*|nationalit[ée])',
        'secrets et cryptographie' => '(?:secrets?|chiffr\w+|encrypt\w*|crypt\w*|hash(?:age|ing)?|signatures? (?:num[ée]rique|[ée]lectronique|digitale|de webhooks?|de requ[êe]tes?)|(?:digital|electronic|webhook|hmac) signatures?|hmac|certificats?|certificates?|cl[ée]s? priv[ée]es?|private keys?)',
        'exposition' => '(?:webhooks?|api publique|public api|ssrf|open redirect|csrf|cors|xss|injections? (?:sql|nosql|ldap|xss|html|de commandes?|de code|command|code)|(?:sql|command|code|ldap|nosql) injections?|sqli|sanitiz\w+|sanitis\w+|firewall|pare-feu|rate[- ]limit\w*|throttl\w+)',
    ];

    /** Termes propres aux chemins de fichiers (composants d'une application, pas des mots d'un cahier des charges). */
    private const PATH_EXTRAS = '(?:middlewares?|guards?|voters?|securit\w*|firewall|fortify|sanctum|passport|jetstream|policy|policies)';

    private const INFRA = '#^(routes/|config/|migrations?/|database/|\.github/|docker|composer\.(json|lock)$|package(-lock)?\.json$|\.env|\.htaccess|nginx|makefile|bootstrap/)#i';

    /** Écarte un terme : marqueur dans la même proposition, au plus MAX_NEGATION_WORDS mots avant le terme. */
    private const NEGATION_BEFORE = '/(?:\bpas\s+(?:de|d\')|\bsans\b(?!\s+doute)|\baucune?\b|\bwithout\b|\bno\b|\bnot\s+(?:include|needed|required)|n\'inclut\s+pas|ne\s+(?:g[èe]re|traite|couvre)\s+pas)/iu';

    private const MAX_NEGATION_WORDS = 6;

    /** Écarte la proposition qui le contient (pas la phrase entière). */
    private const NEGATION_SCOPE = '/hors\s+(?:du\s+)?(?:p[ée]rim[èe]tre|scope)|out\s+of\s+scope|not\s+in\s+scope|non\s+concern[ée]|ne\s+concerne\s+pas|n\'est\s+pas\s+concern[ée]|non[- ]objectifs?/iu';

    /** Exclusion en tête de proposition (« Hors périmètre : paiement, wallet ») : vaut jusqu'au prochain « mais ». */
    private const LEADING_SCOPE = '/^\W*(?:hors\s+(?:du\s+)?(?:p[ée]rim[èe]tre|scope)|out\s+of\s+scope|not\s+in\s+scope|non[- ]objectifs?|non[- ]goals?)/iu';

    /** Frontière de proposition : virgule, point-virgule ou conjonction d'opposition (cette dernière rompt aussi une exclusion en tête). */
    private const CLAUSE_SPLIT = '/(\s*[,;]?\s*\b(?:mais|but|sauf|cependant|toutefois|however|except|alors\s+que|tandis\s+que)\s+|\s*[,;]\s*)/iu';

    /** Rend la proposition ambiguë : le risque n'est ni confirmé ni écarté. */
    private const UNCERTAIN = '/peut-[êe]tre|[ée]ventuel\w*|[àa]\s+(?:d[ée]finir|confirmer|d[ée]terminer|valider|voir|[ée]tudier)|\btbd\b|\btodo\b|to\s+be\s+(?:decided|defined|confirmed)|\bmaybe\b|\bperhaps\b|si\s+besoin|ult[ée]rieur\w*|plus\s+tard|\blater\b|\?/iu';

    /** Titre de section qui exclut tout son contenu. */
    private const EXCLUDING_HEADING = '/hors\s+(?:du\s+)?(?:p[ée]rim[èe]tre|scope)|out\s+of\s+scope|non[- ]objectifs?|non[- ]goals?|exclusions?|exclu(?:s|e|es)?\b/iu';

    private const MAX_TEXT = 200000;

    public function __construct(private readonly ?ApprovalManager $approvals = null)
    {
    }

    /**
     * Évalue un ensemble d'informations.
     *
     * @param array<string, string>  $texts source (« description », « reports/architecture.md »…) => contenu
     * @param list<string>|null      $paths fichiers créés ou modifiés ; [] = aucun à ce stade ; null = indéterminables
     * @param list<string>           $incomplete sources attendues mais absentes, vides ou manifestement incomplètes (livrables) :
     *                               leur absence est un doute, jamais une absence de risque
     */
    public function assess(array $texts, ?array $paths = [], array $incomplete = []): RiskAssessment
    {
        $firm = [];
        $doubts = [];
        $ignored = [];
        $informative = false;
        foreach ($incomplete as $source) {
            $doubts[sprintf('[analyse] source incomplète : %s', $source)] = true;
        }
        foreach ($texts as $source => $text) {
            if (trim($text) === '') {
                continue;
            }
            $informative = true;
            foreach ($this->scanText((string) $source, $text) as [$kind, $reason]) {
                match ($kind) {
                    'firm' => $firm[$reason] = true,
                    'doubt' => $doubts[$reason] = true,
                    default => $ignored[$reason] = true,
                };
            }
        }
        if ($paths !== null) {
            foreach ($this->sensitivePaths($paths) as $reason) {
                $firm[$reason] = true;
            }
            $informative = $informative || $paths !== [];
        }

        if ($firm !== []) {
            return new RiskAssessment(RiskAssessment::REQUIRED, array_keys($firm), array_keys($ignored));
        }
        if ($paths === null) {
            return new RiskAssessment(RiskAssessment::UNKNOWN, [...array_keys($doubts), 'fichiers modifiés indéterminables (hors Git, instantané absent ou trop volumineux)'], array_keys($ignored));
        }
        if ($doubts !== []) {
            return new RiskAssessment(RiskAssessment::UNKNOWN, array_keys($doubts), array_keys($ignored));
        }
        if (!$informative) {
            return new RiskAssessment(RiskAssessment::UNKNOWN, ['aucune information à évaluer'], array_keys($ignored));
        }

        return new RiskAssessment(RiskAssessment::NONE, ['aucun terme ni chemin à risque'], array_keys($ignored));
    }

    /** Motif pour lequel ce chemin est sensible, ou null s'il ne l'est pas. */
    public function pathReason(string $path): ?string
    {
        if (!mb_check_encoding($path, 'UTF-8')) {
            return 'chemin non UTF-8 : non interprétable';
        }
        $path = (string) preg_replace('#^(\./)+#', '', ltrim(str_replace('\\', '/', $path), '/'));
        if ($path === '' || str_contains($path, '..')) {
            return 'chemin non interprétable';
        }
        $decision = $this->approvals?->classifyPath($path);
        if ($decision !== null) {
            return $decision->reason;
        }
        if (preg_match(self::INFRA, $path) !== 0) {
            return "{$path} : configuration, routes, migrations, dépendances ou infrastructure";
        }
        // « OrderPolicy.php » → « Order Policy php » : les mots sont comparés entiers (« Oracle » ne contient plus « acl »).
        $words = (string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])|[\/_.\-]+/', ' ', $path);
        foreach (self::CATEGORIES as $category => $pattern) {
            if (preg_match('~\b' . $pattern . '\b~iu', $words) !== 0) { // false (échec) = sensible par prudence
                return "{$path} : catégorie de risque ({$category})";
            }
        }
        if (preg_match('~\b' . self::PATH_EXTRAS . '\b~iu', $words) !== 0) {
            return "{$path} : composant de sécurité de l'application";
        }

        return null;
    }

    /**
     * @param list<string> $paths
     *
     * @return list<string> motifs, un par chemin sensible
     */
    public function sensitivePaths(array $paths): array
    {
        $reasons = [];
        foreach ($paths as $path) {
            $reason = $this->pathReason($path);
            if ($reason !== null) {
                $reasons[] = $reason;
            }
        }

        return $reasons;
    }

    /**
     * @return list<array{0: 'firm'|'doubt'|'ignored', 1: string}>
     */
    private function scanText(string $source, string $text): array
    {
        $found = [];
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_scrub($text, 'UTF-8');
            $found[] = ['doubt', sprintf('[analyse] texte non UTF-8 valide, caractères remplacés (%s)', $source)];
        }
        if (mb_strlen($text) > self::MAX_TEXT) {
            $text = mb_substr($text, 0, self::MAX_TEXT);
            $found[] = ['doubt', sprintf('[analyse] texte tronqué à %d caractères, suite non analysée (%s)', self::MAX_TEXT, $source)];
        }
        $lines = preg_split('/\R/u', $text);
        if ($lines === false) {
            return [...$found, ['doubt', sprintf('[analyse] échec du découpage du texte (%s)', $source)]];
        }
        $excludedLevel = null; // niveau du titre de section « hors périmètre » en cours
        foreach ($lines as $line) {
            $heading = [];
            if (preg_match('/^\s{0,3}(#{1,6})\s+(.*)$/u', $line, $heading) === 1) {
                $level = strlen($heading[1]);
                if ($excludedLevel !== null && $level <= $excludedLevel) {
                    $excludedLevel = null;
                }
                if ($excludedLevel === null && preg_match(self::EXCLUDING_HEADING, $heading[2]) === 1) {
                    $excludedLevel = $level;
                    continue;
                }
            }
            $sentences = preg_split('/(?<=[.;!?])\s+/u', $line);
            if ($sentences === false) {
                $found[] = ['doubt', sprintf('[analyse] échec du découpage d\'une phrase (%s)', $source)];
                $sentences = [$line];
            }
            foreach ($sentences as $sentence) {
                foreach ($this->scanSentence($source, $sentence, $excludedLevel !== null) as $hit) {
                    $found[] = $hit;
                }
            }
        }

        return $found;
    }

    /**
     * La phrase est découpée en propositions : exclusion, négation et incertitude ne valent que localement.
     *
     * @return list<array{0: 'firm'|'doubt'|'ignored', 1: string}>
     */
    private function scanSentence(string $source, string $sentence, bool $inExcludedSection): array
    {
        $parts = preg_split(self::CLAUSE_SPLIT, $sentence, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            $parts = [$sentence];
        }
        $hits = [];
        $carried = false; // exclusion en tête de proposition, valable jusqu'à une conjonction d'opposition
        $clause = '';
        foreach ($parts as $i => $part) {
            if ($i % 2 === 1) { // séparateur
                if (preg_match('/\pL/u', $part) === 1) {
                    $carried = false;
                }
                continue;
            }
            $clause = $part;
            if ($clause === '') {
                continue;
            }
            $scoped = $inExcludedSection || $carried || preg_match(self::NEGATION_SCOPE, $clause) === 1;
            if (preg_match(self::LEADING_SCOPE, $clause) === 1) {
                $carried = true;
                $scoped = true;
            }
            foreach ($this->scanClause($source, $clause, $scoped) as $hit) {
                $hits[] = $hit;
            }
        }

        return $hits;
    }

    /**
     * @return list<array{0: 'firm'|'doubt'|'ignored', 1: string}>
     */
    private function scanClause(string $source, string $clause, bool $scoped): array
    {
        $hits = [];
        $uncertain = preg_match(self::UNCERTAIN, $clause) === 1;
        foreach (self::CATEGORIES as $category => $pattern) {
            $count = preg_match_all('~\b' . $pattern . '\b~iu', $clause, $matches, PREG_OFFSET_CAPTURE);
            if ($count === false) { // échec d'exécution : jamais interprété comme « rien trouvé »
                $hits[] = ['doubt', sprintf('[%s] échec de l\'analyse (%s)', $category, $source)];
                continue;
            }
            foreach ($matches[0] as [$term, $byteOffset]) {
                $reason = sprintf('[%s] « %s » (%s)', $category, mb_strtolower((string) $term), $source);
                if ($uncertain) {
                    $hits[] = ['doubt', $reason . ' — formulation incertaine'];
                } elseif ($scoped || $this->negatedBefore(substr($clause, 0, (int) $byteOffset))) {
                    $hits[] = ['ignored', $reason . ' — écarté explicitement'];
                } else {
                    $hits[] = ['firm', $reason];
                }
            }
        }

        return $hits;
    }

    /** Un marqueur de négation précède-t-il le terme, à moins de MAX_NEGATION_WORDS mots, dans la même proposition ? */
    private function negatedBefore(string $before): bool
    {
        if (preg_match_all(self::NEGATION_BEFORE, $before, $m, PREG_OFFSET_CAPTURE) < 1) {
            return false;
        }
        [$marker, $offset] = $m[0][array_key_last($m[0])];
        $between = substr($before, (int) $offset + strlen((string) $marker));

        return preg_match_all('/\S+/u', $between) <= self::MAX_NEGATION_WORDS;
    }
}
