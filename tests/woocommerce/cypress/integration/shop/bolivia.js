/* global Cypress, it, describe, before, context, cy */

import * as R from 'ramda';
import { fakerES as faker } from '@faker-js/faker';
import defaults from '../../../../defaults';
import {assertUrlStatus} from '../../../../utils';
import Woocommerce from '../../../lib/operator';

const mock = (data) => (R.merge(
  data,
  {
    firstName: faker.person.firstName(),
    lastName: faker.person.lastName(),
    address: faker.location.street(),
    state: 'Beni',
    stateId: 'H',
    country: 'Bolivia',
    countryId: 'BO',
    city: faker.location.city(),
    phone: faker.phone.number({ style: 'national' }),
    email: faker.internet.email({ provider: 'example.test' }),
  },
));

let woocommerce;

describe('Woocommerce', () => {
  before(() => {
    assertUrlStatus(Cypress.expose('DEMO_URL'));

    woocommerce = new Woocommerce(cy);
  });

  context('Bolivia', () => {
    context('Pagosnet', () => {
      it('can buy `wonder womans purse` using Pagosnet', () => {
        woocommerce.buyWonderWomansPurseWithPagosnet(mock(
          {
            paymentMethod: defaults.pay.api.DEFAULT_VALUES.paymentMethods.bo.pagosnet.id,
          },
        ));
      });
    });
  });
});
