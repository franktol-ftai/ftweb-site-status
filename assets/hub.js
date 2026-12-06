/* FTWeb Status hub-dashboard: filters, details en CSV-export. Alle tekst via textContent (geen HTML-injectie). */
(function () {
	'use strict';

	var D = window.FTWS_DATA || { sites: [], domains: [] };
	var LEVEL_ORDER = { red: 0, orange: 1, green: 2 };
	var LEVEL_LABEL = { red: 'Rood', orange: 'Oranje', green: 'Groen', info: 'Info' };

	function el(tag, attrs, children) {
		var n = document.createElement(tag);
		attrs = attrs || {};
		Object.keys(attrs).forEach(function (k) {
			if (k === 'text') { n.textContent = attrs[k]; }
			else if (k === 'class') { n.className = attrs[k]; }
			else if (k.indexOf('on') === 0) { n.addEventListener(k.slice(2), attrs[k]); }
			else { n.setAttribute(k, attrs[k]); }
		});
		(children || []).forEach(function (c) {
			if (c === null || c === undefined || c === false) { return; }
			n.appendChild(typeof c === 'string' ? document.createTextNode(c) : c);
		});
		return n;
	}

	function dot(level) { return el('span', { class: 'ftws-dot ftws-' + level, title: LEVEL_LABEL[level] || level }); }

	function uniq(arr) {
		var seen = {}, out = [];
		arr.forEach(function (v) { if (v !== '' && v !== null && v !== undefined && !seen[v]) { seen[v] = 1; out.push(v); } });
		return out.sort(function (a, b) { return String(a).localeCompare(String(b), 'nl', { numeric: true }); });
	}

	function fmtDate(ts) {
		if (!ts) { return '-'; }
		var d = new Date(ts * 1000);
		return d.toLocaleDateString('nl-NL');
	}

	function daysAgo(ts) {
		if (!ts) { return '-'; }
		var days = Math.floor((Date.now() / 1000 - ts) / 86400);
		return days <= 0 ? 'vandaag' : days + ' d geleden';
	}

	function counts(rows) {
		var c = { red: 0, orange: 0, green: 0 };
		rows.forEach(function (r) { c[r.level]++; });
		return c;
	}

	/* ---------------------------------------------------------------- */
	/* Generieke tabel met filters                                       */
	/* ---------------------------------------------------------------- */

	function buildView(root, cfg) {
		var state = {};
		var filterBar = el('div', { class: 'ftws-filters' });
		var summary = el('div', { class: 'ftws-summary' });
		var table = el('table', { class: 'widefat ftws-table' });
		var thead = el('thead');
		var tbody = el('tbody');
		table.appendChild(thead);
		table.appendChild(tbody);

		cfg.filters.forEach(function (f) {
			var input;
			if (f.type === 'select') {
				var opts = typeof f.options === 'function' ? f.options(cfg.rows) : f.options;
				input = el('select', { 'aria-label': f.label }, [el('option', { value: '', text: f.label + ': alle' })].concat(
					opts.map(function (o) {
						var v = typeof o === 'object' ? o.value : o;
						var t = typeof o === 'object' ? o.label : o;
						return el('option', { value: v, text: t });
					})
				));
				input.addEventListener('change', function () { state[f.key] = input.value; render(); });
			} else {
				input = el('input', { type: 'search', placeholder: f.label, 'aria-label': f.label });
				input.addEventListener('input', function () { state[f.key] = input.value.trim().toLowerCase(); render(); });
			}
			filterBar.appendChild(input);
		});

		var reset = el('button', { class: 'button', type: 'button', text: 'Wis filters' });
		reset.addEventListener('click', function () {
			state = {};
			filterBar.querySelectorAll('select, input').forEach(function (i) { i.value = ''; });
			render();
		});
		var csv = el('button', { class: 'button', type: 'button', text: 'Exporteer CSV' });
		csv.addEventListener('click', function () { exportCsv(current(), cfg); });
		filterBar.appendChild(reset);
		filterBar.appendChild(csv);

		var sortCol = null, sortDir = 1;
		var hr = el('tr');
		cfg.columns.forEach(function (c, i) {
			var th = el('th', { text: c.label, class: c.cls || '' });
			if (c.sort) {
				th.className = (c.cls ? c.cls + ' ' : '') + 'ftws-sortable';
				th.title = 'Klik om te sorteren';
				th.addEventListener('click', function () {
					sortDir = sortCol === i ? -sortDir : 1;
					sortCol = i;
					hr.querySelectorAll('th').forEach(function (h) { h.removeAttribute('data-dir'); });
					th.setAttribute('data-dir', sortDir === 1 ? 'asc' : 'desc');
					render();
				});
			}
			hr.appendChild(th);
		});
		thead.appendChild(hr);

		root.appendChild(filterBar);
		root.appendChild(summary);
		root.appendChild(el('div', { class: 'ftws-scroll' }, [table]));

		function current() {
			return cfg.rows.filter(function (r) {
				return cfg.filters.every(function (f) {
					var v = state[f.key];
					return !v || f.test(r, v);
				});
			});
		}

		function render() {
			var rows = current();
			if (sortCol !== null) {
				var key = cfg.columns[sortCol].sort;
				rows = rows.slice().sort(function (a, b) {
					var va = key(a), vb = key(b);
					var ea = va === '' || va === null || va === undefined, eb = vb === '' || vb === null || vb === undefined;
					if (ea || eb) { return ea === eb ? 0 : (ea ? 1 : -1); } // lege waarden altijd onderaan
					return sortDir * String(va).localeCompare(String(vb), 'nl', { numeric: true });
				});
			}
			var c = counts(rows);
			summary.textContent = '';
			summary.appendChild(el('span', { text: rows.length + ' van ' + cfg.rows.length + ' ' + cfg.noun }));
			['red', 'orange', 'green'].forEach(function (l) {
				summary.appendChild(el('span', { class: 'ftws-count' }, [dot(l), ' ' + c[l]]));
			});

			tbody.textContent = '';
			if (!rows.length) {
				tbody.appendChild(el('tr', {}, [el('td', { colspan: cfg.columns.length, text: cfg.rows.length ? 'Geen resultaten met deze filters.' : 'Nog geen gegevens. Vul de lijst bij Instellingen en klik op controleren.' })]));
				return;
			}
			rows.forEach(function (r) {
				var tr = el('tr', { class: 'ftws-row' });
				cfg.columns.forEach(function (c) {
					var v = c.render(r);
					tr.appendChild(el('td', { class: c.cls || '' }, [typeof v === 'string' || typeof v === 'number' ? String(v) : v]));
				});
				var detail = el('tr', { class: 'ftws-detail', hidden: 'hidden' }, [el('td', { colspan: cfg.columns.length }, [cfg.detail(r)])]);
				tr.addEventListener('click', function (e) {
					if (e.target.closest('a, button')) { return; }
					if (detail.hasAttribute('hidden')) { detail.removeAttribute('hidden'); tr.classList.add('open'); }
					else { detail.setAttribute('hidden', 'hidden'); tr.classList.remove('open'); }
				});
				tbody.appendChild(tr);
				tbody.appendChild(detail);
			});
		}

		render();
	}

	function exportCsv(rows, cfg) {
		var lines = [cfg.csv.map(function (c) { return c.label; })];
		rows.forEach(function (r) { lines.push(cfg.csv.map(function (c) { return c.value(r); })); });
		var text = lines.map(function (l) {
			return l.map(function (v) {
				v = v === null || v === undefined ? '' : String(v);
				return /[";\n]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v;
			}).join(';');
		}).join('\r\n');
		var blob = new Blob(['﻿' + text], { type: 'text/csv;charset=utf-8' });
		var a = el('a', { href: URL.createObjectURL(blob), download: cfg.file + '-' + new Date().toISOString().slice(0, 10) + '.csv' });
		document.body.appendChild(a);
		a.click();
		setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 500);
	}

	function flagList(flags, extra) {
		var ul = el('ul', { class: 'ftws-flags' });
		flags.forEach(function (f) {
			ul.appendChild(el('li', { class: 'ftws-flag-' + f.level }, [dot(f.level), ' ' + f.text]));
		});
		if (extra) { ul.appendChild(el('li', { class: 'ftws-flag-info' }, [dot('info'), ' ' + extra])); }
		if (!flags.length && !extra) { ul.appendChild(el('li', {}, [dot('green'), ' Niets bijzonders'])); }
		return ul;
	}

	function kv(pairs) {
		var dl = el('dl', { class: 'ftws-kv' });
		pairs.forEach(function (p) {
			dl.appendChild(el('dt', { text: p[0] }));
			dl.appendChild(el('dd', { text: p[1] === null || p[1] === undefined || p[1] === '' ? '-' : String(p[1]) }));
		});
		return dl;
	}

	/** Gezondheidsscore 0-100: rood -30, oranje -10, info -2. */
	function healthScore(r) {
		var sc = 100;
		r.flags.forEach(function (f) { sc -= f.level === 'red' ? 30 : f.level === 'orange' ? 10 : f.level === 'info' ? 2 : 0; });
		return Math.max(0, Math.min(100, sc));
	}

	function healthColor(sc) {
		if (sc >= 90) { return ['#9ccc65', '#7cb342']; }
		if (sc >= 75) { return ['#c0c75c', '#a2ab3c']; }
		if (sc >= 60) { return ['#dcc45e', '#c4a93a']; }
		if (sc >= 45) { return ['#f3bf5b', '#e8a33a']; }
		if (sc >= 30) { return ['#ee8a52', '#dd6a30']; }
		return ['#e5534b', '#c62828'];
	}

	function flagSummary(r) {
		var sc = healthScore(r);
		var c = healthColor(sc);
		var fill = el('span', { class: 'ftws-bar-fill' });
		fill.style.width = Math.max(sc, 6) + '%';
		fill.style.background = 'linear-gradient(to bottom, ' + c[0] + ', ' + c[1] + ')';
		var bar = el('span', { class: 'ftws-health', 'aria-label': 'Gezondheid ' + sc + ' van 100' }, [el('span', { class: 'ftws-bar-track' }, [fill])]);
		bar.addEventListener('mouseenter', function () {
			var box = el('div', {}, [el('strong', { text: 'Gezondheid: ' + sc + '/100' })]);
			box.appendChild(flagList(r.flags, r.auto ? r.auto + ' kleine update(s) wachten op automatische installatie' : ''));
			showPop(bar, box);
		});
		bar.addEventListener('mouseleave', hidePop);
		return bar;
	}

	/* Zwevende pop-up (position: fixed, zodat de scrollende tabel hem niet afknipt). */
	var POP = null;
	function showPop(anchor, content) {
		if (!POP) { POP = el('div', { class: 'ftws-pop' }); document.body.appendChild(POP); }
		POP.textContent = '';
		POP.appendChild(content);
		POP.style.display = 'block';
		var a = anchor.getBoundingClientRect();
		var w = POP.offsetWidth, h = POP.offsetHeight;
		var left = Math.min(a.left, window.innerWidth - w - 12);
		var top = a.bottom + 6;
		if (top + h > window.innerHeight - 8) { top = Math.max(8, a.top - h - 6); }
		POP.style.left = Math.max(8, left) + 'px';
		POP.style.top = top + 'px';
	}
	function hidePop() { if (POP) { POP.style.display = 'none'; } }
	window.addEventListener('scroll', hidePop, true);

	/* ---------------------------------------------------------------- */
	/* Websites                                                          */
	/* ---------------------------------------------------------------- */

	function sitesView(root) {
		var rows = D.sites || [];
		var t = document.getElementById('ftws-sites-time');
		if (t) { t.textContent = D.sitesTime ? 'Laatst gecontroleerd: ' + D.sitesTime : ''; }

		var CATS = { updates: 'Updates', php: 'PHP', ssl: 'SSL', beveiliging: 'Beveiliging', mail: 'Mail', licentie: 'Licenties', eigen: 'Eigen plugins', techniek: 'Techniek', activiteit: 'Slapende sites', seo: 'Zoekmachines', plugins: 'Inactieve plugins', bereik: 'Niet bereikbaar' };

		buildView(root, {
			rows: rows,
			noun: 'sites',
			file: 'ftweb-websites',
			filters: [
				{ key: 'level', label: 'Status', type: 'select', options: [{ value: 'red', label: 'Rood' }, { value: 'orange', label: 'Oranje' }, { value: 'green', label: 'Groen' }, { value: 'action', label: 'Rood + oranje' }],
					test: function (r, v) { return v === 'action' ? r.level !== 'green' : r.level === v; } },
				{ key: 'hosting', label: 'Hosting', type: 'select', options: function (rs) { return uniq(rs.map(function (r) { return r.hosting; })); },
					test: function (r, v) { return r.hosting === v; } },
				{ key: 'builder', label: 'Builder', type: 'select', options: function (rs) { return uniq([].concat.apply([], rs.map(function (r) { return r.builders; }))); },
					test: function (r, v) { return r.builders.indexOf(v) !== -1; } },
				{ key: 'php', label: 'PHP', type: 'select', options: function (rs) { return uniq(rs.map(function (r) { return r.php_minor; })); },
					test: function (r, v) { return r.php_minor === v; } },
				{ key: 'klant', label: 'Klant', type: 'select', options: function (rs) { return uniq(rs.map(function (r) { return r.klant; })); },
					test: function (r, v) { return r.klant === v; } },
				{ key: 'contract', label: 'Contract', type: 'select', options: ['ja', 'nee'],
					test: function (r, v) { return r.contract === v; } },
				{ key: 'woo', label: 'Webshop', type: 'select', options: [{ value: 'ja', label: 'WooCommerce' }, { value: 'nee', label: 'Geen webshop' }],
					test: function (r, v) { return v === 'ja' ? !!r.woo : !r.woo; } },
				{ key: 'avg', label: 'Verwerkersovereenkomst', type: 'select', options: [{ value: 'ja', label: 'Getekend' }, { value: 'nee', label: 'Niet getekend' }, { value: '?', label: 'Onbekend' }],
					test: function (r, v) { return v === '?' ? !r.avg : r.avg === v; } },
				{ key: 'cookies', label: 'Cookies', type: 'select', options: [{ value: 'ja', label: 'Cookies: ja' }, { value: 'nee', label: 'Cookies: nee' }, { value: 'cookiewall', label: 'Cookiewall' }, { value: '?', label: 'Onbekend' }],
					test: function (r, v) { return v === '?' ? !r.cookies : r.cookies === v; } },
				{ key: 'privacy', label: 'Privacypagina', type: 'select', options: [{ value: 'ja', label: 'Privacypagina: ja' }, { value: 'nee', label: 'Privacypagina: nee' }, { value: '?', label: 'Onbekend' }],
					test: function (r, v) { return v === '?' ? !r.privacy : r.privacy === v; } },
				{ key: 'cat', label: 'Signaal', type: 'select', options: Object.keys(CATS).map(function (k) { return { value: k, label: CATS[k] }; }),
					test: function (r, v) { return r.flags.some(function (f) { return f.cat === v; }); } },
				{ key: 'plugin', label: 'Plugin bevat…', type: 'text',
					test: function (r, v) { return r.plugins.some(function (p) { return (p.slug + ' ' + p.name).toLowerCase().indexOf(v) !== -1; }); } },
				{ key: 'q', label: 'Zoek site of klant…', type: 'text',
					test: function (r, v) { return (r.host + ' ' + r.klant + ' ' + r.klantnr).toLowerCase().indexOf(v) !== -1; } }
			],
			columns: [
				{ label: '', render: function (r) { return dot(r.level); }, sort: function (r) { return LEVEL_ORDER[r.level]; } },
				{ label: 'Online', render: uptimeCell, sort: function (r) { return r.uptime ? (r.uptime.up ? 1 : 0) : 2; } },
				{ label: '', render: siteActions, cls: 'ftws-col-act' },
				{ label: 'Site', render: siteCell, sort: function (r) { return r.host; } },
				{ label: 'Klant', render: function (r) { return el('span', { class: 'ftws-trunc', title: r.klant + (r.contract === 'ja' ? ' (onderhoudscontract)' : ''), text: r.klant + (r.contract === 'ja' ? ' ✓' : '') }); }, sort: function (r) { return r.klant; }, cls: 'ftws-col-klant' },
				{ label: 'Klantnr.', render: function (r) { return r.klantnr || ''; }, sort: function (r) { return r.klantnr; } },
				{ label: 'Hosting', render: function (r) { return r.hosting; }, sort: function (r) { return r.hosting; } },
				{ label: 'Builder', render: function (r) { return r.builder; }, sort: function (r) { return r.builder; } },
				{ label: 'Cookies', render: cookiesCell, sort: cookiesText },
				{ label: 'Privacy', render: privacyCell, sort: privacyText },
				{ label: 'PHP', render: function (r) { return r.php || '-'; }, sort: function (r) { return r.php; } },
				{ label: 'WP', render: function (r) { return r.wp || '-'; }, sort: function (r) { return r.wp; } },
				{ label: 'Gezondheid', render: flagSummary, sort: function (r) { return 1000 + healthScore(r); } }
			],
			detail: siteDetail,
			csv: [
				{ label: 'Status', value: function (r) { return LEVEL_LABEL[r.level]; } },
				{ label: 'Gezondheid', value: function (r) { return healthScore(r); } },
				{ label: 'Site', value: function (r) { return r.host; } },
				{ label: 'Klant', value: function (r) { return r.klant; } },
				{ label: 'Klantnummer', value: function (r) { return r.klantnr; } },
				{ label: 'Contract', value: function (r) { return r.contract; } },
				{ label: 'Verwerkersovereenkomst', value: function (r) { return r.avg; } },
				{ label: 'Cookies', value: function (r) { return r.cookies; } },
				{ label: 'Privacypagina', value: function (r) { return r.privacy; } },
				{ label: 'Hosting', value: function (r) { return r.hosting; } },
				{ label: 'Builder', value: function (r) { return r.builder; } },
				{ label: 'PHP', value: function (r) { return r.php; } },
				{ label: 'WordPress', value: function (r) { return r.wp; } },
				{ label: 'WooCommerce', value: function (r) { return r.woo || ''; } },
				{ label: 'SSL dagen', value: function (r) { return r.ssl_days; } },
				{ label: 'SMTP', value: function (r) { return r.mail ? r.mail.smtp.join(', ') : ''; } },
				{ label: 'Signalen', value: function (r) { return r.flags.map(function (f) { return LEVEL_LABEL[f.level] + ': ' + f.text; }).join(' / '); } },
				{ label: 'Plugins', value: function (r) { return r.plugins.map(function (p) { return p.slug + ' ' + p.version + (p.active ? '' : ' (inactief)'); }).join('; '); } }
			]
		});
	}

	function iconBtn(icon, title, attrs) {
		var a = Object.assign({ class: 'ftws-ico', title: title, 'aria-label': title }, attrs);
		return el(a.href ? 'a' : 'button', a, [el('span', { class: 'dashicons ' + icon })]);
	}

	/** Vaste kolom met icoontjes links van de sitenaam: beheer en bewerken, altijd op dezelfde plek. */
	function siteActions(r) {
		var box = el('span', { class: 'ftws-acts' });
		box.appendChild(r.admin_url
			? iconBtn('dashicons-wordpress', 'Naar wp-admin', { href: r.admin_url, target: '_blank', rel: 'noopener' })
			: el('span', { class: 'ftws-ico-empty' }));
		box.appendChild(r.id !== D.hubId
			? iconBtn('dashicons-edit', 'Bewerken', { type: 'button', onclick: function () { openSiteForm(r); } })
			: el('span', { class: 'ftws-ico-empty' }));
		return box;
	}

	function siteCell(r) {
		var span = el('span', { class: 'ftws-site' }, [el('a', { href: r.url, target: '_blank', rel: 'noopener', text: r.host })]);
		if (r.type === 'static') { span.appendChild(el('span', { class: 'ftws-badge', text: 'statisch' })); }
		return span;
	}

	/** Cookies: naam van de cookiebanner als die gevonden is, anders jouw invoer, anders leeg. */
	function cookiesText(r) {
		var d = r.privacy_detect;
		if (d && d.cookie && d.cookie.length) { return d.cookie.join(', '); }
		return r.cookies || '';
	}

	/** Privacy: jouw invoer, anders "ja" als WordPress een privacypagina heeft, anders leeg. */
	function privacyText(r) {
		if (r.privacy) { return r.privacy; }
		return r.privacy_detect && r.privacy_detect.page ? 'ja' : '';
	}

	function cookiesCell(r) {
		var t = cookiesText(r);
		return el('span', { title: r.cookies ? 'Ingevuld: ' + r.cookies : '' , text: t });
	}

	function privacyCell(r) {
		var page = r.privacy_detect && r.privacy_detect.page;
		return el('span', { title: page || '', text: privacyText(r) });
	}

	function mailLinks(emails) {
		var span = el('span');
		String(emails || '').split(/\s*,\s*/).filter(Boolean).forEach(function (e, i) {
			if (i) { span.appendChild(document.createTextNode(', ')); }
			span.appendChild(el('a', { href: 'mailto:' + e, text: e }));
		});
		return span;
	}

	function uptimeCell(r) {
		if (!r.uptime) { return el('span', { class: 'ftws-muted', text: '-' }); }
		if (r.uptime.up) {
			return el('span', { title: 'Bereikbaar sinds ' + fmtDateTime(r.uptime.since) }, [dot('green'), r.uptime.fails ? ' 1x mislukt' : '']);
		}
		return el('span', { title: r.uptime.error }, [dot('red'), ' plat sinds ' + fmtDateTime(r.uptime.since)]);
	}

	function fmtDateTime(ts) {
		if (!ts) { return '-'; }
		var d = new Date(ts * 1000);
		return d.toLocaleDateString('nl-NL', { day: 'numeric', month: 'short' }) + ' ' + d.toLocaleTimeString('nl-NL', { hour: '2-digit', minute: '2-digit' });
	}

	function clientCard(nr) {
		var c = nr && D.clients ? D.clients[nr] : null;
		if (!c) { return null; }
		var box = el('div', { class: 'ftws-card' }, [el('h4', { text: 'Klant ' + c.nr + ': ' + c.naam })]);
		var lines = [];
		if (c.contact) { lines.push(el('div', { text: c.contact })); }
		if (c.email) { lines.push(el('div', {}, [mailLinks(c.email)])); }
		if (c.tel) { lines.push(el('div', {}, [el('a', { href: 'tel:' + c.tel.replace(/[^0-9+]/g, ''), text: c.tel })])); }
		lines.push(el('div', { class: 'ftws-muted', text: 'Verwerkersovereenkomst: ' + (c.avg === 'ja' ? 'getekend' : c.avg === 'nee' ? 'niet getekend' : 'onbekend') }));
		if (c.notitie) { lines.push(el('div', { class: 'ftws-muted', text: c.notitie })); }
		lines.forEach(function (l) { box.appendChild(l); });
		return box;
	}

	function notesBlock(siteId) {
		var box = el('div', { class: 'ftws-notes' });
		function draw(list) {
			box.textContent = '';
			var now = new Date();
			var monthMin = list.filter(function (n) {
				var d = new Date(n.time * 1000);
				return d.getMonth() === now.getMonth() && d.getFullYear() === now.getFullYear();
			}).reduce(function (a, n) { return a + (parseInt(n.minutes, 10) || 0); }, 0);
			box.appendChild(el('h4', { text: 'Logboek' + (monthMin ? ' (' + monthMin + ' min deze maand)' : '') }));

			var text = el('textarea', { rows: '2', class: 'large-text', placeholder: 'Wat heb je gedaan? Bijv. menu aangepast' });
			var min = el('input', { type: 'number', min: '0', step: '5', class: 'small-text', placeholder: 'min' });
			var date = el('input', { type: 'date', value: D.today || '' });
			var btn = el('button', { type: 'button', class: 'button button-primary', text: 'Toevoegen' });
			btn.addEventListener('click', function (e) {
				e.stopPropagation();
				if (!text.value.trim()) { text.focus(); return; }
				btn.disabled = true;
				post('ftws_note_add', { site: siteId, text: text.value, minutes: min.value || 0, date: date.value }, function (list2) { D.notes[siteId] = list2; draw(list2); }, function () { btn.disabled = false; });
			});
			[text, min, date].forEach(function (i) { i.addEventListener('click', function (e) { e.stopPropagation(); }); });
			box.appendChild(el('div', { class: 'ftws-note-form' }, [text, el('div', {}, [min, ' minuten ', date, ' ', btn])]));

			var ul = el('ul', { class: 'ftws-note-list' });
			list.forEach(function (n) {
				var del = el('button', { type: 'button', class: 'button-link ftws-del', text: 'verwijderen' });
				del.addEventListener('click', function (e) {
					e.stopPropagation();
					if (!window.confirm('Deze notitie verwijderen?')) { return; }
					post('ftws_note_delete', { site: siteId, id: n.id }, function (list2) { D.notes[siteId] = list2; draw(list2); });
				});
				ul.appendChild(el('li', {}, [
					el('strong', { text: fmtDate(n.time) }), ' ',
					el('span', { class: 'ftws-muted', text: (n.minutes ? n.minutes + ' min · ' : '') + n.user }), ' ', del,
					el('div', { class: 'ftws-note-text', text: n.text })
				]));
			});
			if (!list.length) { ul.appendChild(el('li', { class: 'ftws-muted', text: 'Nog geen notities.' })); }
			box.appendChild(ul);
		}
		D.notes = D.notes || {};
		draw(D.notes[siteId] || []);
		return box;
	}

	function post(action, data, ok, always) {
		var body = new URLSearchParams();
		body.append('action', action);
		body.append('nonce', D.nonce);
		Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
		fetch(D.ajax, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (res) { return res.json(); })
			.then(function (json) {
				if (json && json.success) { ok(json.data); } else { window.alert('Opslaan mislukt: ' + (json && json.data ? json.data : 'onbekende fout')); }
			})
			.catch(function () { window.alert('Opslaan mislukt: geen verbinding'); })
			.then(function () { if (always) { always(); } });
	}

	function siteDetail(r) {
		var wrap = el('div', { class: 'ftws-detail-inner' });
		var top = el('div', { class: 'ftws-top' });
		var left = el('div', {}, [el('h4', { text: 'Signalen' }), flagList(r.flags, r.auto ? r.auto + ' kleine update(s) wachten op automatische installatie' : '')]);
		top.appendChild(left);
		var card = clientCard(r.klantnr);
		if (card) { top.appendChild(card); }
		wrap.appendChild(top);
		wrap.appendChild(el('div', { class: 'ftws-privacy' }, [
			el('strong', { text: 'Privacy: ' }),
			'cookies ' + (r.cookies || '?') + ' · privacypagina ' + (r.privacy || '?') + ' · verwerkersovereenkomst ' + (r.avg || '?'),
			r.privacy_detect ? el('span', { class: 'ftws-muted', text: '  (gevonden op de site: ' + detectText(r.privacy_detect) + ')' }) : null
		]));
		wrap.appendChild(notesBlock(r.id));
		if (r.error) { return wrap; }
		appendSiteTech(wrap, r);
		return wrap;
	}

	/** Technische details van een site (statisch of WordPress), herbruikbaar in Overzicht. */
	function appendSiteTech(wrap, r) {
		if (r.type === 'static') {
			var f = r.files || {};
			wrap.appendChild(el('h4', { text: 'Statische site' }));
			wrap.appendChild(kv([
				['PHP', r.php], ['Bewaakte bestanden', f.count],
				['Nieuw sinds vorige check', f.changes && f.changes['new'].length ? f.changes['new'].join(', ') : 'geen'],
				['Gewijzigd', f.changes && f.changes.changed.length ? f.changes.changed.join(', ') : 'geen'],
				['Verwijderd', f.changes && f.changes.removed.length ? f.changes.removed.join(', ') : 'geen'],
				['SSL', r.ssl_days !== null ? r.ssl_days + ' dagen geldig' : '-']
			]));
			var rec = f.recent || {};
			wrap.appendChild(el('h4', { text: 'Laatst gewijzigde bestanden' }));
			wrap.appendChild(el('ul', {}, Object.keys(rec).map(function (k) { return el('li', { text: fmtDate(rec[k]) + '  ' + k }); })));
			return wrap;
		}

		var grid = el('div', { class: 'ftws-grid' });
		grid.appendChild(el('div', {}, [el('h4', { text: 'Algemeen' }), kv([
			['WordPress', r.wp], ['PHP', r.php], ['Database', r.db], ['Builder', r.builder], ['WooCommerce', r.woo || 'nee'],
			['SSL', r.ssl_days !== null ? r.ssl_days + ' dagen geldig' : '-'], ['Server', r.server ? r.server.hostname : '']
		])]));
		grid.appendChild(el('div', {}, [el('h4', { text: 'Beveiliging en mail' }), kv([
			['Aantal beheerders', r.security.admin_count], ['Gebruiker "admin"', r.security.admin_user ? 'ja' : 'nee'],
			['Bestandseditor', r.security.file_edit ? 'aan' : 'uit'], ['XML-RPC', r.security.xmlrpc ? 'aan' : 'uit'],
			['Registratie open', r.security.users_can_register ? 'ja' : 'nee'],
			['Beheerders', (r.security.admins || []).map(function (a) { return a.login; }).join(', ')],
			['Externe beheertoegang', (r.security.remote || []).join(', ') || 'geen'],
			['SMTP', r.mail.smtp.join(', ') || 'geen'], ['Formulieren', r.mail.forms.join(', ') || '-']
		])]));
		grid.appendChild(el('div', {}, [el('h4', { text: 'Activiteit en techniek' }), kv([
			['Laatste inhoudswijziging', r.activity.last_content ? fmtDate(r.activity.last_content) + ' (' + daysAgo(r.activity.last_content) + ')' : '-'],
			['Laatste login', r.activity.last_login ? fmtDate(r.activity.last_login) : 'nog niet gemeten'],
			['Database', r.tech.db_size_mb !== null ? r.tech.db_size_mb + ' MB' : '-'],
			['PHP-geheugen', r.tech.memory_limit + (r.tech.wp_memory_limit ? ' (WP ' + r.tech.wp_memory_limit + ')' : '')],
			['Max. upload', r.tech.max_upload_mb + ' MB'],
			['WP-cron', (r.tech.cron_disabled ? 'servercron' : 'WP-cron') + (r.tech.cron_overdue_min > 60 ? ', ' + Math.round(r.tech.cron_overdue_min / 60) + ' uur achter' : ', loopt')]
		])]));
		wrap.appendChild(grid);

		wrap.appendChild(el('h4', { text: 'Plugins (' + r.plugins.length + ')' }));
		var pt = el('table', { class: 'widefat striped ftws-sub' });
		pt.appendChild(el('thead', {}, [el('tr', {}, ['Plugin', 'Versie', 'Update', 'Auto-update', 'Status'].map(function (h) { return el('th', { text: h }); }))]));
		var pb = el('tbody');
		r.plugins.slice().sort(function (a, b) { return a.name.localeCompare(b.name); }).forEach(function (p) {
			var status = [p.active ? 'actief' : 'inactief'];
			if (p.own) { status.push('eigen'); }
			if (p.mu) { status.push('MU'); }
			if (!p.known && !p.own && !p.mu) { status.push('geen update-info'); }
			pb.appendChild(el('tr', { class: p.update ? 'ftws-has-update' : '' }, [
				el('td', { text: p.name }), el('td', { text: p.version }), el('td', { text: p.update || '' }),
				el('td', { text: p.mu ? '' : (p.auto_update ? 'aan' : 'uit') }), el('td', { text: status.join(', ') })
			]));
		});
		pt.appendChild(pb);
		wrap.appendChild(pt);

		wrap.appendChild(el('h4', { text: "Thema's" }));
		wrap.appendChild(el('p', { text: r.themes.map(function (t) { return t.name + ' ' + t.version + (t.role ? ' (' + t.role + ')' : '') + (t.update ? ' -> ' + t.update : ''); }).join(' · ') }));
		return wrap;
	}

	/* ---------------------------------------------------------------- */
	/* Domeinen                                                          */
	/* ---------------------------------------------------------------- */

	function webStatus(r) {
		if (!r.a.length && !r.www) { return 'geen website'; }
		if (!r.http) { return '-'; }
		if (r.http.error) { return 'fout'; }
		if (r.redirect) { return '→ ' + r.redirect; }
		return 'HTTP ' + r.http.code;
	}

	function domainsView(root) {
		var rows = D.domains || [];
		var t = document.getElementById('ftws-domains-time');
		if (t) { t.textContent = D.domainsTime ? 'Laatst gecontroleerd: ' + D.domainsTime : ''; }

		buildView(root, {
			rows: rows,
			noun: 'domeinen',
			file: 'ftweb-domeinen',
			filters: [
				{ key: 'level', label: 'Status', type: 'select', options: [{ value: 'red', label: 'Rood' }, { value: 'orange', label: 'Oranje' }, { value: 'green', label: 'Groen' }, { value: 'action', label: 'Rood + oranje' }],
					test: function (r, v) { return v === 'action' ? r.level !== 'green' : r.level === v; } },
				{ key: 'type', label: 'Soort', type: 'select', options: [{ value: 'site', label: 'Gekoppelde website' }, { value: 'redirect', label: 'Doorverwijzing' }, { value: 'mailonly', label: 'Alleen mail' }, { value: 'none', label: 'Geparkeerd/ongebruikt' }],
					test: function (r, v) {
						var web = r.a.length || r.www;
						if (v === 'site') { return r.is_site; }
						if (v === 'redirect') { return !!r.redirect; }
						if (v === 'mailonly') { return !web && r.mx.length; }
						return !web && !r.mx.length;
					} },
				{ key: 'hosting', label: 'Hosting', type: 'select', options: function (rs) { return uniq(rs.map(function (r) { return r.hosting; })); },
					test: function (r, v) { return r.hosting === v; } },
				{ key: 'dns', label: 'DNS', type: 'select', options: function (rs) { return uniq(rs.map(function (r) { return r.dns; })); },
					test: function (r, v) { return r.dns === v; } },
				{ key: 'mail', label: 'Mail', type: 'select', options: function (rs) { return uniq(rs.map(function (r) { return r.mail || 'geen'; })); },
					test: function (r, v) { return (r.mail || 'geen') === v; } },
				{ key: 'klant', label: 'Klant', type: 'select', options: function (rs) { return uniq(rs.map(function (r) { return r.klant; })); },
					test: function (r, v) { return r.klant === v; } },
				{ key: 'q', label: 'Zoek domein…', type: 'text',
					test: function (r, v) { return (r.domain + ' ' + r.klant + ' ' + r.klantnr).toLowerCase().indexOf(v) !== -1; } }
			],
			columns: [
				{ label: '', render: function (r) { return dot(r.level); }, sort: function (r) { return LEVEL_ORDER[r.level]; } },
				{ label: '', cls: 'ftws-col-act', render: function (r) {
					return el('span', { class: 'ftws-acts' }, [iconBtn('dashicons-edit', 'Bewerken', { type: 'button', onclick: function () { openDomainForm(r.domain); } })]);
				} },
				{ label: 'Domein', render: function (r) { return el('a', { href: 'https://' + r.domain, target: '_blank', rel: 'noopener', text: r.domain }); }, sort: function (r) { return r.domain; } },
				{ label: 'Klant', render: function (r) { return el('span', { class: 'ftws-trunc', title: r.klant, text: r.klant }); }, sort: function (r) { return r.klant; }, cls: 'ftws-col-klant' },
				{ label: 'Klantnr.', render: function (r) { return r.klantnr || ''; }, sort: function (r) { return r.klantnr; } },
				{ label: 'Website', render: webStatus },
				{ label: 'Hosting', render: function (r) { return r.hosting || '-'; }, sort: function (r) { return r.hosting; } },
				{ label: 'DNS', render: function (r) { return r.dns || '-'; } },
				{ label: 'Mail', render: function (r) { return r.mail || '-'; } },
				{ label: 'SPF', render: function (r) { return r.mx.length ? r.spf : '-'; } },
				{ label: 'DMARC', render: function (r) { return r.mx.length ? r.dmarc : '-'; } },
				{ label: 'SSL', render: function (r) { return r.ssl_days !== null ? r.ssl_days + ' d' : '-'; } },
				{ label: 'Verloopt', render: function (r) { return typeof r.expires === 'number' ? r.expires + ' d' : r.expires; }, sort: function (r) { return typeof r.expires === 'number' ? r.expires : ''; } }
			],
			detail: function (r) {
				var wrap = el('div', { class: 'ftws-detail-inner' });
				var top = el('div', { class: 'ftws-top' }, [el('div', {}, [flagList(r.flags.filter(function (f) { return f.level !== 'green'; }))])]);
				var card = clientCard(r.klantnr);
				if (card) { top.appendChild(card); }
				wrap.appendChild(top);
				wrap.appendChild(kv([
					['A-record', r.a.join(', ')], ['www', r.www], ['Nameservers', r.ns.join(', ')], ['MX', r.mx.join(', ')],
					['SPF', r.spf_raw.join(' | ')], ['DMARC-beleid', r.dmarc],
					['Website', r.http ? (r.http.error ? r.http.error : 'HTTP ' + r.http.code + (r.http.final ? ' (' + r.http.final + ')' : '')) : '-']
				]));
				return wrap;
			},
			csv: [
				{ label: 'Status', value: function (r) { return LEVEL_LABEL[r.level]; } },
				{ label: 'Domein', value: function (r) { return r.domain; } },
				{ label: 'Klant', value: function (r) { return r.klant; } },
				{ label: 'Klantnummer', value: function (r) { return r.klantnr; } },
				{ label: 'Website', value: webStatus },
				{ label: 'Hosting', value: function (r) { return r.hosting; } },
				{ label: 'DNS', value: function (r) { return r.dns; } },
				{ label: 'Nameservers', value: function (r) { return r.ns.join(', '); } },
				{ label: 'Mail', value: function (r) { return r.mail; } },
				{ label: 'MX', value: function (r) { return r.mx.join(', '); } },
				{ label: 'SPF', value: function (r) { return r.spf_raw.join(' | '); } },
				{ label: 'DMARC', value: function (r) { return r.dmarc; } },
				{ label: 'SSL dagen', value: function (r) { return r.ssl_days; } },
				{ label: 'Verloopt (dagen)', value: function (r) { return r.expires; } },
				{ label: 'Signalen', value: function (r) { return r.flags.map(function (f) { return LEVEL_LABEL[f.level] + ': ' + f.text; }).join(' / '); } }
			]
		});
	}

	function incidentsView(root) {
		var down = (D.sites || []).filter(function (r) { return r.uptime && !r.uptime.up; });
		var inc = (D.incidents || []).slice(0, 5);
		if (!down.length && !inc.length) {
			root.appendChild(el('p', { class: 'ftws-muted', text: D.uptimeTime ? 'Bereikbaarheid laatst gecheckt: ' + D.uptimeTime + '. Geen storingen.' : 'Bereikbaarheid nog niet gecheckt.' }));
			return;
		}
		var box = el('div', { class: 'ftws-incidents' + (down.length ? ' ftws-down' : '') });
		if (down.length) {
			box.appendChild(el('strong', { text: 'Nu niet bereikbaar: ' + down.map(function (r) { return r.host; }).join(', ') }));
		}
		if (inc.length) {
			box.appendChild(el('div', { class: 'ftws-muted', text: 'Recente storingen: ' + inc.map(function (i) {
				return i.host + ' ' + fmtDateTime(i.start) + (i.end ? ' (' + Math.max(1, Math.round((i.end - i.start) / 60)) + ' min)' : ' (nog bezig)');
			}).join(' · ') }));
		}
		root.appendChild(box);
	}

	function staticLineBuilder() {
		var d = document.getElementById('ftws-static-domain');
		var line = document.getElementById('ftws-static-line');
		if (!d || !line) { return; }
		var upd = function () {
			var host = d.value.trim().replace(/^https?:\/\//, '').replace(/\/.*$/, '');
			line.value = host ? 'https://' + host + '/ftweb-status.php | ' + line.getAttribute('data-key') + ' |  |  |  | ' : '';
		};
		d.addEventListener('input', upd);
	}

	/* ---------------------------------------------------------------- */
	/* Overzicht (nieuw): domeinen en websites samen                     */
	/* ---------------------------------------------------------------- */

	var KIND_LABEL = { wordpress: 'WordPress', 'static': 'Statisch', redirect: 'Doorverwijzing', web: 'Website zonder plugin', mail: 'Alleen mail', parked: 'Geparkeerd' };
	var KIND_ORDER = { wordpress: 0, 'static': 0, web: 1, redirect: 2, mail: 3, parked: 4 };

	function domainKind(d) {
		var web = d.a.length || d.www;
		if (d.redirect) { return 'redirect'; }
		if (web) { return 'web'; }
		if (d.mx.length) { return 'mail'; }
		return 'parked';
	}

	function buildOverviewRows() {
		var sites = D.sites || [], domains = D.domains || [];
		var byDomain = {};
		domains.forEach(function (d) { byDomain[d.domain] = d; });
		var used = {};
		var rows = [];

		sites.forEach(function (s) {
			var dom = byDomain[s.host] || null;
			if (dom) { used[dom.domain] = true; }
			var aliases = domains.filter(function (d) { return d.redirect && d.redirect === s.host && d.domain !== s.host; });
			aliases.forEach(function (a) { used[a.domain] = true; });
			var flags = s.flags.slice();
			if (dom) {
				dom.flags.forEach(function (f) { if (f.cat !== 'ssl' && f.cat !== 'web') { flags.push(f); } });
			}
			aliases.forEach(function (a) {
				a.flags.forEach(function (f) { if (f.level !== 'info') { flags.push({ level: f.level, cat: f.cat, text: a.domain + ': ' + f.text }); } });
			});
			rows.push(mergedRow(s.host, s, dom, aliases, flags));
		});

		domains.forEach(function (d) {
			if (used[d.domain]) { return; }
			rows.push(mergedRow(d.domain, null, d, [], d.flags.slice()));
		});

		rows.sort(function (a, b) {
			return (KIND_ORDER[a.kind] - KIND_ORDER[b.kind]) || (LEVEL_ORDER[a.level] - LEVEL_ORDER[b.level]) || a.domain.localeCompare(b.domain);
		});
		return rows;
	}

	function mergedRow(domain, site, dom, aliases, flags) {
		var order = { red: 0, orange: 1, info: 2 };
		flags.sort(function (a, b) { return order[a.level] - order[b.level]; });
		var level = flags.some(function (f) { return f.level === 'red'; }) ? 'red' : flags.some(function (f) { return f.level === 'orange'; }) ? 'orange' : 'green';
		var src = site || dom;
		return {
			domain: domain, site: site, dom: dom, aliases: aliases, flags: flags, level: level,
			kind: site ? site.type : domainKind(dom),
			id: site ? site.id : domain,
			klant: src.klant || (dom ? dom.klant : ''), klantnr: src.klantnr || (dom ? dom.klantnr : ''),
			contract: site ? site.contract : '', avg: site ? site.avg : '',
			hosting: site ? site.hosting : (dom.hosting || ''),
			builder: site ? site.builder : KIND_LABEL[domainKind(dom)],
			builders: site ? site.builders : [],
			php: site ? site.php : '', php_minor: site ? site.php_minor : '', wp: site ? site.wp : '',
			cookies: site ? site.cookies : '', privacy: site ? site.privacy : '', privacy_detect: site ? site.privacy_detect : null,
			uptime: site ? site.uptime : null, auto: site ? site.auto : 0,
			plugins: site ? site.plugins : [], mail: dom ? dom.mail : ''
		};
	}

	function overviewActions(r) {
		var box = el('span', { class: 'ftws-acts' });
		if (r.site) {
			box.appendChild(r.site.admin_url ? iconBtn('dashicons-wordpress', 'Naar wp-admin', { href: r.site.admin_url, target: '_blank', rel: 'noopener' }) : el('span', { class: 'ftws-ico-empty' }));
			box.appendChild(r.site.id !== D.hubId ? iconBtn('dashicons-edit', 'Website bewerken', { type: 'button', onclick: function () { openSiteForm(r.site); } }) : el('span', { class: 'ftws-ico-empty' }));
		} else {
			box.appendChild(el('span', { class: 'ftws-ico-empty' }));
			box.appendChild(iconBtn('dashicons-edit', 'Domein bewerken', { type: 'button', onclick: function () { openDomainForm(r.domain); } }));
		}
		return box;
	}

	function overviewDomainCell(r) {
		var url = r.site ? r.site.url : 'https://' + r.domain;
		var span = el('span', { class: 'ftws-site' }, [el('a', { href: url, target: '_blank', rel: 'noopener', text: r.domain })]);
		if (r.kind === 'static') { span.appendChild(el('span', { class: 'ftws-badge', text: 'statisch' })); }
		if (r.kind === 'redirect' && r.dom.redirect) { span.appendChild(el('span', { class: 'ftws-muted', text: '→ ' + r.dom.redirect })); }
		if (r.aliases.length) {
			span.appendChild(el('span', { class: 'ftws-badge', title: 'Verwijzen hierheen: ' + r.aliases.map(function (a) { return a.domain; }).join(', '), text: '+' + r.aliases.length + ' domein' + (r.aliases.length > 1 ? 'en' : '') }));
		}
		return span;
	}

	function domainBlock(d, aliases) {
		var box = el('div', {});
		box.appendChild(el('h4', { text: 'Domein & mail' }));
		box.appendChild(kv([
			['Website', webStatus(d)], ['Wijst naar', d.a.join(', ') + (d.www ? '  (www: ' + d.www + ')' : '')], ['Hosting (IP)', d.hosting],
			['DNS', d.dns + (d.ns.length ? '  (' + d.ns.join(', ') + ')' : '')],
			['Mail', (d.mail || 'geen') + (d.mx.length ? '  (' + d.mx.join(', ') + ')' : '')],
			['SPF', d.spf_raw.join(' | ') || (d.mx.length ? 'ontbreekt' : '-')], ['DMARC', d.mx.length ? d.dmarc : '-'],
			['SSL', d.ssl_days !== null ? d.ssl_days + ' dagen geldig' : '-'],
			['Verloopt', typeof d.expires === 'number' ? 'over ' + d.expires + ' dagen' : d.expires]
		]));
		if (aliases && aliases.length) {
			box.appendChild(el('h4', { text: 'Domeinen die hierheen verwijzen' }));
			box.appendChild(el('ul', {}, aliases.map(function (a) {
				return el('li', {}, [dot(a.level), ' ' + a.domain + '  ', el('button', { type: 'button', class: 'button-link ftws-edit', text: 'bewerken', onclick: function () { openDomainForm(a.domain); } })]);
			})));
		}
		return box;
	}

	function overviewDetail(r) {
		var wrap = el('div', { class: 'ftws-detail-inner' });
		var top = el('div', { class: 'ftws-top' });
		top.appendChild(el('div', {}, [el('h4', { text: 'Signalen' }), flagList(r.flags, r.auto ? r.auto + ' kleine update(s) wachten op automatische installatie' : '')]));
		var card = clientCard(r.klantnr);
		if (card) { top.appendChild(card); }
		wrap.appendChild(top);
		if (r.site) {
			wrap.appendChild(el('div', { class: 'ftws-privacy' }, [
				el('strong', { text: 'Privacy: ' }),
				'cookies ' + (r.cookies || '?') + ' · privacypagina ' + (r.privacy || '?') + ' · verwerkersovereenkomst ' + (r.avg || '?'),
				r.privacy_detect ? el('span', { class: 'ftws-muted', text: '  (gevonden op de site: ' + detectText(r.privacy_detect) + ')' }) : null
			]));
		}
		wrap.appendChild(notesBlock(r.id));
		if (r.dom) { wrap.appendChild(domainBlock(r.dom, r.aliases)); }
		if (r.site && !r.site.error) {
			wrap.appendChild(el('h4', { class: 'ftws-section', text: 'Website' }));
			appendSiteTech(wrap, r.site);
		}
		return wrap;
	}

	function overviewView(root) {
		var rows = buildOverviewRows();
		var t = document.getElementById('ftws-overview-time');
		if (t) { t.textContent = (D.sitesTime ? 'Websites: ' + D.sitesTime : '') + (D.domainsTime ? ' · Domeinen: ' + D.domainsTime : ''); }
		var CATS = { updates: 'Updates', php: 'PHP', ssl: 'SSL', beveiliging: 'Beveiliging', mail: 'Mail', dns: 'DNS', web: 'Website', domein: 'Domein verloopt', licentie: 'Licenties', eigen: 'Eigen plugins', techniek: 'Techniek', privacy: 'Privacy', activiteit: 'Slapende sites', bereik: 'Niet bereikbaar' };
		buildView(root, {
			rows: rows,
			noun: 'domeinen',
			file: 'ftweb-overzicht',
			filters: [
				{ key: 'level', label: 'Status', type: 'select', options: [{ value: 'red', label: 'Rood' }, { value: 'orange', label: 'Oranje' }, { value: 'green', label: 'Groen' }, { value: 'action', label: 'Rood + oranje' }],
					test: function (r, v) { return v === 'action' ? r.level !== 'green' : r.level === v; } },
				{ key: 'kind', label: 'Soort', type: 'select', options: [{ value: 'site', label: 'Websites' }, { value: 'redirect', label: 'Doorverwijzingen' }, { value: 'web', label: 'Website zonder plugin' }, { value: 'mail', label: 'Alleen mail' }, { value: 'parked', label: 'Geparkeerd' }],
					test: function (r, v) { return v === 'site' ? !!r.site : r.kind === v; } },
				{ key: 'hosting', label: 'Hosting', type: 'select', options: function (rs) { return uniq(rs.map(function (r) { return r.hosting; })); }, test: function (r, v) { return r.hosting === v; } },
				{ key: 'builder', label: 'Builder', type: 'select', options: function (rs) { return uniq([].concat.apply([], rs.map(function (r) { return r.builders; }))); }, test: function (r, v) { return r.builders.indexOf(v) !== -1; } },
				{ key: 'php', label: 'PHP', type: 'select', options: function (rs) { return uniq(rs.map(function (r) { return r.php_minor; })); }, test: function (r, v) { return r.php_minor === v; } },
				{ key: 'klant', label: 'Klant', type: 'select', options: function (rs) { return uniq(rs.map(function (r) { return r.klant; })); }, test: function (r, v) { return r.klant === v; } },
				{ key: 'contract', label: 'Contract', type: 'select', options: ['ja', 'nee'], test: function (r, v) { return r.contract === v; } },
				{ key: 'mail', label: 'Mail', type: 'select', options: function (rs) { return uniq(rs.map(function (r) { return r.mail || 'geen'; })); }, test: function (r, v) { return (r.mail || 'geen') === v; } },
				{ key: 'cat', label: 'Signaal', type: 'select', options: Object.keys(CATS).map(function (k) { return { value: k, label: CATS[k] }; }), test: function (r, v) { return r.flags.some(function (f) { return f.cat === v; }); } },
				{ key: 'plugin', label: 'Plugin bevat…', type: 'text', test: function (r, v) { return r.plugins.some(function (p) { return (p.slug + ' ' + p.name).toLowerCase().indexOf(v) !== -1; }); } },
				{ key: 'q', label: 'Zoek domein of klant…', type: 'text', test: function (r, v) { return (r.domain + ' ' + r.aliases.map(function (a) { return a.domain; }).join(' ') + ' ' + r.klant + ' ' + r.klantnr).toLowerCase().indexOf(v) !== -1; } }
			],
			columns: [
				{ label: '', render: function (r) { return dot(r.level); }, sort: function (r) { return LEVEL_ORDER[r.level]; } },
				{ label: 'Online', render: uptimeCell, sort: function (r) { return r.uptime ? (r.uptime.up ? 1 : 0) : 2; } },
				{ label: '', render: overviewActions, cls: 'ftws-col-act' },
				{ label: 'Domein', render: overviewDomainCell, sort: function (r) { return r.domain; } },
				{ label: 'Klant', render: function (r) { return el('span', { class: 'ftws-trunc', title: r.klant, text: r.klant + (r.contract === 'ja' ? ' ✓' : '') }); }, sort: function (r) { return r.klant; }, cls: 'ftws-col-klant' },
				{ label: 'Klantnr.', render: function (r) { return r.klantnr || ''; }, sort: function (r) { return r.klantnr; } },
				{ label: 'Hosting', render: function (r) { return r.hosting; }, sort: function (r) { return r.hosting; } },
				{ label: 'Soort', render: function (r) { return el('span', { class: r.site ? '' : 'ftws-muted', text: r.builder }); }, sort: function (r) { return KIND_ORDER[r.kind] + r.builder; } },
				{ label: 'Cookies', render: function (r) { return r.site ? cookiesCell(r) : ''; }, sort: cookiesText },
				{ label: 'Privacy', render: function (r) { return r.site ? privacyCell(r) : ''; }, sort: privacyText },
				{ label: 'PHP', render: function (r) { return r.php; }, sort: function (r) { return r.php; } },
				{ label: 'WP', render: function (r) { return r.wp; }, sort: function (r) { return r.wp; } },
				{ label: 'Gezondheid', render: flagSummary, sort: function (r) { return 1000 + healthScore(r); } }
			],
			detail: overviewDetail,
			csv: [
				{ label: 'Status', value: function (r) { return LEVEL_LABEL[r.level]; } },
				{ label: 'Gezondheid', value: function (r) { return healthScore(r); } },
				{ label: 'Domein', value: function (r) { return r.domain; } },
				{ label: 'Soort', value: function (r) { return KIND_LABEL[r.kind]; } },
				{ label: 'Verwijzen hierheen', value: function (r) { return r.aliases.map(function (a) { return a.domain; }).join(', '); } },
				{ label: 'Klant', value: function (r) { return r.klant; } },
				{ label: 'Klantnummer', value: function (r) { return r.klantnr; } },
				{ label: 'Contract', value: function (r) { return r.contract; } },
				{ label: 'Hosting', value: function (r) { return r.hosting; } },
				{ label: 'Builder', value: function (r) { return r.site ? r.builder : ''; } },
				{ label: 'PHP', value: function (r) { return r.php; } },
				{ label: 'WordPress', value: function (r) { return r.wp; } },
				{ label: 'Mail', value: function (r) { return r.mail; } },
				{ label: 'SPF', value: function (r) { return r.dom ? r.dom.spf_raw.join(' | ') : ''; } },
				{ label: 'DMARC', value: function (r) { return r.dom ? r.dom.dmarc : ''; } },
				{ label: 'Verloopt (dagen)', value: function (r) { return r.dom ? r.dom.expires : ''; } },
				{ label: 'Signalen', value: function (r) { return r.flags.map(function (f) { return LEVEL_LABEL[f.level] + ': ' + f.text; }).join(' / '); } }
			]
		});
	}

	/* ---------------------------------------------------------------- */
	/* Formulieren                                                       */
	/* ---------------------------------------------------------------- */

	function detectText(p) {
		var parts = [];
		parts.push(p.cookie && p.cookie.length ? 'cookiebanner ' + p.cookie.join(', ') : 'geen cookiebanner-plugin');
		if (p.tracking && p.tracking.length) { parts.push('tracking ' + p.tracking.join(', ')); }
		parts.push(p.page ? 'privacypagina ingesteld' : 'geen privacypagina in WordPress');
		return parts.join('; ');
	}

	var YESNO = [{ value: '', label: 'Onbekend' }, { value: 'ja', label: 'Ja' }, { value: 'nee', label: 'Nee' }];
	var CLIENT_FIELDS = [
		{ key: 'klantnummer', label: 'Klantnummer', list: 'ftws-client-list' },
		{ key: 'naam', label: 'Klantnaam' },
		{ key: 'contact', label: 'Contactpersoon' },
		{ key: 'email', label: 'E-mail', help: 'Meerdere adressen? Scheid ze met een komma.' },
		{ key: 'tel', label: 'Telefoon', type: 'tel' },
		{ key: 'avg', label: 'Verwerkersovereenkomst akkoord', options: YESNO },
		{ key: 'notitie', label: 'Notitie over de klant', type: 'textarea' }
	];

	function clientList() {
		var dl = document.getElementById('ftws-client-list');
		if (!dl) {
			dl = el('datalist', { id: 'ftws-client-list' });
			document.body.appendChild(dl);
		}
		dl.textContent = '';
		Object.keys(D.clients || {}).forEach(function (nr) { dl.appendChild(el('option', { value: nr, label: nr + ' ' + D.clients[nr].naam })); });
	}

	function modal(title, sections, values, onSave, onDelete) {
		clientList();
		var inputs = {};
		var overlay = el('div', { class: 'ftws-modal-bg' });
		var box = el('div', { class: 'ftws-modal', role: 'dialog', 'aria-label': title });
		var msg = el('div', { class: 'ftws-modal-msg' });
		box.appendChild(el('h2', { text: title }));
		sections.forEach(function (sec) {
			var fs = el('fieldset', { class: 'ftws-fs' }, [el('legend', { text: sec.title })]);
			if (sec.intro) { fs.appendChild(sec.intro); }
			var grid = el('div', { class: 'ftws-form-grid' });
			sec.fields.forEach(function (f) {
				var input;
				if (f.options) {
					input = el('select', {}, f.options.map(function (o) { return el('option', { value: o.value, text: o.label }); }));
				} else if (f.type === 'textarea') {
					input = el('textarea', { rows: '2' });
				} else {
					input = el('input', { type: f.type || 'text', placeholder: f.placeholder || '' });
					if (f.list) { input.setAttribute('list', f.list); }
				}
				input.value = values[f.key] !== undefined && values[f.key] !== null ? values[f.key] : '';
				input.name = f.key;
				inputs[f.key] = input;
				var lab = el('label', { class: 'ftws-field' + (f.type === 'textarea' || f.wide ? ' ftws-wide' : '') }, [el('span', { text: f.label }), input]);
				if (f.help) { lab.appendChild(el('small', { class: 'ftws-muted', text: f.help })); }
				grid.appendChild(lab);
			});
			fs.appendChild(grid);
			box.appendChild(fs);
		});
		var save = el('button', { type: 'button', class: 'button button-primary', text: 'Opslaan' });
		var cancel = el('button', { type: 'button', class: 'button', text: 'Annuleren' });
		var actions = el('div', { class: 'ftws-modal-actions' }, [save, cancel]);
		if (onDelete) {
			var del = el('button', { type: 'button', class: 'button-link ftws-del', text: 'Verwijderen' });
			del.addEventListener('click', function () { onDelete(close, msg); });
			actions.appendChild(del);
		}
		box.appendChild(msg);
		box.appendChild(actions);
		overlay.appendChild(box);
		document.body.appendChild(overlay);
		function close() { overlay.remove(); document.removeEventListener('keydown', esc); }
		function esc(e) { if (e.key === 'Escape') { close(); } }
		document.addEventListener('keydown', esc);
		cancel.addEventListener('click', close);
		overlay.addEventListener('click', function (e) { if (e.target === overlay) { close(); } });
		save.addEventListener('click', function () {
			var data = {};
			Object.keys(inputs).forEach(function (k) { data[k] = inputs[k].value; });
			save.disabled = true;
			save.textContent = 'Bezig…';
			msg.textContent = '';
			onSave(data, function (err) {
				save.disabled = false;
				save.textContent = 'Opslaan';
				msg.textContent = err;
			});
		});
		var first = box.querySelector('input, select, textarea');
		if (first) { first.focus(); }
		return inputs;
	}

	function editorPost(action, data, onOk, onErr) {
		var body = new URLSearchParams();
		body.append('action', action);
		body.append('nonce', D.editorNonce);
		Object.keys(data).forEach(function (k) { body.append(k, data[k] === undefined ? '' : data[k]); });
		fetch(D.ajax, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (res) { return res.json(); })
			.then(function (json) { if (json && json.success) { onOk(json.data); } else { onErr(json && json.data ? json.data : 'Opslaan mislukt.'); } })
			.catch(function () { onErr('Opslaan mislukt: geen verbinding.'); });
	}

	function reloadTo(tab) {
		var u = new URL(window.location.href);
		u.searchParams.set('tab', tab);
		u.searchParams.delete('ftws_msg');
		window.location.href = u.toString();
	}

	/** Vult klantvelden als een bestaand klantnummer wordt gekozen. */
	function bindClientLookup(inputs) {
		if (!inputs.klantnummer) { return; }
		inputs.klantnummer.addEventListener('change', function () {
			var c = (D.clients || {})[inputs.klantnummer.value.trim()];
			if (!c) { return; }
			['naam', 'contact', 'email', 'tel', 'avg', 'notitie'].forEach(function (k) { if (inputs[k]) { inputs[k].value = c[k] || ''; } });
		});
	}

	function hostingOptions() {
		return [{ value: '', label: 'Automatisch herkennen' }].concat((D.hostingOptions || []).map(function (h) { return { value: h, label: h }; }));
	}

	function openSiteForm(row) {
		var cfg = null;
		if (row) {
			(D.siteConfig || []).forEach(function (s) {
				var base = s.url.replace(/\/[^\/]+\.php$/i, '');
				if (base.replace(/^https?:\/\/(www\.)?/i, '').replace(/\/$/, '') === row.url.replace(/^https?:\/\/(www\.)?/i, '').replace(/\/$/, '')) { cfg = s; }
			});
		}
		var nr = cfg ? (cfg.klantnummer || '') : '';
		var c = (D.clients || {})[nr] || {};
		var values = {
			url: cfg ? cfg.url : '', key: cfg ? cfg.key : '', hosting: cfg ? cfg.hosting : '', contract: cfg ? cfg.contract : '',
			cookies: cfg ? (cfg.cookies || '') : '', privacy: cfg ? (cfg.privacy || '') : '',
			klantnummer: nr, naam: c.naam || (cfg ? cfg.klant : ''), contact: c.contact || '', email: c.email || '', tel: c.tel || '', avg: c.avg || '', notitie: c.notitie || ''
		};
		var paste = null;
		if (!cfg) {
			paste = el('input', { type: 'text', class: 'large-text code', placeholder: 'Plak hier de regel van de site (https://… | sleutel …) om adres en sleutel in te vullen' });
		}
		var hint = row && row.privacy_detect ? el('p', { class: 'ftws-muted', text: 'Gevonden op de site: ' + detectText(row.privacy_detect) }) : null;
		var inputs = modal(cfg ? 'Site bewerken: ' + row.host : 'Site toevoegen', [
			{ title: 'Website', intro: paste, fields: [
				{ key: 'url', label: 'Adres', placeholder: 'https://voorbeeld.nl', wide: true, help: 'Statische site: adres van het statusbestand, bijv. https://voorbeeld.nl/ftweb-status.php' },
				{ key: 'key', label: 'Sleutel', wide: true, help: 'Staat op de site onder Instellingen > FTWeb Site Status' },
				{ key: 'hosting', label: 'Hosting', options: hostingOptions() },
				{ key: 'contract', label: 'Onderhoudscontract', options: YESNO }
			] },
			{ title: 'Privacy', intro: hint, fields: [
				{ key: 'cookies', label: 'Bevat cookies', options: [{ value: '', label: 'Onbekend' }, { value: 'ja', label: 'Ja' }, { value: 'nee', label: 'Nee' }, { value: 'cookiewall', label: 'Cookiewall' }] },
				{ key: 'privacy', label: 'Privacypagina', options: YESNO }
			] },
			{ title: 'Klant', intro: el('p', { class: 'ftws-muted', text: 'Kies een bestaand klantnummer om de gegevens over te nemen. Wijzigingen gelden voor alle sites van deze klant.' }), fields: CLIENT_FIELDS }
		], values, function (data, fail) {
			data.original = cfg ? cfg.url : '';
			editorPost('ftws_site_save', data, function () { reloadTo('websites'); }, fail);
		}, cfg ? function (close, msg) {
			if (!window.confirm(row.host + ' uit het overzicht verwijderen? De plugin op de site zelf blijft staan.')) { return; }
			editorPost('ftws_site_delete', { original: cfg.url }, function () { reloadTo('websites'); }, function (e) { msg.textContent = e; });
		} : null);
		bindClientLookup(inputs);
		if (paste) {
			paste.addEventListener('input', function () {
				var parts = paste.value.split('|').map(function (x) { return x.trim(); });
				if (parts[0]) { inputs.url.value = parts[0]; }
				if (parts[1]) { inputs.key.value = parts[1]; }
			});
		}
	}

	function openDomainForm(domain) {
		var cfg = null;
		(D.domainConfig || []).forEach(function (d) { if (d.domain === domain) { cfg = d; } });
		var nr = cfg ? (cfg.klantnummer || '') : '';
		var c = (D.clients || {})[nr] || {};
		var auto = domain && !cfg;
		var inputs = modal(domain ? 'Domein bewerken: ' + domain : 'Domein toevoegen', [
			{ title: 'Domein', intro: auto ? el('p', { class: 'ftws-muted', text: 'Dit domein komt automatisch mee via een website. Opslaan zet het ook in de domeinlijst.' }) : null, fields: [
				{ key: 'domain', label: 'Domein', placeholder: 'voorbeeld.nl', wide: true }
			] },
			{ title: 'Klant', fields: [
				{ key: 'klantnummer', label: 'Klantnummer', list: 'ftws-client-list' },
				{ key: 'naam', label: 'Klantnaam' }
			] }
		], { domain: domain || '', klantnummer: nr, naam: c.naam || (cfg ? cfg.klant : '') }, function (data, fail) {
			data.original = cfg ? cfg.domain : '';
			var cl = (D.clients || {})[data.klantnummer];
			if (cl) { ['contact', 'email', 'tel', 'avg', 'notitie'].forEach(function (k) { data[k] = cl[k] || ''; }); }
			editorPost('ftws_domain_save', data, function () { reloadTo('domeinen'); }, fail);
		}, cfg ? function (close, msg) {
			if (!window.confirm(domain + ' uit de domeinlijst verwijderen?')) { return; }
			editorPost('ftws_domain_delete', { original: domain }, function () { reloadTo('domeinen'); }, function (e) { msg.textContent = e; });
		} : null);
		bindClientLookup(inputs);
	}

	function openClientForm(nr) {
		var c = nr ? (D.clients || {})[nr] : null;
		var values = c ? { klantnummer: c.nr, naam: c.naam, contact: c.contact, email: c.email, tel: c.tel, avg: c.avg || '', notitie: c.notitie } : {};
		modal(c ? 'Klant bewerken: ' + c.naam : 'Klant toevoegen', [{ title: 'Klant', fields: CLIENT_FIELDS }], values, function (data, fail) {
			data.original = c ? c.nr : '';
			editorPost('ftws_client_save', data, function () { reloadTo('klanten'); }, fail);
		}, c ? function (close, msg) {
			if (!window.confirm('Klantkaart ' + c.nr + ' (' + c.naam + ') verwijderen? Sites en domeinen houden hun klantnummer.')) { return; }
			editorPost('ftws_client_delete', { original: c.nr }, function () { reloadTo('klanten'); }, function (e) { msg.textContent = e; });
		} : null);
	}

	function clientsView(root) {
		var list = Object.keys(D.clients || {}).map(function (nr) { return D.clients[nr]; });
		var counts = D.clientCounts || {};
		if (!list.length) {
			root.appendChild(el('p', { text: 'Nog geen klanten. Voeg een klant toe, of vul de klantgegevens in bij een site.' }));
			return;
		}
		var t = el('table', { class: 'widefat striped ftws-clients' });
		t.appendChild(el('thead', {}, [el('tr', {}, ['Nr.', 'Klant', 'Contactpersoon', 'E-mail', 'Telefoon', 'Verwerkersovk.', 'Sites', 'Domeinen', 'Notitie', ''].map(function (h) { return el('th', { text: h }); }))]));
		var tb = el('tbody');
		list.forEach(function (c) {
			var n = counts[c.nr] || {};
			tb.appendChild(el('tr', {}, [
				el('td', { text: c.nr }), el('td', {}, [el('strong', { text: c.naam })]), el('td', { text: c.contact }),
				el('td', {}, [c.email ? mailLinks(c.email) : '']),
				el('td', {}, [c.tel ? el('a', { href: 'tel:' + c.tel.replace(/[^0-9+]/g, ''), text: c.tel }) : '']),
				el('td', {}, [c.avg === 'ja' ? dot('green') : c.avg === 'nee' ? dot('red') : dot('info'), ' ' + (c.avg || 'onbekend')]),
				el('td', { text: String(n.sites || 0) }), el('td', { text: String(n.domains || 0) }), el('td', { text: c.notitie }),
				el('td', {}, [el('button', { type: 'button', class: 'button button-small', text: 'Bewerken', onclick: function () { openClientForm(c.nr); } })])
			]));
		});
		t.appendChild(tb);
		root.appendChild(t);
	}

	document.addEventListener('DOMContentLoaded', function () {
		var addSite = document.getElementById('ftws-add-site');
		if (addSite) { addSite.addEventListener('click', function () { openSiteForm(null); }); }
		var addDomain = document.getElementById('ftws-add-domain');
		if (addDomain) { addDomain.addEventListener('click', function () { openDomainForm(''); }); }
		var addClient = document.getElementById('ftws-add-client');
		if (addClient) { addClient.addEventListener('click', function () { openClientForm(''); }); }
		var ov = document.getElementById('ftws-overview');
		if (ov) { overviewView(ov); }
		var cl = document.getElementById('ftws-clients');
		if (cl) { clientsView(cl); }
		var inc = document.getElementById('ftws-incidents');
		if (inc) { incidentsView(inc); }
		staticLineBuilder();
		var s = document.getElementById('ftws-sites');
		if (s) { sitesView(s); }
		var d = document.getElementById('ftws-domains');
		if (d) { domainsView(d); }
	});
})();
