/* global Cypress, it, describe, before, context, cy */

import * as R from 'ramda';
import { fakerES as faker } from '@faker-js/faker';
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
    state: faker.location.state(),
    zipcode: faker.location.zipCode(),
    document: '1078578409',
    phone: faker.phone.number({ style: 'national' }),
    email: faker.internet.email({ provider: 'example.test' }),
    country: 'Colombia',
    countryId: 'CO',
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

  context('Colombia', () => {
    context('Pse', () => {
      it('can buy `wonder womans purse` using Pse to personal', () => {
        woocommerce.buyWonderWomansPurseWithPseToPersonal(mock(
          {
            paymentMethod: defaults.pay.api.DEFAULT_VALUES.paymentMethods.co.pse.id,
            paymentType: defaults.pay.api.DEFAULT_VALUES.paymentMethods.co.pse.types.agrario,
          },
        ));
      });
    });

    context('Baloto', () => {
      it('can buy `wonder womans purse` using Baloto to personal', () => {
        woocommerce.buyWonderWomansPurseWithBalotoToPersonal(mock(
          {
            paymentMethod: defaults.pay.api.DEFAULT_VALUES.paymentMethods.co.baloto.id,
          },
        ));
      });
    });

    context('Credit Card', () => {
      it('can buy `wonder womans purse`, using credit card', () => {
        const mockData = {
          paymentMethod: defaults.pay.api.DEFAULT_VALUES.paymentMethods.co.creditcard.id,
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
  });
});
