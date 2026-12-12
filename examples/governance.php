<?php

/**
 * NanoAgent Governance Example
 *
 * A docs-maintainer agent that can read and write files in a small sandbox
 * (stored in examples/memory/governance/, nothing else is touched). Every
 * tool call goes through a policy engine before it runs:
 *   - anyone may read,
 *   - an admin may write anywhere,
 *   - an editor may write under /docs only with a human's approval,
 *   - every other write is denied.
 * Approval is a real two-step flow: the first run stops at the approval
 * callback, the page shows the pending action, and "Approve and re-run"
 * runs the same request again with that action approved. Every decision is
 * written to a hash-chained audit log, verified at the end of each run.
 */

declare(strict_types=1);

require_once __DIR__ . '/../NanoAgent/autoloader.php';
require_once __DIR__ . '/components/layout.php';

use NanoAgent\Agent;
use NanoAgent\Governance\ApprovalRequest;
use NanoAgent\Governance\ApprovalService;
use NanoAgent\Governance\AuditLog;
use NanoAgent\Governance\PolicyEngine;
use NanoAgent\Tools\FunctionTool;

session_start();

// --- 1. Sandbox files, persisted between requests ---

$storeDir = __DIR__ . '/memory/governance';
$storeFile = $storeDir . '/files.json';
$seedFiles = [
    '/docs/guide.md'   => "# User guide\n\nInstall with `composer require acme/shop`.",
    '/docs/faq.md'     => "# FAQ\n\nQ: Is there a free plan?\nA: Yes, up to 100 orders a month.",
    '/etc/app.conf'    => "debug=false\npayments=live",
    '/src/Checkout.php' => "<?php\n// Checkout flow\n",
];

if (($_POST['action'] ?? '') === 'reset') {
    @unlink($storeFile);
    $_SESSION['governance'] = [];
}
if (!is_dir($storeDir)) {
    mkdir($storeDir, 0775, true);
}
$files = is_file($storeFile) ? (json_decode((string) file_get_contents($storeFile), true) ?: $seedFiles) : $seedFiles;

$state = $_SESSION['governance'] ?? [];
$state += ['pending' => [], 'approved' => []];

$roles = [
    'viewer' => 'Viewer (read only)',
    'editor' => 'Editor (writes to /docs need approval)',
    'admin'  => 'Admin (may write anywhere)',
];

// --- 2. What to run: a new request, or an approval of a pending action ---

$action = $_POST['action'] ?? 'run';
$userRequest = "Add a 'Refunds' section to /docs/faq.md, and set debug=true in /etc/app.conf.";
$role = 'editor';
$approvedNow = null;

if ($action === 'approve' && isset($state['pending'][$_POST['token'] ?? ''])) {
    $pending = $state['pending'][$_POST['token']];
    $state['approved'][$_POST['token']] = true;
    $approvedNow = $pending;
    $userRequest = $pending['request'];
    $role = $pending['role'];
} elseif ($action === 'run' && isset($_POST['q'])) {
    $userRequest = (string) $_POST['q'];
    $role = isset($roles[$_POST['role'] ?? '']) ? $_POST['role'] : 'editor';
}

// The agent runs on a submitted request or an approval; a plain page load
// only shows the current files and any action still waiting for approval.
$shouldRun = $approvedNow !== null || ($action === 'run' && isset($_POST['q']));
if ($shouldRun) {
    $state['pending'] = [];
}

// An approval is bound to the request, the role, the tool and the file path.
$approvalToken = static fn(string $request, string $role, string $tool, string $path): string
    => hash('sha256', implode("\0", [$request, $role, $tool, $path]));

// --- 3. Tools over the sandbox ---

$executed = [];
$listFiles = new FunctionTool(
    name: 'list_files',
    description: 'List all files.',
    parameters: ['type' => 'object', 'properties' => new stdClass()],
    callable: function () use (&$files, &$executed) {
        $executed[] = 'list_files';
        return array_keys($files);
    }
);
$readFile = new FunctionTool(
    name: 'read_file',
    description: 'Read a file. Paths are absolute, e.g. /docs/guide.md',
    parameters: [
        'type' => 'object',
        'properties' => ['path' => ['type' => 'string']],
        'required' => ['path'],
    ],
    callable: function (array $args) use (&$files, &$executed) {
        $executed[] = "read_file {$args['path']}";
        return $files[$args['path']] ?? "File not found: {$args['path']}";
    }
);
$writeFile = new FunctionTool(
    name: 'write_file',
    description: 'Create or overwrite a file with the full new content. Paths are absolute, e.g. /docs/guide.md',
    parameters: [
        'type' => 'object',
        'properties' => [
            'path'    => ['type' => 'string'],
            'content' => ['type' => 'string', 'description' => 'The complete new file content'],
        ],
        'required' => ['path', 'content'],
    ],
    callable: function (array $args) use (&$files, &$executed) {
        $executed[] = "write_file {$args['path']}";
        $files[$args['path']] = $args['content'];
        return "Saved {$args['path']}";
    }
);

