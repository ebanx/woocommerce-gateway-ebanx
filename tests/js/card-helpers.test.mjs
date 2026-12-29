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

const EXPECTED_MESSAGES_BR = {
  'BP-DR-48': 'Verifique se os dados do cartão estão corretos.',
  'BP-DR-49': 'Ei, você esqueceu de preencher o número do seu cartão.',
  'BP-DR-51': 'Ei, faltou uma informação aqui! Preencha com o nome que aparece em seu cartão.',
  'BP-DR-54': 'Ops, faltou o CVV do cartão.',
  'BP-DR-55': 'Por favor, verifique o código de segurança (CVV) do cartão.',
  'BP-DR-56': 'Ei, faltou preencher a data de vencimento do cartão.',
  'BP-DR-57': 'A data do cartão deve estar no formato MM/AA.',
  'BP-DR-67': 'A data de validade do cartão é inválida ou está expirada.',
  'BP-DR-75': 'O número do cartão informado é inválido. Confira se não houve um erro de digitação e tente de novo.',
  'BP-DR-77': 'Por favor, escolha um país válido.',
  'BP-DR-83': 'Não processamos cartões emitidos fora do país. Por favor, use outro cartão ou escolha outro método de pagamento.',
  'BP-DR-95': 'Ops, confira se você preencheu mesmo com o seu nome e não com o número do cartão.',
  'BP-DR-101': 'Ops! Esse cartão não está liberado para fazer compras na internet. Entre em contato com o seu banco para mais informações.',
  'BP-DR-124': 'Não foi possível concluir a transação. Por favor, tente novamente.',
  'BP-R-32': 'Esta compra excedeu o limite permitido no EBANX.'
};

const EXPECTED_MESSAGES_ES = {
  'BP-DR-48': 'Por favor, verifica que la información de la tarjeta esté correcta.',
  'BP-DR-49': '¡Ey!, olvidaste introducir el número de tu tarjeta.',
  'BP-DR-51': '¡Ups!, faltó llenar este campo. Llénalo con el nombre que aparece en tu tarjeta.',
  'BP-DR-54': '¡Ups!, faltó el CVV de la tarjeta.',
  'BP-DR-55': 'Por favor, verifica el código de seguridad (CVV) de la tarjeta.',
  'BP-DR-56': '¡Ey!, has omitido la fecha de vencimiento de la tarjeta.',
  'BP-DR-57': 'Por favor, escribe la fecha en el formato MM/AA.',
  'BP-DR-67': 'La fecha de vencimiento de la tarjeta no es válida o está vencida.',
  'BP-DR-75': 'El número de la tarjeta es inválido. Confirma si no hay un error de escritura y vuelve a intentarlo.',
  'BP-DR-77': 'Por favor, escoge un país válido.',
  'BP-DR-83': 'No procesamos tarjetas emitidas fuera del país. Por favor, utilice otra tarjeta, o seleccione otro método de pago.',
  'BP-DR-95': '¡Ups! Confirma que hayas llenado este campo con tu nombre y no con otros datos de la tarjeta.',
  'BP-DR-101': '¡Lo sentimos!, vuelve a intentarlo con otra tarjeta.',
  'BP-DR-124': 'No se pudo completar la transacción. Por favor, inténtalo de nuevo.',
  'BP-R-32': 'Esta compra es mayor que el límite permitido para las compras realizadas en EBANX.'
};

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

test('getError maps all 15 EBANX status codes to exact Portuguese messages for br', () => {
  for (const [code, expected] of Object.entries(EXPECTED_MESSAGES_BR)) {
    const err = { message: `Request failed with status code "${code}"` };
    assert.equal(helpers.getError(err, 'br'), expected, `br mapping mismatch for ${code}`);
  }
});

test('getError maps all 15 EBANX status codes to exact Spanish messages for non-br countries', () => {
  for (const [code, expected] of Object.entries(EXPECTED_MESSAGES_ES)) {
    const err = { message: `Request failed with status code "${code}"` };
    assert.equal(helpers.getError(err, 'mx'), expected, `es mapping mismatch for ${code}`);
  }
});

test('getError uses shared Spanish language selection across all non-br LatAm markets', () => {
  const err = { message: 'Request failed with status code "BP-DR-67"' };
  for (const country of ['mx', 'co', 'ar', 'cl', 'pe', 'ec', 'bo']) {
    assert.equal(
      helpers.getError(err, country),
      EXPECTED_MESSAGES_ES['BP-DR-67'],
      `expected Spanish expiry message for ${country}`
    );
  }
  assert.equal(helpers.getError(err, 'br'), EXPECTED_MESSAGES_BR['BP-DR-67']);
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
