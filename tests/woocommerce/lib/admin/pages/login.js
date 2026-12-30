/* global Cypress */
export default class Login {
  constructor(cy) {
    this.cy = cy;
  }

  login() {
    this.cy.env(['ADMIN_USER', 'ADMIN_PASSWORD'], { log: false }).then(({ ADMIN_USER, ADMIN_PASSWORD }) => {
      this.cy
        .visit(`${Cypress.expose('DEMO_URL')}/wp-admin`)
        .get('#user_login', { timeout: 30000 })
        .should('be.visible')
        .type(ADMIN_USER, { log: false })
        .get('#user_pass')
        .should('be.visible')
        .type(ADMIN_PASSWORD, { log: false })
        .get('#wp-submit', { timeout: 30000 })
        .should('be.visible')
        .click();
    });
  }

  logout() {
    this.cy
      .visit(`${Cypress.expose('DEMO_URL')}/wp-admin`)
      .get('#wp-admin-bar-logout > a:nth-child(1)')
      .click({force: true})
      .get('.message')
      .should('be.visible')
      .contains('You are now logged out.');
  }
}
