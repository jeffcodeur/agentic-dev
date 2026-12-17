<?php

declare(strict_types=1);

namespace AgenticDev\Core\Quality;

use AgenticDev\Adapters\ToolCommand;
use Symfony\Component\Process\Process;

/**
 * Exécute uniquement les contrôles déclarés par les adaptateurs (liste blanche).
 * Aucune commande arbitraire : l'identifiant doit exister, l'argv n'est jamais interprété par un shell.
 */
final class QualityManager
{
    /** @var array<string, ToolCommand> */
    private array $tools = [];

    /**
     * @param list<ToolCommand> $tools
     * @param list<string>      $preflightProblems
     * @param null|callable(ToolCommand): array{0: int, 1: string} $runner
     */
    public function __construct(
        private readonly string $root,
        array $tools,
        private readonly array $preflightProblems = [],
        private $runner = null,
        private readonly int $timeout = 900,
    ) {
        foreach ($tools as $tool) {
            $this->tools[$tool->id] = $tool;
        }
    }

    /** @return list<ToolCommand> */
    public function available(): array
    {
        return array_values($this->tools);
    }

    /**
     * @param list<string>|null $only identifiants à exécuter (null = tous les disponibles)
     * @return list<CheckResult>
     */
    public function run(?array $only = null, bool $strictAvailability = false): array
    {
        if ($this->preflightProblems !== []) {
            throw new \RuntimeException(implode("\n", $this->preflightProblems));
        }
        $ids = $only ?? array_keys($this->tools);
        foreach ($ids as $id) {
            if (!isset($this->tools[$id])) {
                throw new \InvalidArgumentException("Contrôle inconnu ou non autorisé : « {$id} ». Disponibles : " . implode(', ', array_keys($this->tools)));
            }
        }
        $results = [];
        foreach ($ids as $id) {
            $tool = $this->tools[$id];
            if (!$tool->available) {
                $results[] = new CheckResult($id, $tool->label, CheckResult::SKIPPED, null, '', $tool->note ?: 'Outil indisponible.');
                continue;
            }
            [$code, $output] = $this->runner !== null ? ($this->runner)($tool) : $this->execute($tool);
            $results[] = new CheckResult($id, $tool->label, $code === 0 ? CheckResult::PASS : CheckResult::FAIL, $code, self::tail($output));
        }

        return $results;
    }

    /** @param list<CheckResult> $results */
    public static function allPassed(array $results): bool
    {
        foreach ($results as $r) {
            if ($r->status === CheckResult::FAIL) {
                return false;
            }
        }

        return true;
    }

    /** @return array{0: int, 1: string} */
    private function execute(ToolCommand $tool): array
    {
        $process = new Process($tool->argv, $this->root, null, null, $this->timeout);
        $process->run();

        return [$process->getExitCode() ?? 1, $process->getOutput() . $process->getErrorOutput()];
    }

    private static function tail(string $output): string
    {
        $output = trim($output);

        return mb_strlen($output) > 2000 ? '…' . mb_substr($output, -2000) : $output;
    }
}
