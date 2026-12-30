/* global Cypress, it, describe, before, context, cy */

import * as R from 'ramda';
import { fakerES as faker } from '@faker-js/faker';
import defaults from '../../../../defaults';
import { assertUrlStatus } from '../../../../utils';
import Woocommerce from '../../../lib/operator';

const mock = (data) => (R.merge(
  data,
  {
    firstName: faker.person.firstName(),
    lastName: faker.person.lastName(),
    address: faker.location.street(),
    city: faker.location.city(),
    state: faker.location.state(),
    zipcode: faker.location.zipCode(),
    phone: faker.phone.number({ style: 'national' }),
    email: faker.internet.email({ provider: 'example.test' }),
    country: 'Ecuador',
    countryId: 'EC',
  },
));

let woocommerce;

describe('Woocommerce', () => {
  before(() => {
    assertUrlStatus(Cypress.expose('DEMO_URL'));

    woocommerce = new Woocommerce(cy);
  });

  context('Ecuador', () => {
    context('SafetyPay', () => {
      it('can buy `wonder womans purse` using SafetyPay(CASH) to personal', () => {
        woocommerce.buyWonderWomansPurseWithSafetyPayToPersonal(mock(
          {
            paymentType: defaults.pay.api.DEFAULT_VALUES.paymentMethods.ec.safetyPay.types.cash,
          },
        ));
      });

      it('can buy `wonder womans purse` using SafetyPay(ONLINE) to personal', () => {
        woocommerce.buyWonderWomansPurseWithSafetyPayToPersonal(mock(
          {
            paymentType: defaults.pay.api.DEFAULT_VALUES.paymentMethods.ec.safetyPay.types.online,
          },
        ));
      });
    });
  });
});
