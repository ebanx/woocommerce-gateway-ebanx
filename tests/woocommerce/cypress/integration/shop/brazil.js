/* global Cypress, it, describe, before, context, cy */

import * as R from 'ramda';
import { fakerPT_BR as faker } from '@faker-js/faker';
import defaults from '../../../../defaults';
import { futureExpiryDate } from '../../../lib/test-card';
import { assertUrlStatus, wrapOrderAssertations } from '../../../../utils';
import Woocommerce from '../../../lib/operator';
import Pay from '../../../../pay/lib/operator';
import Admin from '../../../lib/admin/operator';

const mock = (data) => (R.merge(
  data,
  {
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
  },
));

let pay;
let admin;
let woocommerce;

describe('Woocommerce', () => {
  before(() => {
    assertUrlStatus(Cypress.expose('DEMO_URL'));

    pay = new Pay(cy);
    admin = new Admin(cy);
    woocommerce = new Woocommerce(cy);
  });

  context('Brazil', () => {
    context('Boleto', () => {
      it('can buy `wonder womans purse` using boleto to personal, cancel it and notify', () => {
        admin.login();
        woocommerce.buyWonderWomansPurseWithBoletoToPersonal(mock(
          {
            paymentMethod: defaults.pay.api.DEFAULT_VALUES.paymentMethods.br.boleto.id,
          },
        ), (resp) => {
          woocommerce.cancelPayment(resp.orderNumber);

          admin.notifyPayment(resp.hash) // @note: This is needed because pay can't notify localhost.
            .checkPaymentStatusOnPlatform(resp.orderNumber, 'Cancelled');
          cy.clearCookies();
        });
      });
    });

    context('BankTransfer', () => {
      it('can buy `wonder womans purse` using banktransfer to personal, cancel it and notify', () => {
        admin.login();
        woocommerce.buyWonderWomansPurseWithBankTransferToPersonal(mock(
          {
            paymentMethod: defaults.pay.api.DEFAULT_VALUES.paymentMethods.br.banktransfer.id,
          },
        ), (resp) => {
          woocommerce.cancelPayment(resp.orderNumber);

          admin.notifyPayment(resp.hash) // @note: This is needed because pay can't notify localhost.
            .checkPaymentStatusOnPlatform(resp.orderNumber, 'Failed');
          cy.clearCookies();
        });
      });
    });

    context('Credit Card', () => {
      it('can buy `wonder womans purse`, create account and can one-click', () => {
        const mockData = {
          paymentMethod: defaults.pay.api.DEFAULT_VALUES.paymentMethods.br.creditcard.id,
          instalments: '3',
          card: {
            number: defaults._globals.cardsWhitelist.visa,
            expiryDate: futureExpiryDate(),
            cvv: '123',
          },
          password: faker.internet.password(),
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

              woocommerce.buyWonderWomansPurseByOneClick(mockData.card.cvv);
            });
          });
      });

      it('can buy with manual review option', () => {
        admin
          .login()
          .toggleManualReviewOption();

        cy.clearCookies();

        const mockData = {
          paymentMethod: defaults.pay.api.DEFAULT_VALUES.paymentMethods.br.creditcard.id,
          instalments: '1',
          card: {
            number: defaults._globals.cardsWhitelist.visa,
            expiryDate: futureExpiryDate(),
            cvv: '123',
          },
        };

        woocommerce
          .buyWonderWomansPurseWithCreditCardToPersonal(mock(mockData), (resp) => {
            pay.queryPayment(resp.hash, (payment) => {
              const checkoutPayment = Pay.paymentData({
                amount_ext: (Cypress.expose('JEANS_PRICE')).toFixed(2),
                payment_type_code: 'visa',
                instalments: '1',
                status: 'PE',
                capture_available: false,
              });

              wrapOrderAssertations(payment, checkoutPayment);

              admin
                .login()
                .toggleManualReviewOption();

              cy.clearCookies();
            });
          });
      });
    });

    context('Tef', () => {
      it('can buy `wonder womans purse` using tef (Itaú) to personal', () => {
        woocommerce.buyWonderWomansPurseWithTefToPersonal(mock(
          {
            paymentMethod: defaults.pay.api.DEFAULT_VALUES.paymentMethods.br.tef.id,
            paymentType: defaults.pay.api.DEFAULT_VALUES.paymentMethods.br.tef.types.itau.label,
          },
        ));
      });
    });
  });
});
