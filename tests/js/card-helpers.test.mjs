import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const helperPath = path.resolve(__dirname, '../../assets/js/card-helpers.js');

function loadCardHelpers() {
  const code = fs.readFileSync(helperPath, 'utf8');
  const sandbox = { window: {} };
  vm.runInNewContext(code, sandbox, { filename: helperPath });
  assert.ok(sandbox.window.wc_ebanx_card_helpers, 'wc_ebanx_card_helpers must be attached to window');
  return sandbox.window.wc_ebanx_card_helpers;
}

const helpers = loadCardHelpers();

test('maskCardNumber handles empty and nullish inputs', () => {
  assert.equal(helpers.maskCardNumber(''), '');
  assert.equal(helpers.maskCardNumber(null), '');
  assert.equal(helpers.maskCardNumber(undefined), '');
});

test('maskCardNumber masks short card fragments without leaking digits', () => {
  assert.equal(helpers.maskCardNumber('1'), 'x');
  assert.equal(helpers.maskCardNumber('1234'), 'xxxx');
  assert.equal(helpers.maskCardNumber('12345'), 'x2345');
  assert.equal(helpers.maskCardNumber('1234567890'), 'xxxxxx7890');
});

test('maskCardNumber preserves BIN (first 6) and last 4 for standard cards including Mastercard 2-series', () => {
  assert.equal(helpers.maskCardNumber('2233570000001234'), '223357xxxxxx1234');
  assert.equal(helpers.maskCardNumber('4111111111111111'), '411111xxxxxx1111');
  assert.equal(helpers.maskCardNumber('378282246310005'), '378282xxxxx0005');
  assert.equal(helpers.maskCardNumber('30569309025904'), '305693xxxx5904');
});

test('formatDueDate normalizes 2-digit and 4-digit years and pads single-digit months', () => {
  assert.equal(helpers.formatDueDate({ month: 1, year: 28 }), '01/2028');
  assert.equal(helpers.formatDueDate({ month: '9', year: '29' }), '09/2029');
  assert.equal(helpers.formatDueDate({ month: 12, year: 2030 }), '12/2030');
  assert.equal(helpers.formatDueDate({ month: '10', year: '2027' }), '10/2027');
});

test('formatDueDate rejects invalid months, years, and missing payloads', () => {
  assert.equal(helpers.formatDueDate(null), null);
  assert.equal(helpers.formatDueDate(undefined), null);
  assert.equal(helpers.formatDueDate({}), null);
  assert.equal(helpers.formatDueDate({ month: 0, year: 2028 }), null);
  assert.equal(helpers.formatDueDate({ month: 13, year: 2028 }), null);
  assert.equal(helpers.formatDueDate({ month: -2, year: 2028 }), null);
  assert.equal(helpers.formatDueDate({ month: 6, year: 0 }), null);
  assert.equal(helpers.formatDueDate({ month: 6, year: -1 }), null);
  assert.equal(helpers.formatDueDate({ month: 'abc', year: '2028' }), null);
});

test('getError returns Portuguese messages for br and Spanish messages for other LatAm countries', () => {
  const knownCodes = [
    'BP-DR-48',
    'BP-DR-49',
    'BP-DR-51',
    'BP-DR-54',
    'BP-DR-55',
    'BP-DR-56',
    'BP-DR-57',
    'BP-DR-67',
    'BP-DR-75',
    'BP-DR-77',
    'BP-DR-83',
    'BP-DR-95',
    'BP-DR-101',
    'BP-DR-124',
    'BP-R-32'
  ];

  for (const code of knownCodes) {
    const err = { message: `Request failed with status code "${code}"` };
    const brMsg = helpers.getError(err, 'br');
    const esMsg = helpers.getError(err, 'mx');
    assert.ok(brMsg.length > 0, `br message for ${code} must be non-empty`);
    assert.ok(esMsg.length > 0, `es message for ${code} must be non-empty`);
    assert.notEqual(brMsg, esMsg, `br and es messages for ${code} should differ`);
  }

  assert.match(helpers.getError({ message: 'status code "BP-DR-75"' }, 'br'), /inválido/i);
  assert.match(helpers.getError({ message: 'status code "BP-DR-75"' }, 'co'), /inválido/i);
});

test('getError falls back safely on unknown status codes or missing error messages', () => {
  assert.equal(
    helpers.getError({ message: 'status code "BP-UNKNOWN-999"' }, 'br'),
    'Verifique se os dados do cartão estão corretos.'
  );
  assert.equal(
    helpers.getError({ message: 'status code "BP-UNKNOWN-999"' }, 'ar'),
    'Por favor, verifica que la información de la tarjeta esté correcta.'
  );
  assert.equal(
    helpers.getError({ message: 'Network error' }, 'br'),
    'Não foi possível processar o pagamento. Por favor, tente novamente.'
  );
  assert.equal(
    helpers.getError(null, 'cl'),
    'No fue posible procesar el pago. Por favor, inténtalo de nuevo.'
  );
});
