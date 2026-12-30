const publicKeys = [
  'DEMO_URL',
  'DEMO_PAY_API_URL',
  'DEMO_CURRENCY',
  'DEMO_INTEREST_RATE',
  'DEMO_PLATFORM',
  'DEMO_PLATFORM_VERSION',
  'JEANS_PRICE',
  'PRODUCT_NAME',
];
const secretKeys = ['ADMIN_USER', 'ADMIN_PASSWORD', 'DEMO_INTEGRATION_KEY'];

function localUrl(value, name) {
  if (typeof value !== 'string' || !value) {
    throw new Error(`${name} is required; configure an isolated local test backend first.`);
  }

  let url;
  try {
    url = new URL(value);
  } catch {
    throw new Error(`${name} must be a valid HTTP(S) loopback URL.`);
  }
  if (!['http:', 'https:'].includes(url.protocol) ||
      !['127.0.0.1', 'localhost', '[::1]'].includes(url.hostname) ||
      url.username || url.password || url.search || url.hash) {
    throw new Error(`${name} must be a loopback HTTP(S) URL without credentials, query or fragment.`);
  }
  return url.href.replace(/\/$/, '');
}

function configureBackend(config) {
  const env = config.env;
  for (const key of [...publicKeys, ...secretKeys]) {
    if (env[key] === undefined || env[key] === '') {
      throw new Error(`Missing Cypress test configuration: ${key}`);
    }
  }

  env.DEMO_URL = localUrl(env.DEMO_URL, 'DEMO_URL');
  env.DEMO_PAY_API_URL = localUrl(env.DEMO_PAY_API_URL, 'DEMO_PAY_API_URL');
  config.expose = Object.fromEntries(publicKeys.map((key) => [key, env[key]]));

  return config;
}

module.exports = { configureBackend };
