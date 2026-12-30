/* global Cypress */

export default class Capture {
  constructor(cy) {
    this.cy = cy;
  }

  request(hash) {
    this.cy.env(['DEMO_INTEGRATION_KEY'], { log: false }).then(({ DEMO_INTEGRATION_KEY }) => {
      this.cy.request({
        method: 'GET',
        url: `${Cypress.expose('DEMO_PAY_API_URL')}/capture/`,
        qs: { integration_key: DEMO_INTEGRATION_KEY, hash },
        log: false,
      });
    });
  }
}
