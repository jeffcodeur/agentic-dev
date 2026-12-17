<?php

declare(strict_types=1);

namespace AgenticDev\Core\Agents;

use AgenticDev\Support\FrontMatter;
use AgenticDev\Support\Fs;

final class AgentRegistry
{
    /** @var array<string, AgentDefinition> */
    private array $agents = [];

    /** @param iterable<AgentDefinition> $agents */
    public function __construct(iterable $agents = [])
    {
        foreach ($agents as $agent) {
            $this->register($agent);
        }
    }

    public static function fromDirectory(string $directory): self
    {
        $registry = new self();
        $files = glob(rtrim($directory, '/') . '/*.md') ?: [];
        sort($files);
        foreach ($files as $file) {
            $registry->register(self::parse((string) Fs::read($file), basename($file)));
        }

        return $registry;
    }

    public static function parse(string $document, string $source = 'agent'): AgentDefinition
    {
        [$meta, $body] = FrontMatter::parse($document);
        foreach (['id', 'name', 'description'] as $required) {
            if (!isset($meta[$required]) || !is_string($meta[$required]) || $meta[$required] === '') {
                throw new \InvalidArgumentException("{$source}: champ « {$required} » manquant.");
            }
        }
        $list = static fn (string $key): array => array_values(array_map('strval', (array) ($meta[$key] ?? [])));

        return new AgentDefinition(
            id: $meta['id'],
            name: $meta['name'],
            description: $meta['description'],
            tier: (string) ($meta['tier'] ?? 'standard'),
            tools: $list('tools'),
            maxTurns: (int) ($meta['max_turns'] ?? 25),
            responsibilities: $list('responsibilities'),
            skills: $list('skills'),
            deliverables: $list('deliverables'),
            instructions: trim($body),
            developer: (bool) ($meta['developer'] ?? false),
        );
    }

    public function register(AgentDefinition $agent): void
    {
        if (isset($this->agents[$agent->id])) {
            throw new \InvalidArgumentException("Agent déjà enregistré : {$agent->id}");
        }
        $this->agents[$agent->id] = $agent;
    }

    public function override(AgentDefinition $agent): void
    {
        $this->agents[$agent->id] = $agent;
    }

    public function has(string $id): bool
    {
        return isset($this->agents[$id]);
    }

    public function get(string $id): AgentDefinition
    {
        return $this->agents[$id] ?? throw new \OutOfBoundsException("Agent inconnu : {$id}");
    }

    /** @return array<string, AgentDefinition> */
    public function all(): array
    {
        return $this->agents;
    }

    /** @return list<AgentDefinition> */
    public function developers(): array
    {
        return array_values(array_filter($this->agents, static fn (AgentDefinition $a): bool => $a->developer));
    }
}
