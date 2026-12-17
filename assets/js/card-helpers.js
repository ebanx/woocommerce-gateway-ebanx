(function (window) {
  'use strict';

  var MESSAGES_BR = {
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

  var MESSAGES_ES = {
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

  window.wc_ebanx_card_helpers = {
    maskCardNumber: function (cardNumber) {
      if (!cardNumber) {
        return '';
      }
      if (cardNumber.length <= 4) {
        return new Array(cardNumber.length + 1).join('x');
      }
      if (cardNumber.length <= 10) {
        return new Array(cardNumber.length - 4 + 1).join('x') + cardNumber.slice(-4);
      }
      return cardNumber.slice(0, 6) + new Array(cardNumber.length - 10 + 1).join('x') + cardNumber.slice(-4);
    },

    formatDueDate: function (expires) {
      var month = parseInt(expires && expires.month, 10);
      var year = parseInt(expires && expires.year, 10);
      if (!month || month < 1 || month > 12 || !year || year < 0) {
        return null;
      }
      if (year < 100) {
        year += 2000;
      }
      var paddedMonth = month < 10 ? '0' + month : String(month);
      return paddedMonth + '/' + year;
    },

    getError: function (error, country) {
      var isBrazil = country === 'br';
      var rawMessage = (error && error.message) || '';
      var codeMatch = rawMessage.match(/status code "([^"]+)"/);
      var code = codeMatch && codeMatch[1];

      if (!code) {
        return isBrazil
          ? 'Não foi possível processar o pagamento. Por favor, tente novamente.'
          : 'No fue posible procesar el pago. Por favor, inténtalo de nuevo.';
      }

      var messages = isBrazil ? MESSAGES_BR : MESSAGES_ES;
      var cardFallback = isBrazil
        ? 'Verifique se os dados do cartão estão corretos.'
        : 'Por favor, verifica que la información de la tarjeta esté correcta.';

      return messages[code] || cardFallback;
    }
  };
}(window));
