(function () {
	'use strict';

	/**
	 * Deps are assigned in boot() via BudgetCheck.onReady — never snapshot
	 * window.BudgetCheck* at IIFE evaluation time.
	 * @type {any}
	 */
	let Api;
	/** @type {any} */
	let Msg;
	/** @type {any} */
	let C;
	/** @type {any} */
	let Money;
	/** @type {any} */
	let Dates;
	/** @type {any} */
	let Ws;
	/** @type {any} */
	let SpecialsView;

	const Editor = () => {
		const BC = window.BudgetCheck;
		return (BC && typeof BC.get === 'function')
			? BC.get('TransactionEditor')
			: (window.BudgetCheckTransactionEditor || null);
	};

	/** Never throw if Dates failed to load (script-order edge case). */
	function initialYearMonth() {
		if (Dates && typeof Dates.currentYearMonthSafe === 'function') return Dates.currentYearMonthSafe();
		if (Dates && typeof Dates.currentYearMonth === 'function') return Dates.currentYearMonth();
		const d = new Date();
		const m = d.getMonth() + 1;
		return d.getFullYear() + '-' + (m < 10 ? '0' : '') + m;
	}

	const dashState = { yearMonth: null };
	const LEDGER_PREVIEW_LIMIT = 8;
	/** Guards against a slow response for a previously selected month overwriting the latest one. */
	let dashLoadSeq = 0;
	/** Set on DOMContentLoaded after #app-content exists (see lazy workspace.js). */
	let ws = null;
	let isHousehold = false;
	let dashPeriodPicker = null;
	let lastSummary = null;
	let includeSpecials = false;

	function pad2(n) {
		return n < 10 ? '0' + n : String(n);
	}

	function lastDayOfMonth(year, monthOneBased) {
		return new Date(year, monthOneBased, 0).getDate();
	}

	function defaultBookingDateForMonth(yearMonth) {
		const ym = String(yearMonth || Dates.currentYearMonth());
		if (!/^\d{4}-(0[1-9]|1[0-2])$/.test(ym)) {
			return Dates.isoDate(new Date());
		}
		const [y, m] = ym.split('-').map(Number);
		const from = ym + '-01';
		const to = ym + '-' + pad2(lastDayOfMonth(y, m));
		const ed = Editor();
		return ed ? ed.defaultBookingDateForRange(from, to) : Dates.isoDate(new Date());
	}

	function patchDashboardReceiptCount(transactionId, count) {
		const txId = Number(transactionId);
		if (!txId) return;
		const n = Math.max(0, Number(count) || 0);
		const TxList = (window.BudgetCheck && window.BudgetCheck.get)
			? window.BudgetCheck.get('TransactionList')
			: window.BudgetCheckTransactionList;
		const item = document.querySelector('[data-bc-tx-list] [data-bc-tx-id="' + txId + '"]');
		if (!item) return;
		let receiptEl = item.querySelector('.bc-tx-list__receipt');
		if (n <= 0) {
			if (receiptEl) receiptEl.remove();
			return;
		}
		const label = TxList ? TxList.receiptLabel({ attachmentCount: n, hasAttachments: true }) : String(n);
		if (!receiptEl) {
			receiptEl = C.createElement('div', { class: 'bc-tx-list__receipt' });
			const leftCol = item.querySelector('.bc-tx-list__title')?.parentElement || item.firstElementChild;
			if (leftCol) leftCol.appendChild(receiptEl);
		}
		receiptEl.textContent = label;
	}

	function openNewTransactionFromDashboard(yearMonth) {
		const ed = Editor();
		if (!ed || !Ws.canContribute) return;
		ed.open({
			bookingDate: defaultBookingDateForMonth(yearMonth),
			onSaved: () => loadAndRender(dashState.yearMonth),
			onAttachmentsChanged: (payload) => {
				if (!payload || !payload.transactionId) return;
				patchDashboardReceiptCount(payload.transactionId, payload.attachmentCount);
			},
		});
	}

	function initDashboard() {
		if (!Ws || typeof Ws !== 'object') {
			return;
		}
		ws = Ws.workspace;
		if (!ws) {
			return;
		}
		isHousehold = ws.type === 'household';
		if (isHousehold && SpecialsView) {
			includeSpecials = SpecialsView.getIncludeSpecials(ws.id);
			void SpecialsView.migrateLegacyLocalStorage(ws.id).then(() => {
				includeSpecials = SpecialsView.getIncludeSpecials(ws.id);
				if (lastSummary) {
					const grid = document.querySelector('[data-bc-summary-grid]');
					if (grid && C) {
						C.renderHouseholdSummaryTiles(grid, lastSummary, Ws.htmlLang, { includeSpecials });
					}
				}
			}).catch(() => {
				/* migration is best-effort; page keeps server defaults */
			});
		}
		const summarySection = document.querySelector('[data-bc-summary]');
		const box = summarySection?.querySelector('[data-bc-household-period]');
		const Period = (window.BudgetCheck && window.BudgetCheck.get)
			? window.BudgetCheck.get('HouseholdPeriod')
			: window.BudgetCheckHouseholdPeriod;
		if (isHousehold && box && Period && typeof Period.wire === 'function') {
			dashPeriodPicker = Period.wire(box, {
				workspace: ws,
				htmlLang: Ws.htmlLang,
				initialYearMonth: dashState.yearMonth,
				onChange: (ym) => {
					dashState.yearMonth = ym;
					renderHouseholdQuickActions(ym);
					loadAndRender(ym);
				},
			});
		}
		if (isHousehold) {
			renderHouseholdQuickActions(dashState.yearMonth);
			if (Ws.canContribute && Editor()) {
				void Editor().preload();
			}
		} else {
			loadRecent();
		}
		loadAndRender(isHousehold ? dashState.yearMonth : null);
		wireIncludeSpecialsRefresh();
		wireFireExplainer();
	}

	function wireIncludeSpecialsRefresh() {
		if (!isHousehold || !SpecialsView || !ws) return;
		window.addEventListener('pageshow', (event) => {
			if (!event.persisted) return;
			const next = SpecialsView.refreshIncludeSpecials(ws.id, includeSpecials);
			if (next === includeSpecials) return;
			includeSpecials = next;
			const grid = document.querySelector('[data-bc-summary-grid]');
			if (grid && lastSummary) {
				C.renderHouseholdSummaryTiles(grid, lastSummary, Ws.htmlLang, { includeSpecials });
			}
		});
	}

	function transactionsUrlForMonth(yearMonth) {
		if (!Ws || !Ws.urls || !Ws.urls.transactions) return '#';
		const txUrl = Ws.urls.transactions;
		const ym = String(yearMonth || (Dates && Dates.currentYearMonth ? Dates.currentYearMonth() : initialYearMonth()));
		return Ws.withWorkspace(txUrl)
			+ '&yearMonth=' + encodeURIComponent(ym);
	}

	function makeDashAction(card) {
		let className = 'bc-dash-action';
		if (card.primary) className += ' bc-dash-action--primary';
		if (card.accent) className += ' bc-dash-action--accent';
		if (card.action === 'new-transaction') className += ' bc-dash-action--new';
		if (card.action) {
			const btn = C.createElement('button', {
				type: 'button',
				class: className,
				attrs: { 'data-bc-dash-action': card.action },
			}, [
				C.createElement('span', { class: 'bc-dash-action__title', text: card.title }),
				C.createElement('span', { class: 'bc-dash-action__hint', text: card.hint }),
			]);
			if (card.action === 'new-transaction') {
				wireNewTransactionButton(btn, card.yearMonth);
			}
			return btn;
		}
		return C.createElement('a', {
			class: className,
			href: card.href,
			attrs: { 'data-bc-dash-action-link': card.linkKind || '' },
		}, [
			C.createElement('span', { class: 'bc-dash-action__title', text: card.title }),
			C.createElement('span', { class: 'bc-dash-action__hint', text: card.hint }),
		]);
	}

	function wireNewTransactionButton(btn, yearMonth) {
		if (!btn || btn.dataset.bcDashActionWired === '1') return;
		btn.dataset.bcDashActionWired = '1';
		btn.addEventListener('click', () => openNewTransactionFromDashboard(yearMonth));
	}

	function quickActionHrefs(yearMonth) {
		const ym = String(yearMonth || dashState.yearMonth || initialYearMonth());
		const urls = (Ws && Ws.urls) || {};
		return {
			yearMonth: ym,
			transactions: transactionsUrlForMonth(ym),
			monthly: Ws.withWorkspace(urls.monthly || '#') + '&yearMonth=' + encodeURIComponent(ym),
			yearly: Ws.withWorkspace(urls.yearly || '#'),
		};
	}

	function renderHouseholdQuickActions(yearMonth) {
		const nav = document.querySelector('[data-bc-dash-actions-nav]');
		if (!nav || !C) return;
		const hrefs = quickActionHrefs(yearMonth);
		const serverLinks = nav.querySelectorAll('[data-bc-dash-action-link]');
		if (serverLinks.length) {
			serverLinks.forEach((link) => {
				const kind = link.getAttribute('data-bc-dash-action-link');
				if (kind === 'transactions') link.href = hrefs.transactions;
				else if (kind === 'monthly') link.href = hrefs.monthly;
				else if (kind === 'yearly') link.href = hrefs.yearly;
			});
			const newBtn = nav.querySelector('[data-bc-dash-action="new-transaction"]');
			if (newBtn) wireNewTransactionButton(newBtn, hrefs.yearMonth);
			nav.classList.toggle('bc-dash-actions-grid--count-3', nav.querySelectorAll('.bc-dash-action').length === 3);
			const ledgerLink = document.querySelector('[data-bc-dash-ledger-link]');
			if (ledgerLink) {
				ledgerLink.href = hrefs.transactions;
				ledgerLink.hidden = false;
			}
			return;
		}
		const cards = [
			{
				href: hrefs.transactions,
				linkKind: 'transactions',
				primary: true,
				title: t('budgetcheck', 'Bookings for this month'),
				hint: t('budgetcheck', 'View and add entries in the ledger.'),
			},
			{
				href: hrefs.monthly,
				linkKind: 'monthly',
				title: t('budgetcheck', 'Open monthly plan'),
				hint: t('budgetcheck', 'Review budgets and monthly close.'),
			},
			{
				href: hrefs.yearly,
				linkKind: 'yearly',
				title: t('budgetcheck', 'Yearly overview'),
				hint: t('budgetcheck', 'See income, expenses, and savings across the year.'),
			},
		];
		if (Ws.canContribute) {
			cards.push({
				action: 'new-transaction',
				accent: true,
				yearMonth: hrefs.yearMonth,
				title: t('budgetcheck', 'New transaction'),
				hint: t('budgetcheck', 'Log a transaction'),
			});
		}
		const frag = document.createDocumentFragment();
		cards.forEach((card) => frag.appendChild(makeDashAction(card)));
		nav.replaceChildren(frag);
		nav.classList.toggle('bc-dash-actions-grid--count-3', cards.length === 3);
		const ledgerLink = document.querySelector('[data-bc-dash-ledger-link]');
		if (ledgerLink) {
			ledgerLink.href = hrefs.transactions;
			ledgerLink.hidden = false;
		}
	}

	async function loadAndRender(yearMonth) {
		const seq = ++dashLoadSeq;
		const grid = document.querySelector('[data-bc-summary-grid]');
		const periodLabel = document.querySelector('[data-bc-summary-period]');
		const warningsSection = document.querySelector('[data-bc-warnings]');
		const warningsList = document.querySelector('[data-bc-warnings-list]');
		if (!grid) return;
		grid.setAttribute('aria-busy', 'true');
		if (isHousehold) {
			setHouseholdLedgerBusy(true);
		}
		let summary = null;
		try {
			const data = isHousehold
				? await Api.get('/apps/budgetcheck/api/monthly-summary', { workspaceId: ws.id, yearMonth: yearMonth || Dates.currentYearMonth() })
				: await Api.get('/apps/budgetcheck/api/project-period-summary', { workspaceId: ws.id });
			if (seq !== dashLoadSeq) return; // Stale response; the latest request wins.
			summary = data.summary;
			renderSummaryGrid(grid, summary);
			if (periodLabel) periodLabel.textContent = formatSummaryPeriod(summary);
			const dashLedger = document.querySelector('[data-bc-dash-ledger-help]');
			if (isHousehold && dashLedger) {
				C.renderMonthlyLedgerHelp(dashLedger, summary, yearMonth || Dates.currentYearMonth(), Ws.htmlLang);
			}
			if (isHousehold && dashPeriodPicker && summary.ledgerYearMonthSpan) {
				dashPeriodPicker.refreshLedgerSpan(summary.ledgerYearMonthSpan);
			}
			if (isHousehold) {
				renderHouseholdMonthLedger(summary, yearMonth || Dates.currentYearMonth());
			}
		} catch (err) {
			if (seq !== dashLoadSeq) return;
			Msg.handleApiError(err);
			if (C) {
				grid.replaceChildren(loadErrorCallout(
					t('budgetcheck', 'Could not load the summary.'),
					() => loadAndRender(yearMonth)
				));
			}
			if (isHousehold) {
				renderHouseholdMonthLedger(null, yearMonth || Dates.currentYearMonth());
			}
		} finally {
			if (seq === dashLoadSeq) {
				grid.setAttribute('aria-busy', 'false');
				if (isHousehold) {
					setHouseholdLedgerBusy(false);
				}
			}
		}
		// Warnings are recovery UX — never let a link-building bug wipe a healthy summary.
		if (summary && seq === dashLoadSeq) {
			try {
				renderWarnings(warningsSection, warningsList, summary.warnings || []);
			} catch (warnErr) {
				Msg.handleApiError(warnErr);
				if (warningsSection) {
					warningsSection.hidden = true;
				}
			}
		}
		// Insights are additive: the section only unhides once at least one
		// endpoint answered; failures degrade the section silently.
		if (isHousehold && seq === dashLoadSeq) {
			loadInsights(yearMonth || Dates.currentYearMonth());
		}
	}

	// ------------------------------------------------------------------
	//  Insights (spec: analytics-insights): forecast + top payees + trend.
	// ------------------------------------------------------------------

	let insightsSeq = 0;
	const insightsState = { loaded: false, categories: null };

	async function loadInsights() {
		const seq = ++insightsSeq;
		const section = document.querySelector('[data-bc-insights]');
		if (!section || !isHousehold) return;
		let any = false;
		// Forecast + top payees run in parallel; a failed card degrades to a
		// hidden article, never an error toast on a shared page.
		await Promise.all([
			Api.get('/apps/budgetcheck/api/month-forecast', { workspaceId: ws.id })
				.then((res) => { if (seq === insightsSeq) any = renderForecast(res && res.forecast) || any; })
				.catch(() => {}),
			Api.get('/apps/budgetcheck/api/top-payees', { workspaceId: ws.id, period: 'month', direction: 'expense', limit: 5 })
				.then((res) => { if (seq === insightsSeq) any = renderTopPayees(res && res.result) || any; })
				.catch(() => {}),
			Api.get('/apps/budgetcheck/api/fire-summary', { workspaceId: ws.id })
				.then((res) => { if (seq === insightsSeq) any = renderFire(res && res.fire) || any; })
				.catch(() => {}),
		]);
		if (seq !== insightsSeq) return;
		if (!insightsState.categories) {
			try {
				const data = await Api.get('/apps/budgetcheck/api/categories', { workspaceId: ws.id });
				insightsState.categories = data.categories || [];
			} catch (_) {
				insightsState.categories = [];
			}
		}
		if (seq !== insightsSeq) return;
		any = renderTrendSelect(insightsState.categories) || any;
		insightsState.loaded = true;
		section.hidden = !any;
		const grid = section.querySelector('[data-bc-insights-grid]');
		if (grid) grid.setAttribute('aria-busy', 'false');
	}

	function insightBody(name) {
		return document.querySelector('[data-bc-insight-' + name + ']');
	}

	/** Shared label/value row for the insight cards. */
	function insightRow(label, value) {
		return C.createElement('p', { class: 'bc-insight__row' }, [
			C.createElement('span', { class: 'bc-insight__k', text: label }),
			C.createElement('strong', { class: 'bc-insight__v', text: value }),
		]);
	}

	/**
	 * Sum a list of money envelopes (same workspace currency) into one
	 * envelope Intl can format. Null when nothing carried a currency.
	 */
	function sumEnvelopes(envs) {
		let base = null;
		let minor = 0;
		(envs || []).forEach((env) => {
			if (!env || typeof env !== 'object') return;
			if (!base) base = env;
			minor += Number(env.minor) || 0;
		});
		if (!base) return null;
		return { minor, currency: base.currency, decimals: base.decimals, decimal: base.decimal };
	}

	function renderForecast(fc) {
		const body = insightBody('forecast');
		const article = document.querySelector('[data-bc-insight="forecast"]');
		if (!body || !article) return false;
		if (!fc) {
			article.hidden = true;
			return false;
		}
		if (!fc.dataSufficient) {
			body.replaceChildren(C.createElement('p', {
				class: 'bc-field__hint',
				text: t('budgetcheck', 'Not enough entries yet this month to project an outcome.'),
			}));
			article.hidden = false;
			return true;
		}
		const fmt = (env) => (env && typeof env === 'object' ? Money.formatEnvelope(env, Ws.htmlLang) : '—');
		const nodes = [
			C.createElement('p', { class: 'bc-insight__hero-label', text: t('budgetcheck', 'Projected month end') }),
			C.createElement('p', { class: 'bc-insight__hero', text: fmt(fc.projected && fc.projected.expense) }),
			insightRow(t('budgetcheck', 'So far'), fmt(fc.mtd && fc.mtd.expense)),
		];
		const ratio = fc.budget ? fc.budget.projectedConsumptionRatio : null;
		if (ratio !== null && ratio !== undefined) {
			const pct = Math.round(ratio * 100);
			const capped = Math.min(100, pct);
			const meter = C.createElement('div', {
				class: 'bc-meter',
				attrs: {
					role: 'progressbar',
					'aria-label': t('budgetcheck', 'Budget used (projected)'),
					'aria-valuemin': '0',
					'aria-valuemax': '100',
					'aria-valuenow': String(capped),
					'aria-valuetext': pct + '%',
				},
			}, [
				C.createElement('span', { class: 'bc-meter__fill', attrs: { 'aria-hidden': 'true' } }),
			]);
			meter.firstElementChild.style.width = capped + '%';
			nodes.push(insightRow(t('budgetcheck', 'Budget used (projected)'), pct + '%'));
			nodes.push(meter);
		} else {
			nodes.push(insightRow(t('budgetcheck', 'Budget used (projected)'), t('budgetcheck', 'No budget planned')));
		}
		nodes.push(C.createElement('p', {
			class: 'bc-field__hint',
			text: t('budgetcheck', 'A projection, not a promise: month-to-date pace plus scheduled recurring bookings.'),
		}));
		body.replaceChildren(...nodes);
		article.hidden = false;
		return true;
	}

	function renderTopPayees(res) {
		const body = insightBody('payees');
		const article = document.querySelector('[data-bc-insight="payees"]');
		if (!body || !article) return false;
		const payees = (res && res.payees) || [];
		if (payees.length === 0) {
			body.replaceChildren(C.createElement('p', {
				class: 'bc-field__hint',
				text: t('budgetcheck', 'No payees recorded this month yet.'),
			}));
			article.hidden = false;
			return true;
		}
		const list = C.createElement('ol', { class: 'bc-insight__list', role: 'list' });
		payees.forEach((p, index) => {
			// The API's NULL-payee bucket uses the stable sentinel
			// "(No payee)" (companion contract) — translate at render.
			const name = p.name === '(No payee)' ? t('budgetcheck', 'No payee') : p.name;
			const share = (p.shareRatio === null || p.shareRatio === undefined)
				? null
				: Math.round(p.shareRatio * 100);
			const shareFill = C.createElement('span', { class: 'bc-payee__share-fill' });
			shareFill.style.width = Math.max(2, Math.min(100, share || 0)) + '%';
			list.appendChild(C.createElement('li', { class: 'bc-payee' }, [
				C.createElement('div', { class: 'bc-payee__head' }, [
					C.createElement('span', { class: 'bc-payee__rank', attrs: { 'aria-hidden': 'true' }, text: String(index + 1) }),
					C.createElement('span', { class: 'bc-payee__name', text: name }),
					share !== null ? C.createElement('span', { class: 'bc-payee__pct', text: share + '%' }) : null,
				]),
				C.createElement('div', { class: 'bc-payee__foot' }, [
					C.createElement('span', { class: 'bc-payee__share', attrs: { 'aria-hidden': 'true' } }, [shareFill]),
					C.createElement('strong', { class: 'bc-payee__amount', text: (p.total && typeof p.total === 'object') ? Money.formatEnvelope(p.total, Ws.htmlLang) : '—' }),
				]),
			]));
		});
		body.replaceChildren(list);
		article.hidden = false;
		return true;
	}

	// FIRE card (spec: fire-mode-2026-12-10): opt-in gimmick. Disabled mode
	// hides the article entirely (NN-03); honest states never fake a number.
	// Owner request 2026-12-20: the card stays a glance (hero, progress,
	// verdict, two facts) and every derivation moves into one explainer
	// dialog filled from this same payload.
	function renderFire(fire) {
		const body = insightBody('fire');
		const article = document.querySelector('[data-bc-insight="fire"]');
		if (!body || !article) return false;
		if (!fire || !fire.enabled) {
			article.hidden = true;
			return false;
		}
		article.hidden = false;
		fillFireExplainer(fire);
		const fmt = (env) => (env && typeof env === 'object' ? Money.formatEnvelope(env, Ws.htmlLang) : '—');
		const hint = (text) => C.createElement('p', { class: 'bc-field__hint', text });
		const nodes = [];

		if (fire.status === 'no_data') {
			nodes.push(hint(t('budgetcheck', 'Not enough spending recorded yet. Log expenses for a few months — or set your own FIRE number in the FIRE settings.')));
			body.replaceChildren(...nodes);
			return true;
		}

		nodes.push(C.createElement('p', { class: 'bc-fire__number', text: fmt(fire.fireNumber) }));
		nodes.push(C.createElement('p', {
			class: 'bc-fire__source',
			text: fire.fireNumberSource === 'yours'
				? t('budgetcheck', 'Your own target')
				: t('budgetcheck', 'From your spending'),
		}));

		if (fire.progressRatio !== null && fire.progressRatio !== undefined) {
			const pct = Math.round(fire.progressRatio * 100);
			const capped = Math.min(100, pct);
			const track = C.createElement('div', {
				class: 'bc-fire__track',
				attrs: {
					role: 'progressbar',
					'aria-label': t('budgetcheck', 'Progress towards your FIRE number'),
					'aria-valuemin': '0',
					'aria-valuemax': '100',
					'aria-valuenow': String(capped),
					// The bar caps at 100, the announced value keeps the
					// true percentage (108% must not read as "100%").
					'aria-valuetext': pct + '%',
				},
			}, [
				C.createElement('span', { class: 'bc-fire__fill', attrs: { 'aria-hidden': 'true' } }),
			]);
			const fill = track.firstElementChild;
			if (fill) fill.style.width = capped + '%';
			nodes.push(track);
			nodes.push(C.createElement('p', { class: 'bc-fire__meta' }, [
				C.createElement('strong', { text: pct + '%' }),
				C.createElement('span', { text: fmt(fire.invested) + ' / ' + fmt(fire.fireNumber) }),
			]));
		} else {
			nodes.push(hint(t('budgetcheck', 'Add what you have already invested in the FIRE settings to see your progress.')));
		}

		// Glance = progress + remaining money + time (addendum 2026-12-21).
		// Everything derivation-shaped lives on the FIRE area page.
		const remaining = (fire.fireNumber && fire.invested
			&& typeof fire.fireNumber.minor === 'number' && typeof fire.invested.minor === 'number')
			? Object.assign({}, fire.fireNumber, {
				minor: Math.max(0, fire.fireNumber.minor - fire.invested.minor),
			})
			: null;
		if (remaining) {
			nodes.push(C.createElement('p', { class: 'bc-insight__row bc-fire__remaining' }, [
				C.createElement('span', { class: 'bc-insight__k', text: t('budgetcheck', 'Remaining') }),
				C.createElement('strong', { class: 'bc-insight__v', text: fmt(remaining) }),
			]));
		}

		if (fire.status === 'reached') {
			nodes.push(C.createElement('p', {
				class: 'bc-fire__years',
				text: t('budgetcheck', 'You reached your goal. Your invested money covers it.'),
			}));
		} else if (fire.status === 'never') {
			nodes.push(hint(t('budgetcheck', 'At your current pace you spend what you earn. Save a little each month and this turns into years.')));
		} else if (fire.yearsToFi !== null && fire.yearsToFi !== undefined) {
			const years = Number(fire.yearsToFi).toLocaleString(Ws.htmlLang || 'en', { maximumFractionDigits: 1 });
			// Years-to-FIRE is the card's motivating verdict — hero-adjacent
			// hierarchy, not a footnote (Bachus parity with the mobile card).
			nodes.push(C.createElement('p', {
				class: 'bc-fire__years',
				text: t('budgetcheck', 'About {years} years to go at your current saving pace.').replace('{years}', years),
			}));
		}

		const facts = [
			C.createElement('div', { class: 'bc-fire__fact' }, [
				C.createElement('span', { class: 'bc-fire__fact-label', text: t('budgetcheck', 'Saving per month') }),
				C.createElement('strong', { class: 'bc-fire__fact-value', text: fmt(fire.monthlySavings) }),
			]),
		];
		if (fire.savingsRateRatio !== null && fire.savingsRateRatio !== undefined) {
			facts.push(C.createElement('div', { class: 'bc-fire__fact' }, [
				C.createElement('span', { class: 'bc-fire__fact-label', text: t('budgetcheck', 'Savings rate') }),
				C.createElement('strong', { class: 'bc-fire__fact-value', text: Math.round(fire.savingsRateRatio * 100) + '%' }),
			]));
		}
		nodes.push(C.createElement('div', { class: 'bc-fire__facts' }, facts));

		// Everything derivation-shaped lives behind one disclosure: the card
		// stays a glance, the explainer dialog carries the teaching.
		// One action owns the next step: the FIRE area is the planning home
		// (addendum 2026-12-21). The disclosure content lives there, never
		// duplicated on the card.
		const fireUrl = (Ws.urls && Ws.urls.fire) || '';
		const fireSettingsUrl = Ws.urls?.settingsSections?.fire || '';
		nodes.push(C.createElement('a', {
			class: 'bc-btn bc-btn--secondary bc-fire__open',
			href: fireUrl || fireSettingsUrl || '#',
			attrs: fireUrl || fireSettingsUrl ? {} : { 'data-bc-link': 'settings' },
			text: t('budgetcheck', 'Open your FIRE plan'),
		}));

		body.replaceChildren(...nodes);
		return true;
	}

	// ------------------------------------------------------------------
	//  FIRE explainer dialog (owner request 2026-12-20): one popup that
	//  answers "what does this mean, where do the numbers come from".
	//  Values are filled from the same fire-summary payload; sentences with
	//  embedded values keep their translated template and replace named
	//  placeholders, so every language keeps its own word order.
	// ------------------------------------------------------------------

	function fireExplainSet(root, name, text) {
		root.querySelectorAll('[data-bc-fire-explain="' + name + '"]').forEach((node) => {
			node.textContent = text;
		});
	}

	function fireExplainToggle(root, selector, show) {
		root.querySelectorAll(selector).forEach((node) => {
			node.hidden = !show;
		});
	}

	/** Replace {name} placeholders in a translated sentence, once. */
	function fireExplainTemplate(node, vars) {
		let tpl = node.getAttribute('data-bc-template');
		if (tpl === null) {
			tpl = node.textContent;
			node.setAttribute('data-bc-template', tpl);
		}
		let out = tpl;
		Object.keys(vars).forEach((key) => {
			out = out.split('{' + key + '}').join(String(vars[key]));
		});
		node.textContent = out;
	}

	function fillFireExplainer(fire) {
		const root = document.getElementById('bc-fire-explainer');
		if (!root || !fire || !fire.enabled) return;
		const fmt = (env) => (env && typeof env === 'object' ? Money.formatEnvelope(env, Ws.htmlLang) : '—');
		const pct = (ratio) => (ratio === null || ratio === undefined ? '–' : Math.round(ratio * 100) + '%');
		const percent = (bp) => (bp === null || bp === undefined
			? '–'
			: (Number(bp) / 100).toLocaleString(Ws.htmlLang || 'en', { maximumFractionDigits: 2 }) + '%');
		const noData = fire.status === 'no_data';

		fireExplainToggle(root, '[data-bc-fire-explain-block]', !noData);
		fireExplainToggle(root, '[data-bc-fire-explain-nodata]', noData);
		if (noData) return;

		const years = (fire.yearsToFi !== null && fire.yearsToFi !== undefined)
			? Number(fire.yearsToFi).toLocaleString(Ws.htmlLang || 'en', { maximumFractionDigits: 1 })
			: '–';
		fireExplainSet(root, 'hero', fmt(fire.fireNumber));
		fireExplainSet(root, 'rate', percent(fire.withdrawalRateBp));
		fireExplainSet(root, 'return', percent(fire.expectedReturnBp));
		const plan = (fire.retirementPlan && typeof fire.retirementPlan === 'object') ? fire.retirementPlan : null;
		const planLines = plan && Array.isArray(plan.lines) ? plan.lines : [];
		const hasPlan = !!plan && (
			planLines.length > 0
			|| plan.secureIncomeMonthly !== null
			|| (plan.inflationBp !== null && plan.inflationBp !== undefined && Number(plan.inflationBp) !== 200)
		);
		// The formula must use the spending the target was built from:
		// retirement spending when a plan exists, the base otherwise.
		fireExplainSet(root, 'spending', plan ? fmt(plan.retirementSpending) : fmt(fire.annualSpending));
		fireExplainToggle(root, '[data-bc-fire-explain-plan]', hasPlan);
		if (plan) {
			fireExplainSet(root, 'plan-base', fmt(plan.baseAnnualSpending));
			const lineHost = root.querySelector('[data-bc-fire-explain-lines]');
			if (lineHost) {
				lineHost.replaceChildren(...planLines.map((line) => C.createElement('p', { class: 'bc-insight__row' }, [
					C.createElement('span', { class: 'bc-insight__k', text: String(line.label || '') }),
					C.createElement('strong', { class: 'bc-insight__v', text: fmt(line.amount) }),
				])));
			}
			fireExplainSet(root, 'retirement-spending', fmt(plan.retirementSpending));
			fireExplainSet(root, 'secure-income', plan.secureIncomeMonthly ? fmt(plan.secureIncomeMonthly) : '–');
			fireExplainSet(root, 'secure-starts', plan.secureIncomeStartsYears !== null && plan.secureIncomeStartsYears !== undefined ? String(plan.secureIncomeStartsYears) : '–');
			fireExplainSet(root, 'secure-discounted', plan.secureIncomeDiscounted ? fmt(plan.secureIncomeDiscounted) : '–');
			fireExplainSet(root, 'without-secure', fmt(plan.fireNumberWithoutSecureIncome));
			fireExplainSet(root, 'with-secure', fmt(fire.calculatedFireNumber));
			fireExplainSet(root, 'inflation', percent(plan.inflationBp));
			fireExplainSet(root, 'real-return', percent(plan.realReturnBp));
			fireExplainToggle(root, '[data-bc-fire-explain-real-negative]', Number(plan.realReturnBp) <= 0);
			fireExplainToggle(root, '[data-bc-fire-explain-plan-row="secure"]', !!plan.secureIncomeMonthly);
			const bridge = root.querySelector('[data-bc-fire-explain-bridge]');
			if (bridge) {
				const showBridge = !!plan.secureIncomeMonthly && Number(plan.bridgeYears) > 0;
				bridge.hidden = !showBridge;
				if (showBridge) {
					fireExplainTemplate(bridge, { years: String(plan.bridgeYears), bridge: fmt(plan.bridgeCapital) });
				}
			}
		}
		fireExplainSet(root, 'invested', fmt(fire.invested));
		fireExplainSet(root, 'progress', pct(fire.progressRatio));
		fireExplainSet(root, 'savings', fmt(fire.monthlySavings));
		fireExplainSet(root, 'savings-rate', pct(fire.savingsRateRatio));
		fireExplainSet(root, 'calculated', fmt(fire.calculatedFireNumber));
		fireExplainSet(root, 'lean', fmt(fire.variants && fire.variants.lean && fire.variants.lean.fireNumber));
		fireExplainSet(root, 'fat', fmt(fire.variants && fire.variants.fat && fire.variants.fat.fireNumber));
		fireExplainSet(root, 'coast', fmt(fire.variants && fire.variants.coast && fire.variants.coast.fireNumber));
		const win = fire.window || {};
		fireExplainSet(root, 'window-from', win.from ? Dates.formatDisplayDate(win.from, Ws.htmlLang) : '–');
		fireExplainSet(root, 'window-to', win.to ? Dates.formatDisplayDate(win.to, Ws.htmlLang) : '–');

		fireExplainToggle(root, '[data-bc-fire-explain-formula="calculated"]', fire.fireNumberSource !== 'yours');
		fireExplainToggle(root, '[data-bc-fire-explain-formula="yours"]', fire.fireNumberSource === 'yours');
		fireExplainToggle(root, '[data-bc-fire-explain-row="invested"]', !!fire.investedSet);
		fireExplainToggle(root, '[data-bc-fire-explain-row="progress"]', fire.progressRatio !== null && fire.progressRatio !== undefined);
		fireExplainToggle(root, '[data-bc-fire-explain-row="savings-rate"]', fire.savingsRateRatio !== null && fire.savingsRateRatio !== undefined);
		fireExplainToggle(root, '[data-bc-fire-explain-row="coast"]', !!(fire.variants && fire.variants.coast && fire.variants.coast.fireNumber));
		fireExplainToggle(root, '[data-bc-fire-explain-row="lean"]', !!(fire.variants && fire.variants.lean && fire.variants.lean.fireNumber));
		fireExplainToggle(root, '[data-bc-fire-explain-row="fat"]', !!(fire.variants && fire.variants.fat && fire.variants.fat.fireNumber));
		fireExplainToggle(root, '[data-bc-fire-explain-spending="window"]', fire.annualSpendingSource !== 'override');
		fireExplainToggle(root, '[data-bc-fire-explain-spending="override"]', fire.annualSpendingSource === 'override');
		fireExplainToggle(root, '[data-bc-fire-explain-period]', fire.annualSpendingSource !== 'override');
		fireExplainToggle(root, '[data-bc-fire-explain-years="projected"]', fire.status === 'projected');
		fireExplainToggle(root, '[data-bc-fire-explain-years="reached"]', fire.status === 'reached');
		fireExplainToggle(root, '[data-bc-fire-explain-years="never"]', fire.status === 'never');

		const projected = root.querySelector('[data-bc-fire-explain-years="projected"]');
		if (projected) {
			fireExplainTemplate(projected, { years, savings: fmt(fire.monthlySavings), return: percent(fire.expectedReturnBp) });
		}
		const assumptions = root.querySelector('[data-bc-fire-explain-assumptions]');
		if (assumptions) {
			fireExplainTemplate(assumptions, { rate: percent(fire.withdrawalRateBp), return: percent(fire.expectedReturnBp) });
		}
		const excludedCount = Number(fire.excludedCategoryCount) || 0;
		const one = root.querySelector('[data-bc-fire-explain-excluded="one"]');
		const many = root.querySelector('[data-bc-fire-explain-excluded="many"]');
		if (one) {
			one.hidden = excludedCount !== 1;
			if (excludedCount === 1) fireExplainTemplate(one, { amount: fmt(fire.excludedSpending) });
		}
		if (many) {
			many.hidden = excludedCount < 2;
			if (excludedCount >= 2) fireExplainTemplate(many, { amount: fmt(fire.excludedSpending), count: String(excludedCount) });
		}

		const settingsLink = root.querySelector('[data-bc-fire-explain-settings]');
		if (settingsLink) {
			const url = (Ws.urls && Ws.urls.settingsSections && Ws.urls.settingsSections.fire) || '';
			settingsLink.setAttribute('href', url || '#');
			if (!url) settingsLink.setAttribute('data-bc-link', 'settings');
		}
	}

	function wireFireExplainer() {
		const dialog = document.getElementById('bc-fire-explainer');
		const trigger = document.querySelector('[data-bc-fire-info]');
		if (!dialog || !trigger || dialog.dataset.bcWired === '1') return;
		dialog.dataset.bcWired = '1';
		trigger.addEventListener('click', () => {
			if (typeof dialog.showModal === 'function') dialog.showModal();
			else dialog.setAttribute('open', '');
		});
		dialog.querySelectorAll('[data-bc-fire-explain-close]').forEach((btn) => {
			btn.addEventListener('click', () => dialog.close());
		});
		// Backdrop click closes (forgiving).
		dialog.addEventListener('click', (event) => {
			if (event.target === dialog) dialog.close();
		});
		// NC notification handlers can preventDefault the global Escape
		// keydown, which would leave a showModal() dialog unclosable from the
		// keyboard. Close it ourselves (family pattern: transfer.js /
		// agent-access.js armEscape).
		dialog.addEventListener('keydown', (event) => {
			if (event.key === 'Escape') {
				event.preventDefault();
				event.stopPropagation();
				dialog.close();
			}
		});
	}

	function renderTrendSelect(categories) {
		const body = insightBody('trend');
		const article = document.querySelector('[data-bc-insight="trend"]');
		const select = body && body.querySelector('[data-bc-insight-cat-select]');
		const cmp = body && body.querySelector('[data-bc-insight-compare-select]');
		if (!body || !article || !select || !cmp) return false;
		const expenses = (categories || []).filter((c) => c.isActive && c.type === 'expense');
		if (expenses.length === 0) {
			article.hidden = true;
			return false;
		}
		if (select.options.length === 0) {
			expenses.forEach((c) => select.appendChild(C.createElement('option', { value: String(c.id), text: c.name })));
			// NH-04: optional A-vs-B overlay. The empty option is the
			// no-comparison state; one extra colour keeps the chart readable.
			cmp.appendChild(C.createElement('option', { value: '', text: t('budgetcheck', 'No comparison') }));
			expenses.forEach((c) => cmp.appendChild(C.createElement('option', { value: String(c.id), text: c.name })));
			const reload = () => loadTrend(Number(select.value), Number(cmp.value) || null);
			select.addEventListener('change', reload);
			cmp.addEventListener('change', reload);
		}
		loadTrend(Number(select.value) || expenses[0].id, Number(cmp.value) || null);
		article.hidden = false;
		return true;
	}

	let trendSeq = 0;
	async function loadTrend(categoryId, compareId) {
		const chartHost = document.querySelector('[data-bc-insight-trend-chart]');
		if (!chartHost || !categoryId) return;
		const seq = ++trendSeq;
		chartHost.setAttribute('aria-busy', 'true');
		const fetchOne = (cid) => Api.get('/apps/budgetcheck/api/category-trend', {
			workspaceId: ws.id,
			categoryId: cid,
			months: 12,
			direction: 'expense',
		}).then((res) => ((res && res.trend && res.trend.series) || []));
		try {
			const [seriesA, seriesB] = await Promise.all([
				fetchOne(categoryId),
				compareId ? fetchOne(compareId) : Promise.resolve(null),
			]);
			if (seq !== trendSeq) return;
			renderTrendChart(chartHost, seriesA, seriesB);
		} catch (err) {
			if (seq !== trendSeq) return;
			chartHost.replaceChildren(C.createElement('p', {
				class: 'bc-field__hint',
				text: t('budgetcheck', 'Could not load the trend.'),
			}));
		} finally {
			if (seq === trendSeq) chartHost.setAttribute('aria-busy', 'false');
		}
	}

	/**
	 * CSS/DOM bars only (NN-03 of the analytics spec — no chart library).
	 * Bars are decoration; each month's exact amount is its listitem's
	 * accessible name, and the totals below the chart are the visible text
	 * carrier. The bar height and every shown number use the SAME total
	 * (actual + specials) so the picture can never contradict the figures.
	 */
	function renderTrendChart(host, series, compareSeries) {
		host.replaceChildren();
		const hasCompare = !!(compareSeries && compareSeries.length);
		if (!series.length && !hasCompare) {
			host.appendChild(C.createElement('p', { class: 'bc-field__hint', text: t('budgetcheck', 'No bookings in this category yet.') }));
			return;
		}
		const sumOf = (s) => ((s && s.actual && s.actual.minor) || 0) + ((s && s.specials && s.specials.minor) || 0);
		const max = Math.max(1, ...series.map(sumOf), ...(compareSeries || []).map(sumOf));
		const byMonth = {};
		(compareSeries || []).forEach((s) => { byMonth[s.yearMonth] = s; });
		const lang = Ws.htmlLang || 'en';
		const monthLong = new Intl.DateTimeFormat(lang, { month: 'long' });
		const monthNarrow = new Intl.DateTimeFormat(lang, { month: 'narrow' });
		const dateOf = (ym) => {
			const d = new Date(String(ym) + '-01T12:00:00');
			return Number.isNaN(d.getTime()) ? null : d;
		};
		// Same total the bar is drawn from, shaped as an envelope so Intl
		// formats it with the workspace currency/decimals.
		const totalEnvelope = (s) => {
			const base = (s && s.actual && typeof s.actual === 'object') ? s.actual
				: ((s && s.specials && typeof s.specials === 'object') ? s.specials : null);
			if (!base) return null;
			return { minor: sumOf(s), currency: base.currency, decimals: base.decimals, decimal: base.decimal };
		};
		const fmtTotal = (s) => {
			const env = totalEnvelope(s);
			return env ? Money.formatEnvelope(env, lang) : '0';
		};

		// div + role="list"/"listitem": same AT semantics as ul/li but stays
		// marker-free by design — a bare <ul> trips the rendered-surface
		// contract's list-marker rule.
		const ul = C.createElement('div', { class: 'bc-trend-bars', attrs: { role: 'list' } });
		series.forEach((s) => {
			const total = sumOf(s);
			const pct = Math.round((total / max) * 100);
			const other = hasCompare ? byMonth[s.yearMonth] : null;
			const otherTotal = other ? sumOf(other) : 0;
			const d = dateOf(s.yearMonth);
			const monthName = d ? monthLong.format(d) : String(s.yearMonth);
			let itemLabel = monthName + ' ' + String(s.yearMonth).slice(0, 4) + ': ' + fmtTotal(s);
			if (hasCompare) {
				itemLabel += ' / ' + (other ? fmtTotal(other) : '0');
			}
			const item = C.createElement('div', {
				class: 'bc-trend-bars__item',
				attrs: { role: 'listitem', 'aria-label': itemLabel },
			});
			const wrap = C.createElement('span', { class: 'bc-trend-bars__barwrap', attrs: { 'aria-hidden': 'true' } });
			const bar = C.createElement('span', {
				class: 'bc-trend-bars__bar' + (total === 0 ? ' bc-trend-bars__bar--empty' : ''),
			});
			bar.style.height = Math.max(total === 0 ? 2 : 6, pct) + '%';
			wrap.appendChild(bar);
			if (hasCompare) {
				const barB = C.createElement('span', {
					class: 'bc-trend-bars__bar bc-trend-bars__bar--compare' + (otherTotal === 0 ? ' bc-trend-bars__bar--empty' : ''),
				});
				barB.style.height = Math.max(otherTotal === 0 ? 2 : 6, Math.round((otherTotal / max) * 100)) + '%';
				wrap.appendChild(barB);
			}
			item.appendChild(wrap);
			item.appendChild(C.createElement('span', {
				class: 'bc-trend-bars__label',
				attrs: { 'aria-hidden': 'true' },
				text: d ? monthNarrow.format(d) : String(s.yearMonth).slice(5),
			}));
			ul.appendChild(item);
		});
		host.appendChild(ul);

		// Summary: the visible numbers that the bars only sketch.
		const catSelect = document.querySelector('[data-bc-insight-cat-select]');
		const cmpSelect = document.querySelector('[data-bc-insight-compare-select]');
		const selectedName = (sel) => (
			sel && sel.selectedOptions && sel.selectedOptions[0] ? sel.selectedOptions[0].textContent : ''
		);
		const totalA = sumEnvelopes(series.flatMap((s) => [s.actual, s.specials]));
		const summaryItems = [];
		if (totalA) {
			summaryItems.push(['bc-trend-summary__item', selectedName(catSelect), Money.formatEnvelope(totalA, lang)]);
		}
		if (hasCompare) {
			const totalB = sumEnvelopes((compareSeries || []).flatMap((s) => [s.actual, s.specials]));
			if (totalB) {
				summaryItems.push(['bc-trend-summary__item', selectedName(cmpSelect), Money.formatEnvelope(totalB, lang)]);
			}
		}
		if (totalA && series.length > 0) {
			const avg = Object.assign({}, totalA, { minor: Math.round(totalA.minor / series.length) });
			summaryItems.push(['bc-trend-summary__item bc-trend-summary__item--avg', t('budgetcheck', 'Average per month'), Money.formatEnvelope(avg, lang)]);
		}
		if (summaryItems.length > 0) {
			host.appendChild(C.createElement('p', { class: 'bc-trend-summary' }, summaryItems.map(([cls, label, value]) => (
				C.createElement('span', { class: cls }, [
					C.createElement('span', { class: 'bc-trend-summary__label', text: label }),
					C.createElement('strong', { class: 'bc-trend-summary__value', text: value }),
				])
			))));
		}
	}

	/*
	 * Honest load-failure block: plain message + next-step hint + a real Retry
	 * action that re-invokes the loader. Never leave a bare "could not load"
	 * line as a dead end.
	 */
	function loadErrorCallout(message, retry) {
		const retryBtn = C.createElement('button', {
			type: 'button',
			class: 'button',
			text: t('budgetcheck', 'Retry'),
			on: { click: () => retry() },
		});
		return C.createElement('div', {
			class: 'bc-callout bc-callout--warning bc-load-error',
			attrs: { role: 'alert' },
		}, [
			C.createElement('p', { class: 'bc-load-error__title', text: message }),
			C.createElement('p', {
				class: 'bc-load-error__hint',
				text: t('budgetcheck', 'Check your connection and try again. The most recent attempt did not complete.'),
			}),
			C.createElement('div', { class: 'bc-load-error__actions' }, [retryBtn]),
		]);
	}

	function setHouseholdLedgerBusy(busy) {
		const activityGrid = document.querySelector('[data-bc-dash-activity-grid]');
		const tbody = document.querySelector('[data-bc-dash-ledger-rows]');
		activityGrid?.setAttribute('aria-busy', busy ? 'true' : 'false');
		tbody?.setAttribute('aria-busy', busy ? 'true' : 'false');
	}

	function renderHouseholdMonthLedger(summary, yearMonth) {
		const activityGrid = document.querySelector('[data-bc-dash-activity-grid]');
		const tbody = document.querySelector('[data-bc-dash-ledger-rows]');
		const footer = document.querySelector('[data-bc-dash-ledger-footer]');
		if (!activityGrid || !tbody) return;
		setHouseholdLedgerBusy(false);
		if (!summary) {
			activityGrid.replaceChildren(loadErrorCallout(
				t('budgetcheck', 'Could not load the summary.'),
				() => loadAndRender(yearMonth)
			));
			const retryBtn = C.createElement('button', {
				type: 'button',
				class: 'button',
				text: t('budgetcheck', 'Retry'),
				on: { click: () => loadAndRender(yearMonth) },
			});
			tbody.replaceChildren(C.createElement('tr', null, [
				C.createElement('td', { attrs: { colspan: '3' }, class: 'bc-load-error-cell' }, [
					C.createElement('span', { text: t('budgetcheck', 'Could not load transactions.') + ' ' }),
					retryBtn,
				]),
			]));
			if (footer) footer.hidden = true;
			return;
		}
		renderDashActivity(activityGrid, summary.activity || null);
		const rows = (summary.monthTransactions || []).slice(0, LEDGER_PREVIEW_LIMIT);
		renderDashLedgerRows(tbody, rows, yearMonth);
		const totalCount = Number.parseInt(String(summary.activity?.count ?? rows.length), 10) || 0;
		if (footer) {
			if (totalCount > LEDGER_PREVIEW_LIMIT) {
				const txHref = transactionsUrlForMonth(yearMonth);
				footer.hidden = false;
				footer.replaceChildren(
					C.createElement('a', {
						class: 'bc-dash-ledger-footer__link',
						href: txHref,
						text: t('budgetcheck', 'Open full ledger ({count})').replace('{count}', String(totalCount)),
					}),
				);
			} else if (totalCount === 0) {
				footer.hidden = false;
				footer.replaceChildren(C.createElement('span', {
					text: t('budgetcheck', 'Use the transactions screen to add your first entry.'),
				}));
			} else {
				footer.hidden = true;
				footer.replaceChildren();
			}
		}
	}

	function renderDashActivity(grid, activity) {
		grid.replaceChildren();
		if (!activity || !activity.count) {
			grid.appendChild(C.createElement('p', { class: 'bc-loading', text: t('budgetcheck', 'No transactions this month.') }));
			return;
		}
		[
			[t('budgetcheck', 'Total bookings'), String(activity.count || 0), true],
			[t('budgetcheck', 'Income bookings'), String(activity.incomeCount || 0)],
			[t('budgetcheck', 'Expense bookings'), String(activity.expenseCount || 0)],
			[t('budgetcheck', 'Special bookings'), String(activity.specialCount || 0)],
		].forEach(([label, value, primary]) => {
			grid.appendChild(C.createElement('div', { class: 'bc-summary-tile' + (primary ? ' bc-summary-tile--primary' : '') }, [
				C.createElement('div', { class: 'bc-summary-tile__label', text: label }),
				C.createElement('div', { class: 'bc-summary-tile__value', text: value }),
			]));
		});
	}

	function renderDashLedgerRows(tbody, rows, yearMonth) {
		tbody.replaceChildren();
		if (!rows.length) {
			tbody.appendChild(C.createElement('tr', null, [
				C.createElement('td', { attrs: { colspan: '3' }, class: 'bc-loading', text: t('budgetcheck', 'No transactions this month.') }),
			]));
			return;
		}
		rows.forEach((row) => {
			const tr = C.createElement('tr');
			tr.appendChild(C.createElement('td', {
				text: Dates.formatDisplayDate(row.date, Ws.htmlLang),
				attrs: { 'data-cell': t('budgetcheck', 'Date') },
			}));
			const titleParts = [row.title || ('#' + row.id)];
			if (row.isSpecial) {
				titleParts.push('(' + t('budgetcheck', 'Special') + ')');
			}
			tr.appendChild(C.createElement('td', {
				text: titleParts.join(' '),
				attrs: { 'data-cell': t('budgetcheck', 'Title') },
			}));
			const amountClass = 'bc-table__col--num ' + (row.direction === 'income' ? 'bc-tx-amount--income' : 'bc-tx-amount--expense');
			const directionPrefix = row.direction === 'income' ? t('budgetcheck', 'Income:') : t('budgetcheck', 'Expense:');
			const amountText = (row.direction === 'income' ? '+' : '−') + ' ' + Money.formatEnvelope(row.amount, Ws.htmlLang);
			tr.appendChild(C.createElement('td', { class: amountClass, attrs: { 'data-cell': t('budgetcheck', 'Amount') } }, [
				C.createElement('span', { class: 'bc-sr-only', text: directionPrefix + ' ' }),
				document.createTextNode(amountText),
			]));
			tbody.appendChild(tr);
		});
	}

	async function loadRecent() {
		const list = document.querySelector('[data-bc-recent-list]');
		if (!list) return;
		list.setAttribute('aria-busy', 'true');
		try {
			const data = await Api.get('/apps/budgetcheck/api/transactions', {
				workspaceId: ws.id,
				limit: 8,
				offset: 0,
				to: Dates.isoDate(new Date()),
			});
			const items = data.items || [];
			list.replaceChildren();
			if (items.length === 0) {
				list.appendChild(C.createElement('li', { class: 'bc-tx-list__item' }, [
					C.createElement('div', { class: 'bc-tx-list__title', text: t('budgetcheck', 'No transactions yet.') }),
					C.createElement('div', { class: 'bc-tx-list__meta', text: t('budgetcheck', 'Use the transactions screen to add your first entry.') }),
				]));
				return;
			}
			items.forEach((tx) => list.appendChild(renderTxListItem(tx)));
		} catch (err) {
			Msg.handleApiError(err);
			list.replaceChildren(C.createElement('li', { class: 'bc-tx-list__item' }, [loadErrorCallout(
				t('budgetcheck', 'Could not load transactions.'),
				() => loadRecent()
			)]));
		} finally {
			list.setAttribute('aria-busy', 'false');
		}
	}

	function renderTxListItem(tx) {
		const TxList = (window.BudgetCheck && window.BudgetCheck.get)
			? window.BudgetCheck.get('TransactionList')
			: window.BudgetCheckTransactionList;
		const meta = TxList
			? TxList.recentListMeta(tx, Ws.htmlLang)
			: { text: Dates.formatDisplayDate(tx.bookingDate, Ws.htmlLang), fullNote: null };
		const metaAttrs = meta.fullNote ? { title: meta.fullNote } : {};
		const directionPrefix = tx.direction === 'income' ? t('budgetcheck', 'Income:') : t('budgetcheck', 'Expense:');
		const amount = Money.formatEnvelope(tx.amount, Ws.htmlLang);
		const metaParts = [meta.text];
		if (tx.entryAmountBasis === 'gross') metaParts.push(t('budgetcheck', 'Gross'));
		if (tx.entryAmountBasis === 'net') metaParts.push(t('budgetcheck', 'Net'));
		if (Number.isInteger(tx.vatRateBp)) metaParts.push(window.BudgetCheckL10n.t('VAT {rate}%', { rate: (tx.vatRateBp / 100).toString() }));
		const leftCol = C.createElement('div', null, [
			C.createElement('div', { class: 'bc-tx-list__title', text: tx.title }),
			C.createElement('div', { class: 'bc-tx-list__meta', attrs: metaAttrs, text: metaParts.join(' · ') }),
		]);
		if (TxList && typeof TxList.hasReceipts === 'function' && TxList.hasReceipts(tx)) {
			leftCol.appendChild(C.createElement('div', {
				class: 'bc-tx-list__receipt',
				text: TxList.receiptLabel(tx),
			}));
		}
		if (tx.entryAmountBasis && tx.entryAmountBasis !== 'simple' && tx.net && tx.vat && tx.gross) {
			leftCol.appendChild(C.createElement('div', {
				class: 'bc-tx-list__meta',
				text: t('budgetcheck', 'Net {net} · VAT {vat} · Gross {gross}')
					.replace('{net}', Money.formatEnvelope(tx.net, Ws.htmlLang))
					.replace('{vat}', Money.formatEnvelope(tx.vat, Ws.htmlLang))
					.replace('{gross}', Money.formatEnvelope(tx.gross, Ws.htmlLang)),
			}));
		}
		return C.createElement('li', { class: 'bc-tx-list__item', attrs: { 'data-bc-tx-id': String(tx.id) } }, [
			leftCol,
			C.createElement('div', {
				class: 'bc-tx-list__amount ' + (tx.direction === 'income' ? 'bc-tx-amount--income' : 'bc-tx-amount--expense'),
			}, [
				C.createElement('span', { class: 'bc-sr-only', text: directionPrefix + ' ' }),
				document.createTextNode((tx.direction === 'income' ? '+' : '−') + ' ' + amount),
			]),
		]);
	}

	function renderSummaryGrid(grid, summary) {
		if (isHousehold) {
			lastSummary = summary;
			if (!C || typeof C.renderHouseholdSummaryTiles !== 'function') return;
			C.renderHouseholdSummaryTiles(grid, summary, Ws.htmlLang, { includeSpecials });
			return;
		}
		grid.replaceChildren();
		const totals = summary.totals || {};
		const tiles = [];
		tiles.push(makeTile(t('budgetcheck', 'Income'), totals.income));
		tiles.push(makeTile(t('budgetcheck', 'Expenses'), totals.expense));
		tiles.push(makeTile(t('budgetcheck', 'Net result'), totals.netResult, { primary: true }));
		if (totals.tax && totals.taxBasis) {
			tiles.push(makeTile(t('budgetcheck', 'Tax net total'), totals.tax.net));
			tiles.push(makeTile(t('budgetcheck', 'Tax VAT total'), totals.tax.vat));
			tiles.push(makeTile(
				t('budgetcheck', 'Tax gross total'),
				totals.tax.gross,
				{ hint: t('budgetcheck', 'Budget basis: {basis}').replace('{basis}', totals.taxBasis === 'net' ? t('budgetcheck', 'Net') : t('budgetcheck', 'Gross')) }
			));
		}
		if (summary.allTime && summary.allTime.cap) {
			tiles.push(makeTile(t('budgetcheck', 'Cap'), summary.allTime.cap, { hint: t('budgetcheck', 'Project total cap') }));
			tiles.push(makeTile(t('budgetcheck', 'Spent so far'), summary.allTime.expense));
			tiles.push(makeTile(t('budgetcheck', 'Remaining headroom'), summary.allTime.remainingHeadroom, { primary: true }));
		}
		tiles.forEach((node) => grid.appendChild(node));
	}

	function makeTile(label, env, opts) {
		const o = opts || {};
		return C.createElement('div', { class: 'bc-summary-tile' + (o.primary ? ' bc-summary-tile--primary' : '') }, [
			C.createElement('div', { class: 'bc-summary-tile__label', text: label }),
			C.createElement('div', { class: 'bc-summary-tile__value' }, C.moneyTileValue(env, Ws.htmlLang)),
			o.hint ? C.createElement('div', { class: 'bc-summary-tile__hint', text: o.hint }) : null,
		]);
	}

	function formatSummaryPeriod(summary) {
		if (isHousehold) {
			return Dates.formatYearMonth(summary.yearMonth, Ws.htmlLang);
		}
		const win = summary.window || {};
		if (!win.from || !win.to) return '';
		return Dates.formatDisplayDate(win.from, Ws.htmlLang) + ' – ' + Dates.formatDisplayDate(win.to, Ws.htmlLang);
	}

	function renderWarnings(section, list, warnings) {
		C.renderWarningsList(section, list, warnings, Ws);
	}

	function boot(deps) {
		Api = deps.Api;
		Msg = deps.Messaging;
		C = deps.Components;
		Money = deps.Money;
		Dates = deps.Dates;
		Ws = deps.Workspace;
		SpecialsView = deps.SpecialsView || null;
		dashState.yearMonth = initialYearMonth();
		initDashboard();
	}

	if (!window.BudgetCheck || typeof window.BudgetCheck.onReady !== 'function') {
		return;
	}
	window.BudgetCheck.onReady(boot, {
		required: ['Api', 'Messaging', 'Components', 'Money', 'Dates', 'Workspace'],
		optional: ['SpecialsView', 'TransactionEditor', 'TransactionList', 'HouseholdPeriod'],
	});

})();
