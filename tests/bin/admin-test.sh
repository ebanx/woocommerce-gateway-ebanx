#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/.."
npm run test:woocommerce:no-video -- --spec "woocommerce/cypress/integration/admin/*.js"
