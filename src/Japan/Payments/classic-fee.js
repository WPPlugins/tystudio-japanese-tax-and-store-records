jQuery(function ($) {
	'use strict';
	$(document.body).on('payment_method_selected', function () { $(document.body).trigger('update_checkout'); });
});
