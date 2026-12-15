#!/usr/bin/env bash
# Sends one commit of KOKI Resto to the PRODUCTION server, builds the image there, and restarts the app.
#
#   deploy/produksi/deploy.sh root@<ip-server-produksi>            # the current commit
#   deploy/produksi/deploy.sh root@<ip-server-produksi> <commit>   # an earlier commit, to roll back
#
# The same steps as staging (deploy/app-staging/deploy.sh) with the production compose folder. The server must have
# been prepared once with pasang-server.sh. Deploy to staging first, and outside the outlets' busy hours: screens and
# guests' pages lose the server for about a minute while the app restarts.
set -euo pipefail

export KOKI_DEPLOY_STACK=deploy/produksi/app
exec "$(cd "$(dirname "$0")" && pwd)/../app-staging/deploy.sh" "$@"
