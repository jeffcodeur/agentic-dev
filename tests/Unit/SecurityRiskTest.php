<?php

declare(strict_types=1);

namespace AgenticDev\Tests\Unit;

use AgenticDev\Core\Security\RiskAssessment;
use AgenticDev\Core\Security\SecurityRisk;
use AgenticDev\Detection\ProjectAnalyzer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SecurityRiskTest extends TestCase
{
    /** @return iterable<string, array{0: string}> */
    public static function riskyDescriptions(): iterable
    {
        foreach ([
            'authentification' => 'Ajouter l\'authentification des utilisateurs',
            'connexion' => 'Connexion des utilisateurs avec JWT',
            'autorisations' => 'Gestion des autorisations par équipe',
            'paiement Stripe' => 'Intégrer Stripe pour la facturation',
            'carte' => 'Ajouter le paiement par carte et le login',
            'téléphone' => 'Ajouter un champ adresse et téléphone au client',
            'factures' => 'Télécharger les factures PDF',
            'pièce jointe' => 'Permettre aux clients de joindre une pièce jointe',
            'droits tenant' => 'Gérer les droits d\'accès par tenant',
            'IBAN' => 'Endpoint API de recherche par IBAN',
            'santé' => 'Chiffrer les données de santé',
            'upload' => 'Upload d\'avatar',
            'webhook' => 'Recevoir un webhook du transporteur',
            'rgpd' => 'Export RGPD des données du compte',
            'mot de passe' => 'Réinitialiser le mot de passe',
        ] as $name => $description) {
            yield $name => [$description];
        }
    }

    #[DataProvider('riskyDescriptions')]
    public function testRiskyDescriptionIsRequired(string $description): void
    {
        $verdict = (new SecurityRisk())->assess(['description' => $description]);
        $this->assertSame(RiskAssessment::REQUIRED, $verdict->level, $description);
        $this->assertNotSame([], $verdict->reasons);
        $this->assertTrue(ProjectAnalyzer::looksSecuritySensitive($description));
    }

    /** @return iterable<string, array{0: string}> */
    public static function plainDescriptions(): iterable
    {
        foreach ([
            'CRUD de produits' => 'Ajouter un CRUD de produits',
            'export CSV' => 'Exporter les commandes en CSV',
            'thème' => 'Changer le thème de couleur',
            'auteur' => 'Rédiger la page auteur du blog',
            'author' => 'Show the author name on the blog page',
            'libellé' => 'Corriger un libellé du tableau de bord',
        ] as $name => $description) {
            yield $name => [$description];
        }
    }

    #[DataProvider('plainDescriptions')]
    public function testPlainDescriptionDetectsNothing(string $description): void
    {
        $verdict = (new SecurityRisk())->assess(['description' => $description]);
        $this->assertSame(RiskAssessment::NONE, $verdict->level, $description . ' : ' . implode(' | ', $verdict->reasons));
        $this->assertFalse($verdict->demandsSecurity());
        $this->assertFalse(ProjectAnalyzer::looksSecuritySensitive($description));
    }

    public function testTextIsEvaluatedFromEverySourceAndReasonsNameTheSource(): void
    {
        $verdict = (new SecurityRisk())->assess([
            'description' => 'Ajouter un CRUD de produits',
            'reports/architecture.md' => "# Architecture\nLes images sont déposées via un upload côté admin.",
        ]);
        $this->assertSame(RiskAssessment::REQUIRED, $verdict->level);
        $this->assertStringContainsString('reports/architecture.md', implode(' ', $verdict->reasons));
        $this->assertStringContainsString('upload', implode(' ', $verdict->reasons));
    }

    public function testExplicitExclusionIsAMentionNotARisk(): void
    {
        $verdict = (new SecurityRisk())->assess(['reports/analysis.md' => 'Pas de paiement dans cette itération. Le catalogue est public, sans authentification.']);
        $this->assertSame(RiskAssessment::NONE, $verdict->level);
        $this->assertNotSame([], $verdict->ignored, 'les mentions écartées restent tracées');
        $this->assertStringContainsString('paiement', implode(' ', $verdict->ignored));
    }

    public function testExcludedSectionIsIgnoredUntilTheNextHeading(): void
    {
        $text = "# Analyse\nLister les produits.\n\n## Hors périmètre\n- paiement en ligne\n- gestion des rôles\n\n## Contraintes\nExport CSV uniquement.";
        $verdict = (new SecurityRisk())->assess(['reports/analysis.md' => $text]);
        $this->assertSame(RiskAssessment::NONE, $verdict->level, implode(' | ', $verdict->reasons));
        $this->assertCount(2, $verdict->ignored);

        $after = (new SecurityRisk())->assess(['reports/analysis.md' => $text . "\n## Fonctionnel\nConnexion par mot de passe."]);
        $this->assertSame(RiskAssessment::REQUIRED, $after->level, 'une section suivante n\'est plus exclue');
    }

    public function testExclusionDoesNotHideAnotherRiskInTheSameSentence(): void
    {
        $verdict = (new SecurityRisk())->assess(['description' => 'Login par mot de passe, sans OAuth']);
        $this->assertSame(RiskAssessment::REQUIRED, $verdict->level, 'login et mot de passe précèdent le « sans »');
        $this->assertStringContainsString('login', implode(' ', $verdict->reasons));
        $this->assertStringContainsString('oauth', implode(' ', $verdict->ignored));
    }

    public function testUncertainMentionIsUnknownNotNone(): void
    {
        foreach (['Le paiement est à définir avec le client.', 'Peut-être un upload plus tard', 'Faut-il prévoir un login ?', 'Éventuellement des rôles'] as $text) {
            $verdict = (new SecurityRisk())->assess(['reports/analysis.md' => $text]);
            $this->assertSame(RiskAssessment::UNKNOWN, $verdict->level, $text);
            $this->assertTrue($verdict->demandsSecurity());
        }
        $mixed = (new SecurityRisk())->assess(['reports/analysis.md' => "Login obligatoire.\nUn paiement est à définir."]);
        $this->assertSame(RiskAssessment::REQUIRED, $mixed->level, 'un risque ferme l\'emporte sur un doute');
    }

    public function testAffirmativeMentionOfAProviderStaysRequired(): void
    {
        $verdict = (new SecurityRisk())->assess(['reports/architecture.md' => 'Le projet utilise déjà Stripe pour les abonnements.']);
        $this->assertSame(RiskAssessment::REQUIRED, $verdict->level, 'faux positif assumé plutôt qu\'un faux négatif');
    }

    public function testMissingInformationIsUnknown(): void
    {
        $risk = new SecurityRisk();
        $this->assertSame(RiskAssessment::UNKNOWN, $risk->assess([])->level);
        $this->assertSame(RiskAssessment::UNKNOWN, $risk->assess(['description' => '   '], [])->level);
        $unknownFiles = $risk->assess(['description' => 'Ajouter un CRUD de produits'], null);
        $this->assertSame(RiskAssessment::UNKNOWN, $unknownFiles->level, 'fichiers modifiés indéterminables');
        $this->assertStringContainsString('indéterminables', implode(' ', $unknownFiles->reasons));
        $this->assertTrue($unknownFiles->demandsSecurity());

        $this->assertSame(RiskAssessment::REQUIRED, $risk->assess(['description' => 'Connexion utilisateur'], null)->level, 'un risque ferme prime sur des fichiers inconnus');
        $this->assertSame(RiskAssessment::NONE, $risk->assess(['description' => 'Ajouter un CRUD de produits'], [])->level);
    }

    public function testChangedFilesDriveTheVerdict(): void
    {
        $risk = new SecurityRisk();
        $plain = $risk->assess(['description' => 'Ajouter un CRUD de produits'], ['src/Product/ProductRepository.php', 'tests/ProductTest.php']);
        $this->assertSame(RiskAssessment::NONE, $plain->level);

        $touched = $risk->assess(['description' => 'Ajouter un CRUD de produits'], ['src/Product/ProductRepository.php', 'app/Http/Middleware/Authenticate.php']);
        $this->assertSame(RiskAssessment::REQUIRED, $touched->level);
        $this->assertStringContainsString('Authenticate.php', implode(' ', $touched->reasons));
    }

    public function testPathClassificationKeepsEarlierBehaviourAndFixesSubstringFalsePositives(): void
    {
        $risk = new SecurityRisk();
        foreach (['src/Export/CsvFormatter.php', 'tests/Unit/CsvTest.php', 'README.md', 'resources/views/orders/index.blade.php', 'src/Infrastructure/OracleClient.php', 'src/Author/AuthorBadge.php'] as $path) {
            $this->assertNull($risk->pathReason($path), $path);
        }
        foreach (['routes/web.php', 'composer.json', 'src/Auth/Login.php', 'app/Http/Middleware/Throttle.php', 'database/migrations/2026_create_orders.php', '.env.example', 'config/services.php', '../etc/passwd', '.github/workflows/ci.yml', 'app/Policies/OrderPolicy.php', 'src/Payment/StripeGateway.php', 'src/Http/UploadController.php', 'app/Models/UserPassword.php', 'src/Security/Voter/PostVoter.php'] as $path) {
            $this->assertNotNull($risk->pathReason($path), $path);
        }
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function precisionCases(): iterable
    {
        $cases = [
            // négations et exclusions bornées à leur proposition
            'sans captcha, login' => ['Sans CAPTCHA, login par mot de passe', 'required'],
            'paiement non concerné, mais login' => ['Le paiement n\'est pas concerné ici, mais le login l\'est', 'required'],
            'pas de rôles, mais login' => ['Pas de gestion des rôles, mais ajouter le login', 'required'],
            'exclusivement' => ['Utilisateurs exclusivement internes avec upload de fichiers', 'required'],
            'hors périmètre en tête' => ['Hors périmètre : paiement, wallet', 'none_detected'],
            'hors périmètre puis phrase distincte' => ['Hors périmètre : paiement, wallet. Login par mot de passe.', 'required'],
            'hors périmètre puis mais' => ['Hors périmètre : paiement, mais ajouter le login', 'required'],
            'négation lointaine' => ['Pas de panique. Nous ajoutons ensuite beaucoup de choses dans la page puis un paiement', 'required'],
            // incertitude locale
            'login ferme, export plus tard' => ['Login obligatoire, export PDF plus tard', 'required'],
            'paiement éventuel' => ['Paiement éventuellement prévu plus tard', 'unknown'],
            // précision
            'injection de dépendances' => ['Refactorer l\'injection de dépendances du conteneur', 'none_detected'],
            'connexion MySQL' => ['Connexion à MySQL via PDO', 'none_detected'],
            'connexion à la base' => ['Connexion à la base de données', 'none_detected'],
            'sessions de formation' => ['Planifier les sessions de formation', 'none_detected'],
            'callback' => ['Passer un callback à usort', 'none_detected'],
            'signature de méthode' => ['Changer la signature de la méthode', 'none_detected'],
            'health check' => ['Ajouter un endpoint health', 'none_detected'],
            'injection SQL' => ['Corriger une injection SQL', 'required'],
            'authentification par session' => ['Authentification par session', 'required'],
            'session fixation' => ['Éviter la session fixation', 'required'],
            'page de connexion' => ['Refaire la page de connexion', 'required'],
        ];
        foreach ($cases as $name => $case) {
            yield $name => $case;
        }
    }

    #[DataProvider('precisionCases')]
    public function testPrecisionAndLocalScopes(string $text, string $expected): void
    {
        $verdict = (new SecurityRisk())->assess(['description' => $text]);
        $this->assertSame($expected, $verdict->level, $text . ' : ' . implode(' | ', $verdict->reasons));
    }

    public function testFirmRiskBeatsDoubtAndKeepsExactReasons(): void
    {
        $verdict = (new SecurityRisk())->assess(['description' => 'Login obligatoire, export PDF plus tard']);
        $this->assertStringContainsString('login', implode(' ', $verdict->reasons));
        $this->assertStringNotContainsString('incertaine', implode(' ', $verdict->reasons));
    }

    public function testTruncatedTextIsUnknownNotNone(): void
    {
        $risk = new SecurityRisk();
        $long = str_repeat('Ajouter un CRUD de produits. ', 8000); // > 200 000 caractères
        $verdict = $risk->assess(['reports/architecture.md' => $long . 'Ajouter un paiement.']);
        $this->assertSame(RiskAssessment::UNKNOWN, $verdict->level);
        $this->assertStringContainsString('tronqué', implode(' ', $verdict->reasons));

        $firm = $risk->assess(['reports/architecture.md' => 'Login. ' . $long]);
        $this->assertSame(RiskAssessment::REQUIRED, $firm->level, 'un risque ferme dans la partie analysée prime');
    }

    public function testInvalidUtf8IsNeverNoneDetected(): void
    {
        $risk = new SecurityRisk();
        $this->assertSame(RiskAssessment::UNKNOWN, $risk->assess(['reports/x.md' => "Ajouter un CRUD \xB1\xFF de produits"])->level);
        $this->assertNotNull($risk->pathReason("src/Product/Caf\xE9.php"), 'chemin en UTF-8 invalide');
        $this->assertSame(RiskAssessment::REQUIRED, $risk->assess(['description' => 'CRUD produits'], ["src/Caf\xE9.php"])->level);
    }

    public function testAuthorizationPaths(): void
    {
        $risk = new SecurityRisk();
        foreach (['src/Service/AuthorizationService.php', 'src/Authz/Gate.php'] as $path) {
            $this->assertNotNull($risk->pathReason($path), $path);
            $this->assertSame(RiskAssessment::REQUIRED, $risk->assess(['description' => 'CRUD produits'], [$path])->level);
        }
    }

    public function testAssessmentIsSerializableForAuditTrail(): void
    {
        $data = (new SecurityRisk())->assess(['description' => 'Pas de paiement. Login par mot de passe.'])->toArray();
        $this->assertSame('required', $data['level']);
        $this->assertNotSame([], $data['reasons']);
        $this->assertNotSame([], $data['ignored']);
        $this->assertSame($data, json_decode((string) json_encode($data), true));
    }
}
