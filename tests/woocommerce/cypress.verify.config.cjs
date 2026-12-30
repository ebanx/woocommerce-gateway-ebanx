const { defineConfig } = require('cypress');
const { createServer } = require('node:http');
const base = require('./cypress.config.cjs');
const { configureBackend } = require('./cypress-backend.cjs');

module.exports = defineConfig({
  ...base,
  e2e: {
    ...base.e2e,
    specPattern: 'cypress/verification/compatibility.cy.js',
    async setupNodeEvents(on, config) {
      const observed = [];
      const secret = 'fixture-only-key';
      const server = createServer((request, response) => {
        const url = new URL(request.url, 'http://127.0.0.1');
        if (url.pathname === '/wp-admin' && request.method === 'GET') {
          response.setHeader('Content-Type', 'text/html');
          response.end('<form method="post" action="/wp-admin"><input id="user_login" name="user_login"><input id="user_pass" name="user_pass" type="password"><button id="wp-submit">Login</button></form>');
          return;
        }
        if (url.pathname === '/wp-admin' && request.method === 'POST') {
          let body = '';
          request.on('data', (data) => { body += data; });
          request.on('end', () => {
            const values = new URLSearchParams(body);
            const authorized = values.get('user_login') === 'fixture-user' &&
              values.get('user_pass') === 'fixture-password';
            observed.push({ method: request.method, path: url.pathname, authorized });
            response.statusCode = authorized ? 200 : 403;
            response.setHeader('Content-Type', 'text/html');
            response.end(authorized ? '<p id="fixture-login">Logged in</p>' : 'Denied');
          });
          return;
        }
        const authorized = url.searchParams.get('integration_key') === secret &&
          url.searchParams.get('hash') === 'fixture-payment';
        if (['/ws/query', '/ws/capture/'].includes(url.pathname)) {
          observed.push({ method: request.method, path: url.pathname, authorized });
          response.statusCode = authorized ? 200 : 403;
          response.setHeader('Content-Type', 'application/json');
          response.end(JSON.stringify({
            status: authorized ? 'SUCCESS' : 'ERROR',
            payment: { amount_ext: '100.00', currency_ext: 'BRL', status: 'CO' },
          }));
          return;
        }
        response.statusCode = 404;
        response.end();
      });

      await new Promise((resolve, reject) => {
        server.once('error', reject);
        server.listen(0, '127.0.0.1', resolve);
      });
      const origin = `http://127.0.0.1:${server.address().port}`;
      // Deliberately overwrite any local/project environment with synthetic values.
      config.env = {
        DEMO_URL: origin,
        DEMO_PAY_API_URL: `${origin}/ws`,
        DEMO_CURRENCY: 'BRL',
        DEMO_INTEREST_RATE: 0,
        DEMO_PLATFORM: 'woocommerce',
        DEMO_PLATFORM_VERSION: 'fixture',
        JEANS_PRICE: 100,
        PRODUCT_NAME: 'Jeans',
        ADMIN_USER: 'fixture-user',
        ADMIN_PASSWORD: 'fixture-password',
        DEMO_INTEGRATION_KEY: secret,
      };

      on('task', {
        observedRequests: () => observed,
      });
      on('after:run', () => new Promise((resolve) => {
        server.close(resolve);
        server.closeAllConnections();
      }));
      return configureBackend(config);
    },
  },
});
