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
    document: '9882884-2',
    address: faker.location.street(),
    city: faker.location.city(),
    state: 'Amazonas',
    stateId: 'AMA',
    zipcode: faker.location.zipCode(),
    phone: faker.phone.number({ style: 'national' }),
    email: faker.internet.email({ provider: 'example.test' }),
    country: 'Peru',
    countryId: 'PE',
  },
));

let woocommerce;

describe('Woocommerce', () => {
  before(() => {
    assertUrlStatus(Cypress.expose('DEMO_URL'));

    woocommerce = new Woocommerce(cy);
  });

  context('Peru', () => {
    context('PagoEfectivo', () => {
      it('can buy `wonder womans purse` using PagoEfectivo to personal', () => {
        woocommerce.buyWonderWomansPurseWithPagoEfectivoToPersonal(mock(
          {
            paymentMethod: defaults.pay.api.DEFAULT_VALUES.paymentMethods.pe.pagoEfectivo.id,
          },
        ));
      });
    });

    context('SafetyPay', () => {
      it('can buy `wonder womans purse` using SafetyPay(CASH) to personal', () => {
        woocommerce.buyWonderWomansPurseWithSafetyPayToPersonal(mock(
          {
            paymentMethod: defaults.pay.api.DEFAULT_VALUES.paymentMethods.pe.safetyPay.id,
            paymentType: defaults.pay.api.DEFAULT_VALUES.paymentMethods.pe.safetyPay.types.cash,
          },
        ));
      });

      it('can buy `wonder womans purse` using SafetyPay(ONLINE) to personal', () => {
        woocommerce.buyWonderWomansPurseWithSafetyPayToPersonal(mock(
          {
            paymentMethod: defaults.pay.api.DEFAULT_VALUES.paymentMethods.pe.safetyPay.id,
            paymentType: defaults.pay.api.DEFAULT_VALUES.paymentMethods.pe.safetyPay.types.online,
          },
        ));
      });
    });
  });
});
