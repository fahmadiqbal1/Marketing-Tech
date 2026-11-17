<?php

namespace App\Services;

use InvalidArgumentException;

class AgentSkillManifestValidator
{
    /** @var list<string> */
    private const REQUIRED_FIELDS = [
        'ROLE',
        'TOOLS',
        'INPUTS',
        'OUTPUTS',
        'CONSTRAINTS',
        'PRIORITY_KNOWLEDGE_TOPICS',
        'EVALUATION_CRITERIA',
        'VERSION',
    ];

    /**
     * @return array{agent_id: string, version: int, fields: array<string, string>}
     */
    public function validate(string $agentId, string $manifest): array
    {
        $fields = [];

        foreach (preg_split('/\R/', $manifest) ?: [] as $line) {
            if (preg_match('/^([A-Z][A-Z0-9_]*):\s*(.+)$/', trim($line), $matches) === 1) {
                $fields[$matches[1]] = trim($matches[2]);
            }
        }

        $missing = array_values(array_filter(
            self::REQUIRED_FIELDS,
            fn (string $field): bool => ! isset($fields[$field]) || $fields[$field] === '',
        ));

        if ($missing !== []) {
            throw new InvalidArgumentException(
                "Agent skill manifest [{$agentId}] is missing required fields: ".implode(', ', $missing),
            );
        }

        if (filter_var($fields['VERSION'], FILTER_VALIDATE_INT) === false || (int) $fields['VERSION'] < 1) {
            throw new InvalidArgumentException("Agent skill manifest [{$agentId}] has an invalid VERSION.");
        }

        $configuredAgents = array_keys(config('agents.agents', []));

        if (! in_array($agentId, $configuredAgents, true)) {
            throw new InvalidArgumentException("Agent skill manifest [{$agentId}] has no configured agent.");
        }

        return [
            'agent_id' => "agent.{$agentId}",
            'version' => (int) $fields['VERSION'],
            'fields' => $fields,
        ];
    }
}
