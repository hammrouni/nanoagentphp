<?php

declare(strict_types=1);

namespace Tests;

use NanoAgent\Agent;
use NanoAgent\Orchestrator;
use NanoAgent\Providers\MockProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test: Orchestrator runs N agents sequentially with correct context hand-off.
 */
class OrchestratorTest extends TestCase
{
    /**
     * Test: a 2-agent chain runs sequentially and the final output plus the
     * per-agent results match the expected values. The second agent must
     * receive the first agent's output as its input.
     */
    public function testTwoAgentChainReturnsFinalOutputAndPerAgentResults(): void
    {
        $researcherProvider = new MockProvider([['content' => 'Fact: PHP was created in 1994.']]);
        $writerProvider = new MockProvider([['content' => 'Post: PHP was born in 1994! #PHP']]);

        $researcher = new Agent($researcherProvider, 'You are a researcher.');
        $writer = new Agent($writerProvider, 'You are a writer.');

        $result = Orchestrator::run([$researcher, $writer], 'Research the topic: PHP');

        $this->assertSame('Post: PHP was born in 1994! #PHP', $result['final_output']);
        $this->assertCount(2, $result['results']);

        $this->assertSame($researcher, $result['results'][0]['agent']);
        $this->assertSame('Fact: PHP was created in 1994.', $result['results'][0]['output']);
        $this->assertSame(0, $result['results'][0]['index']);

        $this->assertSame($writer, $result['results'][1]['agent']);
        $this->assertSame('Post: PHP was born in 1994! #PHP', $result['results'][1]['output']);
        $this->assertSame(1, $result['results'][1]['index']);

        // Context hand-off: the writer's request must contain the researcher's output.
        $writerRequests = $writerProvider->getCapturedRequests();
        $writerMessages = $writerRequests[0]['messages'];
        $lastMessage = end($writerMessages);
        $this->assertSame('Fact: PHP was created in 1994.', $lastMessage['content']);
    }

    /**
     * Test: a 3-agent chain propagates each agent's output to the next agent
     * in order, and the final output is the last agent's output.
     */
    public function testThreeAgentChainPropagatesContextSequentially(): void
    {
        $agents = [];
        foreach (['A', 'B', 'C'] as $label) {
            $agents[] = new class($label) {
                public function __construct(private string $label)
                {
                }

                public function chat(string $input): string
                {
                    return $this->label . ':' . $input;
                }
            };
        }

        $result = Orchestrator::run($agents, 'goal');

        $this->assertSame('C:B:A:goal', $result['final_output']);
        $this->assertSame([
            ['agent' => $agents[0], 'output' => 'A:goal', 'index' => 0],
            ['agent' => $agents[1], 'output' => 'B:A:goal', 'index' => 1],
            ['agent' => $agents[2], 'output' => 'C:B:A:goal', 'index' => 2],
        ], $result['results']);
    }

    /**
     * Test: the ported examples/agent_chain.php hand-off. The Writer must
     * receive the exact string the hand-written chain sent it: the brief,
     * two newlines, then the Researcher's output.
     */
    public function testInputPrefixReproducesAgentChainExampleHandOff(): void
    {
        $researcherProvider = new MockProvider([['content' => "- PHP was created in 1994.\n- PHP 8.4 is the latest version."]]);
        $writerProvider = new MockProvider([['content' => 'PHP turns 30! #PHP']]);

        $researcher = new Agent($researcherProvider, 'You are a research specialist.');
        $writer = new Agent($writerProvider, 'You are a creative content writer.');

        $result = Orchestrator::run(
            [$researcher, $writer],
            'Research the topic: PHP',
            ['input_prefixes' => [1 => "Write a post based on these facts:\n\n"]]
        );

        $this->assertSame('PHP turns 30! #PHP', $result['final_output']);
        $this->assertSame("- PHP was created in 1994.\n- PHP 8.4 is the latest version.", $result['results'][0]['output']);
        $this->assertSame('PHP turns 30! #PHP', $result['results'][1]['output']);

        // The Researcher got the bare goal.
        $researcherMessages = $researcherProvider->getCapturedRequests()[0]['messages'];
        $this->assertSame('Research the topic: PHP', end($researcherMessages)['content']);

        // The Writer got the brief prepended to the Researcher's output, byte for byte.
        $writerMessages = $writerProvider->getCapturedRequests()[0]['messages'];
        $this->assertSame(
            "Write a post based on these facts:\n\n- PHP was created in 1994.\n- PHP 8.4 is the latest version.",
            end($writerMessages)['content']
        );
    }

