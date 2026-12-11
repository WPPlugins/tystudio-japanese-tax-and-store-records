(function () {
	'use strict';
	const data = window.wp.data;
	const payments = window.wc.wcBlocksData.paymentStore;
	const update = window.wc.blocksCheckout.extensionCartUpdate;
	let current = '', sent = '', pending = false;
	async function sync() {
		const method = data.select(payments).getActivePaymentMethod();
		if (!method) return;
		if (method !== current) current = method;
		if (pending || sent === current) return;
		pending = true;
		const selected = current;
		try {
			await update({ namespace: 'tytj-offline-payments', data: { method: selected } });
			sent = selected;
		} catch (error) {
			window.wc.wcBlocksData.processErrorResponse?.(error);
		} finally {
			pending = false;
			if (current !== selected) sync();
		}
	}
	data.subscribe(sync, payments);
	sync();
}());
