<?php

declare(strict_types=1);

namespace AgenticDev\Console;

use AgenticDev\Console\Command as C;
use AgenticDev\Version;
use Symfony\Component\Console\Application;

/** Assemble les commandes, une seule fois, pour la CLI autonome et pour Artisan. */
final class ApplicationFactory
{
    /** @return list<class-string<C\AgenticCommand>> */
    public static function commandClasses(): array
    {
        return [
            C\InstallCommand::class, C\DoctorCommand::class, C\FeatureCommand::class, C\BugfixCommand::class,
            C\AuditCommand::class, C\ReleaseCommand::class, C\InitCommand::class, C\StatusCommand::class,
            C\ResumeCommand::class, C\TaskCommand::class, C\CheckCommand::class, C\VerifyCommand::class, C\RejectCommand::class, C\RiskCommand::class, C\ProjectCommand::class, C\ExpandCommand::class,
            C\ProjectStatusCommand::class, C\UpdateCommand::class,
            C\UninstallCommand::class, C\ConfigCommand::class, C\ApproveCommand::class, C\HookPreToolCommand::class,
        ];
    }

    /**
     * @return list<C\AgenticCommand>
     */
    public static function commands(\Closure $rootResolver, string $prefix = ''): array
    {
        return array_map(static fn (string $class): C\AgenticCommand => new $class($rootResolver, $prefix), self::commandClasses());
    }

    /** CLI autonome : `vendor/bin/agentic install`, `vendor/bin/agentic feature "…"`. */
    public static function standalone(?string $cwd = null): Application
    {
        $app = new Application('Agentic Dev', Version::CURRENT);
        $resolver = static fn (): string => self::findProjectRoot($cwd ?? (getcwd() ?: '.'));
        foreach (self::commands($resolver) as $command) {
            // Symfony 7.4+ : addCommand() ; `add()` est supprimé en 8.0.
            method_exists($app, 'addCommand') ? $app->addCommand($command) : $app->add($command);
        }

        return $app;
    }

    /** Remonte depuis $start jusqu'au dossier contenant `.agentic/`, sinon `composer.json`, sinon $start. */
    public static function findProjectRoot(string $start): string
    {
        $env = getenv('AGENTIC_PROJECT');
        if (is_string($env) && $env !== '') {
            return $env;
        }
        $dir = realpath($start) ?: $start;
        $composerDir = null;
        for ($d = $dir; ; $d = dirname($d)) {
            if (is_dir($d . '/.agentic')) {
                return $d;
            }
            if ($composerDir === null && is_file($d . '/composer.json')) {
                $composerDir = $d;
            }
            if (dirname($d) === $d) {
                break;
            }
        }

        return $composerDir ?? $dir;
    }
}
