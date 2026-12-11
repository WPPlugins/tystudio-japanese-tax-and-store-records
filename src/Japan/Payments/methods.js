(function () {
	'use strict';
	for (const name of ['tytj_postal', 'tytj_store']) {
		const method = window.wc.wcSettings.getSetting(name + '_data', null);
		if (!method) continue;
		const description = window.wp.element.createElement('span', null, method.description);
		window.wc.wcBlocksRegistry.registerPaymentMethod({
			name, label: method.title, ariaLabel: method.title, content: description, edit: description,
			canMakePayment: () => true, supports: { features: method.supports }
		});
	}
}());
