/* global wc_ebanx_params, EBANX, wc_ebanx_card_helpers */
if (typeof EBANX !== 'undefined' && typeof wc_ebanx_params !== 'undefined' && wc_ebanx_params.mode) {
	EBANX.prepareCastle({ mode: wc_ebanx_params.mode });
}

jQuery( function($) {
	/**
	 * Object to handle EBANX payment forms.
	 */
	var wc_ebanx_form = {
		isSubmitting: false,

		/**
		 * Initialize event handlers and UI state.
		 */
		init: function( form ) {
			this.form = form;

			$(this.form)
				.on('click', '#place_order', this.onSubmit)
        .on('submit checkout_place_order_ebanx-credit-card-br')
				.on('submit checkout_place_order_ebanx-credit-card-mx')
        .on('submit checkout_place_order_ebanx-credit-card-co');

			$(document.body).on('checkout_error', function () {
				wc_ebanx_form.isSubmitting = false;
			});

			$(document)
				.on(
					'change',
					'#wc-ebanx-cc-form :input',
					this.onCCFormChange
				)
				.on(
					'ebanxErrorCreditCard',
					this.onError
				);
		},

		isEBANXPaymentMethod: function () {
			return $('input[value*=ebanx-credit-card]').is(':checked') && (!$('input[name="wc-ebanx-payment-token"]:checked').length || 'new' === $('input[name="wc-ebanx-payment-token"]:checked').val());
		},

		hasToken: function () {
			return 0 < $('input#ebanx_token').length;
		},

		hasDeviceFingerprint: function () {
			return 0 < $('input#ebanx_device_fingerprint').length;
		},

		block: function () {
			wc_ebanx_form.form.block({
				message: null,
				overlayCSS: {
					background: '#fff',
					opacity: 0.6
				}
			});
		},

		unblock: function () {
			wc_ebanx_form.form.unblock();
		},

		onError: function (e, res) {
      wc_ebanx_form.removeErrors();

			var err = res && res.error;
			var country = (res && res.country) || wc_ebanx_form.getCountry();

			$('#ebanx-credit-cart-form').prepend($('<p class="woocommerce-error"></p>').text(wc_ebanx_card_helpers.getError(err, country)));

			$('body, html').animate({
				scrollTop: $('#ebanx-credit-cart-form').find('.woocommerce-error').offset().top - 20
			});

			wc_ebanx_form.unblock();
		},

    removeErrors: function () {
      $('.woocommerce-error, .ebanx_token').remove();
    },

		getCountry: function () {
			return ($('#billing_country, input[name*="billing_country"]').val() || (typeof wc_ebanx_params !== 'undefined' && wc_ebanx_params.billing_country) || '').toLowerCase();
		},

		appendHiddenInput: function (name, value) {
			wc_ebanx_form.form.append($('<input>', {
				type: 'hidden',
				name: name,
				id: name,
				value: value == null ? '' : String(value)
			}));
		},

		handleError: function (err, country) {
			wc_ebanx_form.isSubmitting = false;
			$( document ).trigger('ebanxErrorCreditCard', { error: err, country: country });
			wc_ebanx_form.removeHiddenInputs();
		},

		onSubmit: function (e) {
			if (!wc_ebanx_form.isEBANXPaymentMethod()) {
				wc_ebanx_form.removeHiddenInputs();
				return;
			}

			if (wc_ebanx_form.isEBANXPaymentMethod()) {
				e.preventDefault();
        e.stopPropagation();
        e.stopImmediatePropagation();

				if (wc_ebanx_form.isSubmitting) {
					return;
				}
				wc_ebanx_form.isSubmitting = true;
				wc_ebanx_form.removeHiddenInputs();

				wc_ebanx_form.block();

				var card      = ($('#ebanx-card-number').val() || '').replace(/\D/g, '');
				var cvv       = ($('#ebanx-card-cvv').val() || '').trim();
				var expires   = jQuery('#ebanx-card-expiry').payment('cardExpiryVal');
				var card_name = $('#ebanx-card-holder-name').val() || ($('#billing_first_name').val() + ' ' + $('#billing_last_name').val());
				var country   = wc_ebanx_form.getCountry();
        var instalments = $('#ebanx-container-new-credit-card').find('select.ebanx-instalments').val();

				try {
					EBANX.init({
						publicIntegrationKey: wc_ebanx_params.key,
						country: country,
						mode: wc_ebanx_params.mode
					});
				} catch (err) {
					wc_ebanx_form.handleError(err, country);
					return;
				}

				var cardUse = $('input[name="ebanx-credit-card-use"]:checked');

				if (cardUse && cardUse.val() && cardUse.val() !== 'new') {
					var savedCard = {
						token: cardUse.val(),
						card_cvv: $(cardUse).parents('.ebanx-credit-card-option').find('.wc-credit-card-form-card-cvc').val(),
						brand: $(cardUse).parents('.ebanx-credit-card-option').find('.ebanx-card-brand-use').val(),
						masked_number: $(cardUse).parents('.ebanx-credit-card-option').find('.ebanx-card-masked-number-use').val(),
						instalments: $(cardUse).parents('.ebanx-form-row').find('select.ebanx-instalments').val()
					};

          wc_ebanx_form.renderInstalments(savedCard.instalments || 1);
          wc_ebanx_form.renderCvv(savedCard.card_cvv);

          EBANX.deviceFingerprint.getSession()
						.then(function (session) {
							if (!session || !session.device_id) {
								throw new Error('Missing device fingerprint session');
							}

							wc_ebanx_form.onEBANXReponse({
								data: {
									status: 'SUCCESS',
									token: savedCard.token,
									card_cvv: savedCard.card_cvv,
									payment_type_code: savedCard.brand,
									masked_card_number: savedCard.masked_number,
									instalments: savedCard.instalments,
									deviceId: session.device_id
								}
							});
						})
						.catch(function (err) {
							wc_ebanx_form.handleError(err, country);
						});
				} else {
					var dueDate = wc_ebanx_card_helpers.formatDueDate(expires);
					if (!dueDate) {
						wc_ebanx_form.handleError(new Error('status code "BP-DR-57"'), country);
						return;
					}

          wc_ebanx_form.renderInstalments(instalments || 1);
          wc_ebanx_form.renderCvv(cvv);

					Promise.all([
						EBANX.cardTokenizer.tokenize({
							card: {
								holderName: card_name,
								number: card,
								cvv: cvv,
								dueDate: dueDate
							},
							countryCode: country,
							paymentTypeCode: 'creditcard'
						}),
						EBANX.deviceFingerprint.getSession()
					])
						.then(function (results) {
							var tokenized = results[0];
							var session = results[1];

							if (!session || !session.device_id) {
								throw new Error('Missing device fingerprint session');
							}

							wc_ebanx_form.onEBANXReponse({
								data: {
									status: 'SUCCESS',
									token: tokenized.token,
									payment_type_code: tokenized.payment_type_code,
									masked_card_number: wc_ebanx_card_helpers.maskCardNumber(card),
									deviceId: session.device_id
								}
							});
						})
						.catch(function (err) {
							wc_ebanx_form.handleError(err, country);
						});
				}
			}
		},

		onCCFormChange: function () {
			$('.woocommerce-error, .ebanx_token').remove();
		},

		toggleCardUse: function () {
			$(document).on('click', 'li[class*="payment_method_ebanx-credit-card"] .ebanx-credit-card-label', function () {
				$('.ebanx-container-credit-card').hide();
				$(this).siblings('.ebanx-container-credit-card').show();
			});
		},

		onEBANXReponse: function (response) {
			wc_ebanx_form.isSubmitting = false;

			if ( response.data && (response.data.status == 'ERROR' || !response.data.token || !response.data.deviceId)) {
				$( document ).trigger('ebanxErrorCreditCard', { response: response } );

        wc_ebanx_form.removeHiddenInputs();
			} else {
				wc_ebanx_form.appendHiddenInput('ebanx_token', response.data.token);
				wc_ebanx_form.appendHiddenInput('ebanx_brand', response.data.payment_type_code);
				wc_ebanx_form.appendHiddenInput('ebanx_masked_card_number', response.data.masked_card_number);
				wc_ebanx_form.appendHiddenInput('ebanx_device_fingerprint', response.data.deviceId);

				wc_ebanx_form.form.submit();
			}
		},

    renderInstalments: function (instalments) {
      wc_ebanx_form.appendHiddenInput('ebanx_billing_instalments', instalments);
    },

    renderCvv: function (cvv) {
      wc_ebanx_form.appendHiddenInput('ebanx_billing_cvv', cvv);
    },

    removeHiddenInputs: function () {
      $('#ebanx_token').remove();
      $('#ebanx_brand').remove();
      $('#ebanx_masked_card_number').remove();
      $('#ebanx_device_fingerprint').remove();
      $('#ebanx_billing_instalments').remove();
      $('#ebanx_billing_cvv').remove();
    }
	};

	wc_ebanx_form.init( $( "form.checkout, form#order_review, form#add_payment_method, form.woocommerce-checkout" ) );

	wc_ebanx_form.toggleCardUse();

	// Update IOF value when instalments is changed
	var update_converted = function (self) {
		var instalments = self.val();
		var country = self.attr('data-country');
		var amount = self.attr('data-amount');
		var currency = self.attr('data-currency');
		var order_id = self.attr('data-order-id');
		var order_key = '';
		if ( order_id && typeof window !== 'undefined' && window.location && window.location.search ) {
			if ( typeof URLSearchParams !== 'undefined' ) {
				order_key = new URLSearchParams( window.location.search ).get( 'key' ) || '';
			} else {
				var keyMatch = window.location.search.match( /[?&]key=([^&]+)/ );
				order_key = keyMatch ? decodeURIComponent( keyMatch[1] ) : '';
			}
		}
		var text = self.parents( '.payment_box' ).find( '#converted-amount' );
		var spinner = self.parents('.payment_box').find('.ebanx-spinner');

		spinner.fadeIn();

		$.ajax({
      url: wc_ebanx_params.ajaxurl,
      type: 'POST',
			data: {
        action: 'ebanx_update_converted_value',
        instalments: instalments,
        country: country,
        amount: amount,
        currency: currency,
        order_id: order_id,
        order_key: order_key
      }
		})
			.done(function (data) {
				text.html(data);
			})
			.always(function () {
				spinner.fadeOut();
			});
	};

	$(document).on('change', 'select.ebanx-instalments', function (){
		update_converted($(this));
	});

	$(document).on('change', 'input[name="ebanx-credit-card-use"]', function () {
		update_converted($(this)
				.parents('.ebanx-credit-card-option')
				.find('select.ebanx-instalments'));
	});

	var selected_instalment;

	$( document ).on( 'change', 'select[name="ebanx-credit-card-installments"]', function () {
		selected_instalment = $( '#ebanx-container-new-credit-card' ).find( 'select.ebanx-instalments' ).val();
	});

	$( 'body' ).on( 'updated_checkout', function () {
		$( '#ebanx-container-new-credit-card' ).find( 'select.ebanx-instalments' ).select2( 'val', selected_instalment );
	} );

	$( document ).on( 'input', '#ebanx-card-number', function() {
		var cvvTextField = $( '#ebanx-card-cvv' );

		cvvTextField.attr( 'maxlength', 3 );
		if ( $( '#ebanx-card-number' ).hasClass( 'amex' ) ) {
			cvvTextField.attr( 'maxlength', 4 );
		}

		if ( $( '#ebanx-card-number' ).hasClass( 'unknown' ) ) {
			cvvTextField.val( '' );
		}
	} );

	CardNumberValidation($);
} );

