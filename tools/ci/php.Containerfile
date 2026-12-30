# SPDX-License-Identifier: AGPL-3.0-or-later
# The gate's PHP image: PHP 8.3 CLI (the oldest version the plugin supports), pcov for coverage, mysqli for WordPress on MariaDB, unzip, git and Composer.
# Built per job, removed after.
# 8.3-cli
FROM docker.io/library/php@sha256:19b402dd653a148ab6f93d2d7e001d17dab084563d6236c357539e105947e6be
RUN apt-get update \
 && apt-get install -y --no-install-recommends git unzip $PHPIZE_DEPS \
 && pecl install pcov \
 && docker-php-ext-enable pcov \
 && docker-php-ext-install mysqli \
 && apt-get purge -y $PHPIZE_DEPS && apt-get autoremove -y && rm -rf /var/lib/apt/lists/* /tmp/pear
# Composer 2
COPY --from=docker.io/library/composer@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e /usr/bin/composer /usr/bin/composer
