const { defineConfig } = require('cypress');

const { configureBackend } = require('./cypress-backend.cjs');

module.exports = defineConfig({
  pageLoadTimeout: 300000,
  defaultCommandTimeout: 30000,
  viewportWidth: 1440,
  viewportHeight: 1440,
  chromeWebSecurity: false,
  watchForFileChanges: false,
  trashAssetsBeforeRuns: false,
  video: false,
  e2e: {
    // Retain the 11 legacy shop/admin spec paths; do not rely on Cypress's new
    // default *.cy.js glob, which would silently discover zero of them.
    specPattern: 'cypress/integration/{shop,admin}/*.js',
    supportFile: 'cypress/support/index.js',
    fixturesFolder: 'cypress/fixtures',
    setupNodeEvents(on, config) {
      if (process.env.EBANX_CYPRESS_ISOLATED !== '1') {
        throw new Error('Legacy payment E2E requires EBANX_CYPRESS_ISOLATED=1 and a disposable WordPress/WooCommerce site with a local Pay stub.');
      }
      return configureBackend(config);
    },
  },
});
