document.addEventListener('DOMContentLoaded', function () {

	function loadScript(url) {
		const script = document.createElement("script");
		script.type = "text/javascript";
		script.src = url;
		document.getElementsByTagName("head")[0].appendChild(script);
	}

	// Price
	// What the price needs, by name: Price::FIELDS. Written here too, because a page kept in a
	// cache can load this file with older settings.
	const priceFields = ['site_id', 'depart', 'retour', 'type_id', 'parking_type', 'nb_pax', 'keep_keys', 'ev_charging', 'cancellation_insurance'];

	function priceRequest(form) {
		return $.param($(form).serializeArray().filter(function (field) {
			return priceFields.includes(field.name);
		}));
	}

	// The answers can arrive in another order than the requests: only the last one counts
	let lastPriceRequest = 0;

	function getPrice() {
		const request = ++lastPriceRequest;
		const site = currentSite();
		clearTimeout(priceTimer);
		if (
			$('#depart').val().length === 0
			|| $('#retour').val().length === 0
		)
			return;
		// Its address holds the previous stay until the answer
		$('#pkmgmt-parking a').addClass('disabled');
		// On fait la liste des options dans une variables javascript
		$.ajax({
			type: 'GET',
			url: '/wp-json/pkmgmt/v1/prices',
			data: priceRequest('#reservation'),
			processData: true,
			dataType: 'json',
			error: function (e, f, g) {
				console.error("get price failed", f);
				if (request === lastPriceRequest)
					$('#pkmgmt-parking a').removeClass('disabled').attr('href', (i, url) => url.split('?')[0]);
			},
			success: function (data) {
				if (request !== lastPriceRequest)
					return;
				if (data.toolong === 0) {
					if (data.complet === 0) {
						const total = parseInt(!isNaN(parseFloat(data.total)) ? data.total : '0');
						$('#total_amount').val(total);
						$('div.total span').html(total + ' €');

					} else {
						console.error(data.complet);
						$('#total_amount').val('0');
						$('div.total span').html('0 €');
					}
				} else {
					console.error(data.toolong);
					$('#total_amount').val('0');
					$('div.total span').html('0 €');
				}
				if (site)
					site.parking = data.parking;
				showParking(site, data.total);
				switchSubmitBtn();
			}
		});
	}

	// The car park doesn't take its bookings on this website: it has moved to parkingofficiel.fr
	// ('moved'), or is being moved ('wait'). The answer to the price says it, and gives the address
	// of the button; a page kept in a cache can be wrong about it, in both directions.
	let priceTimer;

	function showParking(site, total) {
		const parking = site && site.parking;
		const moved = !!parking && parking.state === 'moved';
		$('#pkmgmt-section-details, #pkmgmt-cgv, .pkmgmt-terminal-row, [data-option], #submit')
			.add($('#destination, #modele, #immatriculation').closest('.row'))
			.toggleClass('pkmgmt-elsewhere', moved);
		$('#total').toggleClass('pkmgmt-elsewhere', moved && !(total > 0)).toggleClass('pkmgmt-moved', moved);
		$('#pkmgmt-parking').remove();
		if (!parking)
			return;
		const $notice = $('<div>', {id: 'pkmgmt-parking', class: 'alert alert-info mt-4 text-center', role: 'status'}).append($('<p>', {class: 'mb-0', text: parking.message}));
		if (parking.url)
			$notice.append($('<a>', {class: 'btn btn-primary mt-3', href: parking.url, text: parking.button}));
		$('#submit').attr('disabled', 'disabled').closest('.row').before($notice);
		if (moved && total > 0)
			$('div.total span').text((Number.isInteger(total) ? total : total.toFixed(2).replace('.', ',')) + ' €');
		if (!moved)
			priceTimer = setTimeout(getPrice, 60000);
	}

	function switchSubmitBtn() {
		// #cgv_reservation is always rendered (see refreshTermsAndConditions()) - only
		// gate on it when the current site actually requires it (the 'required' class,
		// kept in sync with the selected site), not on mere DOM presence.
		const site = currentSite();
		if (
			parseInt($('#total_amount').val()) > 0
			&& !(site && site.parking)
			&& (!$('#cgv_reservation').hasClass('required') || $('#cgv_reservation').is(':checked'))
		)
			$("#submit").removeAttr("disabled");
		else
			$("#submit").attr("disabled", "disabled");
	}

	$('#cgv_reservation').on('change', function () {
		switchSubmitBtn($(this).is(':checked'))
	});
	// The site, vehicle type and parking type have their own listeners below: they first
	// update the fields that depend on them, then ask for the price.
	$('#depart, #retour, #nb_pax, .options-checkbox').on('change', function () {
		getPrice();
	})

	// Some block themes (e.g. the sandbox's Twenty Twenty-Five) wrap page content in
	// containers using CSS containment/container-query properties, which - like
	// `transform` - creates a new containing block for `position: fixed` descendants,
	// so the spinner only covered that wrapper instead of the full viewport. Moving it
	// to be a direct child of <body> sidesteps that regardless of theme markup.
	function showSpinner() {
		const $spinner = $('#spinner-container');
		if ($spinner.length && !$spinner.parent().is('body')) {
			$spinner.appendTo('body');
		}
		$spinner.css('display', 'flex');
	}

	// Back from the payment, the browser can show this page as it was left, spinner included
	window.addEventListener('pageshow', function (event) {
		if (event.persisted)
			$('#spinner-container').hide();
	});

	// The website recognises the browser that booked by this random number, for 24 hours: the same
	// form sent again goes on with the same order. Made here because the page can come from a cache.
	function markBrowser() {
		const known = document.cookie.match(/(?:^|; )pkmgmt_browser=([0-9a-f]{32})(?:;|$)/);
		const number = known ? known[1] : Array.from(crypto.getRandomValues(new Uint8Array(16)), function (byte) {
			return byte.toString(16).padStart(2, '0');
		}).join('');
		document.cookie = 'pkmgmt_browser=' + number + '; path=/; max-age=86400; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
	}

	// Parking site: filters vehicle types / storage type / terminals to what the
	// selected site actually supports, since each site has its own tariff. The
	// storage type (parking_type) must always stay aligned with both the selected
	// site AND the selected vehicle type, since valet is only ever offered for cars.
	const vehicleKeyByValue = {'1': 'car', '2': 'motorcycle', '3': 'truck'};
	const parkingKeyByValue = {'0': 'ext', '1': 'int', '2': 'valet'};

	function currentSiteId() {
		const $checked = $('input.site-id:checked');
		return $checked.length ? $checked.val() : external_object.site_id;
	}

	function currentSite() {
		const sites = external_object.sites || {};
		return sites[currentSiteId()];
	}

	// dialog_confirmation is a per-site flag (see sites[].dialog_confirmation) - checking the
	// currently selected site here, rather than a page-load-time snapshot, matters for the
	// same reason as refreshTermsAndConditions(): the visitor can switch sites client-side.
	function dialogConfirmationEnabled() {
		const site = currentSite();
		return !!(site && site.dialog_confirmation === '1');
	}

	// parking_type options shown = site's enabled types, minus valet unless the
	// currently checked vehicle type is a car.
	// The .radio wrapper carries Bootstrap's `d-flex` utility class (`display: flex
	// !important`), which beats a plain inline `display:none` from jQuery's
	// show()/hide()/toggle() - so hiding must go through this !important-scoped class
	// (form.css: `form#reservation div.radio.pkmgmt-hidden`) instead.
	function setRadioHidden($radioWrapper, hidden) {
		$radioWrapper.toggleClass('pkmgmt-hidden', hidden);
	}

	function refreshParkingTypeOptions(site) {
		const $parkingTypeRadios = $('input.parking-type');
		if (!site) {
			setRadioHidden($parkingTypeRadios.closest('.radio'), false);
			return;
		}
		const isCar = vehicleKeyByValue[$('input.type-id:checked').val()] === 'car';
		$parkingTypeRadios.each(function () {
			const key = parkingKeyByValue[$(this).val()];
			let supported = !!(site.type && site.type[key] === '1');
			if (key === 'valet' && !isCar) {
				supported = false;
			}
			setRadioHidden($(this).closest('.radio'), !supported);
			if (!supported && $(this).is(':checked')) {
				$(this).prop('checked', false);
			}
		});
		// Check site-support (the pkmgmt-hidden class) directly rather than :visible,
		// which would also be false while this fieldset itself is offscreen/collapsed
		// for unrelated layout reasons - this should only ever care about site support.
		const $visibleParkingType = $parkingTypeRadios.filter(function () {
			return !$(this).closest('.radio').hasClass('pkmgmt-hidden');
		});
		if ($visibleParkingType.length && !$visibleParkingType.is(':checked')) {
			$visibleParkingType.first().prop('checked', true);
		}
	}

	// keep_keys/ev_charging/cancellation_insurance: opt-in extras configured per site
	// (enabled/price/label), same alignment gap as the parking/vehicle type radios -
	// the checkbox is always rendered (see Form::options()) and JS shows/hides/relabels
	// it for whichever site is selected.
	const optionKeys = ['keep_keys', 'ev_charging', 'cancellation_insurance'];

	function refreshOptions(site) {
		optionKeys.forEach(function (key) {
			const $wrapper = $('[data-option="' + key + '"]');
			if (!$wrapper.length) {
				return;
			}
			if (!site) {
				$wrapper.show();
				return;
			}
			const option = (site.options && site.options[key]) || {};
			const supported = option.enabled === '1' && !!option.price && option.price !== '0' && !!option.label;
			$wrapper.toggle(supported);
			const $checkbox = $wrapper.find('.options-checkbox');
			if (!supported) {
				if ($checkbox.is(':checked')) {
					$checkbox.prop('checked', false);
				}
			} else {
				$wrapper.find('label.form-check-label').text(option.label.replace('%s', option.price));
			}
		});
	}

	// terms_and_conditions: a plain per-site on/off flag (unlike options(), it has no
	// price/label to vary) - always rendered server-side for the same reason as options()
	// above, since the visitor can switch sites client-side: a non-default site enabling it
	// had no visible effect when the checkbox only existed in the DOM for whichever site
	// happened to be current at page-load time. jQuery Validate reads the 'required' class
	// fresh on each check, so toggling it here keeps validation in sync with the checkbox.
	function refreshTermsAndConditions(site) {
		const $wrapper = $('#pkmgmt-cgv');
		if (!$wrapper.length) {
			return;
		}
		const $checkbox = $('#cgv_reservation');
		const required = !!(site && site.terms_and_conditions === '1');
		$wrapper.toggle(required);
		$checkbox.toggleClass('required', required);
		if (!required && $checkbox.is(':checked')) {
			$checkbox.prop('checked', false);
		}
		$('#reservation').validate().element('#cgv_reservation');
	}

	// Valet has no shuttle, so it doesn't ask for passengers. Reads the checked parking type:
	// call it after refreshParkingTypeOptions(). Disabling the field also keeps it out of the
	// validation and of the submitted data; its value is still there if the visitor switches back.
	function refreshPassengers() {
		const valet = parkingKeyByValue[$('input.parking-type:checked').val()] === 'valet';
		$('#nb_pax').prop('disabled', valet).closest('.row').toggle(!valet);
	}

	function applySite(siteId) {
		const sites = external_object.sites || {};
		const site = sites[siteId];
		const $typeIdRadios = $('input.type-id');

		if (!site) {
			setRadioHidden($typeIdRadios.closest('.radio'), false);
			refreshParkingTypeOptions(null);
			refreshPassengers();
			refreshOptions(null);
			refreshTermsAndConditions(null);
			return;
		}

		$typeIdRadios.each(function () {
			const key = vehicleKeyByValue[$(this).val()];
			const supported = !!(site.vehicle_types && site.vehicle_types[key] === '1');
			setRadioHidden($(this).closest('.radio'), !supported);
			if (!supported && $(this).is(':checked')) {
				$(this).prop('checked', false);
			}
		});
		// Same site-support check as refreshParkingTypeOptions() above.
		const $visibleTypeId = $typeIdRadios.filter(function () {
			return !$(this).closest('.radio').hasClass('pkmgmt-hidden');
		});
		if ($visibleTypeId.length && !$visibleTypeId.is(':checked')) {
			$visibleTypeId.first().prop('checked', true);
		}

		refreshParkingTypeOptions(site);
		refreshPassengers();
		refreshOptions(site);
		refreshTermsAndConditions(site);

		const terminals = (external_object.terminals && external_object.terminals[site.airport]) || [];
		$('#terminal_depart, #terminal_arrivee').each(function () {
			const $select = $(this);
			const current = $select.val();
			$select.empty();
			terminals.forEach(function (terminal) {
				$select.append($('<option>', {value: terminal.value, text: terminal.label}));
			});
			if (terminals.some(function (terminal) { return terminal.value === current; })) {
				$select.val(current);
			}
		});
		showParking(site);
	}

	// Validation
	// Must be initialized before anything below can call the bare $('#reservation').validate()
	// (e.g. refreshTermsAndConditions(), reached synchronously via .trigger('change') right
	// after this block) - jQuery Validate only honors the FIRST .validate(...) call made on a
	// given form; every later call (with or without options) just returns that same instance
	// and silently ignores any options passed to it. Previously this real config (rules +
	// submitHandler) was declared near the bottom of the file, by which point the bare call
	// below had already created the validator with no rules and no submitHandler - so this
	// form was always falling through to a plain, unvalidated native submission.
	$.validator.addMethod(
		"customMobile",
		function () {
			return !!iti.isValidNumber();
		},
		"Vérifiez le numéro de téléphone"
	);

	// Shared by the invalidHandler below (client-side submit attempt) and the
	// server-side-error recheck further down - focuses the first field the validator
	// considers invalid, so the visitor isn't left to scroll and find it themselves.
	function focusFirstInvalidField(validator) {
		if (validator.errorList.length) {
			validator.errorList[0].element.focus();
		}
	}

	if (external_object.locale === 'fr_FR')
		loadScript("https://cdnjs.cloudflare.com/ajax/libs/jquery-validate/1.20.0/localization/messages_fr.min.js");
	if (external_object.locale === 'de_DE')
		loadScript("https://cdnjs.cloudflare.com/ajax/libs/jquery-validate/1.20.0/localization/messages_de.min.js");
	if (external_object.locale === 'nl_NL')
		loadScript("https://cdnjs.cloudflare.com/ajax/libs/jquery-validate/1.20.0/localization/messages_nl.min.js");
	$("#reservation").validate({
		// jQuery Validate defaults to ignoring :hidden fields entirely, but a field can be
		// hidden here for reasons unrelated to completeness (e.g. a parking/vehicle-type
		// radio hidden because the selected site doesn't support it via .pkmgmt-hidden) -
		// validating everything regardless of visibility keeps that distinct from "missing".
		ignore: [],
		rules: {
			nom: {
				minlength: 2,
				required: true
			},
			prenom: {
				minlength: 2,
				required: true
			},
			code_postal: {
				digits: true,
				required: true
			},
			mobile: {
				customMobile: true,
				required: true
			},
			email: {
				required: true,
				email: true
			},
			modele: {
				required: true,
				minlength: 2
			},
			immatriculation: {
				required: true,
				minlength: 2
			},
			destination: {
				required: true,
				minlength: 2
			},
			depart: {
				required: true,
			},
			retour: {
				required: true,
			},
			nb_pax: {
				required: true,
			}
		},

		// Focuses the first invalid field so the error label jQuery Validate is about to
		// render (invalid-form fires before showErrors()) is never scrolled out of view.
		invalidHandler: function (event, validator) {
			focusFirstInvalidField(validator);
		},

		submitHandler: function (form) {
			// Again here: the country can have been chosen after the number was typed
			$('#tel_port').val(iti.getNumber());
			if (dialogConfirmationEnabled()) {
				// Don't rely on the main picker's 'select' event (or #email's 'change') having
				// fired at some earlier point to have kept depart2/retour2/email2 in sync - if
				// the value was already correct before that listener was ever triggered (e.g.
				// a pre-filled reload, or the user never re-picked after an earlier edit), it
				// never would have. Sync explicitly from the real, just-validated fields right
				// before the dialog opens, which is the one moment these actually need to be
				// correct regardless of history.
				syncValues('#depart', '#depart2');
				syncValues('#retour', '#retour2');
				syncValues('#email', '#email2');
				easepickCreate(
					$('#depart2').get(0),
					$('#retour2').get(0),
					1,
					function () {
						syncValues('#depart2', '#depart');
						syncValues('#retour2', '#retour');
						getPrice();
					}
				);
				dialogConfirm.dialog("open");
			} else {
				markBrowser();
				showSpinner();
				form.submit();
			}
		}
	})

	$(document).on('change', 'input.site-id', function () {
		applySite($(this).val());
		loadSiteDependentDates();
		getPrice();
	});
	// Single-site deployments have no `input.site-id` in the DOM (see
	// Form::site_field()), so there's nothing to change and trigger applySite() via
	// the listener above - apply the current site's restrictions directly instead of
	// relying on that element existing.
	applySite(currentSiteId());
	loadSiteDependentDates();
	// Dates can come with the address. Asked now that the options this site doesn't sell are unticked.
	getPrice();

	// Switching vehicle type can only ever narrow/widen the valet option; re-check
	// parking_type alignment whenever it changes. The passengers depend on both, and the
	// price is asked last so that it matches what the form shows.
	$(document).on('change', 'input.type-id, input.parking-type', function () {
		refreshParkingTypeOptions(currentSite());
		refreshPassengers();
		getPrice();
	});

	// Date picker
	const DateTime = easepick.DateTime;
	let highSeason = [];
	let bookedDates = [];

	function loadSiteDependentDates() {
		const siteId = currentSiteId();
		$.ajax({
			type: 'GET',
			url: '/wp-json/pkmgmt/v1/high-season',
			data: {site_id: siteId},
			dataType: 'json',
			error: function (e, f, g) {
				console.error("get high season failed", f);
			},
			success: function (data) {
				if (data instanceof Array)
				{
					highSeason = data.map(d => {
						if (d instanceof Array) {
							const start = new DateTime(d[0], 'YYYY-MM-DD');
							const end = new DateTime(d[1], 'YYYY-MM-DD');
							return [start, end];
						}
						return new DateTime(d, 'YYYY-MM-DD');
					});
				}
			}
		});

		$.ajax({
			type: 'GET',
			url: '/wp-json/pkmgmt/v1/booked',
			data: {site_id: siteId},
			dataType: 'json',
			error: function (e, f, g) {
				console.error("get booked failed", f);
			},
			success: function (data) {
				if (data instanceof Array)
				{
					bookedDates = data.map(d => {
						if (d instanceof Array) {
							const start = new DateTime(d[0], 'YYYY-MM-DD');
							const end = new DateTime(d[1], 'YYYY-MM-DD');
							return [start, end];
						}
						return new DateTime(d, 'YYYY-MM-DD');
					});
				}
			}
		});
	}

	function syncValues(source, target) {
		$(target).val($(source).val());
	}

	function easepickCreate(startDateInput, endDateInput, calendars, callback) {
		// easepick's TimePlugin has no "default time" option of its own - left alone it
		// defaults to midnight for a freshly-picked date. Seed it to noon instead, but
		// only when the field doesn't already hold a value, so a date pre-filled from a
		// home-form redirect or a server-side error re-render keeps its real time.
		const hasStartValue = !!(startDateInput && startDateInput.value);
		const hasEndValue = !!(endDateInput && endDateInput.value);
		new easepick.create({
			element: startDateInput,
			lang: 'fr-FR',
			autoApply: false,
			locale: {
				apply: "OK"
			},
			calendars: calendars,
			grid: calendars,
			plugins: ['RangePlugin', 'LockPlugin', 'TimePlugin'],
			css: [
				'https://cdn.jsdelivr.net/npm/@easepick/bundle@1.2.1/dist/index.css',
				external_object.form_css,
			],
			format: 'YYYY-MM-DD HH:mm',
			zIndex: 50,
			setup(picker) {
				if (!hasStartValue) picker.setStartTime('12:00');
				if (!hasEndValue) picker.setEndTime('12:00');
				picker.on('select', () => {
					callback();
				});
				picker.on('view', (evt) => {

					const {view, date, target} = evt.detail;
					if ( view === 'CalendarDay' && date.inArray(highSeason, '[]') ) {
						target.classList.add('high-season');
					}
					// target.append();
				});

			},
			RangePlugin: {
				elementEnd: endDateInput,
				minDate: new Date(),

				locale: {
					one: "jour",
					other: "jours"
				}
			},
			LockPlugin: {
				minDate: new Date(),
				inseparable: false,
				filter(date) {
					return date.inArray(bookedDates, '[]');
				},
			},
			TimePlugin: {
				format: 'HH:mm',
			}
		});
	}

	function initializeDateTimePickers() {

		$('#depart').each(function () {
			easepickCreate(
				$('#depart').get(0),
				$('#retour').get(0),
				2,
				function () {
					getPrice();
					if (dialogConfirmationEnabled()) {
						syncValues('#depart', '#depart2');
						syncValues('#retour', '#retour2');
					}
				}
			);
		});
	}

	initializeDateTimePickers();


	// Zip Codes
	$("#code_postal").catcomplete({
		source: '/wp-json/pkmgmt/v1/zipcode',
		dataType: "json",
		minLength: 2,
		select: function (event, ui) {
			$('#ville').val(ui.item.ville);
			$('#pays').val(ui.item.pays_id);
		}
	});

	// Models vehicle
	$("#modele").catcomplete({
		source: '/wp-json/pkmgmt/v1/vehicle',
		dataType: "json",
		minLength: 2,
		select: function (event, ui) {
			$('#marque').val(ui.item.category);
		}
	});

	// Destination
	$('#destination').catcomplete({
		source: '/wp-json/pkmgmt/v1/destination',
		dataType: "json",
		minLength: 2,
		select: function (event, ui) {
			$('#destination_id').val(ui.item.id);
		}
	});

	// Phone lib
	const indicative = external_object.indicative ? external_object.indicative : "fr";
	const phoneCountries = ["fr", "be", "ch", "de", "nl"];
	const mobileInput = document.querySelector('#mobile');
	const iti = window.intlTelInput(mobileInput, {
		utilsScript: "https://cdn.jsdelivr.net/npm/intl-tel-input@23.1.0/build/js/utils.js",
		formatOnDisplay: false,
		separateDialCode: false,
		autoPlaceholder: "polite",
		autoHideDialCode: true,
		nationalMode: true,
		initialCountry: "fr",
		strictMode: true,
		onlyCountries: phoneCountries,
		preferredCountries: [indicative]
	});

	// France, unless the visitor is in another country of the list. Without an answer, or once the
	// customer has typed a number or opened the list of countries, nothing changes.
	let phoneTouched = false;
	$('#mobile').on('input open:countrydropdown', function () {
		phoneTouched = true;
	});
	fetch("https://ipapi.co/json")
		.then(res => res.json())
		.then(data => {
			const country = data.country_code.toLowerCase();
			if (phoneCountries.includes(country) && !phoneTouched && !mobileInput.value)
				iti.setCountry(country);
		})
		.catch(() => {});

	$('#mobile').on('change', function () {
		$('#tel_port').val(iti.getNumber());
	})
	// Confirmation dialog - #dialog_booking_confirmation is always rendered now (see
	// Form::dialog_booking_confirmation()), so this setup always runs; dialogConfirmationEnabled()
	// (checked at the two places that decide whether to actually open it) is what makes this a
	// no-op for sites that don't use it. jQuery UI's dialog() starts with autoOpen:false, so
	// initializing it unconditionally is harmless either way.
	let dialogConfirm;

	$('#email').on('change', function () {
		$('#email2').val(this.value);
	})
	$('#email2').on('change', function () {
		$('#email').val(this.value);
	})
	dialogConfirm = $('#dialog_booking_confirmation').dialog({
		autoOpen: false,
		// Height is left to the content (fixed 530px previously clipped/left dead space
		// depending on content) - form.css caps width responsively on narrow viewports.
		width: 420,
		modal: true,
		classes: {
			'ui-dialog': 'pkmgmt-dialog',
			'ui-dialog-titlebar': 'pkmgmt-dialog-titlebar',
			'ui-dialog-titlebar-close': 'pkmgmt-dialog-close',
		}
	});
	$('#confirmation').validate({
		submitHandler: function (form) {
			markBrowser();
			showSpinner();
			$.each($('#reservation').serializeArray(), function (i, field) {
				$('<input>').attr({
					type: 'hidden',
					name: field.name,
					value: field.value
				}).appendTo(form);
			})
			form.submit();
		}
	})

	// After a server-side validation error (e.g. Member::create()'s required-field
	// check), the page re-renders fully populated from the submitted values with an
	// error banner on top - focus the actual invalid field instead of leaving the
	// visitor to scroll and find it themselves.
	if ($('.alert-danger').length) {
		focusFirstInvalidField($('#reservation').validate());
	}
});

// Widget auto completion
$.widget("custom.catcomplete", $.ui.autocomplete, {
	_create: function () {
		this._super();
		this.widget().menu("option", "items", "> :not(.ui-autocomplete-category)");
	},
	_renderMenu: function (ul, items) {
		let that = this,
			currentCategory = "";
		$.each(items, function (index, item) {
			let li;
			if (item.category !== currentCategory) {
				ul.append("<li class='ui-autocomplete-category'>" + item.category + "</li>");
				currentCategory = item.category;
			}
			li = that._renderItemData(ul, item);
			if (item.category) {
				li.attr("aria-label", item.category + " : " + item.label);
			}
		});
	}
});


