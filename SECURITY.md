# Security Policy

## Reporting a Vulnerability

If you believe you've found a security vulnerability in NanoAgent, please report it to us **responsibly and privately**. Do **not** open a public issue — a public issue would disclose the vulnerability to everyone before a fix is available.

**Email:** hammrouni.khaled@gmail.com

Please include:

- A description of the issue and its potential impact
- Steps to reproduce (poc if possible)
- Affected version(s)
- Any suggested mitigation

We aim to acknowledge reports within **2 business days** and will do our best to provide a fix promptly. We will credit you in the release notes if you wish — say so in your report.

## Supported Versions

| Version | Supported |
| ------- | --------- |
| 0.6.x   | ✅        |
| 0.5.x   | ✅        |
| < 0.5   | ❌ (security fixes only for critical issues, on a best-effort basis) |

Only the latest release of the current minor series is guaranteed to receive prompt security fixes.

## Scope Notes

- API keys and credentials are always supplied by the **user** at runtime (config array, environment variables, or your own storage). NanoAgent does not store, cache, or transmit credentials anywhere other than the provider you configure.
- `NanoAgent/config.php` is **git-ignored by design** (`config.php.example` is the committed template). Never commit a real config file containing live keys.
- Tool functions registered with the agent run **in your process with your privileges** — treat any function you expose as an agent tool as trusted code. Allowlisting MCP tools (`registerMcpServer()`) is provided precisely so you control what remote servers can invoke.

## Out of Scope

- Vulnerabilities in third-party services (provider APIs, MCP servers you run)
- Issues caused by exposing your own application to untrusted input without your own validation
