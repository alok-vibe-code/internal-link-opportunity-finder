(() => {
	'use strict';

	function node(tag, text = '', className = '') {
		const element = document.createElement(tag);
		element.textContent = text;
		element.className = className;
		return element;
	}

	function link(url, title) {
		const anchor = node('a', title);
		try {
			const parsed = new URL(url);
			if (['http:', 'https:'].includes(parsed.protocol) && !parsed.username && !parsed.password) {
				anchor.href = parsed.href;
			}
		} catch {
			// Keep the title visible if the URL cannot be opened.
		}
		return anchor;
	}

	function card(row, analyzer, target) {
		const result = node('article', '', 'ilf-card');
		const title = node('h3');
		title.append(link(row.url, row.title));
		result.append(title, node('p', row.kind === 'anchor_present' ? 'Anchor already appears in the passage' : 'Needs a sentence edit', 'ilf-card-status'));
		if (row.section) result.append(node('p', row.section, 'ilf-section'));
		const passage = node('blockquote');
		passage.append(node('p', row.paragraph));
		result.append(passage, node('p', row.reason));
		const url = new URL(analyzer);
		url.hash = 'alok-placement?' + new URLSearchParams({ source: row.url, target }).toString();
		const action = link(url.href, 'Find more placements in this article');
		action.className = 'ilf-action';
		action.target = '_blank';
		action.rel = 'noopener';
		action.setAttribute('aria-label', 'Find more placements in this article (opens in a new tab)');
		result.append(action);
		return result;
	}

	async function request(url, options) {
		const response = await fetch(url, Object.assign({ cache: 'no-store', credentials: 'same-origin' }, options));
		const body = await response.json();
		if (!response.ok) {
			const error = new Error(body.message || 'The scan service is unavailable.');
			error.status = response.status;
			throw error;
		}
		return body;
	}

	function init(root) {
		const find = selector => root.querySelector(selector);
		const form = find('form');
		const button = find('button');
		const feedback = find('[data-feedback]');
		const report = find('[data-report]');
		const results = find('[data-opportunities]');
		const linked = find('[data-linked]');
		const endpoint = new URL(root.dataset.endpoint);
		const headers = root.dataset.nonce ? { 'X-WP-Nonce': root.dataset.nonce } : {};
		const storage = 'alok-ilf-run:' + location.pathname;
		let lastCards = '';
		let lastLinks = '';

		function remember(value) {
			try {
				if (value) sessionStorage.setItem(storage, JSON.stringify(value));
				else sessionStorage.removeItem(storage);
			} catch {
				// The current search works without browser storage.
			}
		}

		function render(data, target) {
			report.hidden = false;
			const counts = data.coverage;
			find('[data-coverage]').textContent = counts.scanned + ' scanned · ' + counts.discovered + ' found · ' +
				counts.skipped + ' skipped · ' + counts.unavailable + ' unavailable';
			const messages = [];
			if (data.reused) messages.push('Using a recent scan of this blog.');
			if (data.limited) messages.push('Coverage is capped at 3,000 posts.');
			if (data.discovery_incomplete) messages.push('Some pages used to discover posts were unavailable. The scan may cover only part of the blog.');
			if (data.paused) messages.push('The blog asked the scanner to slow down. The scan will resume automatically.');
			if (data.target_unavailable) messages.push('The destination text was unavailable. Results use your preferred anchor.');
			if (data.matching > data.opportunities.length) messages.push('Showing the top ' + data.opportunities.length + ' of ' + data.matching + ' matches.');
			find('[data-notes]').textContent = messages.join(' ');

			const cards = JSON.stringify([data.status, data.opportunities]);
			if (cards !== lastCards) {
				lastCards = cards;
				const visible = data.opportunities.map(row => card(row, root.dataset.analyzer, target));
				if (!visible.length && data.status === 'done') visible.push(node('p', 'No suitable passages were found in the scanned articles.'));
				results.replaceChildren(...visible);
			}
			linked.hidden = !data.linked_total;
			find('[data-linked-summary]').textContent = 'Already link to this page (' + data.linked_total + ')';
			const links = JSON.stringify(data.already_linked);
			if (links !== lastLinks) {
				lastLinks = links;
				find('[data-linked-list]').replaceChildren(...data.already_linked.map(row => {
					const item = node('li');
					item.append(link(row.url, row.title));
					return item;
				}));
			}
			const progress = { queued: 'Waiting to start the scan…', ranking: 'Ranking articles…', scanning: 'Scanning the blog. Results appear as posts are reviewed.' };
			const message = data.status === 'done' ? 'Scan complete.' : progress[data.phase];
			if (feedback.textContent !== message) feedback.textContent = message;
		}

		async function poll(run) {
			const url = new URL(endpoint);
			if (url.searchParams.has('rest_route')) {
				url.searchParams.set('rest_route', url.searchParams.get('rest_route') + '/' + run.id);
			} else {
				url.pathname = url.pathname.replace(/\/$/, '') + '/' + run.id;
			}
			// Use a new cache key for reports visited before the LiteSpeed exclusion.
			url.searchParams.set('ilf_live', '1');
			for (;;) {
				try {
					const data = await request(url, { headers });
					if (data.status === 'expired') {
						remember(null);
						feedback.textContent = 'This scan expired. Start another search to see current results.';
						break;
					}
					render(data, run.target);
					if (data.status === 'done') break;
				} catch (error) {
					if (error.status === 404) {
						remember(null);
						feedback.textContent = error.message;
						break;
					}
					feedback.textContent = 'Could not check scan progress. Trying again shortly…';
				}
				await new Promise(resolve => setTimeout(resolve, 12500));
			}
			button.disabled = false;
		}

		form.addEventListener('submit', async event => {
			event.preventDefault();
			button.disabled = true;
			report.hidden = true;
			lastCards = lastLinks = '';
			feedback.textContent = 'Starting the scan…';
			const fields = Object.fromEntries(new FormData(form));
			try {
				const run = await request(endpoint, { method: 'POST', headers: { ...headers, 'Content-Type': 'application/json' }, body: JSON.stringify(fields) });
				const saved = Object.assign(fields, run);
				remember(saved);
				void poll(saved);
			} catch (error) {
				feedback.textContent = error.message;
				button.disabled = false;
			}
		});

		try {
			const saved = JSON.parse(sessionStorage.getItem(storage));
			if (saved && /^[a-f0-9]{48}$/.test(saved.id) && typeof saved.target === 'string') {
				for (const key of ['blog', 'target', 'anchor']) form.elements.namedItem(key).value = saved[key] || '';
				button.disabled = true;
				void poll(saved);
			}
		} catch {
			// A new scan is available when there is no saved report.
		}
	}

	document.querySelectorAll('[data-ilf]').forEach(init);
})();
