/* global Cypress, it, describe, before, context, cy */

import * as R from 'ramda';
import { fakerES_MX as faker } from '@faker-js/faker';
import defaults from '../../../../defaults';
import { futureExpiryDate } from '../../../lib/test-card';
import {assertUrlStatus, wrapOrderAssertations} from '../../../../utils';
import Woocommerce from '../../../lib/operator';
import Pay from '../../../../pay/lib/operator';

const mock = (data) => (R.merge(
  data,
  {
    firstName: faker.person.firstName(),
    lastName: faker.person.lastName(),
    address: faker.location.street(),
    city: faker.location.city(),
    state: 'Ciudad de México',
    stateId: 'DF',
    zipcode: faker.location.zipCode(),
    phone: faker.phone.number({ style: 'national' }),
    email: faker.internet.email({ provider: 'example.test' }),
    country: 'Mexico',
    countryId: 'MX',
  },
));

let woocommerce;
let pay;

describe('Woocommerce', () => {
  before(() => {
    assertUrlStatus(Cypress.expose('DEMO_URL'));

    pay = new Pay(cy);
    woocommerce = new Woocommerce(cy);
  });

  context('Mexico', () => {
    context('Oxxo', () => {
      it('can buy `wonder womans purse` using oxxo to personal', () => {
        woocommerce.buyWonderWomansPurseWithOxxoToPersonal(mock(
          {
            paymentMethod: defaults.pay.api.DEFAULT_VALUES.paymentMethods.mx.oxxo.id,
          },
        ));
      });
    });

    context('Debit Card', () => {
      it('can buy `wonder womans purse`, using debit card', () => {
        const mockData = {
          paymentMethod: defaults.pay.api.DEFAULT_VALUES.paymentMethods.mx.debitcard.id,
          card: {
            name: faker.person.fullName(),
            number: defaults._globals.cardsWhitelist.visa,
            expiryDate: futureExpiryDate(),
            cvv: '123',
          },
        };

        woocommerce
          .buyWonderWomansPurseWithDebitCardToPersonal(mock(mockData));
      });
    });

    context('Credit Card', () => {
      it('can buy `wonder womans purse`, using credit card and create account without one-click', () => {
        const mockData = {
          paymentMethod: defaults.pay.api.DEFAULT_VALUES.paymentMethods.mx.creditcard.id,
          instalments: '3',
          card: {
            name: faker.person.fullName(),
            number: defaults._globals.cardsWhitelist.visa,
            expiryDate: futureExpiryDate(),
            cvv: '123',
          },
        };

        woocommerce
          .buyWonderWomansPurseWithCreditCardToPersonal(mock(mockData), (resp) => {
            pay.queryPayment(resp.hash, (payment) => {
              const checkoutPayment = Pay.paymentData({
                amount_ext: (Cypress.expose('JEANS_PRICE') + Cypress.expose('DEMO_INTEREST_RATE')).toFixed(2),
                payment_type_code: 'visa',
                instalments: '3',
                status: 'CO',
              });

              wrapOrderAssertations(payment, checkoutPayment);
            });
          });
      });
    });

    context('Spei', () => {
      it('can buy `wonder womans purse`, using Spei to personal', () => {
        const mockData = {
          paymentMethod: defaults.pay.api.DEFAULT_VALUES.paymentMethods.mx.spei.id,
        };

        woocommerce
          .buyWonderWomansPurseWithSpeiToPersonal(mock(mockData));
      });
    });
  });
});
