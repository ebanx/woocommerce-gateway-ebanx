# E2E TESTS ❤

Our e2e tests, is an assortment of [Cypress](https://www.cypress.io/) artifacts, to facilitate and clarify the creation, execution and maintenance of end-to-end automated tests that run covering several journeys of EBANX Woocommerce Plugin.

## Setup and run

Use the Node version pinned in the root `.nvmrc` (24.22.1) and npm 11.19.1 (or a compatible newer npm 11), then install the pinned test dependencies from the lockfile:

```sh
cd tests
npm ci --ignore-scripts
npm run cypress:install
npm run cypress:verify
npm run lint
npm run test:toolchain
npm run test:cypress:compatibility
```

The compatibility command uses an isolated loopback fixture and proves all 11 legacy
spec files and their 33 scenarios register under Cypress 16. It also exercises
the migrated Faker data, login and Pay request helpers through a local HTTP
fixture, including positive and negative checkout schema cases. It is **not** full WordPress/Pay E2E coverage. The toolchain CI job runs this fixture in headless Chrome.

Run `npm run lint:staged` locally before committing. npm comes from the pinned
Node runtime; the old bundled npm and auto-installing pre-commit packages are
not needed. CI independently runs lint and the dependency contract tests.
Use `npm audit` to inspect the complete locked test dependency graph.

Configure an independently provisioned, disposable WordPress/WooCommerce test
site with a local Pay stub before running the legacy checkout and admin journeys.
The CI compatibility smoke does not provision or execute these full journeys.
Copy `woocommerce/cypress.env.example.json` to the ignored
`woocommerce/cypress.env.json` and fill in only disposable test credentials.
Both URL values must use loopback hosts. Keep the WordPress transport blocked
from all external Pay endpoints; the Cypress URL guard is not a server egress
firewall. The fixture must provide the Jeans product, supported country
payment methods, and the expected admin and Pay lifecycles.

```sh
EBANX_CYPRESS_ISOLATED=1 npm run test:woocommerce
EBANX_CYPRESS_ISOLATED=1 TEST_COUNTRY=brazil npm test
EBANX_CYPRESS_ISOLATED=1 npm run cypress:open
EBANX_CYPRESS_ISOLATED=1 bash bin/admin-test.sh
```

The country runner rejects unknown country names, the admin runner selects
only the three admin specs, and all commands propagate Cypress's exit status.
No live merchant accounts or Pay keys should be used.

## Collaborators

Our test interface provides some useful objects and frameworks to help you in your test suite.

1. [Faker](https://fakerjs.dev/)
2. [Utils.js]()
3. [Defaults.js]()
4. [Ramda](http://ramdajs.com/)
5. [Joi](https://github.com/hapijs/joi)

### Operators 

Operators are responsible for performing high-level functions across different journeys.
Even though all operator are initially implemented using the _actual_ user interface, i.e. using the browser, the plan is to provide alternate interchangeable operators, that either simulate or bypass the public API in order to achieve faster tests.


#### Example

*UI* example:

```js
import Cart from './pages/cart';
import MyOrders from './pages/myOrders';
import WonderWomansPurse from './pages/wonderWomansPurse';

const buyWonderWomansPurse = Symbol('buyWonderWomansPurse');

export default class Woocommerce {
  constructor(cy) {
    this.cy = cy;
    this.pages = {
      cart: new Cart(cy),
      myOrders: new MyOrders(cy),
      wonderWomansPurse: new WonderWomansPurse(cy),
    };
  }

  [buyWonderWomansPurse]() {
    this.pages.wonderWomansPurse
      .buy();

    this.pages.cart
      .proceedToCheckoutWithOpened();
  }

  buyWonderWomansPurseByOneClick(cvv) {
    this.pages.wonderWomansPurse
      .buyByOneClick(cvv);

    this.pages.myOrders
      .stillOnView();

    return this;
  }
}
```

*API* example: 

```js
export default class Api {
  constructor(cy) {
    this.cy = cy;
  }

  sampleRequest() {
    cypress
      .request({
        method: 'POST',
        headers: {
          'Content-Type': 'application/json'
        },
        body: {
          sample: '...'
        },
        url: '...'
      })
      .then((response) => {
        if (response.status != 200) {
          throw new Error(JSON.stringify(response));
        }

        return response;
      });
  }
}
```

### Pages 

Pages are responsible for providing DOM object manipulation.

#### Example

```js
/* global Cypress, expect */

const url = Symbol('url');

export default class WonderWomansPurse {
  constructor(cy) {
    this.cy = cy;
  }

  [url]() {
    return `${Cypress.expose('DEMO_URL')}/index.php/wonder-woman-s-purse.html`;
  }

  visit() {
    this.cy
      .visit(this[url]())
      .url()
      .then(($url) => {
        expect($url).to.equal(this[url]());
      });

    return this;
  }
}

```

### Schemas 

Schemas are responsible for providing system common objects validations, using [Joi.js](https://github.com/hapijs/joi).

#### Example

```js
import * as R from 'ramda';
import Joi from 'joi';
import defaults from '../../../defaults';

export const CHECKOUT_SCHEMA = {
  pe: {
    compliance: () => ({
      city: Joi.string().required(),
      phone: Joi.string().required(),
      email: Joi.string().required(),
      state: Joi.string().required(),
      country: Joi.string().required(),
      zipcode: Joi.string().required(),
      address: Joi.string().required(),
      password: Joi.string().optional(),
      document: Joi.string().required(),
      lastName: Joi.string().required(),
      countryId: Joi.string().required(),
      firstName: Joi.string().required(),
      paymentMethod: Joi.any().allow(
        R.pluck('id')(
          R.values(
            defaults.pay.api.DEFAULT_VALUES.paymentMethods.pe
          )
        )
      ).optional(),
    }),
    pagoEfectivo() {
      return Joi.object().keys(
        Object.assign(
          {},
          this.compliance(),
          {
            schema: 'PeruPagoEfectivo',
          }
        )
      ).without('schema', R.keys(this.compliance()));
    },
  },
};
```

Your schema should always contain the `schema` property.

### Elements:

1. Your operator should never provide page access to your tests.
2. Your operators and pages should whenever possible return `self` to use chain pattern call methods.
3. Your page should never provide access for your elements.
4. Try to use functional programming and Ramda.js
5. Default values or common test value must be in defaults.js
5. Commons interface values or functions must be in utils.js
6. See Cypress [best practices](https://docs.cypress.io/guides/references/best-practices.html#content-inner)
