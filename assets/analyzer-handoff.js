(() => {
	'use strict';
	const prefix = '#alok-placement?';
	if (!window.location.hash.startsWith(prefix)) return;

	function validWebURL(value) {
		if (!value || value.length > 2048 || /[\u0000-\u0020\u007f\\]/.test(value)) return false;
		try {
			const url = new URL(value);
			return ['http:', 'https:'].includes(url.protocol) && !url.username && !url.password && !url.port && url.hostname.includes('.');
		} catch {
			return false;
		}
	}

	const values = new URLSearchParams(window.location.hash.slice(prefix.length));
	const source = values.get('source');
	const target = values.get('target');
	if (!validWebURL(source) || !validWebURL(target)) return;

	const form = document.getElementById('bi-source-url')?.form;
	if (!form || !form.elements.namedItem('target_url')) return;
	for (const [name, value] of [['source_url', source], ['target_url', target]]) {
		const input = form.elements.namedItem(name);
		if (input && !input.value) input.value = value;
	}
})();
