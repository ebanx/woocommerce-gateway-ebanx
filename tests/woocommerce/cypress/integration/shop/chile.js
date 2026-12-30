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
    document: '123456789',
    phone: faker.phone.number({ style: 'national' }),
    email: faker.internet.email({ provider: 'example.test' }),
    country: 'Chile',
    countryId: 'CL',
  },
));

let woocommerce;

describe('Woocommerce', () => {
  before(() => {
    assertUrlStatus(Cypress.expose('DEMO_URL'));

    woocommerce = new Woocommerce(cy);
  });

  context('Chile', () => {
    context('Sencillito', () => {
      it('can buy `wonder womans purse` using Sencillito to personal', () => {
        woocommerce.buyWonderWomansPurseWithSencillitoToPersonal(mock(
          {
            paymentMethod: defaults.pay.api.DEFAULT_VALUES.paymentMethods.cl.sencillito.id,
          },
        ));
      });
    });

    context('ServiPag', () => {
      it('can buy `wonder womans purse` using ServiPag to personal', () => {
        woocommerce.buyWonderWomansPurseWithServiPagToPersonal(mock(
          {
            paymentMethod: defaults.pay.api.DEFAULT_VALUES.paymentMethods.cl.servipag.id,
          },
        ));
      });
    });

    context('Webpay', () => {
      it('can buy `wonder womans purse` using Webpay to personal', () => {
        woocommerce.buyWonderWomansPurseWithWebpayToPersonal(mock(
          {
            paymentMethod: defaults.pay.api.DEFAULT_VALUES.paymentMethods.cl.webpay.id,
          },
        ));
      });
    });

    context('Multicaja', () => {
      it('can buy `wonder womans purse` using Multicaja to personal', () => {
        woocommerce.buyWonderWomansPurseWithMulticajaToPersonal(mock(
          {
            paymentMethod: defaults.pay.api.DEFAULT_VALUES.paymentMethods.cl.multicaja.id,
          },
        ));
      });
    });
  });
});
