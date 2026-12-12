<?php

declare(strict_types=1);

namespace NanoAgent;

/**
 * Orchestrator runs a chain of agents sequentially, passing each agent's
 * output as the next agent's input, and returns the final output together
 * with the per-agent results.
 */
class Orchestrator
{
    /**
     * Orchestrator::run(array $agents, string $goal, array $options = []) must execute the agents sequentially, passing each agent's output as the next agent's input, and return the final output together with a collection of per-agent results.
     *
     * Run the given agents in order.
     *
     * The first agent receives $goal as its input. Each following agent
     * receives the previous agent's output verbatim as its input, including
     * null or false if an agent returns one.
     *
     * @param array<int, Agent> $agents Agents to run, in order.
     * @param string $goal Input for the first agent.
     * @param array<string, mixed> $options {
     *     Optional per-agent text to prepend to the input before it is handed
     *     to that agent. The chain itself is the only hand-off rule; a prefix
     *     just lets an agent frame the previous output it receives.
     *
     *     @type array<int, string> $input_prefixes Keyed by agent index; the
     *           string is prepended to that agent's input (e.g. the Researcher
     *           -> Writer pattern, where the Writer receives
     *           "Write a post based on these facts:\n\n" . $research).
     * }
     * @return array{
     *     final_output: mixed,
     *     results: array<int, array{agent: Agent, output: mixed, index: int}>
     * }
     */
    public static function run(array $agents, string $goal, array $options = []): array
    {
        $results = [];
        $output = $goal;
        /** @var array<int, string> $prefixes Per-agent text prepended to that agent's input. */
        $prefixes = $options['input_prefixes'] ?? [];

        foreach ($agents as $index => $agent) {
            $input = $output;
            if (isset($prefixes[$index])) {
                $input = $prefixes[$index] . $output;
            }

            $output = $agent->chat($input);

            $results[] = [
                'agent' => $agent,
                'output' => $output,
                'index' => $index,
            ];
        }

        return [
            'final_output' => $output,
            'results' => $results,
        ];
    }
}
