/* global Cypress */

import * as R from 'ramda';
import { composeName } from '../../utils';

export default class Pay {
  constructor(cy) {
    this.cy = cy;
  }

  static customerData (checkoutData, object = {}) {
    return R.merge({
      email: R.pipe(R.pick(['email']), R.values, R.join(''), R.toLower)(checkoutData),
      name: composeName(checkoutData),
    }, object);
  }

  static paymentData (data) {
    return R.merge({
      currency_ext: Cypress.expose('DEMO_CURRENCY'),
    }, data);
  }

  queryPayment(hash, next) {
    this.cy.env(['DEMO_INTEGRATION_KEY'], { log: false }).then(({ DEMO_INTEGRATION_KEY }) => {
      this.cy.request({
        method: 'GET',
        url: `${Cypress.expose('DEMO_PAY_API_URL')}/query`,
        qs: { hash, integration_key: DEMO_INTEGRATION_KEY },
        log: false,
      }).then((response) => {
        if (response.status !== 200 || response.body.status !== 'SUCCESS') {
          throw new Error('Pay query did not return SUCCESS');
        }

        if (typeof next === 'function') {
          next(response.body.payment);
        }
      });
    });
  }
}
