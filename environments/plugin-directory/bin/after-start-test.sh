#!/bin/bash
#
# Runs after wp-env start for the test environment.
# Installs PHPUnit 11, Yoast polyfills and Subversion in the test container, and
# creates the stub tables that live outside WordPress on production.
#

set -euo pipefail

CONFIG="--config plugin-directory/.wp-env.test.json"
RUN="npx wp-env $CONFIG run cli"

# The SVN tests run the real client against a local repository.
echo "Installing Subversion..."
$RUN sudo sh -c 'command -v svnadmin > /dev/null || apk add --no-cache -q subversion' 2>&1

echo "Installing PHPUnit 11 and polyfills..."
$RUN composer global require -W phpunit/phpunit:^11.0 2>&1
$RUN composer require --dev yoast/phpunit-polyfills:^4.0 --working-dir=/wordpress-phpunit 2>&1

# The file only uses CREATE TABLE IF NOT EXISTS, so re-importing it on every
# start is safe.
echo "Creating stub database tables..."
$RUN -- wp db import wp-content/env-bin/database-tables.sql 2>&1
