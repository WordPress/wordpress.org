# GitHub Configuration, Actions & Workflows

This folder contains the repository's configuration for GitHub, automated CI/CD workflows, and custom helper scripts for static analysis.

---

## Directory Map

- **[workflows/](workflows/)**: Automated GitHub Actions yaml files.
- **[bin/](bin/)**: Supporting scripts used by workflows or developers.
- **[unit-tests-suites.yml](unit-tests-suites.yml)**: Unit test suite definitions — the single source of truth for which suites exist and which paths trigger them.

---

## Custom Scripts (`.github/bin/`)

### 1. [phpcs-branch.php](bin/phpcs-branch.php)
- **Purpose:** Optimizes static analysis checks inside PRs. Instead of checking the whole repository (which contains legacy code violations), it isolates PHPCS violations to **only the lines added or modified in the current branch**.
- **Mechanism:**
  - Runs standard `phpcs` on newly added files (`diff-filter=A`).
  - Runs `phpcs-changed` on modified files (`diff-filter=M`), creating temporary files/diffs to calculate only the violations introduced on the changed lines.
  - Errors and warnings both fail the check.
  - In GitHub Actions, also emits each violation as an inline annotation on the PR diff.
- **Usage:**
  ```bash
  BASE_REF=trunk php .github/bin/phpcs-branch.php
  ```
  `BASE_REF` accepts a Git branch, ref, or commit. CI compares PR merge commits
  against `HEAD^1`, and trunk pushes against the push's previous commit. An
  unset or invalid comparison ref fails the check.

---

## GitHub Actions Workflows (`.github/workflows/`)

### 1. [Static Analysis (PHP Linting)](workflows/phpcs.yml) (`phpcs.yml`)
- **Trigger:** Runs on pull requests and pushes to `trunk` that modify PHP files, either PHPCS ruleset, the root Composer manifest or lockfile, or the lint workflow/helper.
- **Actions:** Sets up PHP 8.4, installs composer tools, and executes the `phpcs-branch.php` helper script to report PHPCS syntax/standard compliance on changed lines. FreeScout's separate full scan only runs when FreeScout files, Composer dependencies, or this workflow change.

### 2. [Unit Tests](workflows/unit-tests.yml) (`unit-tests.yml`)
- **Trigger:** Runs on pull requests and pushes to `trunk` (only the suites affected by the changed files), plus a daily scheduled run and manual dispatch (all suites).
- **Suite definitions:** [unit-tests-suites.yml](unit-tests-suites.yml) declares every suite, its job matrix configuration, and the paths that can break it. To add a suite, edit that file — the workflow generates its path filters and job matrices from it.
- **Jobs:**
  - **`changes`**: Loads the suite definitions, detects which paths changed, and builds the matrices for the suites that need to run.
  - **`php-standalone`**: Runs PHPUnit on modules that do not depend on WordPress or a database (Serve Happy, Browse Happy, Events API, Slack Trac Bot, and Slack Props Library).
  - **`php-wordpress`**: Sets up Node.js, installs Docker-based `@wordpress/env` (`wp-env`), spins up the local container environment, injects PHPUnit polyfills, and runs unit tests for the Handbook, Plugin Directory, Theme Directory, and Make plugins.

### 3. [Events API (live) Checks](workflows/events-api-live.yml) (`events-api-live.yml`)
- **Trigger:** Runs daily at 14:00 UTC and on manual workflow dispatch.
- **Purpose:** Executes integration/E2E and data freshness checks against the live production endpoints (`api.wordpress.org` and `wordcamp.org`). Runs in isolation from the PR checks to avoid blocking PR merges due to transient external/live issues.

### 4. [Props Bot](workflows/props-bot.yml) (`props-bot.yml`)
- **Trigger:** Pull request lifecycle events (opened, reopened, ready for review, labeled with `props-bot`, or commented on).
- **Purpose:** Automatically scans the pull request's author, commit messages, and review comments to compile a contributor "Props" credit line formatted in WordPress SVN style. Comments the list of credits back on the PR.

### 5. [Lighthouse](workflows/lighthouse.yml) (`lighthouse.yml`)
- **Trigger:** Runs twice daily (00:19 and 12:19 UTC) and on manual workflow dispatch.
- **Purpose:** Audits one representative page per site template on the live network (performance, accessibility, best practices, SEO) and posts the category scores to the site-quality stats endpoint, so regressions show up as a trend. Settings live in [lighthouserc.json](lighthouserc.json).

### 6. [Static Analysis (JS/CSS)](workflows/js-css-lint.yml) (`js-css-lint.yml`)
- **Trigger:** Runs on pull requests and pushes to `trunk` that touch `wordpress.org/public_html/style/`, the Documentation theme (`wporg-documentation-2022`), the Plugin Directory theme (`wporg-plugins-2024`), the Support theme (`wporg-support-2024`), or the Try WordPress theme (`wporg-try`). Any of them runs the job for all five.
- **Actions:** Installs each package from its committed `package-lock.json`, runs its `lint:js` and `lint:css` scripts (and Prettier for `style/`), runs the Try WordPress unit tests, then rebuilds and fails if the committed build output differs. To cover another package with a committed build, commit its lockfile, add it to the matrix, and add its path to both triggers.
