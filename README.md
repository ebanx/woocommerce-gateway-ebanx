# EBANX Payment Gateway for WooCommerce

[![Verification Stack](https://github.com/ebanx/woocommerce-gateway-ebanx/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/ebanx/woocommerce-gateway-ebanx/actions/workflows/ci.yml)

Accept payments with EBANX on your WooCommerce store.

## Requirements

- PHP 7.3 or later
- WordPress 5.5 or later
- WooCommerce 4.5 or later

For the exact verified Classic and High-Performance Order Storage (HPOS) combinations, see the [verification workflow](.github/workflows/ci.yml).

## Install the plugin

1. Download the packaged plugin ZIP from the [latest GitHub release](https://github.com/ebanx/woocommerce-gateway-ebanx/releases/latest). Use the release asset, not the automatically generated source-code ZIP.
2. In the WordPress administrator dashboard, go to Plugins → Add New → Upload Plugin, select the downloaded ZIP, install and activate it.

To obtain EBANX credentials, visit the [EBANX Merchant Area](https://dashboard.ebanx.com) or [contact sales](https://www.ebanx.com/en/contact-sales/). For upgrades from 2.0.x, see the [2.1.0 migration guide](docs/migration-guide-2.1.0.md).

## Development

Clone the repository and install the locked PHP runtime dependencies:

```sh
git clone https://github.com/ebanx/woocommerce-gateway-ebanx.git
cd woocommerce-gateway-ebanx
composer install --no-dev
```

Develop against a disposable local WordPress/WooCommerce installation. The repository also contains a legacy Docker Compose development setup; it is separate from the CI harness and has not been verified against the current compatibility matrix. Do not expose that environment publicly or use live merchant credentials.

See [CONTRIBUTING.md](CONTRIBUTING.md) for development and contribution guidance.

## Verification

GitHub Actions runs the verification stack on pull requests and pushes to master. The PHP checks cover five version tracks (7.3, 8.0, 8.2, 8.4 and 8.5); the integration checks exercise four pinned WordPress/WooCommerce configurations, including Classic storage and HPOS with synchronization disabled.

| Layer | Coverage | Local entry point |
| --- | --- | --- |
| L1 | PHP syntax, dynamic property scanner and JS syntax | `bash tests/scripts/lint-php.sh`, `php tests/scripts/test-dynamic-properties-scanner.php`, `php tests/scripts/check-dynamic-properties.php`, `node tests/scripts/lint-js.mjs` |
| L2 | PHP and JS unit tests | `php tests/scripts/run-php-unit.php`, `node --test tests/js/*.test.mjs` |
| L3 | Disposable WordPress/WooCommerce integration and HTTP contracts | [Provisioning and runner](tests/l3-integration/) |
| Browser tooling | Checkout schema contracts and Cypress compatibility smoke | [Test tooling instructions](tests/README.md) |

All JavaScript verification uses Node 24.22.1 (pinned in `.nvmrc`) and npm 11.19.1 or a compatible newer npm 11. Use `nvm use` from the repository root if you manage Node with nvm. To verify the pinned browser toolchain:

```sh
cd tests
npm ci --ignore-scripts
npm run lint
npm run test:toolchain
npm run cypress:install
npm run cypress:verify
npm run test:cypress:compatibility
```

The Cypress smoke runs against a loopback fixture; it verifies that the original 11 spec files and 33 scenarios register, but does not run every full checkout journey. Those journeys require an independently provisioned disposable site and local Pay stub. Never use live merchant accounts or payment credentials in tests.

See the [verification stack design](docs/verification/verification-stack-design.md) and the [compatibility verification guide](docs/verification/php-compatibility-and-payment-endpoints.md) for details.

## License

Copyright 2017 EBANX Payments. Licensed under the [Apache License, Version 2.0](LICENSE).
