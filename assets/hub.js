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
			if (!cfg.noLevels) {
				['red', 'orange', 'green'].forEach(function (l) {
					summary.appendChild(el('span', { class: 'ftws-count' }, [dot(l), ' ' + c[l]]));
				});
			}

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
				tbody.appendChild(tr);
				if (!cfg.detail) { return; }
				var detail = el('tr', { class: 'ftws-detail', hidden: 'hidden' }, [el('td', { colspan: cfg.columns.length }, [cfg.detail(r)])]);
				tr.addEventListener('click', function (e) {
					if (e.target.closest('a, button')) { return; }
					if (detail.hasAttribute('hidden')) { detail.removeAttribute('hidden'); tr.classList.add('open'); }
					else { detail.setAttribute('hidden', 'hidden'); tr.classList.remove('open'); }
				});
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
		if (r.cookie_scan && r.cookie_scan.banners && r.cookie_scan.banners.length) { return r.cookie_scan.banners.join(', '); }
		return r.cookies || '';
	}

	var CONSENT_TXT = { ja: 'toestemming nodig', mogelijk: 'mogelijk toestemming nodig', nee: 'geen toestemming nodig' };

	/** Cookies en diensten van derden: wat er op de homepage en contactpagina gevonden is. */
	function cookieBlock(r) {
		var s = r.cookie_scan;
		var box = el('div', { class: 'ftws-box ftws-cookiebox' }, [el('h4', { text: 'Cookies en diensten van derden' })]);
		if (!s || !s.t) { box.appendChild(el('p', { class: 'ftws-muted', text: 'Nog niet gescand. Dat gebeurt bij de volgende check van de websites.' })); return box; }
		if (!s.services.length && !s.own.length) { box.appendChild(el('p', { text: 'Geen diensten van derden of cookies gevonden.' })); }
		var groups = {};
		s.services.forEach(function (x) { (groups[x.cat] = groups[x.cat] || []).push(x); });
		['marketing', 'ingesloten inhoud', 'statistiek', 'functioneel', 'privacy'].forEach(function (cat) {
			if (!groups[cat]) { return; }
			box.appendChild(el('div', { class: 'ftws-cookiecat', text: cat === 'privacy' ? 'Overig privacy' : cat.charAt(0).toUpperCase() + cat.slice(1) }));
			groups[cat].forEach(function (x) {
				box.appendChild(el('div', { class: 'ftws-cookierow' }, [
					el('span', { class: 'ftws-cookiename', text: x.name }),
					x.cat === 'privacy' ? el('span', { class: 'ftws-chip ftws-consent-mogelijk', text: 'AVG-aandachtspunt' }) : el('span', { class: 'ftws-chip ftws-consent-' + x.consent, text: CONSENT_TXT[x.consent] }),
					el('span', { class: 'ftws-muted', text: x.cookies })
				]));
			});
		});
		if (s.own.length) {
			box.appendChild(el('div', { class: 'ftws-cookiecat', text: 'Cookies van de site zelf' }));
			box.appendChild(el('div', { class: 'ftws-cookierow' }, [el('span', { text: s.own.map(function (o) { return o.name + (o.label !== 'onbekend' ? ' (' + o.label + ')' : ''); }).join(', ') })]));
		}
		box.appendChild(el('p', { class: 'ftws-muted ftws-cookienote', text: 'Cookiemelding: ' + (cookiesText(r) || 'niet gevonden') + '. Gescand op ' + fmtDateTime(s.t) + ': ' + s.pages.join(', ') + '. Cookies die pas in de browser ontstaan, zijn per dienst genoemd.' }));
		return box;
	}

	function cookieChip(r) {
		var s = r.cookie_scan;
		if (!r.site || !s || !s.services) { return null; }
		var need = s.services.filter(function (x) { return x.consent === 'ja'; });
		if (!need.length) { return null; }
		var banner = !!cookiesText(r);
		return chip(need.length + (need.length === 1 ? ' cookiedienst' : ' cookiediensten'), banner ? 'ftws-chip-quiet' : 'ftws-chip-salmon', need.map(function (x) { return x.name; }).join(', ') + (banner ? '' : ' (geen cookiemelding)'));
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

	/** Eén privacyregel, met dezelfde waarden als de kolommen (eigen invoer, anders wat er gevonden is). */
	function privacyLine(r) {
		var d = r.privacy_detect || {};
		var parts = [
			'Cookies: ' + (cookiesText(r) || 'onbekend'),
			'Privacypagina: ' + (privacyText(r) || 'niet gevonden'),
			'Verwerkersovereenkomst: ' + (r.avg || 'onbekend')
		];
		var line = el('div', { class: 'ftws-privacy' }, [el('strong', { text: 'Privacy  ' }), parts.join(' · ')]);
		if (d.tracking && d.tracking.length) { line.appendChild(el('span', { class: 'ftws-muted', text: '  (tracking gevonden: ' + d.tracking.join(', ') + ')' })); }
		return line;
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
		var box = el('div', { class: 'ftws-clientcard' }, [el('h4', { text: 'Klant ' + c.nr + ': ' + c.naam })]);
		var lines = [];
		if (c.contact) { lines.push(el('div', { text: c.contact })); }
		if (c.email) { lines.push(el('div', {}, [mailLinks(c.email)])); }
		if (c.tel) { lines.push(el('div', {}, [el('a', { href: 'tel:' + c.tel.replace(/[^0-9+]/g, ''), text: c.tel })])); }
		lines.push(el('div', { class: 'ftws-muted', text: 'Verwerkersovereenkomst: ' + avgText(c) }));
		if (c.notitie) { lines.push(el('div', { class: 'ftws-muted', text: c.notitie })); }
		lines.forEach(function (l) { box.appendChild(l); });
		return box;
	}

	function avgText(c) {
		if (c.avg === 'ja') { return 'getekend' + (c.avg_datum ? ' op ' + c.avg_datum : '') + (c.avg_bron ? ' (' + c.avg_bron + ')' : ''); }
		if (c.avg_open) { return 'uitgenodigd' + (c.avg_open !== 'ja' ? ' op ' + c.avg_open : '') + ', nog geen akkoord'; }
		return c.avg === 'nee' ? 'niet getekend' : 'onbekend';
	}

	function shortRegistrar(n) {
		var x = String(n).replace(/\b(B\.?V\.?|N\.?V\.?|Inc\.?|Ltd\.?|LLC|GmbH|S\.?A\.?)\b\.?/gi, '').replace(/[,\s]+$/, '').trim();
		return x.length > 28 ? x.slice(0, 26) + '…' : x;
	}

	function isCancelled(r) { return !!(r.dom && r.dom.cancelled); }

	function wnedText(w) {
		if (!w) { return ''; }
		var t = ['geregistreerd via WNed'];
		if (w.staat) { t.push(w.staat); } else if (w.status) { t.push('status ' + w.status); }
		if (w.auto_renew === true) { t.push('verlengt automatisch'); }
		if (w.auto_renew === false) { t.push('verlengt niet automatisch'); }
		if (typeof w.prijs === 'number') { t.push('inkoop ' + eur(w.prijs)); }
		return t.join(', ');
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
			['PHP-geheugen', r.tech.memory_limit + (r.tech.wp_memory_limit ? ' (WP ' + r.tech.wp_memory_limit + ')' : '') + (r.tech.memory && r.tech.memory.peak_mb !== null ? ', piek 7 dagen ' + r.tech.memory.peak_mb + ' MB' + (r.tech.memory.pct !== null ? ' (' + r.tech.memory.pct + '%)' : '') : '')],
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

	var KIND_LABEL = { wordpress: 'WordPress', 'static': 'Statisch', redirect: 'Doorverwijzing', web: 'Niet gekoppeld', registratie: 'Domeinregistratie', mail: 'Alleen mail', parked: 'Geparkeerd', pending: 'Nog niet gecontroleerd' };
	var KIND_ORDER = { wordpress: 0, 'static': 0, web: 1, redirect: 2, registratie: 3, mail: 4, parked: 5, pending: 6 };

	function domainKind(d) {
		if (d.pending) { return 'pending'; }
		var web = d.a.length || d.www;
		if (d.redirect) { return 'redirect'; }
		if (d.registratie) { return 'registratie'; }
		if (web) { return 'web'; }
		if (d.mx.length) { return 'mail'; }
		return 'parked';
	}

	function buildOverviewRows() {
		var sites = D.sites || [], domains = (D.domains || []).slice();
		var byDomain = {};
		domains.forEach(function (d) { byDomain[d.domain] = d; });
		// Domeinen die al in de lijst staan maar nog niet gecontroleerd zijn.
		(D.domainConfig || []).forEach(function (c) {
			if (byDomain[c.domain]) { return; }
			var cl = (D.clients || {})[c.klantnummer] || {};
			var d = { domain: c.domain, klant: cl.naam || c.klant || '', klantnr: c.klantnummer || '', level: 'green', pending: true, is_site: false,
				hosting: '', a: [], www: '', dns: '', ns: [], mail: '', mx: [], spf: '', spf_raw: [], dmarc: '', http: null, redirect: '', ssl_days: null, expires: '',
				flags: [{ level: 'info', cat: 'dns', text: 'Nog niet gecontroleerd. Dit gebeurt op de achtergrond, of klik op Domeinen controleren.' }] };
			domains.push(d);
			byDomain[c.domain] = d;
		});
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
			cookie_scan: site ? site.cookie_scan : null,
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

	function domainBlock(d, aliases) {
		var box = el('div', {});
		box.appendChild(el('h4', { text: 'Domein & mail' }));
		box.appendChild(kv([
			['Website', webStatus(d)], ['Wijst naar', d.a.join(', ') + (d.www ? '  (www: ' + d.www + ')' : '')], ['Hosting (IP)', d.hosting],
			['DNS', d.dns + (d.ns.length ? '  (' + d.ns.join(', ') + ')' : '')],
			['Mail', (d.mail || 'geen') + (d.mx.length ? '  (' + d.mx.join(', ') + ')' : '')],
			['SPF', d.spf_raw.join(' | ') || (d.mx.length ? 'ontbreekt' : '-')], ['DMARC', d.mx.length ? d.dmarc : '-'],
			['SSL', d.ssl_days !== null ? d.ssl_days + ' dagen geldig' : '-'],
			['Verloopt', typeof d.expires === 'number' ? (d.expires < 0 ? 'verlopen' : 'over ' + d.expires + ' dagen') : d.expires],
			['Registratie', d.wned ? wnedText(d.wned) : (d.registrar ? 'bij ' + d.registrar + (d.reg_states && d.reg_states.length ? ', status ' + d.reg_states.join(', ') : '') + (d.expires === 'n.v.t.' ? ', vervaldatum niet openbaar' : '') : '')],
			['Inkoop', d.inkoop && typeof d.inkoop.verlengen === 'number' ? eur(d.inkoop.verlengen) + ' per jaar (.' + d.inkoop.tld + ', excl. btw)' : '']
		]));
		if (aliases && aliases.length) {
			box.appendChild(el('h4', { text: 'Domeinen die hierheen verwijzen' }));
			box.appendChild(el('ul', {}, aliases.map(function (a) {
				return el('li', {}, [dot(a.level), ' ' + a.domain + '  ', el('button', { type: 'button', class: 'button-link ftws-edit', text: 'bewerken', onclick: function () { openDomainForm(a.domain); } })]);
			})));
		}
		return box;
	}

	/* Kaartweergave (1.3.0) ------------------------------------------- */

	var STATUS_TXT = { red: 'actie nodig', orange: 'opletten', green: 'gezond' };

	function chip(text, cls, title) { return el('span', { class: 'ftws-chip' + (cls ? ' ' + cls : ''), text: text, title: title || '' }); }

	function cardChips(r) {
		var c = [];
		if (r.site) {
			c.push(chip(r.kind === 'static' ? 'Statisch' : 'WordPress · ' + r.builder));
		} else {
			c.push(chip(KIND_LABEL[r.kind], 'ftws-chip-quiet'));
		}
		if (r.kind === 'registratie') { c.push(chip('Geen hosting', 'ftws-chip-quiet')); }
		else if (r.hosting && r.hosting !== 'Onbekend' && r.kind !== 'mail' && r.kind !== 'parked') { c.push(chip(r.site ? r.hosting : 'Hosting ' + r.hosting, '', 'Server waar de website staat')); }
		if (r.php) { c.push(chip('PHP ' + r.php, 'ftws-chip-mono')); }
		if (r.wp) { c.push(chip('WP ' + r.wp, 'ftws-chip-mono')); }
		var ck = r.site ? cookiesText(r) : '';
		if (ck) { c.push(chip(ck, 'ftws-chip-ok', 'Cookies')); }
		var cc = cookieChip(r);
		if (cc) { c.push(cc); }
		if (r.site && privacyText(r) === 'ja') { c.push(chip('Privacy ja', 'ftws-chip-ok')); }
		if (r.site && r.privacy === 'nee') { c.push(chip('Geen privacypagina', 'ftws-chip-salmon')); }
		var cl = r.klantnr && D.clients ? D.clients[r.klantnr] : null;
		if (r.site && cl && cl.avg_open && cl.avg !== 'ja') { c.push(chip('Verwerkersovk. uitgenodigd', 'ftws-chip-cream')); }
		else if (r.site && r.avg === 'nee') { c.push(chip('Verwerkersovk. ontbreekt', 'ftws-chip-salmon')); }
		if (r.dom && !r.dom.wned && r.dom.registrar) { c.push(chip('Registratie ' + shortRegistrar(r.dom.registrar), 'ftws-chip-quiet', 'Registrar: ' + r.dom.registrar)); }
		if (r.dom && r.dom.wned) {
			var wl = 'Registratie WNed' + (r.dom.cancelled ? ' · opgezegd' : r.dom.wned.auto_renew === false ? ' · niet auto' : '');
			c.push(chip(wl, r.dom.wned.auto_renew === false && !r.dom.cancelled ? 'ftws-chip-salmon' : 'ftws-chip-quiet', 'Registratie'));
		}
		return el('div', { class: 'ftws-chips' }, c);
	}

	function cardMeta(r) {
		var parts = [];
		var m = el('div', { class: 'ftws-meta' });
		if (r.klant) { m.appendChild(el('strong', { text: r.klant })); if (r.klantnr) { m.appendChild(document.createTextNode(' #' + r.klantnr)); } }
		if (r.dom && r.dom.ns && r.dom.ns[0]) { parts.push(r.dom.ns[0]); }
		if (r.dom && r.dom.mail) { parts.push('mail ' + r.dom.mail); }
		if (r.dom && typeof r.dom.expires === 'number') { parts.push(r.dom.expires < 0 ? 'domein verlopen' : 'domein verloopt over ' + r.dom.expires + ' d'); }
		if (parts.length) { m.appendChild(document.createTextNode((r.klant ? ' · ' : '') + parts.join(' · '))); }
		return m;
	}

	function cardMoney(r) {
		var list = r.subs;
		if (!list.length) { return null; }
		return el('div', { class: 'ftws-money' }, list.map(function (x) { return el('span', { class: 'ftws-subchip', text: subLabel(x) }); }));
	}

	function editFor(r) { return function () { if (r.site && r.site.id !== D.hubId) { openSiteForm(r.site); } else { openDomainForm(r.domain); } }; }

	function subsBox(r) {
		var box = el('div', { class: 'ftws-box ftws-box-salmon' }, [el('h4', { text: 'Abonnementen' })]);
		if (!r.subs.length) {
			box.appendChild(el('p', { class: 'ftws-muted', text: 'Nog geen abonnementen ingevuld.' }));
		} else {
			box.appendChild(kv(r.subs.map(function (x) {
				return [x.omschrijving || TYPE_LABEL[x.type], eur(parseFloat(x.bedrag) || 0) + ' ' + PERIOD_SHORT[x.periode] + (x.renew ? ' · verlengt ' + x.renew : '')];
			})));
			box.appendChild(el('p', { class: 'ftws-subtotal' }, [el('strong', { text: 'Totaal ' + eur(subsMonthly(r.subs)) + ' per maand' }), el('span', { class: 'ftws-muted', text: ' (excl. btw)' })]));
		}
		if (!(r.site && r.site.id === D.hubId)) {
			box.appendChild(el('button', { type: 'button', class: 'button-link ftws-add', text: r.subs.length ? 'Abonnementen bewerken' : '+ Abonnement toevoegen', onclick: editFor(r) }));
		}
		return box;
	}

	function cardDetail(r) {
		var wrap = el('div', { class: 'ftws-card-detail' });
		var left = el('div'), right = el('div');
		left.appendChild(el('div', { class: 'ftws-box' }, [el('h4', { text: 'Signalen' }), flagList(r.flags, r.auto ? r.auto + ' kleine update(s) wachten op automatische installatie' : '')]));
		if (r.site) { left.appendChild(privacyLine(r)); left.appendChild(cookieBlock(r)); }
		if (r.dom) { left.appendChild(el('div', { class: 'ftws-box' }, [domainBlock(r.dom, r.aliases)])); }
		var card = clientCard(r.klantnr);
		if (card) { card.classList.add('ftws-box', 'ftws-box-cream'); right.appendChild(card); }
		right.appendChild(subsBox(r));
		right.appendChild(el('div', { class: 'ftws-box' }, [notesBlock(r.id)]));
		wrap.appendChild(el('div', { class: 'ftws-detail-grid' }, [left, right]));
		if (r.site && !r.site.error) {
			var tech = el('div', { class: 'ftws-box ftws-box-wide' }, [el('h4', { text: 'Website' })]);
			appendSiteTech(tech, r.site);
			wrap.appendChild(tech);
		}
		return wrap;
	}

	function onlineBadge(u) {
		if (u.up) {
			return el('span', { class: 'ftws-online is-up', title: 'Bereikbaar sinds ' + fmtDateTime(u.since) + (u.fails ? ' (laatste check 1x mislukt)' : '') }, [el('i', { 'aria-hidden': 'true' }), 'online']);
		}
		return el('span', { class: 'ftws-online is-down', title: 'Offline sinds ' + fmtDateTime(u.since) + (u.error ? ': ' + u.error : '') }, [el('i', { 'aria-hidden': 'true' }), 'offline']);
	}

	function buildCard(r) {
		var detail = null;
		var more = el('button', { type: 'button', class: 'button-link ftws-more', text: 'Details ▾' });
		var right = el('div', { class: 'ftws-card-right' }, [
			isCancelled(r) ? el('span', { class: 'ftws-status ftws-status-cancelled', text: 'opgezegd' }) : el('span', { class: 'ftws-status ftws-status-' + r.level, text: STATUS_TXT[r.level] }),
			flagSummary(r),
			overviewActions(r),
			more
		]);
		var url = r.site ? r.site.url : 'https://' + r.domain;
		var title = el('div', { class: 'ftws-card-title' }, [el('a', { class: 'ftws-name', href: url, target: '_blank', rel: 'noopener', text: r.domain })]);
		if (r.uptime) { title.appendChild(onlineBadge(r.uptime)); }
		if (r.kind === 'redirect' && r.dom && r.dom.redirect) { title.appendChild(el('span', { class: 'ftws-muted', text: '→ ' + r.dom.redirect })); }
		if (r.aliases.length) { title.appendChild(chip('+' + r.aliases.length + ' domein' + (r.aliases.length > 1 ? 'en' : ''), '', 'Verwijzen hierheen: ' + r.aliases.map(function (a) { return a.domain; }).join(', '))); }
		var mid = el('div', { class: 'ftws-card-main' }, [title, cardChips(r), cardMeta(r), cardMoney(r)]);
		var c = el('div', { class: 'ftws-card ftws-card-' + (isCancelled(r) ? 'cancelled' : r.level) }, [mid, right]);
		function toggle() {
			if (!detail) { detail = cardDetail(r); c.appendChild(detail); more.textContent = 'Details ▴'; c.classList.add('open'); return; }
			var hidden = detail.hasAttribute('hidden');
			if (hidden) { detail.removeAttribute('hidden'); more.textContent = 'Details ▴'; c.classList.add('open'); } else { detail.setAttribute('hidden', 'hidden'); more.textContent = 'Details ▾'; c.classList.remove('open'); }
		}
		c.addEventListener('click', function (e) {
			if (e.target.closest('a, button, input, select, textarea, label, .ftws-card-detail')) { if (e.target === more) { toggle(); } return; }
			toggle();
		});
		return c;
	}

	function statsTiles(root, rows) {
		var sites = rows.filter(function (r) { return r.site; }).length;
		var red = rows.filter(function (r) { return r.level === 'red'; }).length;
		var orange = rows.filter(function (r) { return r.level === 'orange'; }).length;
		var mrr = 0;
		Object.keys(D.subs || {}).forEach(function (d) { mrr += subsMonthly(D.subs[d]); });
		[[String(sites), 'websites gekoppeld', ''], [String(red), 'vragen direct aandacht', 'ftws-t-red'], [String(orange), 'opletten', 'ftws-t-orange'], [eur(mrr), 'abonnementen per maand (excl. btw)', 'ftws-tile-cream']].forEach(function (t) {
			root.appendChild(el('div', { class: 'ftws-tile ' + t[2] }, [el('b', { text: t[0] }), el('span', { text: t[1] })]));
		});
	}

	function cardsView(root) {
		var rows = buildOverviewRows();
		rows.forEach(function (r) { r.subs = subsFor(r.domain); r.mrr = subsMonthly(r.subs); });
		var stats = document.getElementById('ftws-stats');
		if (stats) { statsTiles(stats, rows.filter(function (r) { return !isCancelled(r); })); }
		var t = document.getElementById('ftws-overview-time');
		if (t) { t.textContent = (D.sitesTime ? 'Websites: ' + D.sitesTime : '') + (D.domainsTime ? ' · Domeinen: ' + D.domainsTime : ''); }

		var state = { kind: 'site', sort: 'urgentie', reg: 'actief' };
		function regTest(r) { return state.reg === 'alle' ? true : state.reg === 'opgezegd' ? isCancelled(r) : !isCancelled(r); }
		var KINDS = [['site', 'Websites'], ['redirect', 'Doorverwijzingen'], ['web', 'Niet gekoppeld'], ['registratie', 'Domeinregistratie'], ['mail', 'Alleen mail'], ['parked', 'Geparkeerd'], ['all', 'Alle']];
		function kindTest(r, k) { return k === 'all' ? true : k === 'site' ? !!r.site : r.kind === k; }
		var CATS = { updates: 'Updates', php: 'PHP', ssl: 'SSL', beveiliging: 'Beveiliging', mail: 'Mail', dns: 'DNS', web: 'Website', domein: 'Domein verloopt', licentie: 'Licenties', eigen: 'Eigen plugins', techniek: 'Techniek', privacy: 'Privacy', activiteit: 'Slapende sites', bereik: 'Niet bereikbaar' };
		var SELECTS = [
			['level', 'Status', [['red', 'Rood'], ['orange', 'Oranje'], ['green', 'Groen'], ['action', 'Rood + oranje']], function (r, v) { return v === 'action' ? r.level !== 'green' : r.level === v; }],
			['hosting', 'Hosting', uniq(rows.map(function (r) { return r.hosting; })).map(function (x) { return [x, x]; }), function (r, v) { return r.hosting === v; }],
			['builder', 'Builder', uniq([].concat.apply([], rows.map(function (r) { return r.builders; }))).map(function (x) { return [x, x]; }), function (r, v) { return r.builders.indexOf(v) !== -1; }],
			['php', 'PHP', uniq(rows.map(function (r) { return r.php_minor; })).map(function (x) { return [x, x]; }), function (r, v) { return r.php_minor === v; }],
			['klant', 'Klant', uniq(rows.map(function (r) { return r.klant; })).map(function (x) { return [x, x]; }), function (r, v) { return r.klant === v; }],
			['contract', 'Contentservice', [['ja', 'ja'], ['nee', 'nee']], function (r, v) { return r.contract === v; }],
			['sub', 'Abonnement', SUB_TYPES.map(function (o) { return [o.value, o.label]; }).concat([['none', 'Geen abonnement']]), function (r, v) { return v === 'none' ? !r.subs.length : r.subs.some(function (x) { return x.type === v; }); }],
			['cat', 'Signaal', Object.keys(CATS).map(function (k) { return [k, CATS[k]]; }), function (r, v) { return r.flags.some(function (f) { return f.cat === v; }); }]
		];
		var SORTS = [['urgentie', 'Sorteren: urgentie'], ['gezondheid', 'Gezondheid laag-hoog'], ['domein', 'Domein A-Z'], ['klant', 'Klant A-Z'], ['klantnr', 'Klantnummer'], ['omzet', 'Omzet hoog-laag']];

		var panel = el('div', { class: 'ftws-filterpanel' });
		var search = el('input', { type: 'search', class: 'ftws-search', placeholder: 'Zoek domein, klant of klantnummer…' });
		var plugin = el('input', { type: 'search', class: 'ftws-search ftws-search-small', placeholder: 'Plugin bevat…' });
		search.addEventListener('input', function () { state.q = search.value.trim().toLowerCase(); render(); });
		plugin.addEventListener('input', function () { state.plugin = plugin.value.trim().toLowerCase(); render(); });
		var pills = el('div', { class: 'ftws-pills' });
		var selRow = el('div', { class: 'ftws-selects' });
		var regSel = el('select', { 'aria-label': 'Registratie' }, [['actief', 'Domeinen: actief'], ['alle', 'Domeinen: alle'], ['opgezegd', 'Domeinen: opgezegd']].map(function (o) { return el('option', { value: o[0], text: o[1] }); }));
		regSel.addEventListener('change', function () { state.reg = regSel.value; render(); });
		selRow.appendChild(regSel);
		SELECTS.forEach(function (d) {
			var sel = el('select', { 'aria-label': d[1] }, [el('option', { value: '', text: d[1] + ': alle' })].concat(d[2].map(function (o) { return el('option', { value: o[0], text: o[1] }); })));
			sel.addEventListener('change', function () { state[d[0]] = sel.value; render(); });
			selRow.appendChild(sel);
		});
		var sortSel = el('select', { 'aria-label': 'Sorteren' }, SORTS.map(function (o) { return el('option', { value: o[0], text: o[1] }); }));
		sortSel.addEventListener('change', function () { state.sort = sortSel.value; render(); });
		selRow.appendChild(sortSel);
		var reset = el('button', { type: 'button', class: 'button', text: 'Wis filters' });
		reset.addEventListener('click', function () { var k = state.kind; state = { kind: k, sort: 'urgentie', reg: 'actief' }; panel.querySelectorAll('select, input').forEach(function (i) { i.value = i === sortSel ? 'urgentie' : i === regSel ? 'actief' : ''; }); render(); });
		var csv = el('button', { type: 'button', class: 'button', text: 'Exporteer CSV' });
		csv.addEventListener('click', function () { exportCsv(current(), { file: 'ftweb-overzicht', csv: CSV_COLS }); });
		panel.appendChild(el('div', { class: 'ftws-searchrow' }, [search, plugin, reset, csv]));
		panel.appendChild(pills);
		panel.appendChild(selRow);
		var summary = el('div', { class: 'ftws-summary' });
		var list = el('div', { class: 'ftws-cards' });
		root.appendChild(panel); root.appendChild(summary); root.appendChild(list);

		function base(kindOverride) {
			return rows.filter(function (r) {
				if (!kindTest(r, kindOverride || state.kind)) { return false; }
				if (!regTest(r)) { return false; }
				if (state.q && (r.domain + ' ' + r.aliases.map(function (a) { return a.domain; }).join(' ') + ' ' + r.klant + ' ' + r.klantnr).toLowerCase().indexOf(state.q) === -1) { return false; }
				if (state.plugin && !r.plugins.some(function (p) { return (p.slug + ' ' + p.name).toLowerCase().indexOf(state.plugin) !== -1; })) { return false; }
				return SELECTS.every(function (d) { return !state[d[0]] || d[3](r, state[d[0]]); });
			});
		}
		function current() {
			var out = base();
			var by = {
				urgentie: function (a, b) { return (LEVEL_ORDER[a.level] - LEVEL_ORDER[b.level]) || (healthScore(a) - healthScore(b)) || a.domain.localeCompare(b.domain); },
				gezondheid: function (a, b) { return healthScore(a) - healthScore(b); },
				domein: function (a, b) { return a.domain.localeCompare(b.domain); },
				klant: function (a, b) { return (a.klant || '~').localeCompare(b.klant || '~', 'nl'); },
				klantnr: function (a, b) { return String(a.klantnr || '~').localeCompare(String(b.klantnr || '~'), 'nl', { numeric: true }); },
				omzet: function (a, b) { return b.mrr - a.mrr; }
			}[state.sort];
			return out.sort(by);
		}
		function render() {
			pills.textContent = '';
			KINDS.forEach(function (k) {
				var n = base(k[0]).length;
				var p = el('button', { type: 'button', class: 'ftws-pill' + (state.kind === k[0] ? ' on' : '') }, [k[1] + ' ', el('em', { text: String(n) })]);
				p.addEventListener('click', function () { state.kind = k[0]; render(); });
				pills.appendChild(p);
			});
			var out = current();
			var cnt = { red: 0, orange: 0, green: 0 };
			out.forEach(function (r) { cnt[r.level]++; });
			summary.textContent = '';
			summary.appendChild(el('span', { text: out.length + ' van ' + rows.filter(regTest).length + ' domeinen' + (state.reg === 'actief' ? ' (opgezegd verborgen)' : '') }));
			['red', 'orange', 'green'].forEach(function (l) { summary.appendChild(el('span', { class: 'ftws-count' }, [dot(l), ' ' + cnt[l]])); });
			var mrr = out.reduce(function (a, r) { return a + r.mrr; }, 0);
			if (mrr) { summary.appendChild(el('span', { class: 'ftws-muted', text: eur(mrr) + ' per maand in deze selectie' })); }
			list.textContent = '';
			if (!out.length) { list.appendChild(el('div', { class: 'ftws-empty', text: rows.length ? 'Geen resultaten met deze filters.' : 'Nog geen gegevens. Voeg een website of domein toe.' })); return; }
			out.forEach(function (r) { list.appendChild(buildCard(r)); });
		}
		render();
	}

	var CSV_COLS = [
		{ label: 'Status', value: function (r) { return LEVEL_LABEL[r.level]; } },
		{ label: 'Gezondheid', value: function (r) { return healthScore(r); } },
		{ label: 'Domein', value: function (r) { return r.domain; } },
		{ label: 'Soort', value: function (r) { return KIND_LABEL[r.kind]; } },
		{ label: 'Verwijzen hierheen', value: function (r) { return r.aliases.map(function (a) { return a.domain; }).join(', '); } },
		{ label: 'Klant', value: function (r) { return r.klant; } },
		{ label: 'Klantnummer', value: function (r) { return r.klantnr; } },
		{ label: 'Contentservice', value: function (r) { return r.contract; } },
		{ label: 'Hosting', value: function (r) { return r.hosting; } },
		{ label: 'Builder', value: function (r) { return r.site ? r.builder : ''; } },
		{ label: 'PHP', value: function (r) { return r.php; } },
		{ label: 'WordPress', value: function (r) { return r.wp; } },
		{ label: 'Mail', value: function (r) { return r.mail; } },
		{ label: 'Abonnementen', value: function (r) { return r.subs.map(subLabel).join(' / '); } },
		{ label: 'Per maand (excl. btw)', value: function (r) { return r.mrr ? r.mrr.toFixed(2).replace('.', ',') : ''; } },
		{ label: 'Signalen', value: function (r) { return r.flags.map(function (f) { return LEVEL_LABEL[f.level] + ': ' + f.text; }).join(' / '); } }
	];

	/* Tabblad Abonnementen ------------------------------------------- */

	function subsView(root) {
		var rows = buildOverviewRows();
		var byDomain = {};
		rows.forEach(function (r) { byDomain[r.domain] = r; r.aliases.forEach(function (a) { byDomain[a.domain] = r; }); });
		var lines = [];
		Object.keys(D.subs || {}).forEach(function (domain) {
			var r = byDomain[domain] || { domain: domain, klant: '', klantnr: '', site: null };
			(D.subs[domain] || []).forEach(function (x) { lines.push({ domain: domain, row: r, sub: x, pm: perMonth(x) }); });
		});
		var tiles = el('div', { class: 'ftws-tiles' });
		var total = lines.reduce(function (a, l) { return a + l.pm; }, 0);
		tiles.appendChild(el('div', { class: 'ftws-tile ftws-tile-cream' }, [el('b', { text: eur(total) }), el('span', { text: 'totaal per maand (excl. btw) · ' + eur(total * 12) + ' per jaar' })]));
		SUB_TYPES.forEach(function (o) {
			var sum = lines.filter(function (l) { return l.sub.type === o.value; }).reduce(function (a, l) { return a + l.pm; }, 0);
			tiles.appendChild(el('div', { class: 'ftws-tile' }, [el('b', { text: eur(sum) }), el('span', { text: o.label + ' per maand' })]));
		});
		root.appendChild(tiles);
		if (!lines.length) { root.appendChild(el('div', { class: 'ftws-empty', text: 'Nog geen abonnementen. Voeg ze toe via Bewerken bij een website of domein in het Overzicht.' })); return; }
		buildView(root, {
			rows: lines.map(function (l) { return { level: 'green', l: l }; }),
			noun: 'abonnementen',
			file: 'ftweb-abonnementen',
			filters: [
				{ key: 'type', label: 'Type', type: 'select', options: SUB_TYPES, test: function (r, v) { return r.l.sub.type === v; } },
				{ key: 'periode', label: 'Periode', type: 'select', options: SUB_PERIODS, test: function (r, v) { return r.l.sub.periode === v; } },
				{ key: 'klant', label: 'Klant', type: 'select', options: function (rs) { return uniq(rs.map(function (r) { return r.l.row.klant; })); }, test: function (r, v) { return r.l.row.klant === v; } },
				{ key: 'q', label: 'Zoek domein of klant…', type: 'text', test: function (r, v) { return (r.l.domain + ' ' + r.l.row.klant + ' ' + r.l.row.klantnr + ' ' + r.l.sub.omschrijving).toLowerCase().indexOf(v) !== -1; } }
			],
			columns: [
				{ label: 'Klant', render: function (r) { return el('span', { class: 'ftws-trunc', text: r.l.row.klant || '-' }); }, sort: function (r) { return r.l.row.klant; }, cls: 'ftws-col-klant' },
				{ label: 'Klantnr.', render: function (r) { return r.l.row.klantnr || ''; }, sort: function (r) { return r.l.row.klantnr; } },
				{ label: 'Domein', render: function (r) { return r.l.domain; }, sort: function (r) { return r.l.domain; } },
				{ label: 'Type', render: function (r) { return TYPE_LABEL[r.l.sub.type]; }, sort: function (r) { return r.l.sub.type; } },
				{ label: 'Omschrijving', render: function (r) { return r.l.sub.omschrijving; }, sort: function (r) { return r.l.sub.omschrijving; } },
				{ label: 'Bedrag', render: function (r) { return eur(parseFloat(r.l.sub.bedrag) || 0) + ' ' + PERIOD_SHORT[r.l.sub.periode]; }, sort: function (r) { return 100000 + (parseFloat(r.l.sub.bedrag) || 0); } },
				{ label: 'Per maand', render: function (r) { return eur(r.l.pm); }, sort: function (r) { return 100000 + r.l.pm; } },
				{ label: 'Verlengt op', render: function (r) { return r.l.sub.renew || ''; }, sort: function (r) { var v = (r.l.sub.renew || '').split('-'); return v.length === 2 ? v[1] + v[0] : ''; } },
				{ label: '', render: function (r) { return iconBtn('dashicons-edit', 'Bewerken', { type: 'button', onclick: editFor(r.l.row) }); }, cls: 'ftws-col-act' }
			],
			noLevels: true,
			csv: [
				{ label: 'Klant', value: function (r) { return r.l.row.klant; } },
				{ label: 'Klantnummer', value: function (r) { return r.l.row.klantnr; } },
				{ label: 'Domein', value: function (r) { return r.l.domain; } },
				{ label: 'Type', value: function (r) { return TYPE_LABEL[r.l.sub.type]; } },
				{ label: 'Omschrijving', value: function (r) { return r.l.sub.omschrijving; } },
				{ label: 'Bedrag excl. btw', value: function (r) { return String(r.l.sub.bedrag).replace('.', ','); } },
				{ label: 'Periode', value: function (r) { return r.l.sub.periode; } },
				{ label: 'Per maand', value: function (r) { return r.l.pm.toFixed(2).replace('.', ','); } },
				{ label: 'Verlengt op', value: function (r) { return r.l.sub.renew || ''; } }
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
		if (p.bron === 'homepage') { parts.push(p.page ? 'link naar privacypagina (' + p.page + ')' : 'geen link naar een privacypagina op de homepage'); }
		else { parts.push(p.page ? 'privacypagina ingesteld' : 'geen privacypagina in WordPress'); }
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
		{ key: 'rapport', label: 'Maandrapport per mail', options: [{ value: '', label: 'Ja' }, { value: 'nee', label: 'Nee, niet sturen' }] },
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
		var widgets = [];
		sections.forEach(function (sec) {
			var fs = el('fieldset', { class: 'ftws-fs' + (sec.cls ? ' ' + sec.cls : '') }, [el('legend', { text: sec.title })]);
			if (sec.intro) { fs.appendChild(sec.intro); }
			if (sec.widget) {
				fs.appendChild(sec.widget.el);
				widgets.push(sec.widget);
				box.appendChild(fs);
				return;
			}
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
			widgets.forEach(function (w) { data[w.key] = JSON.stringify(w.value()); });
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
			['naam', 'contact', 'email', 'tel', 'avg', 'rapport', 'notitie'].forEach(function (k) { if (inputs[k]) { inputs[k].value = c[k] || ''; } });
		});
	}

	function hostingOptions() {
		return [{ value: '', label: 'Automatisch herkennen' }].concat((D.hostingOptions || []).map(function (h) { return { value: h, label: h }; }));
	}

	/* Abonnementen ---------------------------------------------------- */

	var SUB_TYPES = [{ value: 'hosting', label: 'Hosting' }, { value: 'onderhoud', label: 'Onderhoud' }, { value: 'domein', label: 'Domein' }, { value: 'overig', label: 'Overig' }];
	var SUB_PERIODS = [{ value: 'maand', label: 'per maand' }, { value: 'kwartaal', label: 'per kwartaal' }, { value: 'jaar', label: 'per jaar' }];
	var PERIOD_SHORT = { maand: '/mnd', kwartaal: '/kw', jaar: '/jr' };
	var TYPE_LABEL = { hosting: 'Hosting', onderhoud: 'Onderhoud', domein: 'Domein', overig: 'Overig' };

	function subsFor(domain) { return ((D.subs || {})[domain] || []).slice(); }
	function perMonth(sub) { var b = parseFloat(sub.bedrag) || 0; return sub.periode === 'jaar' ? b / 12 : sub.periode === 'kwartaal' ? b / 3 : b; }
	function eur(n) { return '€ ' + (Math.round(n * 100) / 100).toLocaleString('nl-NL', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
	function subsMonthly(list) { return list.reduce(function (a, x) { return a + perMonth(x); }, 0); }
	function subLabel(x) { return (x.omschrijving || TYPE_LABEL[x.type]) + ' ' + eur(parseFloat(x.bedrag) || 0) + ' ' + PERIOD_SHORT[x.periode]; }

	/** Herhaalbare regels voor abonnementen in een formulier. */
	function subsEditor(list) {
		var wrap = el('div', { class: 'ftws-subs' });
		var head = el('div', { class: 'ftws-subrow ftws-subhead' }, ['Type', 'Omschrijving', 'Bedrag (excl.)', 'Periode', 'Verlengt op', ''].map(function (t) { return el('span', { text: t }); }));
		var rowsBox = el('div');
		var total = el('div', { class: 'ftws-subtotal' });
		var rows = [];
		var presets = D.presets || [];
		function upd() {
			var sum = subsMonthly(rows.map(function (r) { return r.val(); }));
			total.textContent = '';
			total.appendChild(el('strong', { text: 'Totaal: ' + eur(sum) + ' per maand' }));
			total.appendChild(el('span', { class: 'ftws-muted', text: '  (kwartaal- en jaarbedragen omgerekend, excl. btw)' }));
		}
		function addRow(x) {
			x = x || { type: 'hosting', omschrijving: '', bedrag: '', periode: 'maand', start: '' };
			var t = el('select', {}, SUB_TYPES.map(function (o) { return el('option', { value: o.value, text: o.label }); }));
			var d = el('input', { type: 'text', placeholder: 'bijv. Hosting Plus' });
			var b = el('input', { type: 'text', inputmode: 'decimal', placeholder: '0,00' });
			var p = el('select', {}, SUB_PERIODS.map(function (o) { return el('option', { value: o.value, text: o.label }); }));
			var st = el('input', { type: 'text', placeholder: 'dd-mm', title: 'Dag en maand van de verlenging, bijv. 01-04', maxlength: 5 });
			var del = el('button', { type: 'button', class: 'ftws-ico', title: 'Regel verwijderen', 'aria-label': 'Regel verwijderen' }, [el('span', { class: 'dashicons dashicons-no-alt' })]);
			t.value = x.type; d.value = x.omschrijving || ''; b.value = x.bedrag ? String(x.bedrag).replace('.', ',') : ''; p.value = x.periode; st.value = x.renew || (x.start ? x.start.slice(8, 10) + '-' + x.start.slice(5, 7) : '');
			var line = el('div', { class: 'ftws-subrow' }, [t, d, b, p, st, del]);
			var block = el('div', { class: 'ftws-subblock' });
			if (presets.length && !x.omschrijving) {
				var ps = el('select', { class: 'ftws-preset', title: 'Prijs van ftweb.nl', 'aria-label': 'Kies uit je prijzen' }, [el('option', { value: '', text: 'Kies uit je prijzen (ftweb.nl)…' })].concat(presets.map(function (q, i) { return el('option', { value: String(i), text: q.label + ' · ' + eur(q.maand) + ' p/m' }); })));
				ps.addEventListener('change', function () {
					var q = presets[parseInt(ps.value, 10)];
					if (!q) { return; }
					t.value = q.type; d.value = q.label; b.value = String(q.maand).replace('.', ','); p.value = 'maand';
					ps.remove(); upd();
				});
				block.appendChild(ps);
			}
			block.appendChild(line);
			var r = { el: line, val: function () { return { type: t.value, omschrijving: d.value.trim(), bedrag: b.value.replace(/\s/g, '').replace(',', '.'), periode: p.value, start: x.start || '', renew: st.value.trim() }; } };
			[t, d, b, p, st].forEach(function (i) { i.addEventListener('input', upd); i.addEventListener('change', upd); });
			del.addEventListener('click', function () { block.remove(); rows = rows.filter(function (q) { return q !== r; }); upd(); });
			rows.push(r);
			rowsBox.appendChild(block);
			upd();
		}
		(list || []).forEach(addRow);
		var add = el('button', { type: 'button', class: 'button-link ftws-add', text: '+ Abonnement toevoegen' });
		add.addEventListener('click', function () { addRow(null); });
		wrap.appendChild(head); wrap.appendChild(rowsBox); wrap.appendChild(add); wrap.appendChild(total);
		upd();
		return { el: wrap, key: 'subs', value: function () { return rows.map(function (r) { return r.val(); }).filter(function (v) { return v.omschrijving || parseFloat(v.bedrag) > 0; }); } };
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
			url: cfg ? cfg.url : '', key: cfg ? cfg.key : '', hosting: cfg ? cfg.hosting : '', contract: cfg ? cfg.contract : '', advies: cfg ? (cfg.advies || '') : '',
			cookies: cfg ? (cfg.cookies || '') : '', privacy: cfg ? (cfg.privacy || '') : '',
			klantnummer: nr, naam: c.naam || (cfg ? cfg.klant : ''), contact: c.contact || '', email: c.email || '', tel: c.tel || '', avg: c.avg || '', rapport: c.rapport || '', notitie: c.notitie || ''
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
				{ key: 'contract', label: 'Contentservice', options: YESNO },
				{ key: 'advies', label: 'Advies in maandrapport', options: [{ value: '', label: 'Geen' }, { value: 'nieuw', label: 'Nieuwe website adviseren' }], help: 'Voor sites die technisch niet meer bij te werken zijn (bijv. een verouderd thema).' }
			] },
			{ title: 'Privacy', intro: hint, fields: [
				{ key: 'cookies', label: 'Bevat cookies', options: [{ value: '', label: 'Onbekend' }, { value: 'ja', label: 'Ja' }, { value: 'nee', label: 'Nee' }, { value: 'cookiewall', label: 'Cookiewall' }] },
				{ key: 'privacy', label: 'Privacypagina', options: YESNO }
			] },
			{ title: 'Klant', intro: el('p', { class: 'ftws-muted', text: 'Kies een bestaand klantnummer om de gegevens over te nemen. Wijzigingen gelden voor alle sites van deze klant.' }), fields: CLIENT_FIELDS },
			{ title: 'Abonnementen', cls: 'ftws-fs-cream', widget: subsEditor(row ? subsFor(row.host) : []) }
		], values, function (data, fail) {
			data.original = cfg ? cfg.url : '';
			editorPost('ftws_site_save', data, function () { reloadTo('overzicht'); }, fail);
		}, cfg ? function (close, msg) {
			if (!window.confirm(row.host + ' uit het overzicht verwijderen? De plugin op de site zelf blijft staan.')) { return; }
			editorPost('ftws_site_delete', { original: cfg.url }, function () { reloadTo('overzicht'); }, function (e) { msg.textContent = e; });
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
				{ key: 'domain', label: 'Domein', placeholder: 'voorbeeld.nl', wide: true },
				{ key: 'soort', label: 'Soort', options: [{ value: '', label: 'Automatisch herkennen' }, { value: 'registratie', label: 'Domeinregistratie (geen hosting)' }], help: 'Bij domeinregistratie geen meldingen over website en SSL.' }
			] },
			{ title: 'Klant', fields: [
				{ key: 'klantnummer', label: 'Klantnummer', list: 'ftws-client-list' },
				{ key: 'naam', label: 'Klantnaam' }
			] },
			{ title: 'Abonnementen', cls: 'ftws-fs-cream', widget: subsEditor(domain ? subsFor(domain) : []) }
		], { domain: domain || '', soort: cfg ? (cfg.soort || '') : '', klantnummer: nr, naam: c.naam || (cfg ? cfg.klant : '') }, function (data, fail) {
			data.original = cfg ? cfg.domain : '';
			var cl = (D.clients || {})[data.klantnummer];
			if (cl) { ['contact', 'email', 'tel', 'avg', 'rapport', 'notitie'].forEach(function (k) { data[k] = cl[k] || ''; }); }
			editorPost('ftws_domain_save', data, function () { reloadTo('overzicht'); }, fail);
		}, cfg ? function (close, msg) {
			if (!window.confirm(domain + ' uit de domeinlijst verwijderen?')) { return; }
			editorPost('ftws_domain_delete', { original: domain }, function () { reloadTo('overzicht'); }, function (e) { msg.textContent = e; });
		} : null);
		bindClientLookup(inputs);
	}

	function openClientForm(nr) {
		var c = nr ? (D.clients || {})[nr] : null;
		var values = c ? { klantnummer: c.nr, naam: c.naam, contact: c.contact, email: c.email, tel: c.tel, avg: c.avg || '', rapport: c.rapport || '', notitie: c.notitie } : {};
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
		if (ov) { cardsView(ov); }
		var sb = document.getElementById('ftws-subscriptions');
		if (sb) { subsView(sb); }
		var cl = document.getElementById('ftws-clients');
		if (cl) { clientsView(cl); }
		var inc = document.getElementById('ftws-incidents');
		if (inc) { incidentsView(inc); }
		staticLineBuilder();
	});
})();