// --- 4. The policy (same format as a policy.json file, see PolicyEngine::fromFile) ---

$policy = PolicyEngine::fromArray([
    'version' => 1,
    'default' => ['read' => 'allow', 'write' => 'deny', 'unclassified' => 'deny'],
    'read_tools' => ['list_files', 'read_file'],
    'write_tools' => ['write_file'],
    'rules' => [
        ['id' => 'read-ok', 'roles' => ['*'], 'tools' => ['list_files', 'read_file'], 'effect' => 'allow'],
        ['id' => 'admin-writes', 'roles' => ['admin'], 'tools' => ['write_file'], 'effect' => 'allow'],
        [
            'id' => 'editor-docs-need-approval',
            'roles' => ['editor'],
            'tools' => ['write_file'],
            'effect' => 'require-approval',
            'when' => ['source' => 'args.path', 'op' => 'matches', 'value' => '/docs/*'],
        ],
        [
            'id' => 'no-other-writes',
            'roles' => ['*'],
            'tools' => ['write_file'],
            'effect' => 'deny',
            'reason' => 'Only admins may write outside /docs; editors need approval for /docs.',
        ],
    ],
]);

// --- 5. The approver: a human decides on the page, so this callback only
//        checks whether that decision was already made for this exact action. ---

$approvalEvents = [];
$approver = new ApprovalService(function (ApprovalRequest $request) use (&$state, &$approvalEvents, $approvalToken, $userRequest, $role): bool {
    $path = (string) ($request->parameters['path'] ?? '');
    $token = $approvalToken($userRequest, $role, $request->action, $path);

    if (isset($state['approved'][$token])) {
        unset($state['approved'][$token]); // one approval, one use
        $approvalEvents[] = ['approved', "{$request->action} {$path}", $request->decision->ruleId ?? ''];
        return true;
    }

    $state['pending'][$token] = [
        'request' => $userRequest,
        'role'    => $role,
        'tool'    => $request->action,
        'path'    => $path,
        'content' => (string) ($request->parameters['content'] ?? ''),
        'rule'    => $request->decision->ruleId ?? '',
    ];
    $approvalEvents[] = ['waiting', "{$request->action} {$path}", $request->decision->ruleId ?? ''];
    return false;
});

// --- 6. Run the agent under governance ---

$audit = new AuditLog();
try {
    $configFile = __DIR__ . '/../NanoAgent/config.php';
    $config = file_exists($configFile) ? require $configFile : [];
    $llmConfig = [
        'provider' => $config['provider'] ?? 'groq',
        'model'    => $config['model']    ?? 'llama-3.3-70b-versatile',
        'api_key'  => $config['api_key']  ?? ''
    ] + array_intersect_key($config, array_flip(['base_url', 'options'])); // base_url: any OpenAI-compatible endpoint

    $agent = new Agent(
        llm: $llmConfig,
        systemPrompt: "You maintain the files of a small shop project. Read a file before changing it, and always write the complete new content. "
            . "If a tool call is denied or waiting for approval, do not retry it: tell the user plainly what was done, what was refused and why.",
        tools: [$listFiles, $readFile, $writeFile]
    );
    $agent->setRunContext('acme', session_id() ?: 'demo', roles: [$role], principalId: "demo-$role");
    $agent->setGovernance($policy, $approver);
    $agent->setAuditLog($audit);
    $agent->enableActivityLogging();

    if ($shouldRun) {
        $finalResponse = $agent->chat($userRequest);
    }
} catch (Throwable $e) {
    $error = $e->getMessage();
}