function CardNumberValidation($) {
	var $msg = $('<p class="woocommerce-error"></p>');
	var cardNumberElementId = "#ebanx-card-number";
	var touched = false;

	$(document).on("blur", cardNumberElementId, function() {
		touched = true;
		validate();
	});

	$(document).on("input", cardNumberElementId, function() {
		if (touched) validate(); 
	});

	function validate() {
		var $cardNumber = $(cardNumberElementId);

		if (!validateCardNumber($cardNumber.val())) {
			var text = getInvalidCardNumberMessage($("#billing_country").val())
			$msg.text(text);
			$msg.insertAfter($cardNumber.parent());
		} else {
			$msg.remove();
		}
	}
}

function getInvalidCardNumberMessage(country) {
	switch (country) {
		case 'BR': return "Número de cartão inválido"
		case 'AR':
		case 'BO':
		case 'CL':
		case 'CO':
		case 'MX':
		case 'PE': return 'Número de tarjeta no válida'
		default: return "Invalid card number";
	}
}

function validateCardNumber(cardNumber) {
	if (!cardNumber || cardNumber.length == 0) return false;
	return luhnCheck(cardNumber.replace(/[\s]/g, ""));
}

function luhnCheck(cardNumber) {
	let b;
	let c;
	let d;
	let e;

	for (d = +cardNumber[b = cardNumber.length - 1], e = 0; b--;) {// eslint-disable-line
		c = +cardNumber[b], d += ++e % 2 ? 2 * c % 10 + (c > 4) : c;// eslint-disable-line
	}

	return (d % 10) === 0;
}
