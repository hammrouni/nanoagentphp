<?php

declare(strict_types=1);

namespace Tests\Harness;

use NanoAgent\Harness\Context\DefaultContextAssembler;
use NanoAgent\Harness\Plugin\Plugin;
use NanoAgent\Harness\Plugin\PluginException;
use NanoAgent\Harness\Plugin\PluginKernel;
use NanoAgent\Harness\Provider\ReplayProvider;
use PHPUnit\Framework\TestCase;

/**
 * Regressions for bugs found while reviewing NanoAgent\Harness.
 */
class HarnessReviewTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nanoagent_harness_' . bin2hex(random_bytes(6));
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->root);
    }

    // --- PluginKernel -----------------------------------------------------

    public function testEntrypointOutsidePluginDirectoryIsRefusedAndNeverRun(): void
    {
        file_put_contents($this->root . '/outside.php', '<?php $GLOBALS["nanoagent_outside_ran"] = true; return [];');
        $this->writePlugin('plugins', 'evil', ['entrypoint' => '../../outside.php'], null);
        $GLOBALS['nanoagent_outside_ran'] = false;

        try {
            (new PluginKernel())->loadFromDirectory($this->root . '/plugins');
            $this->fail('A traversing entrypoint must be refused.');
        } catch (PluginException $e) {
            $this->assertStringContainsString('relative path inside its directory', $e->getMessage());
        }
        $this->assertFalse($GLOBALS['nanoagent_outside_ran'], 'The outside file must not run.');
    }

    public function testAbsoluteEntrypointIsRefused(): void
    {
        $this->writePlugin('plugins', 'abs', ['entrypoint' => $this->root . '/x.php'], null);

        $this->expectException(PluginException::class);
        (new PluginKernel())->loadFromDirectory($this->root . '/plugins');
    }

    public function testEntrypointInSubfolderStillWorks(): void
    {
        $this->writePlugin('plugins', 'nested', ['entrypoint' => 'src/boot.php'], null);
        mkdir($this->root . '/plugins/nested/src');
        file_put_contents($this->root . '/plugins/nested/src/boot.php', '<?php return ["nested.svc" => 42];');

        $kernel = new PluginKernel();
        $kernel->loadFromDirectory($this->root . '/plugins');
        $this->assertSame(42, $kernel->getService('nested.svc'));
    }

    public function testFailedDirectoryLoadRegistersNothing(): void
    {
        $this->writePlugin('plugins', 'a', [], '<?php return ["svc" => 1];');
        $this->writePlugin('plugins', 'b', ['requires' => ['a']], '<?php return ["svc" => 2];');

        $kernel = new PluginKernel();
        try {
            $kernel->loadFromDirectory($this->root . '/plugins');
            $this->fail('A service clash must fail the load.');
        } catch (PluginException $e) {
            $this->assertStringContainsString('Service already registered: svc', $e->getMessage());
        }
        $this->assertSame([], $kernel->getPlugins());
        $this->assertFalse($kernel->hasService('svc'));
    }

    public function testServiceClashOnRegisterLeavesNoHalfRegisteredPlugin(): void
    {
        $kernel = new PluginKernel();
        $kernel->register($this->plugin('first', ['shared' => 1]));

        try {
            $kernel->register($this->plugin('second', ['own' => 2, 'shared' => 3]));
            $this->fail('Clash expected.');
        } catch (\RuntimeException $e) {
            // expected
        }
        $this->assertSame(['first'], array_keys($kernel->getPlugins()));
        $this->assertFalse($kernel->hasService('own'));
        $this->assertSame(1, $kernel->getService('shared'));
    }

    public function testDirectoryPluginCanRequireInCodePlugin(): void
    {
        $kernel = new PluginKernel();
        $kernel->register($this->plugin('core', ['core.db' => 'pdo']));
        $this->writePlugin('plugins', 'reports', ['requires' => ['core']], '<?php return ["reports.svc" => true];');

        $loaded = $kernel->loadFromDirectory($this->root . '/plugins');

        $this->assertSame(['reports'], array_map(fn($m) => $m->name, $loaded));
        $this->assertTrue($kernel->hasService('reports.svc'));
    }

    // --- DefaultContextAssembler ------------------------------------------

    public function testTrimmingNeverSplitsAToolRequestFromItsResults(): void
    {
        $assembler = new DefaultContextAssembler();
        $messages = [
            ['role' => 'system', 'content' => 'sys'],
            ['role' => 'user', 'content' => str_repeat('u', 400)],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [
                ['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'f', 'arguments' => '{}']],
                ['id' => 'c2', 'type' => 'function', 'function' => ['name' => 'g', 'arguments' => '{}']],
            ]],
            ['role' => 'tool', 'tool_call_id' => 'c1', 'content' => str_repeat('r', 200)],
            ['role' => 'tool', 'tool_call_id' => 'c2', 'content' => 'short'],
            ['role' => 'user', 'content' => 'latest question'],
        ];

        foreach ([40, 80, 120, 200] as $budget) {
            $out = $assembler->build($messages, $budget);
            $roles = array_column($out, 'role');
            $hasRequest = in_array('assistant', $roles, true);
            $toolCount = count(array_keys($roles, 'tool', true));
            $this->assertTrue(
                ($hasRequest && $toolCount === 2) || (!$hasRequest && $toolCount === 0),
                "Budget $budget split the tool exchange: " . implode(',', $roles)
            );
            $this->assertSame('system', $roles[0]);
        }
    }

    public function testPromptAndMessagesShareOneBudget(): void
    {
        $assembler = new DefaultContextAssembler();
        $context = $assembler->assemble([
            'tenantId' => 't',
            'sessionId' => 's',
            'budget' => ['maxTokens' => 50],
            'messages' => [
                ['role' => 'user', 'content' => str_repeat('a', 120)],
                ['role' => 'user', 'content' => str_repeat('m', 60)],
            ],
            'prompt' => str_repeat('p', 80),
        ]);

        $data = $context->contextData;
        $total = $assembler->estimateTokens($data['prompt']) + $assembler->estimateMessagesTokens($data['messages']);
        $this->assertLessThanOrEqual(50, $total);
        $this->assertSame($total, $data['token_estimate']);
    }

    public function testWhitespaceTenantAndSessionAreRejectedAndIdsAreTrimmed(): void
    {
        $assembler = new DefaultContextAssembler();

        $context = $assembler->assemble(['tenantId' => ' acme ', 'sessionId' => ' s1 ']);
        $this->assertSame('acme', $context->tenantId);
        $this->assertSame('s1', $context->sessionId);

        $this->expectException(\InvalidArgumentException::class);
        $assembler->assemble(['tenantId' => '   ', 'sessionId' => 's']);
    }

    // --- ReplayProvider ---------------------------------------------------

    public function testReplayStreamYieldsWholeUtf8Characters(): void
    {
        $provider = new ReplayProvider([['content' => 'Café ✓ 日本']]);
        $tokens = [];
        $provider->stream([], function (string $token) use (&$tokens): void {
            $tokens[] = $token;
        });

        $this->assertSame(['C', 'a', 'f', 'é', ' ', '✓', ' ', '日', '本'], $tokens);
    }

    // --- helpers ------------------------------------------------------------

    /**
     * @param array<string, mixed> $overrides
     */
    private function writePlugin(string $parent, string $name, array $overrides, ?string $code): void
    {
        $dir = $this->root . DIRECTORY_SEPARATOR . $parent . DIRECTORY_SEPARATOR . $name;
        mkdir($dir, 0777, true);
        $manifest = array_merge([
            'name' => $name,
            'version' => '1.0.0',
            'provides' => [],
            'requires' => [],
            'capabilities' => [],
        ], $overrides);
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'plugin.json', json_encode($manifest));
        if ($code !== null) {
            file_put_contents($dir . DIRECTORY_SEPARATOR . 'plugin.php', $code);
        }
    }

    /**
     * @param array<string, mixed> $services
     */
    private function plugin(string $name, array $services): Plugin
    {
        return new class($name, $services) implements Plugin {
            /** @param array<string, mixed> $services */
            public function __construct(private string $pluginName, private array $services)
            {
            }

            public function name(): string
            {
                return $this->pluginName;
            }

            public function services(): array
            {
                return $this->services;
            }
        };
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }
}
