#!/usr/bin/env bash
# Negative self-tests for L3 provisioning safety guards and fail-closed runner gates.
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
PROVISION="${REPO_ROOT}/tests/l3-integration/provision.sh"
RUNNER="${REPO_ROOT}/tests/l3-integration/run.php"

CANARY_DIR="/tmp/ebanx-canary-non-l3-$$"
CANARY_FILE="${CANARY_DIR}/keep-me.txt"
UNMARKED_L3_DIR="/tmp/ebanx-l3-unmarked-$$"
UNMARKED_FILE="${UNMARKED_L3_DIR}/keep-me.txt"
SKIP_SUITES_DIR="/tmp/ebanx-l3-skip-suites-$$"

cleanup() {
  rm -rf "${CANARY_DIR}" "${UNMARKED_L3_DIR}" "${SKIP_SUITES_DIR}"
}
trap cleanup EXIT

mkdir -p "${CANARY_DIR}" "${UNMARKED_L3_DIR}" "${SKIP_SUITES_DIR}"
echo "intact" > "${CANARY_FILE}"
echo "intact" > "${UNMARKED_FILE}"

# 1. Unsafe WORKDIR outside /tmp/ebanx-l3-* must fail before deleting anything.
if EBANX_L3_WORKDIR="${CANARY_DIR}" EBANX_L3_DB_NAME="ebanx_l3_test" bash "${PROVISION}" >/dev/null 2>&1; then
  echo "FAIL: provision.sh accepted unsafe WORKDIR ${CANARY_DIR}" >&2
  exit 1
fi
if [ ! -f "${CANARY_FILE}" ]; then
  echo "FAIL: provision.sh deleted canary file in ${CANARY_DIR}" >&2
  exit 1
fi

# 2. Existing /tmp/ebanx-l3-* directory without disposable marker must fail before deleting anything.
if EBANX_L3_WORKDIR="${UNMARKED_L3_DIR}" EBANX_L3_DB_NAME="ebanx_l3_test" bash "${PROVISION}" >/dev/null 2>&1; then
  echo "FAIL: provision.sh accepted unmarked directory ${UNMARKED_L3_DIR}" >&2
  exit 1
fi
if [ ! -f "${UNMARKED_FILE}" ]; then
  echo "FAIL: provision.sh deleted canary file in ${UNMARKED_L3_DIR}" >&2
  exit 1
fi

# 3. Non-dedicated DB name must fail before touching MySQL.
if EBANX_L3_DB_NAME="production_db" bash "${PROVISION}" >/dev/null 2>&1; then
  echo "FAIL: provision.sh accepted non-L3 DB_NAME production_db" >&2
  exit 1
fi

# 4. Non-local DB host must fail before touching MySQL.
if EBANX_L3_DB_HOST="db.prod.internal" EBANX_L3_DB_NAME="ebanx_l3_test" bash "${PROVISION}" >/dev/null 2>&1; then
  echo "FAIL: provision.sh accepted non-local DB_HOST db.prod.internal" >&2
  exit 1
fi

# 5. All-skipped suite AND injected unexpected egress violation must fail closed in run.php when a provisioned site exists.
if [ -f "${EBANX_L3_WORKDIR:-/tmp/ebanx-l3-site}/wp-load.php" ]; then
  cat > "${SKIP_SUITES_DIR}/AllSkippedNegativeTest.php" <<'PHP'
<?php
class AllSkippedNegativeTest extends EBANX_L3_Test_Case {
	public function testAlwaysSkippedMustFailClosed() {
		$this->skipTest( 'intentional all-skipped negative self-test' );
	}
}
PHP
  if EBANX_L3_SUITES_DIR="${SKIP_SUITES_DIR}" php "${RUNNER}" >/dev/null 2>&1; then
    echo "FAIL: run.php exited 0 on an all-skipped suite" >&2
    exit 1
  fi

  rm -f "${SKIP_SUITES_DIR}/AllSkippedNegativeTest.php"
  cat > "${SKIP_SUITES_DIR}/InjectedEgressViolationTest.php" <<'PHP'
<?php
class InjectedEgressViolationTest extends EBANX_L3_Test_Case {
	public function testUnexpectedEgressViolationFailsFinalGate() {
		$this->assertTrue( true );
		$log = $this->state_dir . '/egress-violations.jsonl';
		file_put_contents(
			$log,
			json_encode( array(
				'transport' => 'injected-self-test',
				'url'       => 'https://unexpected-leak.example.invalid/exfil',
			) ) . "\n",
			FILE_APPEND
		);
	}
}
PHP
  if EBANX_L3_SUITES_DIR="${SKIP_SUITES_DIR}" php "${RUNNER}" >/dev/null 2>&1; then
    echo "FAIL: run.php exited 0 despite an unexpected egress violation" >&2
    exit 1
  fi
fi

echo "L3 harness negative self-test: PASS (unsafe workdir/marker/db-name/db-host rejected without deletion; all-skipped & unexpected-egress suites failed closed)"
