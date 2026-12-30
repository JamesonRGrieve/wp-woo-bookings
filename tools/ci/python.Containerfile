# SPDX-License-Identifier: AGPL-3.0-or-later
# The gate's Python image: Python 3.13 and uv, for the ratchet engine. The tools themselves come from uv.lock. Built per
# job, removed after.
# 3.13-slim
FROM docker.io/library/python@sha256:8ecf205d1da0963036b80808e1d91b2a92c6eb305ecf9e663b5b4934e33d0f1f
# uv 0.8
COPY --from=ghcr.io/astral-sh/uv@sha256:1d31be550ff927957472b2a491dc3de1ea9b5c2d319a9cea5b6a48021e2990a6 /uv /uvx /usr/local/bin/
# git: tools/test_ratchet.py exercises the scan over `git ls-files`.
RUN apt-get update && apt-get install -y --no-install-recommends git && rm -rf /var/lib/apt/lists/*
