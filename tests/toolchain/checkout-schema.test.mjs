import assert from 'node:assert/strict';
import test from 'node:test';
import { CHECKOUT_SCHEMA } from '../woocommerce/lib/schemas/checkout.js';
import { validateSchema } from '../utils.js';

const expected = {
  ar: { efectivo: 'ArgentinaEfectivo', creditcard: 'ArgentinaCreditCard' },
  cl: { sencillito: 'ChileSencillito', servipag: 'ChileServiPag', webpay: 'ChileWebpay', multicaja: 'ChileMulticaja' },
  co: { pse: 'ColombiaPse', baloto: 'ColombiaBaloto', creditcard: 'ColombiaCreditCard' },
  bo: { pagosnet: 'BoliviaPagosnet' },
  ec: { safetyPay: 'EcuadorSafetyPay' },
  pe: { safetyPay: 'PeruSafetyPay', pagoEfectivo: 'PeruPagoEfectivo' },
  mx: { debitcard: 'MexicoDebitCard', creditcard: 'MexicoCreditCard', oxxo: 'MexicoOxxo', spei: 'MexicoSpei' },
  br: { creditcard: 'BrazilCreditCard', tef: 'BrazilTef', boleto: 'BrazilBoleto', banktransfer: 'BrazilBankTransfer' },
};

const fieldValues = {
  city: 'Test City',
  phone: '5550100',
  email: 'test@example.test',
  document: 'test-document',
  documentType: 'test-document-type',
  documentTypeId: 'test-document-type-id',
  state: 'Test State',
  country: 'Test Country',
  stateId: 'test-state-id',
  zipcode: '10000',
  address: 'Test Address',
  password: 'test-password',
  lastName: 'Test',
  countryId: 'br',
  firstName: 'Checkout',
  paymentMethod: 'creditcard',
  paymentType: 'Cash',
  instalments: '1',
};

const cardValues = { name: 'Checkout Test', number: 4111111111111111, cvv: '123', expiryDate: '12/30' };

function validInput(keys) {
  return Object.fromEntries(
    Object.entries(keys)
      .filter(([key]) => key !== 'schema')
      .map(([key, field]) => {
        if (key === 'card') {
          return [key, Object.fromEntries(Object.keys(field.keys).map((cardKey) => [cardKey, cardValues[cardKey]]))];
        }
        assert.ok(Object.hasOwn(fieldValues, key), `No fixture value for field ${key}`);
        return [key, fieldValues[key]];
      }),
  );
}

test('all 21 legacy checkout contract factories are present', () => {
  assert.deepEqual(Object.keys(CHECKOUT_SCHEMA), Object.keys(expected));
  for (const [country, methods] of Object.entries(expected)) {
    assert.deepEqual(Object.keys(CHECKOUT_SCHEMA[country]).filter((method) => method !== 'compliance'), Object.keys(methods));
  }
});

for (const [country, methods] of Object.entries(expected)) {
  for (const [method, label] of Object.entries(methods)) {
    test(`${label}: accepts valid data and rejects missing/incorrect fields before checkout`, () => {
      const schema = CHECKOUT_SCHEMA[country][method]();
      const { keys } = schema.describe();
      const input = validInput(keys);
      let callbacks = 0;
      const next = () => { callbacks += 1; };

      validateSchema(schema, input, next);
      assert.equal(callbacks, 1);

      for (const [key, field] of Object.entries(keys)) {
        if (field.flags?.presence !== 'required') continue;
        const { [key]: omitted, ...invalid } = input;
        assert.throws(() => validateSchema(schema, invalid, next), new RegExp(`Invalid checkout data:.*${key}`));
      }

      assert.throws(() => validateSchema(schema, { ...input, city: 123 }, next), new RegExp(`Invalid checkout data:.*city`));
      assert.throws(() => validateSchema(schema, { ...input, schema: label }, next), new RegExp(`Invalid checkout data:`));
      if (keys.card) {
        assert.throws(() => validateSchema(schema, { ...input, card: { ...input.card, cvv: undefined } }, next), new RegExp(`Invalid checkout data:.*cvv`));
      }
      assert.equal(callbacks, 1, 'invalid checkout data must not trigger the continuation');
    });
  }
}
