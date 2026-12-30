#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/.."
: "${TEST_COUNTRY:?Set TEST_COUNTRY to a legacy country spec name}"
case "$TEST_COUNTRY" in
  argentina|bolivia|brazil|chile|colombia|ecuador|mexico|peru) ;;
  *) echo "Unknown country spec: $TEST_COUNTRY" >&2; exit 1 ;;
esac

npm run test:woocommerce:no-video -- --spec "woocommerce/cypress/integration/shop/$TEST_COUNTRY.js"
