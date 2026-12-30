/* global Cypress, it, describe, before, context, cy */

import { fakerPT_BR as faker } from '@faker-js/faker';

import defaults from '../../../../defaults';
import { futureExpiryDate } from '../../../lib/test-card';
import Woocommerce from '../../../lib/operator';
import Admin from '../../../lib/admin/operator';
import { assertUrlStatus } from '../../../../utils';

let woocommerce;
let admin;

const checkoutData = {
  firstName: faker.person.firstName(),
  lastName: faker.person.lastName(),
  address: faker.location.street(),
  city: faker.location.city(),
  state: 'Bahia',
  stateId: 'BA',
  country: 'Brazil',
  countryId: 'BR',
  zipcode: '80230180',
  phone: faker.phone.number({ style: 'national' }),
  email: faker.internet.email({ provider: 'example.test' }),
  document: '278.517.215-98',
  paymentMethod: defaults.pay.api.DEFAULT_VALUES.paymentMethods.br.creditcard.id,
  instalments: '1',
  card: {
    number: defaults._globals.cardsWhitelist.visa,
    expiryDate: futureExpiryDate(),
    cvv: '123',
  },
};

describe('Woocommerce', () => {
  before(() => {
    assertUrlStatus(Cypress.expose('DEMO_URL'));

    woocommerce = new Woocommerce(cy);
    admin = new Admin(cy);
  });

  context('Admin', () => {
    context('Capture', () => {
      it('can capture payment mannually', () => {
        admin
          .login()
          .toggleCaptureOption()
          .logout();

        woocommerce.buyWonderWomansPurseWithCreditCardToPersonal(checkoutData, (resp) => {
          admin
            .login()
            .captureCreditCardPayment(resp.orderNumber)
            .toggleCaptureOption()
            .logout();
        });
      });

      it('can capture and notify through API', () => {
        admin
          .login()
          .toggleCaptureOption()
          .logout();

        woocommerce.buyWonderWomansPurseWithCreditCardToPersonal(checkoutData, (resp) => {
          admin
            .captureCreditCardPaymentThroughAPI(resp.hash)
            .notifyPayment(resp.hash)
            .login()
            .checkPaymentStatusOnPlatform(resp.orderNumber, 'Processing')
            .toggleCaptureOption()
            .logout();
        });
      });
    });
  });
});
