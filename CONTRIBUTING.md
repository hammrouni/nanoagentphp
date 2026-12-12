# Contributing to NanoAgent

Thank you for your interest in contributing to NanoAgent! We welcome contributions from everyone.

## Getting Started

1.  **Fork the repository** on GitHub.
2.  **Clone your fork** locally:
    ```bash
    git clone https://github.com/your-username/nanoagent.git
    cd nanoagent
    ```
3.  **Install dependencies**:
    ```bash
    composer install
    ```

## Running Tests

We use PHPUnit for testing. Please ensure all tests pass before submitting a Pull Request.

```bash
composer test      # PHPUnit (needs the mbstring extension)
composer analyse   # PHPStan, checked against PHP 8.0
```

Some tests skip themselves when `pdo_sqlite` or Node.js is missing; CI runs them.

## How to Contribute

1.  Create a new branch for your feature or bugfix:
    ```bash
    git checkout -b feature/my-new-feature
    ```
2.  Write clear, concise code and add comments where necessary.
3.  Add unit tests for your changes.
4.  Run the tests to ensure nothing is broken.
5.  Commit your changes:
    ```bash
    git commit -m "Add some feature"
    ```
6.  Push to your fork:
    ```bash
    git push origin feature/my-new-feature
    ```
7.  Open a **Pull Request** on the main repository.

## Coding Standards

-   Follow PSR-12 coding standards.
-   Keep PHP 8.0 compatible: no `readonly`, enums, `never`, or other 8.1+ syntax. Mark immutable properties with a `@readonly` docblock instead. PHPStan and the CI matrix (8.0–8.4) catch violations.
-   Keep one implementation per concept: extend `NanoAgent\Usage` for cost accounting and `NanoAgent\Governance` for policy, rather than adding a parallel class.
-   Keep code simple and readable.
-   Update documentation if you change how something works.

## Reporting Bugs

If you find a bug, please open an issue and verify that it hasn't been reported before. Use the **Bug Report** template to provide details.

## Requesting Features

Start a discussion or open an issue using the **Feature Request** template to discuss your idea before implementing it.

Thank you for helping make NanoAgent better!
