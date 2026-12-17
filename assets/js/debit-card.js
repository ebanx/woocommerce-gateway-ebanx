/* global wc_ebanx_params */
EBANX.config.setMode(wc_ebanx_params.mode);
EBANX.config.setPublishableKey(wc_ebanx_params.key);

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

			$('#ebanx-debit-cart-form').prepend($('<p class="woocommerce-error"></p>').text(res.response.error.err.message || 'Some error happened. Please, verify the data of your debit card and try again.'));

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

				var card      = $('#ebanx-debit-card-number').val();
				var cvv       = $('#ebanx-debit-card-cvv').val();
				var expires   = $('#ebanx-debit-card-expiry').payment('cardExpiryVal');
				var card_name = $('#ebanx-debit-card-holder-name').val();
				var country   = wc_ebanx_form.getCountry();

				EBANX.config.setCountry(country);

				var debitcard = {
					"card_number": parseInt(card.replace(/ /g,'')),
					"card_name": card_name,
					"card_due_date": (parseInt( expires['month'] ) || 0) + '/' + (parseInt( expires['year'] ) || 0),
					"card_cvv": cvv
				};

				wc_ebanx_form.renderCvv(debitcard.card_cvv);

				EBANX.card.createToken(debitcard, wc_ebanx_form.onEBANXReponse);
			}
		},

		onCCFormChange: function () {
			$('.woocommerce-error, .ebanx_debit_token').remove();
		},

		onEBANXReponse: function (response) {
			if ( response.data && (response.data.status == 'ERROR' || !response.data.token)) {
				wc_ebanx_form.isSubmitting = false;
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
