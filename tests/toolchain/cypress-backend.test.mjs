import assert from 'node:assert/strict';
import test from 'node:test';
import { configureBackend } from '../woocommerce/cypress-backend.cjs';

function fixtureConfig() {
  return {
    env: {
      DEMO_URL: 'http://127.0.0.1:8080/',
      DEMO_PAY_API_URL: 'http://localhost:8081/ws/',
      DEMO_CURRENCY: 'BRL',
      DEMO_INTEREST_RATE: 0,
      DEMO_PLATFORM: 'woocommerce',
      DEMO_PLATFORM_VERSION: 'fixture',
      JEANS_PRICE: 100,
      PRODUCT_NAME: 'Jeans',
      ADMIN_USER: 'fixture-user',
      ADMIN_PASSWORD: 'fixture-password',
      DEMO_INTEGRATION_KEY: 'fixture-key',
    },
    expose: { ADMIN_PASSWORD: 'do not expose', DEMO_INTEGRATION_KEY: 'do not expose' },
  };
}

test('only public loopback configuration is exposed to the browser', () => {
  const config = configureBackend(fixtureConfig());
  assert.equal(config.expose.DEMO_URL, 'http://127.0.0.1:8080');
  assert.equal(config.expose.DEMO_PAY_API_URL, 'http://localhost:8081/ws');
  assert.equal(config.expose.DEMO_INTEREST_RATE, 0);
  for (const key of ['ADMIN_USER', 'ADMIN_PASSWORD', 'DEMO_INTEGRATION_KEY']) {
    assert.equal(Object.hasOwn(config.expose, key), false);
    assert.ok(config.env[key]);
  }
});

test('both endpoints reject non-loopback, embedded credentials, queries, fragments and invalid URLs', () => {
  const invalid = [
    'https://example.test',
    'http://localhost.example.test',
    'http://127.0.0.1@example.test',
    'http://user:password@localhost',
    'http://localhost/?key=fixture',
    'http://localhost/#fragment',
    'file:///tmp/fixture',
    'not-a-url',
  ];
  for (const field of ['DEMO_URL', 'DEMO_PAY_API_URL']) {
    for (const value of invalid) {
      const config = fixtureConfig();
      config.env[field] = value;
      assert.throws(() => configureBackend(config), new RegExp(field));
    }
  }
});

test('missing test configuration fails before the browser is launched', () => {
  for (const field of ['DEMO_URL', 'DEMO_PAY_API_URL', 'ADMIN_PASSWORD', 'DEMO_INTEGRATION_KEY']) {
    const config = fixtureConfig();
    delete config.env[field];
    assert.throws(() => configureBackend(config), new RegExp(field));
  }
});
