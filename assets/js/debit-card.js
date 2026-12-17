/* global wc_ebanx_params, EBANX, wc_ebanx_card_helpers */
if (typeof EBANX !== 'undefined' && typeof wc_ebanx_params !== 'undefined' && wc_ebanx_params.mode) {
	EBANX.prepareCastle({ mode: wc_ebanx_params.mode });
}

// TODO: Create abstract card js to use on debit and debit ?

jQuery( function($) {
	var wc_ebanx_form = {
		isSubmitting: false,

		init: function( form ) {
			this.form = form;

			$(this.form)
				.on('click', '#place_order', this.onSubmit)
				.on('submit checkout_place_order_ebanx-debit-card');

			$(document.body).on('checkout_error', function () {
				wc_ebanx_form.isSubmitting = false;
			});

			$(document)
				.on(
					'ebanxErrorDebitCard',
					this.onError
				);
		},

		isEBANXPaymentMethod: function () {
			return $('input[value=ebanx-debit-card]').is(':checked');
		},

		hasToken: function () {
			return 0 < $('input#ebanx_debit_token').length;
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

			$('#ebanx-debit-cart-form').prepend($('<p class="woocommerce-error"></p>').text(wc_ebanx_card_helpers.getError(err, country)));

			$('body, html').animate({
				scrollTop: $('#ebanx-debit-cart-form').find('.woocommerce-error').offset().top - 20
			});

			wc_ebanx_form.unblock();
		},

		removeErrors: function () {
		  $('.woocommerce-error, .ebanx_debit_token').remove();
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
			$( document ).trigger('ebanxErrorDebitCard', { error: err, country: country });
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

				var card      = ($('#ebanx-debit-card-number').val() || '').replace(/\D/g, '');
				var cvv       = ($('#ebanx-debit-card-cvv').val() || '').trim();
				var expires   = $('#ebanx-debit-card-expiry').payment('cardExpiryVal');
				var card_name = $('#ebanx-debit-card-holder-name').val();
				var country   = wc_ebanx_form.getCountry();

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

				var dueDate = wc_ebanx_card_helpers.formatDueDate(expires);
				if (!dueDate) {
					wc_ebanx_form.handleError(new Error('status code "BP-DR-57"'), country);
					return;
				}

				wc_ebanx_form.renderCvv(cvv);

				EBANX.cardTokenizer.tokenize({
					card: {
						holderName: card_name,
						number: card,
						cvv: cvv,
						dueDate: dueDate
					},
					countryCode: country,
					paymentTypeCode: 'debitcard'
				})
					.then(function (tokenized) {
						wc_ebanx_form.onEBANXReponse({
							data: {
								status: 'SUCCESS',
								token: tokenized.token,
								masked_card_number: wc_ebanx_card_helpers.maskCardNumber(card)
							}
						});
					})
					.catch(function (err) {
						wc_ebanx_form.handleError(err, country);
					});
			}
		},

		onCCFormChange: function () {
			$('.woocommerce-error, .ebanx_debit_token').remove();
		},

		onEBANXReponse: function (response) {
			wc_ebanx_form.isSubmitting = false;

			if ( response.data && (response.data.status == 'ERROR' || !response.data.token)) {
				$( document ).trigger('ebanxErrorDebitCard', { response: response } );

        		wc_ebanx_form.removeHiddenInputs();
			} else {
				wc_ebanx_form.appendHiddenInput('ebanx_debit_token', response.data.token);
				wc_ebanx_form.appendHiddenInput('ebanx_masked_card_number', response.data.masked_card_number);
				wc_ebanx_form.form.submit();
			}
		},

		renderCvv: function (cvv) {
		  wc_ebanx_form.appendHiddenInput('ebanx_billing_cvv', cvv);
		},

		removeHiddenInputs: function () {
		  $('#ebanx_debit_token').remove();
		  $('#ebanx_billing_cvv').remove();
		  $('#ebanx_masked_card_number').remove();
		}
	};

	wc_ebanx_form.init( $( "form.checkout, form#order_review, form#add_payment_method, form.woocommerce-checkout" ) );
} );
