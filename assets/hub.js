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
			var th = el('th', { text: c.label });
			if (c.sort) {
				th.className = 'ftws-sortable';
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
		root.appendChild(table);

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
					tr.appendChild(el('td', {}, [typeof v === 'string' || typeof v === 'number' ? String(v) : v]));
				});
				var detail = el('tr', { class: 'ftws-detail', hidden: 'hidden' }, [el('td', { colspan: cfg.columns.length }, [cfg.detail(r)])]);
				tr.addEventListener('click', function (e) {
					if (e.target.tagName === 'A') { return; }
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

	function flagSummary(r) {
		var red = r.flags.filter(function (f) { return f.level === 'red'; });
		var orange = r.flags.filter(function (f) { return f.level === 'orange'; });
		var top = red[0] || orange[0];
		var parts = [];
		if (red.length) { parts.push(red.length + ' rood'); }
		if (orange.length) { parts.push(orange.length + ' oranje'); }
		if (r.auto) { parts.push(r.auto + ' auto'); }
		return el('span', {}, [
			el('strong', { text: parts.join(', ') || 'OK' }),
			top ? el('div', { class: 'ftws-muted', text: top.text }) : null
		]);
	}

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
				{ key: 'cat', label: 'Signaal', type: 'select', options: Object.keys(CATS).map(function (k) { return { value: k, label: CATS[k] }; }),
					test: function (r, v) { return r.flags.some(function (f) { return f.cat === v; }); } },
				{ key: 'plugin', label: 'Plugin bevat…', type: 'text',
					test: function (r, v) { return r.plugins.some(function (p) { return (p.slug + ' ' + p.name).toLowerCase().indexOf(v) !== -1; }); } },
				{ key: 'q', label: 'Zoek site of klant…', type: 'text',
					test: function (r, v) { return (r.host + ' ' + r.klant + ' ' + r.klantnr).toLowerCase().indexOf(v) !== -1; } }
			],
			columns: [
				{ label: '', render: function (r) { return dot(r.level); }, sort: function (r) { return LEVEL_ORDER[r.level]; } },
				{ label: 'Site', render: function (r) { return el('a', { href: r.url, target: '_blank', rel: 'noopener', text: r.host }); }, sort: function (r) { return r.host; } },
				{ label: 'Klant', render: function (r) { return r.klant + (r.contract === 'ja' ? ' ✓' : ''); }, sort: function (r) { return r.klant; } },
				{ label: 'Klantnr.', render: function (r) { return r.klantnr || ''; }, sort: function (r) { return r.klantnr; } },
				{ label: 'Hosting', render: function (r) { return r.hosting; }, sort: function (r) { return r.hosting; } },
				{ label: 'Builder', render: function (r) { return r.builder; }, sort: function (r) { return r.builder; } },
				{ label: 'PHP', render: function (r) { return r.php || '-'; }, sort: function (r) { return r.php; } },
				{ label: 'WP', render: function (r) { return r.wp || '-'; }, sort: function (r) { return r.wp; } },
				{ label: 'Signalen', render: flagSummary }
			],
			detail: siteDetail,
			csv: [
				{ label: 'Status', value: function (r) { return LEVEL_LABEL[r.level]; } },
				{ label: 'Site', value: function (r) { return r.host; } },
				{ label: 'Klant', value: function (r) { return r.klant; } },
				{ label: 'Klantnummer', value: function (r) { return r.klantnr; } },
				{ label: 'Contract', value: function (r) { return r.contract; } },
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

	function siteDetail(r) {
		var wrap = el('div', { class: 'ftws-detail-inner' });
		wrap.appendChild(el('h4', { text: 'Signalen' }));
		wrap.appendChild(flagList(r.flags, r.auto ? r.auto + ' kleine update(s) wachten op automatische installatie' : ''));
		if (r.error) { return wrap; }

		var grid = el('div', { class: 'ftws-grid' });
		grid.appendChild(el('div', {}, [el('h4', { text: 'Algemeen' }), kv([
			['WordPress', r.wp], ['PHP', r.php], ['Database', r.db], ['Builder', r.builder], ['WooCommerce', r.woo || 'nee'],
			['SSL', r.ssl_days !== null ? r.ssl_days + ' dagen geldig' : '-'], ['Server', r.server ? r.server.hostname : '']
		])]));
		grid.appendChild(el('div', {}, [el('h4', { text: 'Beveiliging en mail' }), kv([
			['Beheerders', r.security.admin_count], ['Gebruiker "admin"', r.security.admin_user ? 'ja' : 'nee'],
			['Bestandseditor', r.security.file_edit ? 'aan' : 'uit'], ['XML-RPC', r.security.xmlrpc ? 'aan' : 'uit'],
			['Registratie open', r.security.users_can_register ? 'ja' : 'nee'],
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
				{ label: 'Domein', render: function (r) { return el('a', { href: 'https://' + r.domain, target: '_blank', rel: 'noopener', text: r.domain }); }, sort: function (r) { return r.domain; } },
				{ label: 'Klant', render: function (r) { return r.klant; }, sort: function (r) { return r.klant; } },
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
				wrap.appendChild(flagList(r.flags.filter(function (f) { return f.level !== 'green'; })));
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

	document.addEventListener('DOMContentLoaded', function () {
		var s = document.getElementById('ftws-sites');
		if (s) { sitesView(s); }
		var d = document.getElementById('ftws-domains');
		if (d) { domainsView(d); }
	});
})();
