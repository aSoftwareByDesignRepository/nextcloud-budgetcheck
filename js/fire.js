(function () {
	'use strict';

	/**
	 * FIRE area (spec: planning/features/budgetcheck/fire-planning-model-2026-12-21).
	 * The page is server-rendered; this module owns only the plan editor:
	 * add/remove lines and one save through the workspace PUT (the single
	 * writer of FIRE settings). Deps are live-read in boot(), never snapped
	 * at IIFE time.
	 */

	/** @type {any} */
	let Api;
	/** @type {any} */
	let Msg;
	/** @type {any} */
	let Money;
	/** @type {any} */
	let Ws;
	/** @type {any} */
	let L10n;

	/** Shared translate helper: collapses the catalogs' vsprintf `%%`. */
	function t(text, vars) {
		return L10n.t(text, vars);
	}

	function currencyDecimals() {
		if (Ws && Ws.workspace && typeof Ws.workspace.currencyDecimals === 'number') {
			return Ws.workspace.currencyDecimals;
		}
		return (Ws && Ws.workspace && Ws.workspace.currencyCode === 'JPY') ? 0 : 2;
	}

	function wirePlanForm(form) {
		const list = form.querySelector('[data-bc-fire-lines]');
		const template = document.querySelector('[data-bc-fire-line-template]');
		const addButton = form.querySelector('[data-bc-fire-add-line]');
		const maxLines = 20;

		const rowCount = () => (list ? list.querySelectorAll('[data-bc-fire-line]').length : 0);

		/** Clone the translated row template; null when the cap is hit. */
		const addRow = (labelText) => {
			if (!list || !template) return null;
			if (rowCount() >= maxLines) {
				Msg.announce(t('Too many plan lines - use at most 20.'), 'error');
				return null;
			}
			list.appendChild(template.content.cloneNode(true));
			const row = list.lastElementChild;
			const label = row && row.querySelector('[data-bc-line-label]');
			if (label && labelText) label.value = labelText;
			return row;
		};

		if (list && template && addButton) {
			addButton.addEventListener('click', () => {
				const row = addRow();
				const first = row && row.querySelector('[data-bc-line-label]');
				if (first) first.focus();
			});
			form.querySelectorAll('[data-bc-fire-preset]').forEach((button) => {
				button.addEventListener('click', () => {
					const row = addRow(button.getAttribute('data-bc-fire-preset') || button.textContent.trim());
					const amount = row && row.querySelector('[data-bc-line-amount]');
					if (amount) amount.focus();
				});
			});
			list.addEventListener('click', (event) => {
				const remove = event.target && event.target.closest
					? event.target.closest('[data-bc-line-remove]')
					: null;
				if (!remove) return;
				const row = remove.closest('[data-bc-fire-line]');
				if (row) row.remove();
			});
		}

		// Row-scoped inline error (AC-06.3): aria-invalid + .bc-field-error on
		// the offending row only, never on every line sharing data-field.
		const clearRowError = (row) => {
			const input = row.querySelector('[data-bc-line-amount]');
			const error = row.querySelector('[data-bc-line-error]');
			if (input) input.removeAttribute('aria-invalid');
			if (error) {
				error.hidden = true;
				error.textContent = '';
			}
		};
		const showRowError = (row, input, message) => {
			if (input) {
				input.setAttribute('aria-invalid', 'true');
				input.focus();
			}
			const error = row.querySelector('[data-bc-line-error]');
			if (error) {
				error.hidden = false;
				error.textContent = message;
			}
			Msg.announce(message, 'error');
		};
		if (list) {
			list.addEventListener('input', (event) => {
				const row = event.target && event.target.closest
					? event.target.closest('[data-bc-fire-line]')
					: null;
				if (row) clearRowError(row);
			});
		}

		// Money.parseHuman is positive-only by contract; plan lines may be
		// negative ("commute ends"), so the sign is peeled off and reapplied
		// here instead of forking the parser.
		const readMoney = (input, allowNegative) => {
			const raw = String(input && input.value || '').trim();
			if (raw === '') return { empty: true, minor: null };
			const negative = allowNegative && raw.startsWith('-');
			let minor = null;
			try {
				minor = Money.parseHuman(negative ? raw.slice(1) : raw, currencyDecimals());
			} catch (_) {
				minor = null;
			}
			return { empty: false, minor: minor === null ? null : (negative ? -minor : minor) };
		};

		const incomeInput = form.querySelector('[name="fireSecureIncomeMonthly"]');
		const yearsInput = form.querySelector('[name="fireSecureIncomeStartsYears"]');
		const startsHint = form.querySelector('[data-bc-fire-starts-hint]');
		const syncStartsHint = () => {
			if (!startsHint) return;
			const hasIncome = String(incomeInput && incomeInput.value || '').trim() !== '';
			const hasYears = String(yearsInput && yearsInput.value || '').trim() !== '';
			startsHint.hidden = hasIncome || !hasYears;
		};
		if (incomeInput) incomeInput.addEventListener('input', syncStartsHint);
		if (yearsInput) yearsInput.addEventListener('input', syncStartsHint);
		syncStartsHint();

		form.addEventListener('submit', async (event) => {
			event.preventDefault();
			if (!Ws || !Ws.canManage || !Ws.workspace) return;

			const payload = {};
			const lines = [];
			const rows = form.querySelectorAll('[data-bc-fire-line]');
			for (const row of rows) {
				const labelInput = row.querySelector('[data-bc-line-label]');
				const amountInput = row.querySelector('[data-bc-line-amount]');
				const label = String(labelInput && labelInput.value || '').trim();
				const amount = readMoney(amountInput, true);
				// A completely empty row is not an error - it is ignored.
				if (label === '' && amount.empty) continue;
				if (label === '' || label.length > 80) {
					showRowError(row, labelInput, t('Each plan line needs a name of 1 to 80 characters.'));
					return;
				}
				if (amount.empty || amount.minor === null) {
					showRowError(row, amountInput, t('Each plan line needs a whole amount.'));
					return;
				}
				lines.push({ label, amountMinor: amount.minor });
			}
			payload.fireRetirementLines = lines;

			const income = readMoney(incomeInput, false);
			if (!income.empty && (income.minor === null || income.minor < 0)) {
				Msg.fieldError('fireSecureIncomeMonthlyMinor', t('Secure income must be a whole amount of zero or more.'));
				if (incomeInput) incomeInput.focus();
				return;
			}
			payload.fireSecureIncomeMonthlyMinor = income.empty ? null : income.minor;

			const yearsRaw = String(yearsInput && yearsInput.value || '').trim();
			if (yearsRaw === '') {
				payload.fireSecureIncomeStartsYears = null;
			} else if (!/^\d+$/.test(yearsRaw) || Number(yearsRaw) > 60) {
				Msg.fieldError('fireSecureIncomeStartsYears', t('Secure income start must be between 0 and 60 years.'));
				if (yearsInput) yearsInput.focus();
				return;
			} else {
				payload.fireSecureIncomeStartsYears = Number(yearsRaw);
			}

			const inflationInput = form.querySelector('[name="fireInflationPercent"]');
			const inflationBp = Money.parsePercentBp(inflationInput && inflationInput.value);
			if (inflationBp === null || inflationBp < 0 || inflationBp > 1000) {
				Msg.fieldError('fireInflationBp', t('Inflation must be between 0%% and 10%%.'));
				if (inflationInput) inflationInput.focus();
				return;
			}
			payload.fireInflationBp = inflationBp;

			const submit = form.querySelector('button[type="submit"]');
			if (submit) submit.disabled = true;
			try {
				await Api.put('/apps/budgetcheck/api/workspaces/' + Ws.workspace.id, payload);
				Msg.announce(t('Plan saved.'), 'success');
				window.setTimeout(() => window.location.reload(), 600);
			} catch (err) {
				if (submit) submit.disabled = false;
				Msg.handleApiError(err);
			}
		});
	}

	function wireEditShortcut() {
		const link = document.querySelector('[data-bc-fire-edit]');
		const editor = document.querySelector('[data-bc-fire-plan]');
		if (!link || !editor) return;
		link.addEventListener('click', (event) => {
			event.preventDefault();
			editor.open = true;
			const reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
			editor.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'start' });
			const first = editor.querySelector('summary');
			if (first) first.focus({ preventScroll: true });
		});
	}

	function boot(deps) {
		Api = deps.Api;
		Msg = deps.Messaging;
		Money = deps.Money;
		Ws = deps.Workspace;
		L10n = deps.L10n;
		const form = document.querySelector('[data-bc-fire-plan-form]');
		if (form) wirePlanForm(form);
		wireEditShortcut();
	}

	if (!window.BudgetCheck || typeof window.BudgetCheck.onReady !== 'function') {
		return;
	}
	window.BudgetCheck.onReady(boot, {
		required: ['Api', 'Messaging', 'Money', 'Workspace', 'L10n'],
	});
})();
