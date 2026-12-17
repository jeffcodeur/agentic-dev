<?php

declare(strict_types=1);

namespace AgenticDev\Adapters\Laravel;

use AgenticDev\Adapters\Contracts\Adapter;
use AgenticDev\Adapters\ToolCommand;
use AgenticDev\Detection\ProjectContext;

final class LaravelAdapter implements Adapter
{
    public function id(): string
    {
        return 'laravel';
    }

    public function label(): string
    {
        return 'Laravel';
    }

    public function detect(ProjectContext $project): bool
    {
        return $project->requires('laravel/framework', false) || ($project->has('artisan') && $project->has('bootstrap/app.php'));
    }

    public function tools(ProjectContext $project): array
    {
        $tools = [
            new ToolCommand('tests', 'php artisan test', 'tests', ['php', 'artisan', 'test'], $project->has('artisan'), $this->id(), 'Vérifiez que phpunit.xml cible une base jetable (jamais production).'),
            new ToolCommand('format', 'Laravel Pint', 'format', ['vendor/bin/pint', '--test'], $project->hasVendorBin('pint'), $this->id(), $project->hasVendorBin('pint') ? '' : 'Laravel Pint non installé.'),
        ];
        $larastan = $project->requires('larastan/larastan') || $project->requires('nunomaduro/larastan');
        $tools[] = new ToolCommand(
            'static-analysis',
            $larastan ? 'Larastan (PHPStan)' : 'PHPStan',
            'static',
            ['vendor/bin/phpstan', 'analyse', '--no-progress', '--memory-limit=1G'],
            $project->hasVendorBin('phpstan'),
            $this->id(),
            $larastan ? '' : 'Larastan recommandé pour comprendre Eloquent.',
        );

        return $tools;
    }

    public function rules(): array
    {
        return [
            'Architecture Laravel : Route → Form Request → Controller → (Action/Service) → Model → API Resource ; suis les conventions déjà présentes dans `app/`.',
            'Validation par Form Requests ; autorisation par Policies/Gates (jamais seulement côté interface) ; protège l\'assignation de masse (`$fillable`).',
            'Transactions (`DB::transaction`) et `lockForUpdate` pour les transitions d\'état concurrentes ; jobs en file idempotents avec reprises bornées.',
            'Migrations : ne réécris jamais une migration déjà appliquée ; sûres et réversibles ; `migrate:fresh`, `db:wipe` et migrations de production exigent une approbation humaine.',
            'Tests HTTP : succès, validation, non authentifié, interdit (403) et cas limites ; `php artisan test`.',
            'Événements, listeners et files : ne place pas de logique métier critique dans un listener non transactionnel.',
        ];
    }

    public function sensitivePaths(): array
    {
        return [
            ['id' => 'laravel-config-sensitive', 'decision' => 'ask', 'pattern' => '^config/(auth|database|session|sanctum|services|permission|fortify)\.php$', 'reason' => 'Configuration sensible Laravel.'],
            ['id' => 'laravel-authz', 'decision' => 'ask', 'pattern' => '^app/(Policies|Http/Middleware)/', 'reason' => 'Autorisation et middleware.'],
            ['id' => 'laravel-bootstrap', 'decision' => 'ask', 'pattern' => '^bootstrap/app\.php$', 'reason' => 'Amorçage de l\'application.'],
            ['id' => 'laravel-applied-migration', 'decision' => 'ask', 'pattern' => '^database/migrations/.+\.php$', 'reason' => 'Migration possiblement déjà appliquée : ne modifier qu\'avec accord.'],
        ];
    }

    public function globs(): array
    {
        return ['app/**/*.php', 'routes/**/*.php', 'database/**/*.php', 'tests/**/*.php'];
    }

    public function preflight(ProjectContext $project): array
    {
        return $project->has('bootstrap/cache/config.php')
            ? ['La configuration Laravel est en cache (bootstrap/cache/config.php) : les tests pourraient atteindre une vraie base. Lancez `php artisan config:clear`.']
            : [];
    }
}
