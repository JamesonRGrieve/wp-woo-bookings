# SPDX-License-Identifier: AGPL-3.0-or-later
# The gate's Node image on a runner lane: Node 22 LTS, the same version as .github/workflows/ci.yml, with pnpm through
# corepack (package.json's packageManager pins it by hash). Built per job, removed after.
FROM docker.io/library/node:22.24.0-slim@sha256:c88745c2d38bc82ba20d2bdfdb18423b1d2b8968dbcfc6dbae140044ed14b31e
RUN corepack enable
