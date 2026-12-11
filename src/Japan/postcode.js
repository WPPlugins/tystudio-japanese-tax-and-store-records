/* Optional local dictionary. Only fill blank fields of a Japanese address. */
(function () {
	'use strict';
	const latest = new Map();
	const normalize = function (value) {
		return typeof value === 'string' ? value.trim().replace(/^(\d{3})-(\d{4})$/, '$1$2') : '';
	};
	document.addEventListener('focusout', function (event) {
		const field = event.target;
		const match = /^(billing|shipping)([-_])postcode$/.exec(field.id || '');
		if (!match) return;
		const request = {};
		latest.set(field.id, request);
		const digits = normalize(field.value);
		if (!/^\d{7}$/.test(digits)) return;
		const group = match[1];
		const block = match[2] === '-';
		const cart = block && window.wc?.wcBlocksData?.cartStore;
		const current = function () { return cart && window.wp?.data?.select(cart)?.getCustomerData?.()?.[group + 'Address']; };
		const item = function (name) { return document.getElementById(group + match[2] + name); };
		const apply = function (result, deferred) {
			if (!result || latest.get(field.id) !== request || field.isConnected === false || normalize(field.value) !== digits) return;
			const address = current();
			if ((block ? address?.country : item('country')?.value) !== 'JP') return;
			if (block && item('country')?.value && item('country').value !== 'JP') return;
			if (deferred && block && address.postcode && normalize(address.postcode) !== digits) return;
			const keys = ['state', 'city', 'address_1'];
			// A full Blocks address update could replace an edit before its input has reached the store.
			if (block && keys.some(function (key) {
				const visible = item(key)?.value;
				return visible && visible !== address[key];
			})) return;
			const changes = {};
			const conflicts = function (key) {
				const suggested = result[key];
				if (typeof suggested !== 'string' || !suggested.trim()) return false;
				return [item(key)?.value, block ? address[key] : ''].some(function (entered) {
					return typeof entered === 'string' && entered.trim() && entered.trim() !== suggested.trim();
				});
			};
			for (const key of keys) {
				// Classic change handlers may edit another input; Blocks may still be committing a keystroke.
				if (conflicts('state') || conflicts('city')) return;
				const value = result[key];
				if (typeof value !== 'string' || !value.trim() || value.length > 120) continue;
				if (block) {
					if (!address[key] && !item(key)?.value) changes[key] = value;
				} else {
					const input = item(key);
					if (input && !input.value) {
						input.value = value;
						input.dispatchEvent(new Event('change', { bubbles: true }));
					}
				}
			}
			if (block && Object.keys(changes).length) {
				const actions = window.wp.data.dispatch(cart);
				const next = Object.assign({}, address, changes);
				if (group === 'billing') actions.setBillingAddress(next);
				else actions.setShippingAddress(next);
			}
		};
		try {
			if ((block ? current()?.country : item('country')?.value) !== 'JP') return;
			let result;
			if (typeof window.tytjLocalPostcode === 'function') result = window.tytjLocalPostcode(digits);
			if (!result && typeof window.tytjLocalPostcodeAsync === 'function') result = window.tytjLocalPostcodeAsync(digits);
			if (result && typeof result.then === 'function') {
				Promise.resolve(result).then(value => apply(value, true)).catch(function () {});
			} else {
				apply(result, false);
			}
		} catch {
			// An unavailable dictionary leaves the customer's inputs editable.
		}
	});
}());