    /**
     * Test: a prefix may target the first agent (applied to the goal), and an
     * index with no prefix receives the previous output unchanged.
     */
    public function testInputPrefixesApplyOnlyToListedIndexes(): void
    {
        $agents = [];
        foreach (['A', 'B', 'C'] as $label) {
            $agents[$label] = new class($label) {
                public mixed $received = 'unset';

                public function __construct(private string $label)
                {
                }

                public function chat(string $input): string
                {
                    $this->received = $input;
                    return $this->label . '-out';
                }
            };
        }

        $result = Orchestrator::run(
            array_values($agents),
            'goal',
            ['input_prefixes' => [0 => 'First: ', 2 => 'Third: ']]
        );

        $this->assertSame('First: goal', $agents['A']->received);
        $this->assertSame('A-out', $agents['B']->received);
        $this->assertSame('Third: B-out', $agents['C']->received);
        $this->assertSame('C-out', $result['final_output']);
    }

    /**
     * Test: a prefix in front of a null or false output does not stop the
     * chain; the next agent still runs and receives the prefixed value.
     */
    public function testInputPrefixWithNullAndFalseOutputsContinuesChain(): void
    {
        foreach ([null, false] as $value) {
            $nullAgent = new class($value) {
                public function __construct(private mixed $value)
                {
                }

                public function chat(mixed $input): mixed
                {
                    return $this->value;
                }
            };

            $sink = new class {
                public mixed $received = 'unset';

                public function chat(mixed $input): string
                {
                    $this->received = $input;
                    return 'done';
                }
            };

            $result = Orchestrator::run([$nullAgent, $sink], 'goal', ['input_prefixes' => [1 => 'Brief: ']]);

            $this->assertSame($value, $result['results'][0]['output']);
            $this->assertSame('Brief: ', $sink->received, get_debug_type($value) . ' output');
            $this->assertSame('done', $result['final_output']);
        }
    }

    /**
     * Test: an empty agents array returns the goal unchanged and no results.
     */
    public function testEmptyAgentsArrayReturnsGoalUnchanged(): void
    {
        $result = Orchestrator::run([], 'do the thing');

        $this->assertSame('do the thing', $result['final_output']);
        $this->assertSame([], $result['results']);
    }

    /**
     * Test: a null output is passed verbatim to the next agent, which keeps
     * running, and is recorded in the per-agent results.
     */
    public function testNullOutputIsPassedToNextAgent(): void
    {
        $nullAgent = new class {
            public function chat(mixed $input): ?string
            {
                return null;
            }
        };

        $sink = new class {
            public mixed $received = 'unset';

            public function chat(mixed $input): string
            {
                $this->received = $input;
                return 'done';
            }
        };

        $result = Orchestrator::run([$nullAgent, $sink], 'goal');

        $this->assertNull($result['results'][0]['output']);
        $this->assertNull($sink->received);
        $this->assertSame('done', $result['final_output']);
    }

    /**
     * Test: a false output is passed verbatim to the next agent, which keeps
     * running, and is recorded in the per-agent results.
     */
    public function testFalseOutputIsPassedToNextAgent(): void
    {
        $falseAgent = new class {
            public function chat(mixed $input): bool
            {
                return false;
            }
        };

        $sink = new class {
            public mixed $received = 'unset';

            public function chat(mixed $input): string
            {
                $this->received = $input;
                return 'done';
            }
        };

        $result = Orchestrator::run([$falseAgent, $sink], 'goal');

        $this->assertFalse($result['results'][0]['output']);
        $this->assertFalse($sink->received);
        $this->assertSame('done', $result['final_output']);
    }
}