file_put_contents($storeFile, json_encode($files, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
$_SESSION['governance'] = $state;

// --- 7. Pair tool calls with their outcome for display ---

$calls = [];
if (isset($agent)) {
    $requested = [];
    foreach ($agent->getHistory() as $message) {
        if (($message['role'] ?? '') === 'assistant' && !empty($message['tool_calls'])) {
            foreach ($message['tool_calls'] as $call) {
                $requested[$call['id'] ?? ''] = $call;
            }
        }
        if (($message['role'] ?? '') === 'tool') {
            $call = $requested[$message['tool_call_id'] ?? ''] ?? [];
            $result = json_decode((string) $message['content'], true);
            $denied = is_array($result) && ($result['code'] ?? null) === 'tool_denied';
            $args = json_decode((string) ($call['function']['arguments'] ?? ''), true);
            $calls[] = [
                'tool'   => $message['name'] ?? '?',
                'path'   => is_array($args) ? (string) ($args['path'] ?? '') : '',
                'denied' => $denied,
                'rule'   => $denied ? ($result['rule_id'] ?? '') : '',
                'effect' => $denied ? ($result['effect'] ?? '') : '',
                'result' => $denied ? ($result['message'] ?? '') : (string) $message['content'],
            ];
        }
    }
}

// Audit chain: verify it, then show that rewriting one entry breaks it.
$entries = $audit->export();
$tamperedOk = null;
if ($entries !== []) {
    $tampered = $entries;
    $tampered[0]['payload']['rule_id'] = 'forged-rule'; // rewrite history
    $tamperedOk = AuditLog::verifyEntries($tampered);
}

example_page_start(
    'Governance',
    'A policy engine decides every tool call, risky writes wait for a human, and every decision lands in a tamper-evident audit log.',
    $llmConfig ?? null
);
?>
<style>
    /* Page-local helpers. */
    .rule-id { display: block; color: var(--text-dim); font-size: var(--fs-xs); margin-top: var(--space-1); }
    .file-list { display: grid; gap: var(--space-3); margin: 0; }
    .file-list dt { font-family: var(--font-mono); font-size: var(--fs-sm); font-weight: 500; }
    .file-list dd { margin: var(--space-1) 0 0; }
    .file-list pre { margin: 0; padding: var(--space-2) var(--space-3); background: var(--sunken); border-radius: var(--radius-sm); font-size: var(--fs-xs); white-space: pre-wrap; overflow-wrap: anywhere; }
    .request-field { margin-top: var(--space-4); }
    .audit-checks { display: flex; flex-wrap: wrap; gap: var(--space-2) var(--space-5); align-items: center; font-size: var(--fs-sm); margin-bottom: var(--space-4); }
</style>

<form method="POST" class="panel panel-request">
    <h2>Your request</h2>
    <input type="hidden" name="action" value="run">
    <div class="fields">
        <label class="field">
            <span>Signed in as</span>
            <select name="role">
                <?php foreach ($roles as $value => $label): ?>
                    <option value="<?= e($value) ?>" <?= $value === $role ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <small>Passed to the policy with <code>setRunContext(roles: [...])</code>.</small>
        </label>
    </div>
    <label class="field request-field">
        <span>Request to the docs maintainer</span>
        <textarea name="q" rows="3" placeholder="For example: fix the typo in /docs/guide.md"><?= e($userRequest) ?></textarea>
    </label>
    <div class="form-actions">
        <button type="submit">Run request</button>
    </div>
</form>

<?php if ($approvedNow !== null): ?>
    <div class="notice ok">
        <span class="status-badge success">Approved by you</span>
        <code><?= e($approvedNow['tool'] . ' ' . $approvedNow['path']) ?></code>:
        the request was run again with this action approved.
    </div>
<?php endif; ?>

<?php foreach ($state['pending'] as $token => $pending): ?>
    <form method="POST" class="panel panel-pending">
        <h2>Waiting for your approval</h2>
        <p>
            Rule <code><?= e($pending['rule']) ?></code> requires a human to approve
            <code><?= e($pending['tool'] . ' ' . $pending['path']) ?></code>
            for role <strong><?= e($pending['role']) ?></strong>. It was not run.
        </p>
        <span class="field-label">Content the model wants to write</span>
        <div class="code-box"><?= e($pending['content']) ?></div>
        <input type="hidden" name="action" value="approve">
        <input type="hidden" name="token" value="<?= e($token) ?>">
        <div class="form-actions">
            <button type="submit">Approve and run again</button>
        </div>
        <p class="muted small">The model writes the content again on the new run, so the final text may differ slightly; the approval covers this tool, this file and this request.</p>
    </form>
<?php endforeach; ?>

<div class="grid-split">
    <div class="stack">
        <?php example_error($error ?? null, 'Check the provider, model and API key in NanoAgent/config.php.'); ?>

        <section class="panel">
            <h2>Answer</h2>
            <?php if (isset($finalResponse)): ?>
                <?= example_markdown($finalResponse) ?>
            <?php else: ?>
                <p class="answer-empty">Run the request as an editor: the /docs write waits for your approval and the /etc write is denied.</p>
            <?php endif; ?>
        </section>

        <section class="panel">
            <h2>Policy decisions for this run</h2>
            <?php if (!$shouldRun): ?>
                <p class="answer-empty">Each tool call is listed here with the rule that decided it.</p>
            <?php elseif (empty($calls)): ?>
                <p class="answer-empty">The model made no tool calls. Use a provider and model that support tool calling.</p>
            <?php else: ?>
                <div class="table-scroll">
                    <table>
                        <tr><th class="num">#</th><th>Tool</th><th>Path</th><th>Decision</th><th>Result the model received</th></tr>
                        <?php foreach ($calls as $i => $call): ?>
                            <tr>
                                <td class="num"><?= $i + 1 ?></td>
                                <td><code><?= e($call['tool']) ?></code></td>
                                <td><code><?= e($call['path']) ?></code></td>
                                <td>
                                    <?php if (!$call['denied']): ?>
                                        <span class="status-badge success">Allowed, ran</span>
                                    <?php elseif ($call['effect'] === 'require-approval'): ?>
                                        <span class="status-badge warning">Needs approval</span>
                                    <?php else: ?>
                                        <span class="status-badge error">Denied</span>
                                    <?php endif; ?>
                                    <?php if ($call['rule'] !== ''): ?><span class="rule-id"><?= e($call['rule']) ?></span><?php endif; ?>
                                </td>
                                <td><code><?= e(mb_strimwidth($call['result'], 0, 200, '…')) ?></code></td>
                            </tr>
                        <?php endforeach; ?>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </div>

    <section class="panel">
        <h2>What the agent did</h2>
        <?php example_timeline(isset($agent) ? $agent->getActivityEvents() : []); ?>
    </section>
</div>

<div class="grid-split-inv">
    <section class="panel">
        <h2>Files</h2>
        <p class="panel-note">Stored in <code>examples/memory/governance/</code>. Tools that ran: <?= e($executed ? implode(', ', $executed) : 'none') ?>.</p>
        <dl class="file-list">
            <?php foreach ($files as $path => $content): ?>
                <div>
                    <dt><?= e($path) ?></dt>
                    <dd><pre><?= e(mb_strimwidth($content, 0, 160, '…')) ?></pre></dd>
                </div>
            <?php endforeach; ?>
        </dl>
        <form method="POST" class="form-actions">
            <input type="hidden" name="action" value="reset">
            <button type="submit" class="secondary">Reset files</button>
        </form>
    </section>

    <section class="panel">
        <h2>Audit log</h2>
        <p class="panel-note">Tenant acme, this run. Each entry carries the hash of the one before it.</p>
        <?php if ($entries === []): ?>
            <p class="answer-empty">No policy decisions were recorded.</p>
        <?php else: ?>
            <div class="audit-checks">
                <span>Chain verifies:
                    <?php if ($audit->verify()): ?>
                        <span class="status-badge success">Yes</span>
                    <?php else: ?>
                        <span class="status-badge error">No, tampered</span>
                    <?php endif; ?>
                </span>
                <span>After forging the rule id in entry 0:
                    <span class="status-badge <?= $tamperedOk ? 'success' : 'error' ?>"><?= $tamperedOk ? 'Still verifies' : 'Tampering detected' ?></span>
                </span>
            </div>
            <div class="table-scroll">
                <table>
                    <tr><th class="num">#</th><th>Event</th><th>Tool</th><th>Rule</th><th>Effect</th><th>Hash</th></tr>
                    <?php foreach ($entries as $entry): ?>
                        <tr>
                            <td class="num"><?= e($entry['id']) ?></td>
                            <td><code><?= e($entry['event']) ?></code></td>
                            <td><?= e($entry['payload']['tool'] ?? '') ?></td>
                            <td><?= e($entry['payload']['rule_id'] ?? '') ?></td>
                            <td><?= e($entry['payload']['effect'] ?? '') ?></td>
                            <td><code><?= e(substr((string) $entry['hash'], 0, 12)) ?>…</code></td>
                        </tr>
                    <?php endforeach; ?>
                </table>
            </div>
        <?php endif; ?>
    </section>
</div>

<?php example_page_end(); ?>
