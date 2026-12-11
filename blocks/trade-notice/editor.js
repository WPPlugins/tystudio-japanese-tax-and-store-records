/* global wp, tytjTradeNoticeEditor */
(function () {
	'use strict';
	const config = tytjTradeNoticeEditor;
	const el = wp.element.createElement;
	const attributes = {};
	Object.keys(config.fields).forEach(function (key) {
		attributes[key] = {type: 'string', default: ''};
	});
	attributes.share = {type: 'boolean', default: false};
	wp.blocks.registerBlockType('tytj/trade-notice', {
		apiVersion: 3,
		title: config.title,
		icon: 'media-document',
		category: 'widgets',
		attributes: attributes,
		supports: {html: false, multiple: false},
		edit: function (props) {
			const source = wp.data.select('core/editor');
			const id = source && source.getCurrentPostType() === 'page' && source.getCurrentPostId();
			const fields = Object.keys(config.fields).map(function (key) {
				return el(wp.components.TextareaControl, {
					key: key,
					label: config.fields[key],
					value: props.attributes[key],
					rows: 2,
					onChange: function (value) { props.setAttributes({[key]: value}); }
				});
			});
			if (id) {
				fields.push(el(wp.components.CheckboxControl, {
					key: 'share', label: config.enable, checked: props.attributes.share,
					onChange: function (value) { props.setAttributes({share: value}); }
				}));
				if (props.attributes.share) {
					fields.push(el('p', {key: 'reuse'}, config.share, ' ', el('code', {}, '[tytj_trade_notice page="' + id + '"]')));
				}
			}
			return el('div', wp.blockEditor.useBlockProps(), fields);
		},
		save: function () { return null; }
	});
}());
