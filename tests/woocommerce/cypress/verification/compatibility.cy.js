/* global Cypress, cy, describe, it, expect */

import { fakerES, fakerES_MX, fakerPT_BR } from '@faker-js/faker';
import Pay from '../../../pay/lib/operator';
import Capture from '../../lib/admin/pages/capture';
import Login from '../../lib/admin/pages/login';
import { futureExpiryDate } from '../../lib/test-card';
import { CHECKOUT_SCHEMA } from '../../lib/schemas/checkout';
import { validateSchema } from '../../../utils';

// These imports force Cypress's own browser preprocessor to bundle each
// original spec and all its operators. Capture registration, never run the
// historical payment callbacks against the synthetic backend.
const legacySpecs = [
  ['argentina', 7, () => require('../integration/shop/argentina')],
  ['bolivia', 1, () => require('../integration/shop/bolivia')],
  ['brazil', 5, () => require('../integration/shop/brazil')],
  ['chile', 4, () => require('../integration/shop/chile')],
  ['colombia', 3, () => require('../integration/shop/colombia')],
  ['ecuador', 2, () => require('../integration/shop/ecuador')],
  ['mexico', 4, () => require('../integration/shop/mexico')],
  ['peru', 3, () => require('../integration/shop/peru')],
  ['capture', 2, () => require('../integration/admin/capture')],
  ['paymentByLink', 1, () => require('../integration/admin/paymentByLink')],
  ['refund', 1, () => require('../integration/admin/refund')],
];

describe('Cypress 16 dependency compatibility (local fixture only)', () => {
  it('bundles and registers all 11 legacy specs and all 33 scenarios', () => {
    const original = Object.fromEntries(
      ['describe', 'context', 'before', 'it'].map((name) => [name, globalThis[name]]),
    );
    const suites = [];
    const registered = [];
    const registerSuite = (name, callback) => {
      suites.push(name);
      try {
        callback();
      } finally {
        suites.pop();
      }
    };
    try {
      globalThis.describe = registerSuite;
      globalThis.context = registerSuite;
      globalThis.before = () => {};
      globalThis.it = (name, callback) => {
        expect(callback).to.be.a('function');
        registered.push([...suites, name].join(' / '));
      };
      for (const [name, count, load] of legacySpecs) {
        const before = registered.length;
        load();
        expect(registered.length - before, name).to.equal(count);
      }
    } finally {
      Object.assign(globalThis, original);
    }
    expect(registered).to.have.length(33);
    expect(new Set(registered).size).to.equal(33);
  });

  it('generates valid synthetic locale data and non-expired fixture cards', () => {
    for (const faker of [fakerES, fakerES_MX, fakerPT_BR]) {
      expect(faker.person.firstName()).to.be.a('string').and.not.be.empty;
      expect(faker.person.lastName()).to.be.a('string').and.not.be.empty;
      expect(faker.location.street()).to.be.a('string').and.not.be.empty;
      expect(faker.location.city()).to.be.a('string').and.not.be.empty;
      expect(faker.phone.number({ style: 'national' })).to.be.a('string').and.not.be.empty;
      expect(faker.internet.email({ provider: 'example.test' })).to.match(/@example\.test$/);
    }
    expect(futureExpiryDate(new Date('2026-12-31T00:00:00Z'))).to.equal('12/28');
  });

  it('validates an actual checkout schema and rejects invalid fixture input', () => {
    const valid = {
      firstName: 'Fixture', lastName: 'Customer', address: 'Example street',
      city: 'Curitiba', state: 'Parana', stateId: 'PR', country: 'Brazil',
      countryId: 'BR', zipcode: '80000000', phone: '41900000000',
      email: 'fixture@example.test', document: '278.517.215-98',
      paymentMethod: 'boleto',
    };
    const schema = CHECKOUT_SCHEMA.br.boleto();
    let accepted = false;
    validateSchema(schema, valid, () => { accepted = true; });
    expect(accepted).to.equal(true);
    let invalidError;
    let continued = false;
    try {
      validateSchema(schema, { ...valid, city: '' }, () => { continued = true; });
    } catch (error) {
      invalidError = error;
    }
    expect(continued).to.equal(false);
    expect(invalidError).to.be.instanceOf(Error);
    expect(invalidError.message).to.equal('Invalid checkout data: "city" is not allowed to be empty');
  });

  it('uses secure secret access and performs actual HTTP login, query and capture', () => {
    expect(Cypress.expose('ADMIN_PASSWORD')).to.be.undefined;
    expect(Cypress.expose('DEMO_INTEGRATION_KEY')).to.be.undefined;

    new Login(cy).login();
    cy.get('#fixture-login').should('have.text', 'Logged in');

    new Pay(cy).queryPayment('fixture-payment', (payment) => {
      expect(payment).to.deep.equal({
        amount_ext: '100.00',
        currency_ext: 'BRL',
        status: 'CO',
      });
      expect(Pay.paymentData({ amount_ext: '100.00' })).to.deep.equal({ currency_ext: 'BRL', amount_ext: '100.00' });
    });
    new Capture(cy).request('fixture-payment');
    cy.task('observedRequests').should('deep.equal', [
      { method: 'POST', path: '/wp-admin', authorized: true },
      { method: 'GET', path: '/ws/query', authorized: true },
      { method: 'GET', path: '/ws/capture/', authorized: true },
    ]);
  });
});
