/**
 * UX1 Studio AI Search - live suggestions and results page updates.
 *
 * All markup returned by the endpoint is built (and escaped) on the server by AiSearch\Renderer; this script only
 * inserts it. Configuration: data-uxs-config on each search field.
 */
(() => {
	'use strict';

	const RECENT_KEY = 'uxs_recent_searches';

	const debounce = (fn, wait) => {
		let timer;
		return (...args) => {
			clearTimeout(timer);
			timer = setTimeout(() => fn(...args), wait);
		};
	};

	const config = (root) => {
		try {
			return JSON.parse(root.getAttribute('data-uxs-config')) || null;
		} catch {
			return null;
		}
	};

	async function api(cfg, path, params, signal) {
		const url = `${cfg.url}${path}&${new URLSearchParams({ ...params, uxslang: cfg.lang })}`;
		const res = await fetch(url, { signal, credentials: 'same-origin', headers: { Accept: 'application/json' } });
		const json = await res.json();
		if (!res.ok || !json.ok) {
			throw new Error(`HTTP ${res.status}`);
		}
		return json.data;
	}

	function getRecent() {
		try {
			const list = JSON.parse(window.localStorage.getItem(RECENT_KEY) || '[]');
			return Array.isArray(list) ? list.filter((t) => typeof t === 'string').slice(0, 5) : [];
		} catch {
			return [];
		}
	}

	function addRecent(value) {
		const q = (value || '').trim().slice(0, 100);
		if (q.length < 2) {
			return;
		}
		try {
			window.localStorage.setItem(RECENT_KEY, JSON.stringify([q, ...getRecent().filter((t) => t !== q)].slice(0, 5)));
		} catch { /* storage blocked */ }
	}

	function initField(root) {
		const cfg = config(root);
		const form = root.querySelector('form');
		const input = root.querySelector('.uxs-search__input');
		const list = root.querySelector('.uxs-suggest');
		if (!cfg || !form || !input || !list) {
			return;
		}

		const suggestOn = root.getAttribute('data-suggest') === '1';
		const results = root.getAttribute('data-live') === '1' ? root.closest('[data-uxs-results]') : null;
		let controller = null;
		let seq = 0;

		const setOpen = (open) => {
			list.hidden = !open;
			if (suggestOn) {
				input.setAttribute('aria-expanded', open ? 'true' : 'false');
			}
			if (!open) {
				input.removeAttribute('aria-activedescendant');
			}
		};
		const options = () => Array.from(list.querySelectorAll('[role="option"]'));
		const setActive = (index) => {
			options().forEach((opt, i) => {
				const on = i === index;
				opt.classList.toggle('is-active', on);
				opt.setAttribute('aria-selected', on ? 'true' : 'false');
				if (on) {
					opt.id = opt.id || `${list.id}-opt-${i}`;
					input.setAttribute('aria-activedescendant', opt.id);
					opt.scrollIntoView({ block: 'nearest' });
				}
			});
		};

		const showIdle = () => {
			const groups = [[cfg.recent, getRecent()], [cfg.popularTitle, cfg.popular || []]].filter(([, terms]) => terms.length);
			list.textContent = '';
			groups.forEach(([title, terms]) => {
				const heading = document.createElement('div');
				heading.className = 'uxs-suggest__heading';
				heading.textContent = title;
				list.appendChild(heading);
				terms.forEach((term) => {
					const btn = document.createElement('button');
					btn.type = 'button';
					btn.className = 'uxs-suggest__term';
					btn.setAttribute('role', 'option');
					btn.textContent = term;
					btn.addEventListener('click', () => {
						input.value = term;
						addRecent(term);
						form.requestSubmit();
					});
					list.appendChild(btn);
				});
			});
			setOpen(groups.length > 0);
		};

		const fetchSuggestions = debounce(async (q, mine) => {
			if (mine !== seq) {
				return;
			}
			controller = new AbortController();
			root.classList.add('is-loading');
			try {
				const data = await api(cfg, 'suggest', { q }, controller.signal);
				if (mine === seq) {
					list.innerHTML = data.html;
					setOpen(data.html !== '');
				}
			} catch (err) {
				if (mine === seq && err.name !== 'AbortError') {
					list.textContent = cfg.error;
					setOpen(true);
				}
			}
			if (mine === seq) {
				root.classList.remove('is-loading');
			}
		}, 200);

		const live = results ? debounce((q) => {
			const state = stateOf(results);
			state.type = '';
			state.page = 1;
			syncUrl(q, '');
			loadBody(results, q, cfg);
		}, 350) : null;

		input.addEventListener('input', () => {
			const q = input.value.trim();
			if (live) {
				live(q);
			}
			if (!suggestOn) {
				return;
			}
			const mine = ++seq;
			controller?.abort();
			root.classList.remove('is-loading');
			if (q.length === 0) {
				showIdle();
			} else if (q.length >= cfg.minChars) {
				fetchSuggestions(q, mine);
			} else {
				setOpen(false);
			}
		});

		input.addEventListener('focus', () => {
			if (suggestOn && input.value.trim() === '') {
				showIdle();
			}
		});

		input.addEventListener('keydown', (e) => {
			const opts = options();
			const current = opts.findIndex((opt) => opt.classList.contains('is-active'));
			if (e.key === 'ArrowDown' && !list.hidden && opts.length) {
				e.preventDefault();
				setActive((current + 1) % opts.length);
			} else if (e.key === 'ArrowUp' && !list.hidden && opts.length) {
				e.preventDefault();
				setActive(current <= 0 ? opts.length - 1 : current - 1);
			} else if (e.key === 'Enter' && current > -1 && !list.hidden) {
				e.preventDefault();
				opts[current].click();
			} else if (e.key === 'Escape') {
				setOpen(false);
			}
		});

		form.addEventListener('submit', () => {
			addRecent(input.value);
			setOpen(false);
		});
		list.addEventListener('click', (e) => {
			if (e.target.closest('a[role="option"]')) {
				addRecent(input.value);
			}
		});
		document.addEventListener('click', (e) => {
			if (!root.contains(e.target)) {
				setOpen(false);
			}
		});

		// Overlay design: the icon opens a full-screen search.
		const overlay = root.querySelector('.uxs-overlay');
		if (overlay) {
			const trigger = root.querySelector('[data-uxs-open]');
			const open = () => {
				overlay.hidden = false;
				trigger.setAttribute('aria-expanded', 'true');
				document.documentElement.classList.add('uxs-lock');
				setTimeout(() => input.focus(), 30);
			};
			const close = () => {
				overlay.hidden = true;
				trigger.setAttribute('aria-expanded', 'false');
				document.documentElement.classList.remove('uxs-lock');
				setOpen(false);
				trigger.focus();
			};
			trigger.addEventListener('click', open);
			root.querySelector('[data-uxs-close]').addEventListener('click', close);
			overlay.addEventListener('mousedown', (e) => {
				if (e.target === overlay) {
					close();
				}
			});
			document.addEventListener('keydown', (e) => {
				if (e.key === 'Escape' && !overlay.hidden) {
					close();
				}
			});
			root.uxsOpen = open;
		}
	}

	// Ctrl/Cmd+K (and "/" outside of inputs) jumps to the command field, else to the first search field of the page.
	document.addEventListener('keydown', (e) => {
		const isK = (e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k';
		const typing = /^(INPUT|TEXTAREA|SELECT)$/.test(e.target.tagName || '') || e.target.isContentEditable;
		if (!isK && !(e.key === '/' && !typing && !e.ctrlKey && !e.metaKey && !e.altKey)) {
			return;
		}
		const root = document.querySelector('.uxs-search--command') || document.querySelector('.uxs-search--overlay') || document.querySelector('.uxs-search');
		if (!root) {
			return;
		}
		e.preventDefault();
		if (root.uxsOpen) {
			root.uxsOpen();
			return;
		}
		const field = root.querySelector('.uxs-search__input');
		field?.focus();
		field?.select();
	});

	// ---- results page ----

	const states = new WeakMap();

	function stateOf(container) {
		if (!states.has(container)) {
			const type = new URLSearchParams(window.location.search).get('type') || '';
			states.set(container, { type, page: 1, controller: null, seq: 0 });
		}
		return states.get(container);
	}

	async function loadBody(container, q, cfg) {
		const body = container.querySelector('.uxs-results__body');
		const state = stateOf(container);
		state.controller?.abort();
		state.controller = new AbortController();
		const mine = ++state.seq;
		container.classList.add('is-loading');
		try {
			const data = await api(cfg, 'search', {
				q, type: state.type, page: state.page, layout: container.getAttribute('data-layout') || '',
			}, state.controller.signal);
			if (mine === state.seq) {
				body.innerHTML = data.html;
			}
		} catch (err) {
			if (mine === state.seq && err.name !== 'AbortError') {
				body.textContent = cfg.error;
			}
		}
		if (mine === state.seq) {
			container.classList.remove('is-loading');
		}
	}

	function syncUrl(q, type) {
		const url = new URL(window.location.href);
		for (const [name, value] of [['q', q], ['type', type]]) {
			if (value) {
				url.searchParams.set(name, value);
			} else {
				url.searchParams.delete(name);
			}
		}
		window.history.replaceState(window.history.state, '', url);
	}

	document.addEventListener('click', (e) => {
		const chip = e.target.closest?.('.uxs-results__types [data-type]');
		const more = e.target.closest?.('[data-uxs-more]');
		const container = (chip || more)?.closest('[data-uxs-results]');
		const root = container?.querySelector('[data-uxs-search]');
		const cfg = root && config(root);
		if (!cfg) {
			return;
		}
		const state = stateOf(container);
		if (chip) {
			state.type = chip.getAttribute('data-type') || '';
			state.page = 1;
		} else {
			state.page += 1;
		}
		const q = root.querySelector('.uxs-search__input').value.trim();
		syncUrl(q, state.type);
		loadBody(container, q, cfg);
	});

	const init = () => document.querySelectorAll('[data-uxs-search]').forEach((root) => {
		if (!root.dataset.uxsReady) {
			root.dataset.uxsReady = '1';
			initField(root);
		}
	});

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
