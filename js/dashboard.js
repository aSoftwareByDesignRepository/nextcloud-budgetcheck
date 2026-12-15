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
	}

	function insightBody(name) {
		return document.querySelector('[data-bc-insight-' + name + ']');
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
		const rows = [
			[t('budgetcheck', 'So far'), fmt(fc.mtd && fc.mtd.expense)],
			[t('budgetcheck', 'Projected month end'), fmt(fc.projected && fc.projected.expense)],
			[t('budgetcheck', 'Budget used (projected)'), fc.budget && fc.budget.projectedConsumptionRatio !== null && fc.budget.projectedConsumptionRatio !== undefined
				? Math.round(fc.budget.projectedConsumptionRatio * 100) + '%'
				: t('budgetcheck', 'No budget planned')],
		];
		body.replaceChildren(...rows.map(([k, v]) => C.createElement('p', { class: 'bc-insight__row' }, [
			C.createElement('span', { class: 'bc-insight__k', text: k }),
			C.createElement('strong', { class: 'bc-insight__v', text: v }),
		])));
		body.appendChild(C.createElement('p', {
			class: 'bc-field__hint',
			text: t('budgetcheck', 'A projection, not a promise: month-to-date pace plus scheduled recurring bookings.'),
		}));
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
		const list = C.createElement('ol', { class: 'bc-insight__list' });
		payees.forEach((p) => {
			list.appendChild(C.createElement('li', { class: 'bc-insight__row' }, [
				C.createElement('span', { class: 'bc-insight__k', text: p.name }),
				C.createElement('strong', {
					class: 'bc-insight__v',
					text: ((p.total && typeof p.total === 'object') ? Money.formatEnvelope(p.total, Ws.htmlLang) : '—')
						+ (p.shareRatio !== undefined ? ' · ' + Math.round(p.shareRatio * 100) + '%' : ''),
				}),
			]));
		});
		body.replaceChildren(list);
		article.hidden = false;
		return true;
	}

	// FIRE card (spec: fire-mode-2026-12-10): opt-in gimmick. Disabled mode
	// hides the article entirely (NN-03); honest states never fake a number.
	function renderFire(fire) {
		const body = insightBody('fire');
		const article = document.querySelector('[data-bc-insight="fire"]');
		if (!body || !article) return false;
		if (!fire || !fire.enabled) {
			article.hidden = true;
			return false;
		}
		article.hidden = false;
		const fmt = (env) => (env && typeof env === 'object' ? Money.formatEnvelope(env, Ws.htmlLang) : '—');
		const row = (k, v) => C.createElement('p', { class: 'bc-insight__row' }, [
			C.createElement('span', { class: 'bc-insight__k', text: k }),
			C.createElement('strong', { class: 'bc-insight__v', text: v }),
		]);
		const hint = (text) => C.createElement('p', { class: 'bc-field__hint', text });
		const nodes = [];

		if (fire.status === 'no_data') {
			nodes.push(hint(t('budgetcheck', 'Not enough spending recorded yet. Log expenses for a few months — or set your own FIRE number in the FIRE settings.')));
			body.replaceChildren(...nodes);
			return true;
		}

		nodes.push(C.createElement('p', { class: 'bc-fire__number', text: fmt(fire.fireNumber) }));
		nodes.push(hint(fire.fireNumberSource === 'yours'
			? t('budgetcheck', 'Your own FIRE number — the target you set yourself.')
			: t('budgetcheck', 'Your FIRE number: annual spending ÷ withdrawal rate. From then on, spending is covered by withdrawals.')));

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
					'aria-valuetext': capped + '%',
				},
			}, [
				C.createElement('span', { class: 'bc-fire__fill', attrs: { 'aria-hidden': 'true' } }),
			]);
			const fill = track.firstElementChild;
			if (fill) fill.style.width = capped + '%';
			nodes.push(row(t('budgetcheck', 'Already invested'), pct + '%'));
			nodes.push(track);
		} else {
			nodes.push(hint(t('budgetcheck', 'Add what you have already invested in the FIRE settings to see your progress.')));
		}

		if (fire.status === 'reached') {
			nodes.push(C.createElement('p', {
				class: 'bc-fire__years',
				text: t('budgetcheck', 'You have reached your FIRE number. Congratulations — your goal is within your invested amount.'),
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

		nodes.push(row(
			fire.annualSpendingSource === 'override'
				? t('budgetcheck', 'Annual spending (your setting)')
				: t('budgetcheck', 'Annual spending (last 12 months)'),
			fmt(fire.annualSpending),
		));
		if (fire.fireNumberSource === 'yours' && fire.calculatedFireNumber && fire.calculatedFireNumber.minor > 0) {
			nodes.push(row(t('budgetcheck', 'Calculated from spending'), fmt(fire.calculatedFireNumber)));
		}
		nodes.push(row(t('budgetcheck', 'You save per month'), fmt(fire.monthlySavings)));
		if (fire.savingsRateRatio !== null && fire.savingsRateRatio !== undefined) {
			nodes.push(row(t('budgetcheck', 'Savings rate'), Math.round(fire.savingsRateRatio * 100) + '%'));
		}
		if (fire.variants && fire.variants.lean) {
			nodes.push(row(t('budgetcheck', 'Lean FIRE (70% of spending)'), fmt(fire.variants.lean.fireNumber)));
		}
		if (fire.variants && fire.variants.fat) {
			nodes.push(row(t('budgetcheck', 'Fat FIRE (130% of spending)'), fmt(fire.variants.fat.fireNumber)));
		}
		if (fire.variants && fire.variants.coast && fire.variants.coast.fireNumber) {
			const horizon = fire.variants.coast.horizonYears;
			const coastLabel = horizon !== null && horizon !== undefined
				? t('budgetcheck', 'Coast FIRE in {years} years').replace('{years}', String(horizon))
				: t('budgetcheck', 'Coast FIRE');
			nodes.push(row(coastLabel, fmt(fire.variants.coast.fireNumber)));
			if (fire.variants.coast.progressRatio !== null && fire.variants.coast.progressRatio !== undefined) {
				nodes.push(row(t('budgetcheck', 'Coast progress'), Math.round(fire.variants.coast.progressRatio * 100) + '%'));
			}
		}
		// Tracker history (spec fire-tracker-mobile): recorded snapshots only.
		// Change is split into booked savings transfers vs growth after them —
		// deposits never pose as returns (NN-FT-04).
		const history = Array.isArray(fire.history) ? fire.history : [];
		if (history.length > 0) {
			const fmtDate = (iso) => {
				const d = new Date(String(iso) + 'T12:00:00');
				return Number.isNaN(d.getTime())
					? String(iso)
					: new Intl.DateTimeFormat(Ws.htmlLang || 'en', { dateStyle: 'medium' }).format(d);
			};
			const signed = (env) => (env && typeof env === 'object' && Number(env.minor) < 0 ? fmt(env) : '+' + fmt(env));
			nodes.push(hint(t('budgetcheck', 'Recorded progress')));
			history.slice(-3).reverse().forEach((snap) => {
				const progress = snap.progressRatio !== null && snap.progressRatio !== undefined
					? ' · ' + Math.round(snap.progressRatio * 100) + '%'
					: '';
				nodes.push(row(fmtDate(snap.recordedAt), fmt(snap.invested) + progress));
			});
			const change = fire.changeSinceFirst;
			if (change && history.length >= 2) {
				nodes.push(hint(t('budgetcheck', '{amount} since {date}')
					.replace('{amount}', signed(change.change))
					.replace('{date}', fmtDate(change.from))));
				nodes.push(hint(t('budgetcheck', '{amount} after booked savings transfers ({contributions} paid in)')
					.replace('{amount}', signed(change.growth))
					.replace('{contributions}', fmt(change.contributions))));
			}
		} else if (fire.investedSet) {
			nodes.push(hint(t('budgetcheck', 'History starts with your next saved invested amount.')));
		}
		if (fire.excludedCategoryCount > 0) {
			const excludedText = fire.excludedCategoryCount === 1
				? t('budgetcheck', 'Excludes {amount} in one non-living-cost category.')
				: t('budgetcheck', 'Excludes {amount} in {count} non-living-cost categories.');
			nodes.push(hint(excludedText
				.replace('{amount}', fmt(fire.excludedSpending))
				.replace('{count}', String(fire.excludedCategoryCount))));
		}
		nodes.push(hint(t('budgetcheck', 'An estimate for motivation, not financial advice. Assumptions live in the FIRE settings.')));
		if (Ws.canManage) {
			// Deep-link straight to the FIRE settings page when the catalog
			// emitted its URL (household); fall back to the generic settings
			// landing only where it did not.
			const fireSettingsUrl = Ws.urls?.settingsSections?.fire || '';
			nodes.push(C.createElement('a', {
				class: 'bc-inline-link',
				href: fireSettingsUrl || '#',
				attrs: fireSettingsUrl ? {} : { 'data-bc-link': 'settings' },
				text: t('budgetcheck', 'Adjust FIRE settings'),
			}));
		}
		body.replaceChildren(...nodes);
		return true;
	}

	function renderTrendSelect(categories) {
		const body = insightBody('trend');
		const article = document.querySelector('[data-bc-insight="trend"]');
		const select = body && body.querySelector('[data-bc-insight-cat-select]');
		if (!body || !article || !select) return false;
		const expenses = (categories || []).filter((c) => c.isActive && c.type === 'expense');
		if (expenses.length === 0) {
			article.hidden = true;
			return false;
		}
		if (select.options.length === 0) {
			expenses.forEach((c) => select.appendChild(C.createElement('option', { value: String(c.id), text: c.name })));
			// NH-04: optional A-vs-B overlay — a second "compare with" select
			// keeps the chart readable (one extra colour, not N).
			const cmp = C.createElement('select', {
				class: 'bc-input bc-insight-compare',
				attrs: { 'data-bc-insight-compare-select': '', 'aria-label': t('budgetcheck', 'Compare with') },
			});
			cmp.appendChild(C.createElement('option', { value: '', text: t('budgetcheck', 'No comparison') }));
			expenses.forEach((c) => cmp.appendChild(C.createElement('option', { value: String(c.id), text: c.name })));
			select.insertAdjacentElement('afterend', cmp);
			const reload = () => loadTrend(Number(select.value), Number(cmp.value) || null);
			select.addEventListener('change', reload);
			cmp.addEventListener('change', reload);
		}
		const cmpSel = body.querySelector('[data-bc-insight-compare-select]');
		loadTrend(Number(select.value) || expenses[0].id, Number(cmpSel && cmpSel.value) || null);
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
	 * CSS/DOM bars only (NN-03 of the analytics spec — no chart library). The
	 * numbers are the semantic content; bars are aria-hidden decoration.
	 */
	function renderTrendChart(host, series, compareSeries) {
		host.replaceChildren();
		if (!series.length && !(compareSeries && compareSeries.length)) {
			host.appendChild(C.createElement('p', { class: 'bc-field__hint', text: t('budgetcheck', 'No bookings in this category yet.') }));
			return;
		}
		const sumOf = (s) => ((s && s.actual && s.actual.minor) || 0) + ((s && s.specials && s.specials.minor) || 0);
		const max = Math.max(
			1,
			...series.map(sumOf),
			...(compareSeries || []).map(sumOf),
		);
		const byMonth = {};
		(compareSeries || []).forEach((s) => { byMonth[s.yearMonth] = s; });
		// div + role="list"/"listitem": same AT semantics as ul/li but stays
		// marker-free by design — a bare <ul> trips the rendered-surface
		// contract's list-marker rule.
		const ul = C.createElement('div', { class: 'bc-trend-bars', attrs: { role: 'list' } });
		series.forEach((s) => {
			const total = sumOf(s);
			const pct = Math.round((total / max) * 100);
			const li = C.createElement('div', { class: 'bc-trend-bars__item', attrs: { role: 'listitem' } });
			const bar = C.createElement('span', {
				class: 'bc-trend-bars__bar' + (total === 0 ? ' bc-trend-bars__bar--empty' : ''),
				attrs: { 'aria-hidden': 'true' },
			});
			bar.style.height = Math.max(total === 0 ? 2 : 6, pct) + '%';
			li.appendChild(bar);
			const other = compareSeries ? byMonth[s.yearMonth] : null;
			if (compareSeries) {
				const otherTotal = other ? sumOf(other) : 0;
				const barB = C.createElement('span', {
					class: 'bc-trend-bars__bar bc-trend-bars__bar--compare' + (otherTotal === 0 ? ' bc-trend-bars__bar--empty' : ''),
					attrs: { 'aria-hidden': 'true' },
				});
				barB.style.height = Math.max(otherTotal === 0 ? 2 : 6, Math.round((otherTotal / max) * 100)) + '%';
				li.appendChild(barB);
			}
			const val = C.createElement('span', {
				class: 'bc-trend-bars__val',
				text: compareSeries
					? (((s.actual && typeof s.actual === 'object') ? Money.formatEnvelope(s.actual, Ws.htmlLang) : '—')
						+ ' / ' + ((other && other.actual && typeof other.actual === 'object') ? Money.formatEnvelope(other.actual, Ws.htmlLang) : '—'))
					: ((s.actual && typeof s.actual === 'object') ? Money.formatEnvelope(s.actual, Ws.htmlLang) : '—'),
			});
			const label = C.createElement('span', {
				class: 'bc-trend-bars__label',
				text: String(s.yearMonth).slice(5),
			});
			li.appendChild(val);
			li.appendChild(label);
			ul.appendChild(li);
		});
		host.appendChild(ul);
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
