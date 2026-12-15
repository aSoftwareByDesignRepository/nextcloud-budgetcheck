(function () {
	'use strict';

	/** @type {any} */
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
	/** @type {any} */
	let EntityPicker;
	/** @type {any} */
	let CatalogPickers;


	let capabilities = null;
	let workspaceTimezonePicker = null;
	let workspaceCurrencyPicker = null;
	const budgetDefaultsState = {
		dirty: new Map(),
	};

	function pageInit() {
		const Legacy = window.BudgetCheckWorkspaceSettingsLegacyRedirect;
		if (Legacy && typeof Legacy.resolve === 'function') {
			const redirectUrl = Legacy.resolve(document, window.location);
			if (redirectUrl) {
				window.location.replace(redirectUrl);
				return;
			}
		}
		bootstrap();
	}

	function activeSettingsSection() {
		const root = document.getElementById('app-content');
		return root && typeof root.getAttribute === 'function'
			? String(root.getAttribute('data-bc-settings-section') || '')
			: '';
	}

	async function bootstrap() {
		if (!Ws || typeof Ws !== 'object') return;
		const section = activeSettingsSection();

		if (section === 'workspace') {
			const needsCaps = document.querySelector('[data-bc-timezone-picker]')
				|| document.querySelector('[data-bc-currency-picker]');
			if (needsCaps) {
				try {
					const data = await Api.get('/apps/budgetcheck/api/workspaces');
					capabilities = data.capabilities || {};
				} catch (err) {
					Msg.handleApiError(err);
				}
			}
			await initWorkspaceCatalogPickers();
			hydrateWorkspaceForm();
			wireWorkspaceForm();
			return;
		}

		if (section === 'tax') {
			hydrateTaxForm();
			wireTaxForm();
			wireVatPresetUi();
			return;
		}

		if (section === 'fire') {
			hydrateFireForm();
			wireFireForm();
			return;
		}

		if (section === 'planning-view') {
			await initSummaryViewPreferences();
			return;
		}

		if (section === 'categories') {
			if (Ws.workspace) {
				loadCategories();
			}
			return;
		}

		if (section === 'payees') {
			if (Ws.workspace) {
				loadPayees();
			}
			return;
		}

		if (section === 'categorization-rules') {
			if (Ws.workspace && Ws.canManage) {
				loadCatRules();
			}
			return;
		}

		if (section === 'notifications') {
			if (Ws.workspace) {
				loadAlertPrefs();
				wireAlertPrefsForm();
			}
			return;
		}

		if (section === 'alerts') {
			if (Ws.workspace) {
				loadAlertLog();
			}
			return;
		}

		if (section === 'budget-defaults') {
			if (Ws.canManage) {
				loadBudgetDefaults();
			}
			return;
		}

		if (section === 'booking-statuses') {
			if (Ws.workspace && Ws.workspace.type === 'project') {
				loadBookingStatuses();
			}
			return;
		}

		if (section === 'members') {
			if (Ws.canManage) {
				syncPrivateMembersUi();
				loadMembers();
				initMemberInvite();
				initGroupInvite();
			}
			return;
		}

		if (section === 'recurring') {
			if (Ws.canContribute || Ws.canManage) {
				loadRecurring();
			}
			return;
		}

		if (section === 'help') {
			wireHelpPanels();
			return;
		}

		// Unknown / empty section attribute: fail closed (no blanket mega-page boot).
	}

	function syncPrivateMembersUi() {
		const isPrivate = String(Ws.workspace?.privacyMode || 'standard') === 'private';
		const panel = document.querySelector('[data-bc-group-invite]');
		const blocked = document.querySelector('[data-bc-private-groups-blocked]');
		if (blocked) {
			blocked.hidden = !isPrivate;
		}
		if (!panel) {
			return;
		}
		panel.querySelectorAll('input, select, button').forEach((el) => {
			if (el.closest('[data-bc-private-groups-blocked]')) {
				return;
			}
			el.disabled = isPrivate;
			if (isPrivate) {
				el.setAttribute('aria-disabled', 'true');
			} else {
				el.removeAttribute('aria-disabled');
			}
		});
		if (isPrivate) {
			panel.setAttribute('aria-disabled', 'true');
			panel.classList.add('is-private-locked');
		} else {
			panel.removeAttribute('aria-disabled');
			panel.classList.remove('is-private-locked');
		}
	}

	function workspaceBudgetDecimals() {
		return typeof Ws.workspace?.currencyDecimals === 'number'
			? Ws.workspace.currencyDecimals
			: (Ws.workspace?.currencyCode === 'JPY' ? 0 : 2);
	}

	async function initSummaryViewPreferences() {
		if (!Ws.workspace || Ws.workspace.type !== 'household' || !SpecialsView) {
			return;
		}
		const host = document.querySelector('[data-bc-summary-view-prefs]');
		if (!host) {
			return;
		}
		try {
			await SpecialsView.migrateLegacyLocalStorage(Ws.workspace.id);
		} catch (_) {
			/* best effort */
		}
		SpecialsView.mountToggle(host, {
			workspaceId: Ws.workspace.id,
			alwaysShow: true,
			inputId: 'bc-include-specials-pref',
		});
	}

	async function loadBudgetDefaults() {
		if (!Ws.workspace || Ws.workspace.type !== 'household') return;
		const tbody = document.querySelector('[data-bc-budget-default-rows]');
		if (!tbody) return;
		try {
			const [catData, defaultsData] = await Promise.all([
				Api.get('/apps/budgetcheck/api/categories', { workspaceId: Ws.workspace.id }),
				Api.get('/apps/budgetcheck/api/budget-defaults', { workspaceId: Ws.workspace.id }),
			]);
			const defaultsMap = new Map();
			(defaultsData.defaults || []).forEach((row) => {
				if (row && row.categoryId) defaultsMap.set(Number(row.categoryId), row);
			});
			const categories = window.BudgetCheckConstants.budgetableCategories(catData.categories || []);
			tbody.replaceChildren();
			if (categories.length === 0) {
				tbody.appendChild(C.createElement('tr', null, [
					C.createElement('td', { attrs: { colspan: '3' }, class: 'bc-loading', text: t('budgetcheck', 'Add income or expense categories first.') }),
				]));
				return;
			}
			const decimals = workspaceBudgetDecimals();
			let lastType = null;
			categories.forEach((cat) => {
				if (cat.type !== lastType) {
					lastType = cat.type;
					const sectionLabel = cat.type === 'income'
						? t('budgetcheck', 'Income')
						: t('budgetcheck', 'Expenses');
					const sectionRow = C.createElement('tr', { class: 'bc-table__section' });
					const th = C.createElement('th', {
						attrs: { colspan: '3', scope: 'colgroup' },
						class: 'bc-table__section-label',
						text: sectionLabel,
					});
					sectionRow.appendChild(th);
					tbody.appendChild(sectionRow);
				}
				const tr = C.createElement('tr');
				tr.appendChild(C.createElement('td', {
					text: cat.name,
					attrs: { 'data-cell': t('budgetcheck', 'Category') },
				}));
				tr.appendChild(C.createElement('td', {
					text: cat.type === 'income' ? t('budgetcheck', 'Income') : t('budgetcheck', 'Expense'),
					attrs: { 'data-cell': t('budgetcheck', 'Direction') },
				}));
				const td = C.createElement('td', {
					class: 'bc-table__col--num',
					attrs: { 'data-cell': t('budgetcheck', 'Default amount') },
				});
				const input = C.createElement('input', {
					type: 'text',
					inputmode: 'decimal',
					class: 'bc-input',
					attrs: { 'aria-label': t('budgetcheck', 'Default amount') + ' ' + cat.name },
				});
				const env = defaultsMap.get(Number(cat.id))?.planned || null;
				input.value = env && typeof env.minor === 'number'
					? (env.minor / Math.pow(10, decimals)).toFixed(decimals).replace('.', ',')
					: '';
				input.addEventListener('input', () => {
					budgetDefaultsState.dirty.set(Number(cat.id), input.value);
					toggleBudgetDefaultsSave(true);
				});
				td.appendChild(input);
				tr.appendChild(td);
				tbody.appendChild(tr);
			});
			wireBudgetDefaultsSave();
			toggleBudgetDefaultsSave(false);
		} catch (err) {
			Msg.handleApiError(err);
		}
	}

	function toggleBudgetDefaultsSave(enabled) {
		document.querySelectorAll('[data-bc-action="save-budget-defaults"]').forEach((btn) => {
			btn.disabled = !enabled;
		});
	}

	function wireBudgetDefaultsSave() {
		document.querySelectorAll('[data-bc-action="save-budget-defaults"]').forEach((btn) => {
			if (btn.dataset.bcBudgetDefaultsWired === '1') return;
			btn.dataset.bcBudgetDefaultsWired = '1';
			btn.addEventListener('click', async () => {
				if (!Ws.workspace || Ws.workspace.type !== 'household') return;
				const rows = [];
				const decimals = workspaceBudgetDecimals();
				try {
					budgetDefaultsState.dirty.forEach((value, categoryId) => {
						const raw = String(value || '').trim();
						if (raw === '') {
							rows.push({ categoryId, plannedMinor: 0 });
						} else {
							rows.push({ categoryId, plannedMinor: Money.parseHuman(raw, decimals) });
						}
					});
				} catch (err) {
					Msg.announce(err.message || t('budgetcheck', 'Amount is not a valid number.'), 'error');
					return;
				}
				if (rows.length === 0) {
					return;
				}
				try {
					await Api.post('/apps/budgetcheck/api/budget-defaults/bulk-upsert', {
						workspaceId: Ws.workspace.id,
						rows,
					});
					Msg.announce(t('budgetcheck', 'Default budgets saved.'), 'success');
					budgetDefaultsState.dirty.clear();
					await loadBudgetDefaults();
				} catch (err) {
					Msg.handleApiError(err);
				}
			});
		});
	}

	function wireHelpPanels() {
		const bridge = document.getElementById('bc-spreadsheet-bridge');
		const panels = document.getElementById('bc-help-panels');
		if (!bridge || !panels) {
			return;
		}
		if (localStorage.getItem('bc_spreadsheet_bridge_hidden') === '1') {
			bridge.remove();
			if (!panels.querySelector('details')) {
				panels.remove();
			}
			return;
		}
		const btn = bridge.querySelector('[data-bc-dismiss-bridge]');
		btn?.addEventListener('click', () => {
			localStorage.setItem('bc_spreadsheet_bridge_hidden', '1');
			bridge.remove();
			if (!panels.querySelector('details')) {
				panels.remove();
			}
		});
	}

	async function initWorkspaceCatalogPickers() {
		if (!CatalogPickers || !capabilities) {
			return;
		}
		const tzRoot = document.querySelector('[data-bc-timezone-picker]');
		const curRoot = document.querySelector('[data-bc-currency-picker]');
		if (tzRoot && capabilities.timezoneCatalog) {
			workspaceTimezonePicker = CatalogPickers.attachTimezone(
				tzRoot,
				capabilities.timezoneCatalog,
				{ defaultTimezone: Ws.workspace?.timezone || capabilities.defaultTimezone },
			);
		}
		if (curRoot && capabilities.currencyCatalog) {
			workspaceCurrencyPicker = CatalogPickers.attachCurrency(
				curRoot,
				capabilities.currencyCatalog,
				{ defaultCurrency: Ws.workspace?.currencyCode || capabilities.defaultCurrency },
			);
		}
	}

	function syncWorkspaceCatalogPickersFromWorkspace() {
		if (workspaceTimezonePicker && Ws.workspace?.timezone) {
			workspaceTimezonePicker.setValue(Ws.workspace.timezone);
		}
		if (workspaceCurrencyPicker && Ws.workspace?.currencyCode) {
			workspaceCurrencyPicker.setValue(Ws.workspace.currencyCode);
		}
	}

	function hydrateWorkspaceForm() {
		if (!Ws.workspace) return;
		const form = document.querySelector('[data-bc-workspace-form]');
		if (!form) return;
		setVal(form, 'name', Ws.workspace.name);
		syncWorkspaceCatalogPickersFromWorkspace();
		setVal(form, 'overspendThresholdMinor', Ws.workspace.overspendThresholdMinor !== null ? String(Ws.workspace.overspendThresholdMinor) : '');
		const privacy = String(Ws.workspace.privacyMode || 'standard');
		form.querySelectorAll('input[name="privacyMode"]').forEach((radio) => {
			radio.checked = radio.value === privacy;
		});
		if (Ws.workspace.type === 'household') {
			const pyFromWs = typeof Ws.workspace.primaryPlanningYear === 'number' ? Ws.workspace.primaryPlanningYear : null;
			const pyFromCreated = Number.parseInt(String(Ws.workspace.createdAt || '').slice(0, 4), 10);
			const py = pyFromWs !== null && pyFromWs >= 1900 && pyFromWs <= 9999
				? pyFromWs
				: (Number.isFinite(pyFromCreated) && pyFromCreated >= 1900 ? pyFromCreated : new Date().getFullYear());
			setVal(form, 'primaryPlanningYear', String(py));
			const cb = form.querySelector('input[name="autoCopyBudgetsFromPreviousMonth"]');
			if (cb) cb.checked = !!Ws.workspace.autoCopyBudgetsFromPreviousMonth;
			const generatePlannedDefault = form.querySelector('input[name="generatePlannedFromBudgetsDefault"]');
			if (generatePlannedDefault) generatePlannedDefault.checked = !!Ws.workspace.generatePlannedFromBudgetsDefault;
			const specialsDefault = form.querySelector('input[name="includeSpecialsInTotalsDefault"]');
			if (specialsDefault) specialsDefault.checked = !!Ws.workspace.includeSpecialsInTotalsDefault;
			hydrateDefaultSavingsUi(form);
		} else {
			setVal(form, 'projectStartDate', Ws.workspace.projectStartDate ? String(Ws.workspace.projectStartDate) : '');
			setVal(form, 'projectEndDate', Ws.workspace.projectEndDate ? String(Ws.workspace.projectEndDate) : '');
			setVal(form, 'billingStartDate', Ws.workspace.billingStartDate ? String(Ws.workspace.billingStartDate) : '');
			setVal(form, 'billingEndDate', Ws.workspace.billingEndDate ? String(Ws.workspace.billingEndDate) : '');
			setVal(
				form,
				'projectTotalCapMinor',
				Ws.workspace.projectTotalCapMinor !== null
					? formatMinorForInput(Ws.workspace.projectTotalCapMinor, workspaceCurrencyDecimals())
					: ''
			);
		}
	}

	function hydrateDefaultSavingsUi(form) {
		const mode = String(Ws.workspace?.defaultSavingsTargetMode || '');
		const percentBp = Ws.workspace?.defaultSavingsTargetPercentBp;
		const minor = Ws.workspace?.defaultSavingsTargetMinor;
		const radios = form.querySelectorAll('input[name="defaultSavingsTargetMode"]');
		radios.forEach((radio) => { radio.checked = radio.value === mode; });
		if (!Array.from(radios).some((radio) => radio.checked)) {
			const none = form.querySelector('input[name="defaultSavingsTargetMode"][value=""]');
			if (none) none.checked = true;
		}
		const percentInput = form.querySelector('input[name="defaultSavingsTargetPercent"]');
		if (percentInput) {
			percentInput.value = typeof percentBp === 'number' ? String(Math.round(percentBp / 100)) : '';
		}
		const amountInput = form.querySelector('input[name="defaultSavingsTargetAmount"]');
		if (amountInput) {
			amountInput.value = typeof minor === 'number'
				? formatMinorForInput(minor, workspaceCurrencyDecimals()).replace('.', ',')
				: '';
		}
		syncDefaultSavingsUi(form);
	}

	function formatPercentBp(bp) {
		return String((Number(bp) / 100).toFixed(2)).replace(/\.?0+$/, '');
	}

	/** Forgiving percent parser: "4", "4,5", "4.5" → basis points; null when invalid. */
	function parsePercentBp(raw) {
		const str = String(raw || '').trim().replace(',', '.');
		if (!/^\d+(?:\.\d{1,2})?$/.test(str)) return null;
		return Math.round(Number.parseFloat(str) * 100);
	}

	/** Own FIRE settings page (fire-settings-block spec): hydrate its form. */
	function hydrateFireForm() {
		if (!Ws.workspace || Ws.workspace.type !== 'household') return;
		const form = document.querySelector('[data-bc-fire-form]');
		if (!form) return;
		hydrateFireUi(form);
	}

	function hydrateFireUi(form) {
		const toggle = form.querySelector('input[name="fireModeEnabled"]');
		if (!toggle) return;
		toggle.checked = !!Ws.workspace?.fireModeEnabled;
		const setPercent = (name, bp) => {
			const input = form.querySelector('input[name="' + name + '"]');
			if (input) input.value = typeof bp === 'number' ? formatPercentBp(bp) : '';
		};
		setPercent('fireWithdrawalRatePercent', Ws.workspace?.fireWithdrawalRateBp);
		setPercent('fireExpectedReturnPercent', Ws.workspace?.fireExpectedReturnBp);
		const setMoney = (name, minor) => {
			const input = form.querySelector('input[name="' + name + '"]');
			if (input) {
				input.value = typeof minor === 'number'
					? formatMinorForInput(minor, workspaceCurrencyDecimals())
					: '';
			}
		};
		setMoney('fireFireNumberAmount', Ws.workspace?.fireNumberOverrideMinor);
		setMoney('fireInvestedAmount', Ws.workspace?.fireInvestedMinor);
		setMoney('fireAnnualSpendingOverrideAmount', Ws.workspace?.fireAnnualSpendingOverrideMinor);
		const coastInput = form.querySelector('input[name="fireCoastHorizonYears"]');
		if (coastInput) {
			coastInput.value = typeof Ws.workspace?.fireCoastHorizonYears === 'number'
				? String(Ws.workspace.fireCoastHorizonYears)
				: '';
		}
		syncFireUi(form);
		void loadFireExcludedCategories(form);
	}

	/**
	 * Earning-cost categories (US-FIRE-6): rendered as one forgiving checkbox
	 * per category. The container only gets data-loaded="1" after a successful
	 * fetch, so submit can refuse to wipe exclusions when loading failed.
	 * Inactive categories stay listed so a stored exclusion never vanishes.
	 */
	async function loadFireExcludedCategories(form) {
		const host = form.querySelector('[data-bc-fire-excluded]');
		if (!host || !Ws.workspace) return;
		try {
			const data = await Api.get('/apps/budgetcheck/api/categories', { workspaceId: Ws.workspace.id, includeInactive: '1' });
			const excluded = new Set((Ws.workspace.fireExcludedCategoryIds || []).map((id) => Number(id)));
			const nodes = (data.categories || []).map((cat) => {
				const input = C.createElement('input', {
					type: 'checkbox',
					name: 'fireExcludedCategoryId',
					value: String(cat.id),
					checked: excluded.has(Number(cat.id)),
				});
				const typeLabel = cat.type === 'income'
					? t('budgetcheck', 'Income')
					: t('budgetcheck', 'Expense');
				return C.createElement('label', { class: 'bc-field bc-field--boolean' }, [
					C.createElement('span', { class: 'bc-boolean-control' }, [
						input,
						C.createElement('span', {
							class: 'bc-boolean-control__text',
							text: cat.name + ' · ' + typeLabel,
						}),
					]),
				]);
			});
			if (nodes.length === 0) {
				nodes.push(C.createElement('p', { class: 'bc-field__hint', text: t('budgetcheck', 'No categories yet.') }));
			}
			host.replaceChildren(...nodes);
			host.dataset.loaded = '1';
		} catch (err) {
			host.replaceChildren(C.createElement('p', {
				class: 'bc-field__hint',
				text: t('budgetcheck', 'Categories could not be loaded. Your saved exclusions stay unchanged.'),
			}));
		}
		syncFireUi(form);
	}

	function syncFireUi(form) {
		const toggle = form.querySelector('input[name="fireModeEnabled"]');
		const fields = form.querySelector('[data-bc-fire-fields]');
		if (!toggle || !fields) return;
		fields.hidden = !toggle.checked;
		fields.querySelectorAll('input').forEach((input) => {
			input.disabled = !toggle.checked || !Ws.canManage;
		});
	}

	function syncDefaultSavingsUi(form) {
		const mode = String(form.querySelector('input[name="defaultSavingsTargetMode"]:checked')?.value || '');
		const percentWrap = form.querySelector('[data-bc-default-savings-percent-wrap]');
		const amountWrap = form.querySelector('[data-bc-default-savings-amount-wrap]');
		const showPercent = mode === 'percentage' || mode === 'hybrid';
		const showAmount = mode === 'absolute' || mode === 'hybrid';
		if (percentWrap) percentWrap.hidden = !showPercent;
		if (amountWrap) amountWrap.hidden = !showAmount;
	}

	function workspaceCurrencyDecimals() {
		return typeof Ws.workspace?.currencyDecimals === 'number'
			? Ws.workspace.currencyDecimals
			: (Ws.workspace?.currencyCode === 'JPY' ? 0 : 2);
	}

	function formatMinorForInput(minor, decimals) {
		const div = Math.pow(10, decimals);
		return (Number(minor) / div).toFixed(decimals);
	}

	function hydrateTaxForm() {
		if (!Ws.workspace) return;
		const form = document.querySelector('[data-bc-tax-form]');
		if (!form) return;
		const enabled = form.querySelector('input[name="taxModeEnabled"]');
		if (enabled) enabled.checked = !!Ws.workspace.taxModeEnabled;
		setVal(form, 'taxBudgetBasis', Ws.workspace.taxBudgetBasis || 'gross');
		const presetSelect = form.querySelector('[data-bc-vat-preset]');
		const customWrap = form.querySelector('[data-bc-vat-custom-wrap]');
		const customInput = form.querySelector('[data-bc-vat-custom]');
		if (!presetSelect || !customWrap || !customInput) return;
		const bp = Ws.workspace.defaultVatRateBp;
		const fixed = Array.from(presetSelect.options).map((o) => o.value).filter((v) => v !== 'custom');
		if (bp === null || bp === undefined) {
			presetSelect.value = '0';
			customWrap.hidden = true;
			customInput.value = '';
		} else if (fixed.includes(String(bp))) {
			presetSelect.value = String(bp);
			customWrap.hidden = true;
			customInput.value = '';
		} else {
			presetSelect.value = 'custom';
			customWrap.hidden = false;
			customInput.value = String(bp);
		}
	}

	function wireVatPresetUi() {
		const form = document.querySelector('[data-bc-tax-form]');
		if (!form) return;
		const enabled = form.querySelector('input[name="taxModeEnabled"]');
		const basis = form.querySelector('select[name="taxBudgetBasis"]');
		const presetSelect = form.querySelector('[data-bc-vat-preset]');
		const customWrap = form.querySelector('[data-bc-vat-custom-wrap]');
		const summary = form.querySelector('[data-bc-tax-preview-summary]');
		if (!presetSelect || !customWrap) return;
		const sync = () => {
			const taxOn = !!enabled?.checked;
			if (basis) basis.disabled = !taxOn || !Ws.canManage;
			presetSelect.disabled = !taxOn || !Ws.canManage;
			customWrap.hidden = !taxOn || presetSelect.value !== 'custom';
			const customInput = customWrap.querySelector('[data-bc-vat-custom]');
			if (customInput) customInput.disabled = customWrap.hidden || !Ws.canManage;
			if (summary) {
				const basisValue = String(basis?.value || 'gross');
				const modeLabel = basisValue === 'net' ? t('budgetcheck', 'Net') : t('budgetcheck', 'Gross');
				summary.textContent = taxOn
					? t('budgetcheck', 'Budget and cap calculations currently use: {basis}.').replace('{basis}', modeLabel)
					: t('budgetcheck', 'Tax mode is disabled. Budgets and cap use plain entry amounts.');
			}
		};
		enabled?.addEventListener('change', sync);
		basis?.addEventListener('change', sync);
		presetSelect.addEventListener('change', sync);
		sync();
	}

	function wireWorkspaceForm() {
		const form = document.querySelector('[data-bc-workspace-form]');
		if (!form || !Ws.workspace) return;
		form.addEventListener('submit', async (e) => {
			e.preventDefault();
			if (!Ws.canManage) return;
			const currencyCode = workspaceCurrencyPicker
				? workspaceCurrencyPicker.getValue()
				: getVal(form, 'currencyCode').trim().toUpperCase();
			const timezone = workspaceTimezonePicker
				? workspaceTimezonePicker.getValue()
				: getVal(form, 'timezone').trim();
			if (currencyCode === '') {
				Msg.announce(t('budgetcheck', 'Please choose a currency.'), 'error');
				document.getElementById('bc-ws-currency-input')?.focus();
				return;
			}
			if (timezone === '') {
				Msg.announce(t('budgetcheck', 'Please choose a timezone.'), 'error');
				document.getElementById('bc-ws-timezone-input')?.focus();
				return;
			}
			const payload = {
				name: getVal(form, 'name').trim(),
				currencyCode,
				timezone,
				overspendThresholdMinor: getVal(form, 'overspendThresholdMinor').trim() || null,
			};
			if (Ws.workspace.type === 'household') {
				const pyRaw = getVal(form, 'primaryPlanningYear').trim();
				const py = Number.parseInt(pyRaw, 10);
				if (!Number.isFinite(py) || py < 1900 || py > 9999) {
					Msg.announce(t('budgetcheck', 'Primary planning year must be between 1900 and 9999.'), 'error');
					return;
				}
				payload.primaryPlanningYear = py;
				payload.autoCopyBudgetsFromPreviousMonth = !!form.querySelector('input[name="autoCopyBudgetsFromPreviousMonth"]')?.checked;
				payload.generatePlannedFromBudgetsDefault = !!form.querySelector('input[name="generatePlannedFromBudgetsDefault"]')?.checked;
				payload.includeSpecialsInTotalsDefault = !!form.querySelector('input[name="includeSpecialsInTotalsDefault"]')?.checked;
				const defaultMode = String(form.querySelector('input[name="defaultSavingsTargetMode"]:checked')?.value || '');
				payload.defaultSavingsTargetMode = defaultMode;
				if (defaultMode === '') {
					payload.defaultSavingsTargetPercentBp = null;
					payload.defaultSavingsTargetMinor = null;
				} else {
					if (defaultMode === 'percentage' || defaultMode === 'hybrid') {
						const percentRaw = getVal(form, 'defaultSavingsTargetPercent').trim();
						const pct = Number.parseInt(percentRaw, 10);
						if (!Number.isFinite(pct) || pct < 0 || pct > 100) {
							Msg.announce(t('budgetcheck', 'Percentage must be between 0 and 100.'), 'error');
							return;
						}
						payload.defaultSavingsTargetPercentBp = pct * 100;
					} else {
						payload.defaultSavingsTargetPercentBp = null;
					}
					if (defaultMode === 'absolute' || defaultMode === 'hybrid') {
						const amountRaw = getVal(form, 'defaultSavingsTargetAmount').trim();
						if (amountRaw === '') {
							Msg.announce(t('budgetcheck', 'Enter an amount.'), 'error');
							return;
						}
						try {
							payload.defaultSavingsTargetMinor = Money.parseHuman(amountRaw, workspaceCurrencyDecimals());
						} catch (err) {
							Msg.announce(err.message || t('budgetcheck', 'Amount is not a valid number.'), 'error');
							return;
						}
					} else {
						payload.defaultSavingsTargetMinor = null;
					}
				}
				// FIRE settings live on their own page (Workspace settings → FIRE)
				// and are intentionally not part of this form's payload.
			} else {
				const startRaw = getVal(form, 'projectStartDate').trim();
				const endRaw = getVal(form, 'projectEndDate').trim();
				if (!Dates.isIsoCalendarDay(startRaw) || !Dates.isIsoCalendarDay(endRaw)) {
					Msg.announce(t('budgetcheck', 'Invalid calendar date.'), 'error');
					return;
				}
				payload.projectStartDate = startRaw;
				payload.projectEndDate = endRaw;
				const billStart = getVal(form, 'billingStartDate').trim();
				const billEnd = getVal(form, 'billingEndDate').trim();
				if ((billStart !== '' && !Dates.isIsoCalendarDay(billStart))
					|| (billEnd !== '' && !Dates.isIsoCalendarDay(billEnd))) {
					Msg.announce(t('budgetcheck', 'Invalid calendar date.'), 'error');
					return;
				}
				payload.billingStartDate = billStart === '' ? null : billStart;
				payload.billingEndDate = billEnd === '' ? null : billEnd;
				const cap = getVal(form, 'projectTotalCapMinor').trim();
				if (cap === '') {
					payload.projectTotalCapMinor = null;
				} else {
					try {
						payload.projectTotalCapMinor = Money.parseHuman(cap, workspaceCurrencyDecimals());
					} catch (err) {
						Msg.announce(err.message || t('budgetcheck', 'Amount is not a valid number.'), 'error');
						return;
					}
				}
			}
			if (payload.overspendThresholdMinor !== null) {
				payload.overspendThresholdMinor = Number.parseInt(payload.overspendThresholdMinor, 10);
			}
			const privacyInput = form.querySelector('input[name="privacyMode"]:checked');
			const privacyDisabled = !!form.querySelector('input[name="privacyMode"][disabled]');
			const nextPrivacy = privacyInput ? privacyInput.value : 'standard';
			const prevPrivacy = String(Ws.workspace.privacyMode || 'standard');
			if (!privacyDisabled) {
				payload.privacyMode = nextPrivacy;
			}
			if (!privacyDisabled && nextPrivacy !== prevPrivacy) {
				const confirmMsg = nextPrivacy === 'private'
					? t('budgetcheck', 'Make this workspace private? App administrators who are not members will no longer see it. Remove any groups first. If you are the only manager and your account is removed, this workspace cannot be opened in BudgetCheck — only someone with database access can recover it. Database operators can still read stored data.')
					: t('budgetcheck', 'Switch back to standard? App administrators will be able to see and manage this workspace again.');
				const ok = await C.confirmDialog({
					body: confirmMsg,
					confirmLabel: t('budgetcheck', 'Confirm'),
					danger: nextPrivacy === 'private',
				});
				if (!ok) {
					return;
				}
			}
			try {
				await Api.put('/apps/budgetcheck/api/workspaces/' + Ws.workspace.id, payload);
				Msg.announce(t('budgetcheck', 'Workspace saved.'), 'success');
				window.setTimeout(() => window.location.reload(), 600);
			} catch (err) {
				const msg = String(err?.message || err?.payload?.message || '');
				if (msg.includes('Currency cannot be changed')) {
					Msg.announce(t('budgetcheck', 'Currency cannot be changed once this workspace has transactions.'), 'error');
					return;
				}
				Msg.handleApiError(err);
			}
		});
		form.querySelectorAll('input[name="defaultSavingsTargetMode"]').forEach((radio) => {
			radio.addEventListener('change', () => syncDefaultSavingsUi(form));
		});
		syncDefaultSavingsUi(form);
		wireWorkspaceDelete();
	}

	function wireWorkspaceDelete() {
		const btn = document.querySelector('[data-bc-workspace-delete]');
		if (!btn || !Ws.workspace || !Ws.canManage) return;
		btn.addEventListener('click', async () => {
			const workspaceName = String(Ws.workspace.name || '');
			const workspaceId = Number(Ws.workspace.id);
			if (!workspaceId || workspaceName === '') return;

			let impact = null;
			try {
				const data = await Api.get('/apps/budgetcheck/api/workspaces/' + workspaceId + '/delete-impact');
				impact = data && data.impact ? data.impact : null;
			} catch (err) {
				Msg.handleApiError(err);
				return;
			}

			C.openModal({
				title: t('budgetcheck', 'Delete workspace'),
				primaryLabel: t('budgetcheck', 'Delete permanently'),
				danger: true,
				dialogClass: 'bc-modal__dialog--narrow',
				render: ({ primaryBtn }) => {
					const root = C.createElement('div', { class: 'bc-form-grid bc-workspace-delete-confirm' });
					root.appendChild(C.createElement('p', {
						text: t('budgetcheck', 'This permanently deletes {name} and cannot be undone.', { name: workspaceName }),
					}));
					const stats = C.createElement('ul', { class: 'bc-workspace-delete-confirm__stats' });
					const tx = Number(impact?.transactionCount || 0);
					const att = Number(impact?.attachmentCount || 0);
					const closed = Number(impact?.closedMonthCount || 0);
					stats.appendChild(C.createElement('li', {
						text: n('budgetcheck', '%n booking (including planned and deleted drafts)', '{count} bookings (including planned and deleted drafts)', tx, { count: tx }),
					}));
					stats.appendChild(C.createElement('li', {
						text: n('budgetcheck', '%n attachment', '{count} attachments', att, { count: att }),
					}));
					if (closed > 0) {
						stats.appendChild(C.createElement('li', {
							text: n('budgetcheck', '%n closed month', '{count} closed months', closed, { count: closed }),
						}));
					}
					root.appendChild(stats);

					if (String(Ws.workspace.type) === 'project') {
						const invoiced = Number(impact?.billableInvoicedCount || 0);
						const paid = Number(impact?.billablePaidCount || 0);
						root.appendChild(C.createElement('div', {
							class: 'bc-callout bc-callout--warning',
							attrs: { role: 'note' },
						}, [
							C.createElement('p', {
								text: t('budgetcheck', 'The invoicing app invoices remain, but BudgetCheck settlement links will break.'),
							}),
							(invoiced + paid) > 0
								? C.createElement('p', {
									class: 'bc-callout__hint',
									text: t('budgetcheck', '{invoiced} invoiced and {paid} paid billable bookings are linked today.', {
										invoiced,
										paid,
									}),
								})
								: null,
						].filter(Boolean)));
					}

					root.appendChild(C.createElement('p', {
						text: t('budgetcheck', 'Type the workspace name to confirm:'),
					}));
					root.appendChild(C.createElement('p', {
						class: 'bc-workspace-delete-confirm__name',
						attrs: { 'aria-hidden': 'true' },
						text: workspaceName,
					}));
					const label = C.createElement('label', { class: 'bc-field' }, [
						C.createElement('span', {
							class: 'bc-field__label',
							text: t('budgetcheck', 'Workspace name'),
						}),
					]);
					const input = C.createElement('input', {
						type: 'text',
						name: 'confirmName',
						class: 'bc-input',
						attrs: {
							autocomplete: 'off',
							autocapitalize: 'off',
							spellcheck: 'false',
							'aria-required': 'true',
							maxlength: '120',
						},
					});
					label.appendChild(input);
					root.appendChild(label);

					const syncPrimary = () => {
						if (primaryBtn) {
							primaryBtn.disabled = input.value.trim() !== workspaceName;
						}
					};
					// openModal creates primaryBtn after render; defer enable wiring.
					queueMicrotask(() => {
						const livePrimary = document.querySelector('.bc-modal__dialog .button.danger.primary, .bc-modal__dialog .button.primary');
						if (livePrimary) {
							livePrimary.disabled = true;
							input.addEventListener('input', () => {
								livePrimary.disabled = input.value.trim() !== workspaceName;
							});
						} else {
							input.addEventListener('input', syncPrimary);
						}
					});
					queueMicrotask(() => input.focus());
					return root;
				},
				onSubmit: async (ctx) => {
					const input = ctx.body?.querySelector('input[name="confirmName"]');
					const confirmName = String(input?.value || '').trim();
					if (confirmName !== workspaceName) {
						Msg.announce(t('budgetcheck', 'Type the workspace name exactly to confirm deletion.'), 'error');
						input?.focus();
						return false;
					}
					await Api.del('/apps/budgetcheck/api/workspaces/' + workspaceId, { confirmName });
					Msg.announce(t('budgetcheck', 'Workspace deleted.'), 'success');
					window.setTimeout(() => {
						window.location.href = OC.generateUrl('/apps/budgetcheck/workspaces');
					}, 400);
					return true;
				},
			});
		});
	}

	function wireTaxForm() {
		const form = document.querySelector('[data-bc-tax-form]');
		if (!form || !Ws.workspace) return;
		form.addEventListener('submit', async (e) => {
			e.preventDefault();
			if (!Ws.canManage) return;
			const preset = getVal(form, 'vatPreset');
			let defaultVatRateBp = null;
			if (preset === 'custom') {
				const raw = getVal(form, 'defaultVatRateBp').trim();
				defaultVatRateBp = raw === '' ? null : Number.parseInt(raw, 10);
			} else if (preset !== '') {
				defaultVatRateBp = Number.parseInt(preset, 10);
			}
			const payload = {
				taxModeEnabled: !!form.querySelector('input[name="taxModeEnabled"]')?.checked,
				taxBudgetBasis: getVal(form, 'taxBudgetBasis') || 'gross',
				defaultVatRateBp,
			};
			try {
				await Api.put('/apps/budgetcheck/api/workspaces/' + Ws.workspace.id + '/tax-mode', payload);
				Msg.announce(t('budgetcheck', 'Tax settings saved.'), 'success');
				window.setTimeout(() => window.location.reload(), 600);
			} catch (err) {
				Msg.handleApiError(err);
			}
		});
	}

	/**
	 * Own FIRE settings page submit (fire-settings-block spec): sends only
	 * fire* keys (partial workspace update). Disabling sends only the toggle
	 * so stored assumptions survive a hide/show cycle untouched.
	 */
	function wireFireForm() {
		const form = document.querySelector('[data-bc-fire-form]');
		if (!form || !Ws.workspace || Ws.workspace.type !== 'household') return;
		form.addEventListener('submit', async (e) => {
			e.preventDefault();
			if (!Ws.canManage) return;
			const payload = {
				fireModeEnabled: !!form.querySelector('input[name="fireModeEnabled"]')?.checked,
			};
			if (payload.fireModeEnabled) {
				const withdrawalBp = parsePercentBp(getVal(form, 'fireWithdrawalRatePercent'));
				if (withdrawalBp === null || withdrawalBp < 100 || withdrawalBp > 1000) {
					Msg.fieldError('fireWithdrawalRatePercent', t('budgetcheck', 'Withdrawal rate must be between 1% and 10%.'));
					return;
				}
				payload.fireWithdrawalRateBp = withdrawalBp;
				const returnBp = parsePercentBp(getVal(form, 'fireExpectedReturnPercent'));
				if (returnBp === null || returnBp < 0 || returnBp > 1500) {
					Msg.fieldError('fireExpectedReturnPercent', t('budgetcheck', 'Expected return must be between 0% and 15%.'));
					return;
				}
				payload.fireExpectedReturnBp = returnBp;
				const fireMoney = (inputName, mustBePositive, positiveMessage) => {
					const raw = getVal(form, inputName).trim();
					if (raw === '') return null;
					const minor = Money.parseHuman(raw, workspaceCurrencyDecimals());
					if (mustBePositive && minor <= 0) {
						throw new Error(positiveMessage);
					}
					return minor;
				};
				try {
					payload.fireInvestedMinor = fireMoney('fireInvestedAmount', false, '');
				} catch (err) {
					Msg.fieldError('fireInvestedAmount', err.message || t('budgetcheck', 'Amount is not a valid number.'));
					return;
				}
				try {
					payload.fireAnnualSpendingOverrideMinor = fireMoney(
						'fireAnnualSpendingOverrideAmount',
						true,
						t('budgetcheck', 'Annual spending must be more than zero — or leave it empty to use the last 12 months.'),
					);
				} catch (err) {
					Msg.fieldError('fireAnnualSpendingOverrideAmount', err.message || t('budgetcheck', 'Amount is not a valid number.'));
					return;
				}
				try {
					payload.fireNumberOverrideMinor = fireMoney(
						'fireFireNumberAmount',
						true,
						t('budgetcheck', 'Your own FIRE number must be more than zero — or leave it empty to calculate it from your spending.'),
					);
				} catch (err) {
					Msg.fieldError('fireFireNumberAmount', err.message || t('budgetcheck', 'Amount is not a valid number.'));
					return;
				}
				const coastRaw = getVal(form, 'fireCoastHorizonYears').trim();
				if (coastRaw === '') {
					payload.fireCoastHorizonYears = null;
				} else if (!/^\d+$/.test(coastRaw) || Number(coastRaw) < 1 || Number(coastRaw) > 60) {
					Msg.fieldError('fireCoastHorizonYears', t('budgetcheck', 'Coast horizon must be between 1 and 60 years — or empty for no Coast number.'));
					return;
				} else {
					payload.fireCoastHorizonYears = Number(coastRaw);
				}
				// Only send exclusions when the picker actually loaded —
				// a failed fetch must never silently wipe saved choices.
				const excludedHost = form.querySelector('[data-bc-fire-excluded]');
				if (excludedHost && excludedHost.dataset.loaded === '1') {
					payload.fireExcludedCategoryIds = Array.from(
						form.querySelectorAll('input[name="fireExcludedCategoryId"]:checked'),
					).map((input) => Number(input.value)).filter((id) => Number.isInteger(id) && id > 0);
				}
			}
			// Busy state (design-system async-save recipe): no double submits.
			const submitButton = form.querySelector('button[type="submit"]');
			if (submitButton) submitButton.disabled = true;
			try {
				await Api.put('/apps/budgetcheck/api/workspaces/' + Ws.workspace.id, payload);
				Msg.announce(t('budgetcheck', 'FIRE settings saved.'), 'success');
				window.setTimeout(() => window.location.reload(), 600);
			} catch (err) {
				if (submitButton) submitButton.disabled = false;
				Msg.handleApiError(err);
			}
		});
		form.querySelector('input[name="fireModeEnabled"]')?.addEventListener('change', () => syncFireUi(form));
		syncFireUi(form);
	}

	function taxHandlingModeLabel(mode) {
		switch (String(mode || '')) {
			case 'inherit_workspace':
				return t('budgetcheck', 'Inherit workspace setting');
			case 'taxable':
				return t('budgetcheck', 'Taxable');
			case 'tax_exempt':
				return t('budgetcheck', 'Tax exempt');
			default:
				return String(mode || '');
		}
	}

	function recurringFrequencyLabel(frequency) {
		switch (String(frequency || '')) {
			case 'monthly':
				return t('budgetcheck', 'Monthly');
			case 'quarterly':
				return t('budgetcheck', 'Quarterly');
			case 'yearly':
				return t('budgetcheck', 'Yearly');
			case 'custom_interval':
				return t('budgetcheck', 'Custom (months)');
			case 'schedule':
				return t('budgetcheck', 'Specific dates');
			default:
				return String(frequency || '');
		}
	}

	const RECURRING_MAX_SCHEDULE_ENTRIES = 60;

	function snapScheduleDateOnOrAfter(dates, isoDate) {
		const sorted = [...dates].sort();
		for (let i = 0; i < sorted.length; i++) {
			if (sorted[i] >= isoDate) {
				return sorted[i];
			}
		}
		return null;
	}

	const INTERNAL_UNCATEGORIZED_GROUP = window.BudgetCheckConstants.GROUP_INTERNAL_UNCATEGORIZED;

	function categoryGroupKeyLabel(groupKey) {
		return window.BudgetCheckConstants.categoryGroupKeyLabel(groupKey);
	}

	// ------ Categories ------
	async function loadBookingStatuses() {
		const tbody = document.querySelector('[data-bc-booking-status-rows]');
		if (!tbody || !Ws.workspace || Ws.workspace.type !== 'project') return;
		try {
			const data = await Api.get('/apps/budgetcheck/api/booking-statuses', { workspaceId: Ws.workspace.id, includeInactive: '1' });
			tbody.replaceChildren();
			(data.statuses || []).forEach((status) => tbody.appendChild(renderBookingStatusRow(status)));
			if ((data.statuses || []).length === 0) {
				tbody.appendChild(C.createElement('tr', null, [
					C.createElement('td', { attrs: { colspan: Ws.canManage ? '4' : '3' }, class: 'bc-loading', text: t('budgetcheck', 'No booking statuses yet.') }),
				]));
			}
		} catch (err) {
			Msg.handleApiError(err);
		}
		document.querySelectorAll('[data-bc-action="open-create-booking-status"]').forEach((btn) => {
			if (btn.dataset.bcBookingStatusWired === '1') return;
			btn.dataset.bcBookingStatusWired = '1';
			btn.addEventListener('click', () => openBookingStatusModal(null));
		});
	}

	function renderBookingStatusRow(status) {
		const tr = C.createElement('tr');
		tr.appendChild(C.createElement('td', {
			text: status.name,
			attrs: { 'data-cell': t('budgetcheck', 'Name') },
		}));
		tr.appendChild(C.createElement('td', {
			text: String(status.sortOrder),
			attrs: { 'data-cell': t('budgetcheck', 'Order') },
		}));
		tr.appendChild(C.createElement('td', {
			text: status.isActive ? t('budgetcheck', 'Active') : t('budgetcheck', 'Inactive'),
			attrs: { 'data-cell': t('budgetcheck', 'Status') },
		}));
		if (Ws.canManage) {
			const actions = C.createElement('td', { class: 'bc-table-actions-cell' });
			const actionsGroup = C.createElement('div', {
				class: 'bc-table-actions',
				attrs: { role: 'group', 'aria-label': t('budgetcheck', 'Actions for {title}').replace('{title}', status.name) },
			});
			const edit = C.createElement('button', { type: 'button', class: 'button', text: t('budgetcheck', 'Edit') });
			edit.addEventListener('click', () => openBookingStatusModal(status));
			actionsGroup.appendChild(edit);
			if (status.isActive) {
				const deactivate = C.createElement('button', { type: 'button', class: 'button danger', text: t('budgetcheck', 'Deactivate') });
				deactivate.addEventListener('click', () => deactivateBookingStatus(status));
				actionsGroup.appendChild(deactivate);
			}
			actions.appendChild(actionsGroup);
			tr.appendChild(actions);
		}
		return tr;
	}

	function openBookingStatusModal(status) {
		const isEdit = !!status;
		C.openModal({
			title: isEdit ? t('budgetcheck', 'Edit booking status') : t('budgetcheck', 'New booking status'),
			primaryLabel: isEdit ? t('budgetcheck', 'Save changes') : t('budgetcheck', 'Add status'),
			render: () => {
				const form = C.createElement('form', { class: 'bc-form-grid bc-modal__form' });
				const name = C.createElement('input', { type: 'text', class: 'bc-input', maxlength: 80, required: true, value: status ? status.name : '' });
				wrap(form, t('budgetcheck', 'Name'), name, t('budgetcheck', 'Short label shown in filters and booking lists.'));
				const order = C.createElement('input', { type: 'number', class: 'bc-input', min: '0', max: '10000', step: '1', value: status ? String(status.sortOrder) : '100' });
				wrap(form, t('budgetcheck', 'Order'), order, t('budgetcheck', 'Lower numbers appear first in status pickers.'));
				form._collect = () => ({
					workspaceId: Ws.workspace.id,
					name: name.value.trim(),
					sortOrder: Number.parseInt(order.value, 10) || 100,
				});
				return form;
			},
			onSubmit: async ({ close, body }) => {
				const payload = body && body._collect ? body._collect() : null;
				if (!payload) return false;
				try {
					if (isEdit) {
						await Api.put('/apps/budgetcheck/api/booking-statuses/' + status.id, payload);
						Msg.announce(t('budgetcheck', 'Booking status updated.'), 'success');
					} else {
						await Api.post('/apps/budgetcheck/api/booking-statuses', payload);
						Msg.announce(t('budgetcheck', 'Booking status created.'), 'success');
					}
					await loadBookingStatuses();
					close(true);
				} catch (err) {
					Msg.handleApiError(err);
					return false;
				}
			},
		});
	}

	async function deactivateBookingStatus(status) {
		const ok = await C.confirmDialog({
			title: t('budgetcheck', 'Deactivate this status?'),
			body: t('budgetcheck', 'Bookings currently using it will be reset to no status.'),
			confirmLabel: t('budgetcheck', 'Deactivate'),
			danger: true,
		});
		if (!ok) return;
		try {
			await Api.post('/apps/budgetcheck/api/booking-statuses/' + status.id + '/deactivate');
			Msg.announce(t('budgetcheck', 'Booking status deactivated.'), 'success');
			loadBookingStatuses();
		} catch (err) {
			Msg.handleApiError(err);
		}
	}

	// ------ Categories ------
	async function loadCategories() {
		const tbody = document.querySelector('[data-bc-category-rows]');
		if (!tbody) return;
		try {
			const data = await Api.get('/apps/budgetcheck/api/categories', { workspaceId: Ws.workspace.id, includeInactive: '1' });
			tbody.replaceChildren();
			(data.categories || []).forEach((c) => tbody.appendChild(renderCategoryRow(c)));
			if ((data.categories || []).length === 0) {
				tbody.appendChild(C.createElement('tr', null, [
					C.createElement('td', { attrs: { colspan: '8' }, class: 'bc-loading', text: t('budgetcheck', 'No categories yet.') }),
				]));
			}
		} catch (err) {
			Msg.handleApiError(err);
		}
		document.querySelectorAll('[data-bc-action="open-create-category"]').forEach((btn) => {
			btn.addEventListener('click', () => { void openCategoryModal(null); });
		});
	}

	function renderCategoryRow(cat) {
		const tr = C.createElement('tr');
		tr.appendChild(C.createElement('td', { text: cat.name, attrs: { 'data-cell': t('budgetcheck', 'Name') } }));
		tr.appendChild(C.createElement('td', { text: cat.type === 'income' ? t('budgetcheck', 'Income') : t('budgetcheck', 'Expense'), attrs: { 'data-cell': t('budgetcheck', 'Direction') } }));
		tr.appendChild(C.createElement('td', { text: categoryGroupKeyLabel(cat.groupKey), attrs: { 'data-cell': t('budgetcheck', 'Group') } }));
		tr.appendChild(C.createElement('td', { text: cat.isSpecial ? t('budgetcheck', 'Yes') : t('budgetcheck', 'No'), attrs: { 'data-cell': t('budgetcheck', 'Special') } }));
		tr.appendChild(C.createElement('td', { text: cat.isSavingsTransfer ? t('budgetcheck', 'Yes') : t('budgetcheck', 'No'), attrs: { 'data-cell': t('budgetcheck', 'Savings transfer') } }));
		tr.appendChild(C.createElement('td', { text: taxHandlingModeLabel(cat.taxHandlingMode), attrs: { 'data-cell': t('budgetcheck', 'Tax handling') } }));
		tr.appendChild(C.createElement('td', { text: cat.isActive ? t('budgetcheck', 'Active') : t('budgetcheck', 'Inactive'), attrs: { 'data-cell': t('budgetcheck', 'Status') } }));
		if (Ws.canManage) {
			const actions = C.createElement('td', { class: 'bc-table-actions-cell' });
			const actionsGroup = C.createElement('div', {
				class: 'bc-table-actions',
				attrs: { role: 'group', 'aria-label': t('budgetcheck', 'Actions for {title}').replace('{title}', cat.name) },
			});
			const edit = C.createElement('button', { type: 'button', class: 'button', text: t('budgetcheck', 'Edit') });
			edit.addEventListener('click', () => { void openCategoryModal(cat); });
			actionsGroup.appendChild(edit);
			const canDeactivate = cat.isActive && cat.groupKey !== INTERNAL_UNCATEGORIZED_GROUP;
			if (canDeactivate) {
				const off = C.createElement('button', { type: 'button', class: 'button danger', text: t('budgetcheck', 'Deactivate') });
				off.addEventListener('click', () => deactivateCategory(cat));
				actionsGroup.appendChild(off);
			}
			actions.appendChild(actionsGroup);
			tr.appendChild(actions);
		}
		return tr;
	}

	async function openCategoryModal(cat) {
		const isEdit = !!cat;
		let groupKeys = [];
		try {
			const data = await Api.get('/apps/budgetcheck/api/categories', { workspaceId: Ws.workspace.id, includeInactive: '1' });
			groupKeys = data.groupKeys || [];
		} catch (err) {
			Msg.handleApiError(err);
			return;
		}
		C.openModal({
			title: isEdit ? t('budgetcheck', 'Edit category') : t('budgetcheck', 'New category'),
			primaryLabel: isEdit ? t('budgetcheck', 'Save changes') : t('budgetcheck', 'Add category'),
			render: () => {
				const form = C.createElement('form', { class: 'bc-form-grid bc-modal__form' });
				const name = C.createElement('input', { type: 'text', name: 'name', class: 'bc-input', maxlength: 120, required: true, value: cat ? cat.name : '' });
				wrap(form, t('budgetcheck', 'Name'), name, t('budgetcheck', 'Give the category a clear name people will recognize quickly.'));
				const typeSelect = C.createElement('select', { name: 'type', class: 'bc-input', disabled: isEdit }, [
					C.createElement('option', { value: 'expense', text: t('budgetcheck', 'Expense') }),
					C.createElement('option', { value: 'income', text: t('budgetcheck', 'Income') }),
				]);
				typeSelect.value = cat ? cat.type : 'expense';
				wrap(form, t('budgetcheck', 'Direction'), typeSelect, t('budgetcheck', 'Choose whether this category is used for incoming or outgoing money.'));
				const groupSelect = C.createElement('select', { name: 'groupKeyChoice', class: 'bc-input' });
				groupSelect.appendChild(C.createElement('option', { value: '', text: t('budgetcheck', 'No group') }));
				const sorted = [...new Set(groupKeys)].sort();
				sorted.forEach((k) => groupSelect.appendChild(C.createElement('option', { value: k, text: k })));
				groupSelect.appendChild(C.createElement('option', { value: '__new__', text: t('budgetcheck', 'New group…') }));
				const currentGk = cat && cat.groupKey ? String(cat.groupKey) : '';
				const groupCustom = C.createElement('input', { type: 'text', name: 'groupKeyCustom', class: 'bc-input', maxlength: 64, attrs: { autocomplete: 'off' } });
				const syncGroupCustom = () => {
					const show = groupSelect.value === '__new__';
					groupCustom.hidden = !show;
					customWrap.hidden = !show;
				};
				groupSelect.addEventListener('change', syncGroupCustom);
				wrap(form, t('budgetcheck', 'Group'), groupSelect, t('budgetcheck', 'Optional: group related categories together (for example Home, Travel).'));
				const customWrap = C.createElement('label', { class: 'bc-field', attrs: { 'data-bc-group-custom': '1' } });
				customWrap.appendChild(C.createElement('span', { class: 'bc-field__label', text: t('budgetcheck', 'New group name') }));
				customWrap.appendChild(groupCustom);
				if (currentGk === '') {
					groupSelect.value = '';
					groupCustom.value = '';
				} else if (sorted.includes(currentGk)) {
					groupSelect.value = currentGk;
					groupCustom.value = '';
				} else {
					groupSelect.value = '__new__';
					groupCustom.value = currentGk;
				}
				syncGroupCustom();
				form.appendChild(customWrap);
				const taxSelect = C.createElement('select', { name: 'taxHandlingMode', class: 'bc-input' }, [
					C.createElement('option', { value: 'inherit_workspace', text: t('budgetcheck', 'Inherit workspace setting') }),
					C.createElement('option', { value: 'taxable', text: t('budgetcheck', 'Taxable') }),
					C.createElement('option', { value: 'tax_exempt', text: t('budgetcheck', 'Tax exempt') }),
				]);
				taxSelect.value = cat ? cat.taxHandlingMode : 'inherit_workspace';
				wrap(form, t('budgetcheck', 'Tax handling'), taxSelect, t('budgetcheck', 'Controls how this category behaves when tax mode is enabled.'));
				const specialOuter = C.createElement('label', { class: 'bc-field bc-field--full-width bc-field--boolean' });
				specialOuter.appendChild(C.createElement('span', { class: 'bc-field__label', text: t('budgetcheck', 'Category options') }));
				const specialRow = C.createElement('span', { class: 'bc-boolean-control' });
				const specialInput = C.createElement('input', { type: 'checkbox', name: 'isSpecial', value: '1' });
				specialInput.checked = !!(cat && cat.isSpecial);
				specialRow.appendChild(specialInput);
				specialRow.appendChild(C.createElement('span', { class: 'bc-boolean-control__text', text: t('budgetcheck', 'Enable this if entries in this category are usually one-off or exceptional.') }));
				specialOuter.appendChild(specialRow);
				form.appendChild(specialOuter);
				const savingsOuter = C.createElement('label', { class: 'bc-field bc-field--full-width bc-field--boolean', attrs: { 'data-bc-savings-transfer-wrap': '1' } });
				savingsOuter.appendChild(C.createElement('span', { class: 'bc-field__label', text: t('budgetcheck', 'Savings tracking') }));
				const savingsRow = C.createElement('span', { class: 'bc-boolean-control' });
				const savingsInput = C.createElement('input', { type: 'checkbox', name: 'isSavingsTransfer', value: '1' });
				savingsInput.checked = !!(cat && cat.isSavingsTransfer);
				savingsRow.appendChild(savingsInput);
				savingsRow.appendChild(C.createElement('span', {
					class: 'bc-boolean-control__text',
					text: t('budgetcheck', 'Transfers in this category count toward your savings goal and are excluded from everyday budget balance.'),
				}));
				savingsOuter.appendChild(savingsRow);
				form.appendChild(savingsOuter);
				const syncSavingsUi = () => {
					savingsOuter.hidden = typeSelect.value !== 'expense';
					if (typeSelect.value !== 'expense') {
						savingsInput.checked = false;
					}
				};
				typeSelect.addEventListener('change', syncSavingsUi);
				syncSavingsUi();
				form._collect = () => {
					let groupKey = null;
					const choice = groupSelect.value;
					if (choice === '__new__') {
						const raw = groupCustom.value.trim();
						groupKey = raw === '' ? null : raw;
					} else if (choice === '') {
						groupKey = null;
					} else {
						groupKey = choice;
					}
					return {
						workspaceId: Ws.workspace.id,
						name: name.value.trim(),
						type: typeSelect.value,
						groupKey,
						taxHandlingMode: taxSelect.value,
						isSpecial: specialInput.checked,
						isSavingsTransfer: savingsInput.checked,
					};
				};
				return form;
			},
			onSubmit: async ({ close, body }) => {
				const form = body;
				const payload = form && form._collect ? form._collect() : null;
				if (!payload) return false;
				try {
					if (isEdit) {
						await Api.put('/apps/budgetcheck/api/categories/' + cat.id, payload);
						Msg.announce(t('budgetcheck', 'Category updated.'), 'success');
					} else {
						await Api.post('/apps/budgetcheck/api/categories', payload);
						Msg.announce(t('budgetcheck', 'Category created.'), 'success');
					}
					await loadCategories();
					close(true);
				} catch (err) {
					Msg.handleApiError(err, { reloadOnConflict: false });
					return false;
				}
			},
		});
	}

	async function deactivateCategory(cat) {
		const ok = await C.confirmDialog({
			title: t('budgetcheck', 'Deactivate this category?'),
			body: t('budgetcheck', 'Historical entries keep using it; new transactions cannot pick it.'),
			confirmLabel: t('budgetcheck', 'Deactivate'),
			danger: true,
		});
		if (!ok) return;
		try {
			await Api.post('/apps/budgetcheck/api/categories/' + cat.id + '/deactivate');
			Msg.announce(t('budgetcheck', 'Category deactivated.'), 'success');
			loadCategories();
		} catch (err) {
			Msg.handleApiError(err);
		}
	}

	// ------ Members ------
	async function loadMembers() {
		const tbody = document.querySelector('[data-bc-member-rows]');
		if (!tbody || !Ws.workspace) return;
		try {
			const data = await Api.get('/apps/budgetcheck/api/workspaces/' + Ws.workspace.id + '/members');
			tbody.replaceChildren();
			(data.members || []).forEach((m) => tbody.appendChild(renderMemberRow(m)));
		} catch (err) {
			Msg.handleApiError(err);
		}
	}

	function memberRoleLabel(role) {
		switch (String(role || 'viewer')) {
			case 'manager': return t('budgetcheck', 'Manager');
			case 'contributor': return t('budgetcheck', 'Contributor');
			default: return t('budgetcheck', 'Viewer');
		}
	}

	function renderMemberRow(member) {
		const isGroup = member.type === 'group';
		const tr = C.createElement('tr');
		if (isGroup) {
			tr.dataset.bcGroupId = member.groupId;
		} else {
			tr.dataset.bcUserId = member.userId;
		}

		// Member name (+ a small meta note for group size / missing principals)
		const principalId = isGroup ? member.groupId : member.userId;
		const nameTd = C.createElement('td', { attrs: { 'data-cell': t('budgetcheck', 'Member') } });
		nameTd.appendChild(C.createElement('span', {
			class: 'bc-member-name',
			text: (member.displayName || principalId) + ' (' + principalId + ')',
		}));
		if (isGroup && member.exists === false) {
			nameTd.appendChild(C.createElement('span', { class: 'bc-badge bc-badge--warning', text: t('budgetcheck', 'Group no longer exists') }));
		} else if (isGroup && (typeof member.memberCount === 'number')) {
			const meta = member.memberCount === 1
				? t('budgetcheck', '1 person')
				: t('budgetcheck', '{count} people').replace('{count}', String(member.memberCount));
			nameTd.appendChild(C.createElement('span', { class: 'bc-member-meta', text: meta }));
		} else if (!isGroup && member.enabled === false) {
			nameTd.appendChild(C.createElement('span', { class: 'bc-badge bc-badge--warning', text: t('budgetcheck', 'Disabled account') }));
		}
		tr.appendChild(nameTd);

		// Type badge
		const typeTd = C.createElement('td', { attrs: { 'data-cell': t('budgetcheck', 'Type') } });
		typeTd.appendChild(C.createElement('span', {
			class: 'bc-badge ' + (isGroup ? 'bc-badge--group' : 'bc-badge--user'),
			text: isGroup ? t('budgetcheck', 'Group') : t('budgetcheck', 'User'),
		}));
		tr.appendChild(typeTd);

		// Role select (groups may not be managers)
		const roleOptions = [
			C.createElement('option', { value: 'contributor', text: t('budgetcheck', 'Contributor') }),
			C.createElement('option', { value: 'viewer', text: t('budgetcheck', 'Viewer') }),
		];
		if (!isGroup) {
			roleOptions.unshift(C.createElement('option', { value: 'manager', text: t('budgetcheck', 'Manager') }));
		}
		const roleSelect = C.createElement('select', {
			class: 'bc-input',
			attrs: { 'aria-label': t('budgetcheck', 'Role for {name}').replace('{name}', member.displayName || principalId) },
		}, roleOptions);
		roleSelect.value = member.role;
		const baseUrl = isGroup
			? '/apps/budgetcheck/api/workspace-group-members/'
			: '/apps/budgetcheck/api/workspace-members/'; // urlgate:ok feeds Api.put (OC.generateUrl in common/api.js)
		roleSelect.addEventListener('change', async () => {
			try {
				await Api.put(baseUrl + member.id, { role: roleSelect.value });
				Msg.announce(t('budgetcheck', 'Role updated.'), 'success');
				loadMembers();
			} catch (err) {
				Msg.handleApiError(err);
				roleSelect.value = member.role;
			}
		});
		const roleTd = C.createElement('td', { attrs: { 'data-cell': t('budgetcheck', 'Role') } });
		roleTd.appendChild(roleSelect);
		tr.appendChild(roleTd);

		tr.appendChild(C.createElement('td', {
			text: Dates.formatDisplayDateTime(member.createdAt, Ws.htmlLang),
			attrs: { 'data-cell': t('budgetcheck', 'Added') },
		}));

		const actions = C.createElement('td');
		const remove = C.createElement('button', { type: 'button', class: 'button danger', text: t('budgetcheck', 'Remove') });
		remove.addEventListener('click', async () => {
			const ok = await C.confirmDialog({
				title: isGroup ? t('budgetcheck', 'Remove this group?') : t('budgetcheck', 'Remove this member?'),
				body: isGroup
					? t('budgetcheck', 'Everyone reaching this workspace only through this group will lose access. People with their own role keep it.')
					: t('budgetcheck', 'They will lose access to this workspace.'),
				confirmLabel: t('budgetcheck', 'Remove'),
				danger: true,
			});
			if (!ok) return;
			try {
				await Api.del(baseUrl + member.id);
				Msg.announce(isGroup ? t('budgetcheck', 'Group removed.') : t('budgetcheck', 'Member removed.'), 'success');
				loadMembers();
			} catch (err) {
				Msg.handleApiError(err);
			}
		});
		actions.appendChild(remove);
		tr.appendChild(actions);
		return tr;
	}

	function currentMemberUserIds() {
		const ids = new Set();
		document.querySelectorAll('[data-bc-member-rows] tr[data-bc-user-id]').forEach((tr) => {
			const id = tr.getAttribute('data-bc-user-id');
			if (id) ids.add(id);
		});
		return ids;
	}

	function currentMemberGroupIds() {
		const ids = new Set();
		document.querySelectorAll('[data-bc-member-rows] tr[data-bc-group-id]').forEach((tr) => {
			const id = tr.getAttribute('data-bc-group-id');
			if (id) ids.add(id);
		});
		return ids;
	}

	/**
	 * Wire a directory-search invite block (used for both users and groups).
	 * The two blocks differ only in DOM ids, the search endpoint, and the
	 * mutation payload; the interaction model is identical so we keep one
	 * implementation to avoid drift between them.
	 */
	function wireInvite(opts) {
		const root = document.querySelector(opts.rootSelector);
		if (!root || !Ws.workspace || !EntityPicker || root.dataset.bcInviteWired === '1') {
			return;
		}
		root.dataset.bcInviteWired = '1';
		const q = document.getElementById(opts.queryId);
		const suggest = document.getElementById(opts.suggestId);
		const roleSel = document.getElementById(opts.roleId);
		const btn = root.querySelector('[data-bc-action="' + opts.submitAction + '"]');
		const clearBtn = root.querySelector('[data-bc-action="' + opts.clearAction + '"]');
		const selectedWrap = root.querySelector(opts.selectedWrapSelector);
		const selectedEl = root.querySelector(opts.selectedSelector);
		const selectedRoleEl = root.querySelector(opts.selectedRoleSelector);
		if (!q || !suggest || !roleSel || !btn) return;
		let picked = null;
		const syncInviteButtonLabel = () => {
			btn.textContent = picked
				? opts.strings.addSelectedAs.replace('{role}', memberRoleLabel(roleSel.value))
				: opts.strings.addDefault;
		};
		const setPicked = (next) => {
			picked = next;
			if (selectedEl) {
				selectedEl.textContent = next ? (next.displayName + ' (' + next.id + ')') : '';
			}
			if (selectedRoleEl) {
				selectedRoleEl.textContent = next
					? t('budgetcheck', 'Will be added as: {role}').replace('{role}', memberRoleLabel(roleSel.value))
					: '';
			}
			if (selectedWrap) {
				selectedWrap.hidden = !next;
			}
			btn.disabled = !next;
			syncInviteButtonLabel();
		};
		const pickerStrings = {
			noResults: opts.strings.noResults,
			searchErrorNetwork: t('budgetcheck', 'Search could not load (network).'),
			searchErrorServer: t('budgetcheck', 'Search could not load.'),
		};
		EntityPicker.bindCombobox({
			input: q,
			suggest,
			minLen: 2,
			strings: pickerStrings,
			isTaken: (id) => opts.currentIds().has(id),
			fetchItems: async (query) => {
				try {
					const data = await Api.get(opts.searchEndpoint, { q: query });
					const items = (data[opts.resultKey] || []).filter((it) => it && (!opts.requireEnabled || it.enabled !== false));
					return { items, error: null };
				} catch (err) {
					const status = err && err.status;
					if (status === 0) return { items: [], error: 'network' };
					return { items: [], error: 'server' };
				}
			},
			onPick: (item) => {
				setPicked({ id: item.id, displayName: item.displayName || item.id });
			},
		});
		setPicked(null);
		roleSel.addEventListener('change', () => {
			if (picked && selectedRoleEl) {
				selectedRoleEl.textContent = t('budgetcheck', 'Will be added as: {role}').replace('{role}', memberRoleLabel(roleSel.value));
			}
			syncInviteButtonLabel();
		});
		q.addEventListener('input', () => {
			// If the manager edits the search text after selecting someone, require
			// a fresh explicit selection to prevent adding a stale identity.
			if (picked) {
				setPicked(null);
			}
		});
		clearBtn?.addEventListener('click', () => {
			setPicked(null);
			q.value = '';
			q.focus();
		});
		btn.addEventListener('click', async () => {
			if (!picked) {
				Msg.announce(opts.strings.pickPrompt, 'warning');
				q.focus();
				return;
			}
			if (opts.currentIds().has(picked.id)) {
				Msg.announce(opts.strings.alreadyInList, 'warning');
				setPicked(null);
				q.value = '';
				q.focus();
				return;
			}
			btn.disabled = true;
			try {
				await Api.post(opts.postUrl(), Object.assign({ role: roleSel.value }, opts.payload(picked)));
				Msg.announce(opts.strings.added, 'success');
				setPicked(null);
				roleSel.value = 'viewer';
				q.value = '';
				loadMembers();
			} catch (err) {
				Msg.handleApiError(err, { reloadOnConflict: false });
			} finally {
				if (!picked) {
					btn.disabled = true;
				}
			}
		});
	}

	function initMemberInvite() {
		wireInvite({
			rootSelector: '[data-bc-member-invite]',
			queryId: 'bc-member-invite-q',
			suggestId: 'bc-member-invite-suggest',
			roleId: 'bc-member-invite-role',
			submitAction: 'member-invite-submit',
			clearAction: 'member-invite-clear',
			selectedWrapSelector: '[data-bc-member-selected-wrap]',
			selectedSelector: '[data-bc-member-selected]',
			selectedRoleSelector: '[data-bc-member-selected-role]',
			searchEndpoint: '/apps/budgetcheck/api/admin/users', // urlgate:ok consumed by Api.get (OC.generateUrl in common/api.js)
			resultKey: 'users',
			requireEnabled: true,
			currentIds: currentMemberUserIds,
			postUrl: () => '/apps/budgetcheck/api/workspaces/' + Ws.workspace.id + '/members', // urlgate:ok — fed to Api.post → OC.generateUrl
			payload: (picked) => ({ userId: picked.id }),
			strings: {
				noResults: t('budgetcheck', 'No matching accounts.'),
				pickPrompt: t('budgetcheck', 'Pick a user.'),
				alreadyInList: t('budgetcheck', 'That user is already in the list.'),
				added: t('budgetcheck', 'Member added.'),
				addDefault: t('budgetcheck', 'Add to workspace'),
				addSelectedAs: t('budgetcheck', 'Add selected user as {role}'),
			},
		});
	}

	function initGroupInvite() {
		wireInvite({
			rootSelector: '[data-bc-group-invite]',
			queryId: 'bc-group-invite-q',
			suggestId: 'bc-group-invite-suggest',
			roleId: 'bc-group-invite-role',
			submitAction: 'group-invite-submit',
			clearAction: 'group-invite-clear',
			selectedWrapSelector: '[data-bc-group-selected-wrap]',
			selectedSelector: '[data-bc-group-selected]',
			selectedRoleSelector: '[data-bc-group-selected-role]',
			searchEndpoint: '/apps/budgetcheck/api/admin/groups', // urlgate:ok consumed by Api.get (OC.generateUrl in common/api.js)
			resultKey: 'groups',
			requireEnabled: false,
			currentIds: currentMemberGroupIds,
			postUrl: () => '/apps/budgetcheck/api/workspaces/' + Ws.workspace.id + '/group-members', // urlgate:ok — fed to Api.post → OC.generateUrl
			payload: (picked) => ({ groupId: picked.id }),
			strings: {
				noResults: t('budgetcheck', 'No matching groups.'),
				pickPrompt: t('budgetcheck', 'Pick a group.'),
				alreadyInList: t('budgetcheck', 'That group is already in the list.'),
				added: t('budgetcheck', 'Group added.'),
				addDefault: t('budgetcheck', 'Add group to workspace'),
				addSelectedAs: t('budgetcheck', 'Add selected group as {role}'),
			},
		});
	}

	// ------ Recurring rules ------
	function workspaceTodayIso() {
		try {
			const tz = (Ws.workspace && Ws.workspace.timezone) ? String(Ws.workspace.timezone) : 'UTC';
			return new Intl.DateTimeFormat('en-CA', {
				timeZone: tz,
				year: 'numeric',
				month: '2-digit',
				day: '2-digit',
			}).format(new Date());
		} catch (e) {
			return Dates.isoDate(new Date());
		}
	}

	function recurringPostingModeLabel(mode) {
		return mode === 'plan'
			? t('budgetcheck', 'Plan for bank import')
			: t('budgetcheck', 'Book automatically');
	}

	function recurringPrimaryActionLabel(rule) {
		const isPlan = rule.postingMode === 'plan';
		const today = workspaceTodayIso();
		const due = String(rule.nextDueDate || '') <= today;
		if (isPlan) {
			return due ? t('budgetcheck', 'Add plan now') : t('budgetcheck', 'Add next plan');
		}
		return due ? t('budgetcheck', 'Book now') : t('budgetcheck', 'Book next');
	}

	async function loadRecurring() {
		const tbody = document.querySelector('[data-bc-recurring-rows]');
		if (!tbody || !Ws.workspace) return;
		try {
			const data = await Api.get('/apps/budgetcheck/api/recurring-rules', { workspaceId: Ws.workspace.id });
			const auto = data.autoDue;
			if (auto && (Number(auto.generated || 0) > 0)) {
				const count = Number.parseInt(String(auto.generated || 0), 10) || 0;
				const rules = Number.parseInt(String(auto.rulesProcessed || 0), 10) || 0;
				Msg.announce(
					n('budgetcheck', 'Added %n entry across {rules} rules.', 'Added {count} entries across {rules} rules.', count, { count: count, rules: rules }),
					'success',
				);
			}
			tbody.replaceChildren();
			(data.rules || []).forEach((r) => tbody.appendChild(renderRecurringRow(r)));
			if ((data.rules || []).length === 0) {
				const emptyText = Ws.canManage
					? t('budgetcheck', 'No recurring rules yet. Add rent, salary, or a subscription to start.')
					: t('budgetcheck', 'No recurring rules yet. Ask a manager to add rent, salary, or a subscription.');
				tbody.appendChild(C.createElement('tr', null, [
					C.createElement('td', { attrs: { colspan: '8' }, class: 'bc-loading', text: emptyText }),
				]));
			}
		} catch (err) {
			Msg.handleApiError(err);
		}
		document.querySelectorAll('[data-bc-action="open-create-recurring"]').forEach((btn) => {
			btn.replaceWith(btn.cloneNode(true));
		});
		document.querySelectorAll('[data-bc-action="open-create-recurring"]').forEach((btn) => {
			if (!Ws.canManage) {
				btn.hidden = true;
				btn.disabled = true;
				return;
			}
			btn.addEventListener('click', () => openRecurringModal(null));
		});
		document.querySelectorAll('[data-bc-action="generate-due-recurring"]').forEach((btn) => {
			btn.replaceWith(btn.cloneNode(true));
		});
		document.querySelectorAll('[data-bc-action="generate-due-recurring"]').forEach((btn) => {
			btn.addEventListener('click', () => generateAllDueRecurring());
		});
	}

	function renderRecurringRow(rule) {
		const tr = C.createElement('tr');
		const ruleLabel = rule.title || ('#' + rule.id);
		const today = workspaceTodayIso();
		const isDue = !!rule.isActive && String(rule.nextDueDate || '') <= today;
		tr.appendChild(C.createElement('td', { text: rule.title, attrs: { 'data-cell': t('budgetcheck', 'Title') } }));
		tr.appendChild(C.createElement('td', { text: rule.direction === 'income' ? t('budgetcheck', 'Income') : t('budgetcheck', 'Expense'), attrs: { 'data-cell': t('budgetcheck', 'Type') } }));
		const isSchedule = rule.frequency === 'schedule';
		const scheduleEntries = isSchedule && Array.isArray(rule.schedule) ? rule.schedule : [];
		const hasAmountOverrides = scheduleEntries.some((e) => e && e.amountMinor !== null && e.amountMinor !== undefined);
		tr.appendChild(C.createElement('td', {
			class: 'bc-table__col--num',
			attrs: { 'data-cell': t('budgetcheck', 'Amount') },
			text: hasAmountOverrides
				? t('budgetcheck', 'Varies (default {amount})').replace('{amount}', Money.formatEnvelope(rule.amount, Ws.htmlLang))
				: Money.formatEnvelope(rule.amount, Ws.htmlLang),
		}));
		let freqText = recurringFrequencyLabel(rule.frequency);
		if (isSchedule) {
			if (scheduleEntries.length === 0) {
				freqText = recurringFrequencyLabel('schedule');
			} else {
				freqText = scheduleEntries.length === 1
					? t('budgetcheck', 'Specific dates (1 date)')
					: t('budgetcheck', 'Specific dates ({count} dates)').replace('{count}', String(scheduleEntries.length));
			}
		} else if (rule.intervalCount > 1) {
			freqText += ' \u00d7 ' + rule.intervalCount;
		}
		tr.appendChild(C.createElement('td', { text: freqText, attrs: { 'data-cell': t('budgetcheck', 'When') } }));
		const nextCell = C.createElement('td', {
			class: 'bc-recurring-next-cell',
			attrs: { 'data-cell': t('budgetcheck', 'Next due') },
		});
		nextCell.appendChild(document.createTextNode(Dates.formatDisplayDate(rule.nextDueDate, Ws.htmlLang)));
		if (isDue) {
			nextCell.appendChild(C.createElement('span', {
				class: 'bc-recurring-due-pill',
				text: t('budgetcheck', 'Due'),
				attrs: {
					title: t('budgetcheck', 'This date is today or earlier'),
					'aria-label': t('budgetcheck', 'Due — this date is today or earlier'),
				},
			}));
		}
		tr.appendChild(nextCell);
		tr.appendChild(C.createElement('td', { text: recurringPostingModeLabel(rule.postingMode || 'book'), attrs: { 'data-cell': t('budgetcheck', 'How it posts') } }));
		tr.appendChild(C.createElement('td', { text: rule.isActive ? t('budgetcheck', 'Active') : t('budgetcheck', 'Inactive'), attrs: { 'data-cell': t('budgetcheck', 'Status') } }));
		const actions = C.createElement('td', { class: 'bc-recurring-actions-cell' });
		const actionsGroup = C.createElement('div', { class: 'bc-recurring-actions', attrs: { role: 'group', 'aria-label': t('budgetcheck', 'Actions for {title}').replace('{title}', ruleLabel) } });
		if (rule.isActive) {
			const primaryLabel = recurringPrimaryActionLabel(rule);
			const gen = C.createElement('button', {
				type: 'button',
				class: isDue ? 'button primary' : 'button',
				text: primaryLabel,
				attrs: { 'aria-label': primaryLabel + ' — ' + ruleLabel },
			});
			gen.addEventListener('click', () => generateRecurring(rule, { dueCatchUp: isDue }));
			actionsGroup.appendChild(gen);
			if (Ws.canManage && rule.endDate) {
				const genFull = C.createElement('button', {
					type: 'button',
					class: 'button',
					text: t('budgetcheck', 'Add full period'),
					attrs: { 'aria-label': t('budgetcheck', 'Add full period for {title}').replace('{title}', ruleLabel) },
				});
				genFull.addEventListener('click', () => generateRecurring(rule, { fullPeriod: true }));
				actionsGroup.appendChild(genFull);
			}
		} else {
			actionsGroup.appendChild(C.createElement('span', {
				class: 'bc-muted',
				text: t('budgetcheck', 'Paused — turn Active on to book again.'),
			}));
		}
		if (Ws.canManage) {
			const edit = C.createElement('button', {
				type: 'button',
				class: 'button',
				text: t('budgetcheck', 'Edit'),
				attrs: { 'aria-label': t('budgetcheck', 'Edit rule {title}').replace('{title}', ruleLabel) },
			});
			edit.addEventListener('click', () => openRecurringModal(rule));
			actionsGroup.appendChild(edit);
			const del = C.createElement('button', {
				type: 'button',
				class: 'button danger',
				text: t('budgetcheck', 'Delete'),
				attrs: { 'aria-label': t('budgetcheck', 'Delete rule {title}').replace('{title}', ruleLabel) },
			});
			del.addEventListener('click', () => deleteRecurring(rule));
			actionsGroup.appendChild(del);
		}
		actions.appendChild(actionsGroup);
		tr.appendChild(actions);
		return tr;
	}

	async function openRecurringModal(rule) {
		if (!Ws.canManage) {
			Msg.announce(t('budgetcheck', 'Only managers can create or edit recurring rules.'), 'error');
			return;
		}
		const isEdit = !!rule;
		const cats = await Api.get('/apps/budgetcheck/api/categories', { workspaceId: Ws.workspace.id });
		const decimals = typeof Ws.workspace.currencyDecimals === 'number' ? Ws.workspace.currencyDecimals : (Ws.workspace.currencyCode === 'JPY' ? 0 : 2);
		C.openModal({
			title: isEdit ? t('budgetcheck', 'Edit rule') : t('budgetcheck', 'New recurring rule'),
			primaryLabel: isEdit ? t('budgetcheck', 'Save changes') : t('budgetcheck', 'Add rule'),
			render: () => {
				const form = C.createElement('form', { class: 'bc-form-grid bc-modal__form' });
				form.appendChild(C.createElement('p', {
					class: 'bc-field__hint bc-field__hint--block',
					text: t('budgetcheck', 'Name it clearly (for example “Spotify” or “Salary”). Pick how often it repeats, then choose whether BudgetCheck should book it as a real transaction or only show a plan reminder.'),
				}));
				const titleInput = C.createElement('input', { type: 'text', name: 'title', class: 'bc-input', maxlength: 180, required: true, value: rule ? rule.title : '' });
				wrap(form, t('budgetcheck', 'Title'), titleInput, t('budgetcheck', 'Use a short name that explains what repeats.'));
				const directionSelect = C.createElement('select', { name: 'direction', class: 'bc-input' }, [
					C.createElement('option', { value: 'expense', text: t('budgetcheck', 'Expense') }),
					C.createElement('option', { value: 'income', text: t('budgetcheck', 'Income') }),
				]);
				directionSelect.value = rule ? rule.direction : 'expense';
				wrap(form, t('budgetcheck', 'Type (income or expense)'), directionSelect, t('budgetcheck', 'Select whether this repeats as income or expense.'));
				const catSelect = C.createElement('select', { name: 'categoryId', class: 'bc-input', required: true });
				const filter = () => {
					catSelect.replaceChildren();
					(cats.categories || []).filter((c) => c.type === directionSelect.value && c.isActive).forEach((c) => {
						catSelect.appendChild(C.createElement('option', { value: String(c.id), text: c.name }));
					});
					if (rule && rule.categoryId) {
						const opt = Array.from(catSelect.options).find((o) => o.value === String(rule.categoryId));
						if (opt) catSelect.value = opt.value;
					}
				};
				filter();
				directionSelect.addEventListener('change', filter);
				wrap(form, t('budgetcheck', 'Category'), catSelect, t('budgetcheck', 'Only active categories of the selected type are shown.'));
				const minorToHuman = (minor) => (minor / Math.pow(10, decimals)).toFixed(decimals).replace('.', ',');
				const amountInput = C.createElement('input', {
					type: 'text', inputmode: 'decimal', name: 'amount', class: 'bc-input', required: true,
					value: rule ? minorToHuman(rule.amount.minor) : '',
					attrs: { 'aria-label': t('budgetcheck', 'Amount') },
				});
				const amountLabelText = C.createElement('span', { class: 'bc-field__label', text: t('budgetcheck', 'Amount') });
				const amountHintId = 'bc-rec-amount-hint-' + Math.random().toString(36).slice(2);
				const amountHint = C.createElement('span', {
					id: amountHintId,
					class: 'bc-field__hint',
					text: t('budgetcheck', 'Enter the amount for each occurrence.'),
				});
				amountInput.setAttribute('aria-describedby', amountHintId);
				form.appendChild(C.createElement('label', { class: 'bc-field' }, [amountLabelText, amountInput, amountHint]));

				const defaultMode = rule && rule.postingMode === 'plan' ? 'plan' : 'book';
				const modeBook = C.createElement('input', {
					type: 'radio', name: 'postingMode', value: 'book', class: 'bc-radio',
					attrs: { id: 'bc-rec-mode-book' },
				});
				const modePlan = C.createElement('input', {
					type: 'radio', name: 'postingMode', value: 'plan', class: 'bc-radio',
					attrs: { id: 'bc-rec-mode-plan' },
				});
				if (defaultMode === 'plan') {
					modePlan.checked = true;
				} else {
					modeBook.checked = true;
				}
				const modeFieldset = C.createElement('fieldset', { class: 'bc-recurring-mode-fieldset' }, [
					C.createElement('legend', { text: t('budgetcheck', 'How should this post?') }),
					C.createElement('div', { class: 'bc-recurring-mode-options', attrs: { role: 'radiogroup', 'aria-label': t('budgetcheck', 'How should this post?') } }, [
						C.createElement('label', { class: 'bc-recurring-mode-option', attrs: { for: 'bc-rec-mode-book' } }, [
							modeBook,
							C.createElement('span', { class: 'bc-recurring-mode-option__body' }, [
								C.createElement('span', { class: 'bc-recurring-mode-option__title', text: t('budgetcheck', 'Book automatically') }),
								C.createElement('span', {
									class: 'bc-recurring-mode-option__hint',
									text: t('budgetcheck', 'On the due day, write a real transaction. Recommended for rent, salary, and subscriptions you enter by hand.'),
								}),
							]),
						]),
						C.createElement('label', { class: 'bc-recurring-mode-option', attrs: { for: 'bc-rec-mode-plan' } }, [
							modePlan,
							C.createElement('span', { class: 'bc-recurring-mode-option__body' }, [
								C.createElement('span', { class: 'bc-recurring-mode-option__title', text: t('budgetcheck', 'Plan for bank import') }),
								C.createElement('span', {
									class: 'bc-recurring-mode-option__hint',
									text: t('budgetcheck', 'Create a planned reminder. A matching bank import removes it. Do not use this if you also book the same payment automatically.'),
								}),
							]),
						]),
					]),
				]);
				form.appendChild(modeFieldset);

				const freqSelect = C.createElement('select', { name: 'frequency', class: 'bc-input' }, [
					C.createElement('option', { value: 'monthly', text: t('budgetcheck', 'Monthly') }),
					C.createElement('option', { value: 'quarterly', text: t('budgetcheck', 'Quarterly') }),
					C.createElement('option', { value: 'yearly', text: t('budgetcheck', 'Yearly') }),
					C.createElement('option', { value: 'custom_interval', text: t('budgetcheck', 'Custom (months)') }),
					C.createElement('option', { value: 'schedule', text: t('budgetcheck', 'Specific dates') }),
				]);
				freqSelect.value = rule ? rule.frequency : 'monthly';
				wrap(form, t('budgetcheck', 'Repeat'), freqSelect, t('budgetcheck', 'Choose how often this should happen.'));
				const intervalSelect = C.createElement('select', { name: 'intervalCount', class: 'bc-input' }, [
					C.createElement('option', { value: '2', text: t('budgetcheck', 'Every 2 months') }),
					C.createElement('option', { value: '3', text: t('budgetcheck', 'Every 3 months') }),
					C.createElement('option', { value: '4', text: t('budgetcheck', 'Every 4 months') }),
					C.createElement('option', { value: '6', text: t('budgetcheck', 'Every 6 months') }),
					C.createElement('option', { value: '12', text: t('budgetcheck', 'Every 12 months') }),
					C.createElement('option', { value: '24', text: t('budgetcheck', 'Every 24 months') }),
					C.createElement('option', { value: '36', text: t('budgetcheck', 'Every 36 months') }),
				]);
				const existingInterval = rule && rule.intervalCount > 1 ? String(rule.intervalCount) : '2';
				const hasExistingOption = Array.from(intervalSelect.options).some((opt) => opt.value === existingInterval);
				if (!hasExistingOption) {
					intervalSelect.appendChild(C.createElement('option', {
						value: existingInterval,
						text: t('budgetcheck', 'Every {count} months').replace('{count}', existingInterval),
					}));
				}
				intervalSelect.value = existingInterval;
				const intervalWrap = C.createElement('label', { class: 'bc-field bc-field--full-width bc-recurring-interval-wrap' }, [
					C.createElement('span', { class: 'bc-field__label', text: t('budgetcheck', 'Custom interval') }),
					intervalSelect,
					C.createElement('span', { class: 'bc-field__hint', text: t('budgetcheck', 'Only used when Repeat is set to custom months.') }),
				]);
				form.appendChild(intervalWrap);
				const syncIntervalUi = () => {
					const custom = freqSelect.value === 'custom_interval';
					intervalWrap.hidden = !custom;
					intervalSelect.disabled = !custom;
				};
				freqSelect.addEventListener('change', syncIntervalUi);
				syncIntervalUi();
				const dateHintText = t('budgetcheck', 'Date and month fields use your Nextcloud language. Tables and summaries match. The browser\'s calendar popup may still follow your device language in some setups.');
				const startDh = 'bc-rec-dh-s-' + Math.random().toString(36).slice(2);
				const startPurposeId = 'bc-rec-start-purpose-' + Math.random().toString(36).slice(2);
				const startInput = C.createElement('input', {
					type: 'date', name: 'startDate', class: 'bc-input', autocomplete: 'off', required: true,
					value: rule ? String(rule.startDate) : Dates.isoDate(new Date()),
					attrs: { 'aria-describedby': startPurposeId + ' ' + startDh, lang: Ws.htmlLang },
				});
				const startPurposeHint = C.createElement('span', {
					id: startPurposeId,
					class: 'bc-field__hint',
					text: t('budgetcheck', 'First date when this rule can create a booking.'),
				});
				const startHint = C.createElement('span', { id: startDh, class: 'bc-field__hint', text: dateHintText });
				const startFieldWrap = C.createElement('label', { class: 'bc-field' }, [
					C.createElement('span', { class: 'bc-field__label', text: t('budgetcheck', 'Start date') }),
					startInput,
					startPurposeHint,
					startHint,
				]);
				form.appendChild(startFieldWrap);
				const endDh = 'bc-rec-dh-e-' + Math.random().toString(36).slice(2);
				const endSameDayWarningId = 'bc-rec-end-same-' + Math.random().toString(36).slice(2);
				const endInput = C.createElement('input', {
					type: 'date', name: 'endDate', class: 'bc-input', autocomplete: 'off',
					value: rule && rule.endDate ? String(rule.endDate) : '',
					attrs: { 'aria-describedby': endDh + ' ' + endSameDayWarningId, lang: Ws.htmlLang },
				});
				const endHint = C.createElement('span', { id: endDh, class: 'bc-field__hint', text: dateHintText });
				const endSameDayWarning = C.createElement('p', {
					id: endSameDayWarningId,
					class: 'bc-field__warning',
					hidden: true,
					attrs: { role: 'alert' },
					text: t('budgetcheck', 'Start and end date are the same. This rule can create at most one booking on that day and will not repeat afterward. Clear the end date if it should continue on your repeat schedule.'),
				});
				const endFieldWrap = C.createElement('label', { class: 'bc-field' }, [
					C.createElement('span', { class: 'bc-field__label', text: t('budgetcheck', 'End date (optional)') }),
					endInput,
					C.createElement('span', { class: 'bc-field__hint', text: t('budgetcheck', 'Leave empty if this rule should continue indefinitely.') }),
					endHint,
					endSameDayWarning,
				]);
				form.appendChild(endFieldWrap);
				const syncEndDateWarning = () => {
					const start = startInput.value.trim();
					const end = endInput.value.trim();
					const show = end !== ''
						&& start !== ''
						&& end === start
						&& Dates.isIsoCalendarDay(start)
						&& Dates.isIsoCalendarDay(end);
					const wasHidden = endSameDayWarning.hidden;
					endSameDayWarning.hidden = !show;
					if (show && wasHidden) {
						Msg.announce(endSameDayWarning.textContent || '', 'error');
					}
				};
				startInput.addEventListener('input', syncEndDateWarning);
				startInput.addEventListener('change', syncEndDateWarning);
				endInput.addEventListener('input', syncEndDateWarning);
				endInput.addEventListener('change', syncEndDateWarning);
				syncEndDateWarning();

				// ---- Specific dates (schedule) editor ----
				let syncRealignUiRef = null;
				const scheduleRows = C.createElement('div', { class: 'bc-schedule-editor__rows' });
				const scheduleStatus = C.createElement('p', {
					class: 'bc-field__hint bc-schedule-editor__status',
					attrs: { role: 'status', 'aria-live': 'polite' },
				});
				const scheduleAddBtn = C.createElement('button', {
					type: 'button',
					class: 'button bc-schedule-editor__add',
					text: t('budgetcheck', 'Add date'),
				});
				const syncScheduleStatus = () => {
					const count = scheduleRows.children.length;
					scheduleStatus.textContent = count === 1
						? t('budgetcheck', '1 date scheduled.')
						: t('budgetcheck', '{count} dates scheduled.').replace('{count}', String(count));
					scheduleAddBtn.disabled = count >= RECURRING_MAX_SCHEDULE_ENTRIES;
				};
				const addScheduleRow = (dateVal, amountVal, focus) => {
					if (scheduleRows.children.length >= RECURRING_MAX_SCHEDULE_ENTRIES) return;
					const row = C.createElement('div', { class: 'bc-schedule-editor__row' });
					const dateInput = C.createElement('input', {
						type: 'date', class: 'bc-input bc-schedule-editor__date', autocomplete: 'off',
						value: dateVal || '',
						attrs: { 'aria-label': t('budgetcheck', 'Scheduled date'), lang: Ws.htmlLang, 'data-bc-schedule-date': '1' },
					});
					const rowAmountInput = C.createElement('input', {
						type: 'text', inputmode: 'decimal', class: 'bc-input bc-schedule-editor__amount',
						value: amountVal || '',
						attrs: {
							'aria-label': t('budgetcheck', 'Amount for this date (optional)'),
							placeholder: t('budgetcheck', 'Default amount'),
							'data-bc-schedule-amount': '1',
						},
					});
					const removeBtn = C.createElement('button', {
						type: 'button',
						class: 'button bc-schedule-editor__remove',
						text: t('budgetcheck', 'Remove'),
						attrs: { 'aria-label': t('budgetcheck', 'Remove this date') },
					});
					removeBtn.addEventListener('click', () => {
						row.remove();
						if (scheduleRows.children.length === 0) {
							addScheduleRow('', '', false);
						}
						syncScheduleStatus();
						if (syncRealignUiRef) syncRealignUiRef();
						scheduleAddBtn.focus();
					});
					const notifyRealignPreview = () => {
						if (syncRealignUiRef) syncRealignUiRef();
					};
					dateInput.addEventListener('input', notifyRealignPreview);
					dateInput.addEventListener('change', notifyRealignPreview);
					row.appendChild(dateInput);
					row.appendChild(rowAmountInput);
					row.appendChild(removeBtn);
					scheduleRows.appendChild(row);
					if (window.BudgetCheckDates && typeof window.BudgetCheckDates.applyLocaleToTemporalInputs === 'function') {
						window.BudgetCheckDates.applyLocaleToTemporalInputs(row);
					}
					if (focus) dateInput.focus();
					syncScheduleStatus();
				};
				scheduleAddBtn.addEventListener('click', () => addScheduleRow('', '', true));
				const scheduleWrap = C.createElement('fieldset', { class: 'bc-field bc-field--full-width bc-schedule-editor', hidden: true }, [
					C.createElement('legend', { class: 'bc-field__label', text: t('budgetcheck', 'Scheduled dates') }),
					C.createElement('p', {
						class: 'bc-field__hint bc-field__hint--block',
						text: t('budgetcheck', 'Add one row for each date this rule should create a planned booking. Leave a row\'s amount empty to use the default amount above. Dates can be in any order; they are sorted automatically.'),
					}),
					scheduleRows,
					C.createElement('div', { class: 'bc-schedule-editor__footer' }, [scheduleAddBtn, scheduleStatus]),
				]);
				form.appendChild(scheduleWrap);
				if (rule && rule.frequency === 'schedule' && Array.isArray(rule.schedule)) {
					rule.schedule.forEach((entry) => {
						addScheduleRow(
							String(entry.date || ''),
							entry.amountMinor !== null && entry.amountMinor !== undefined ? minorToHuman(entry.amountMinor) : '',
							false
						);
					});
				}
				const syncScheduleUi = () => {
					const scheduleMode = freqSelect.value === 'schedule';
					scheduleWrap.hidden = !scheduleMode;
					startFieldWrap.hidden = scheduleMode;
					endFieldWrap.hidden = scheduleMode;
					startInput.disabled = scheduleMode;
					endInput.disabled = scheduleMode;
					amountLabelText.textContent = scheduleMode ? t('budgetcheck', 'Default amount') : t('budgetcheck', 'Amount');
					amountHint.textContent = scheduleMode
						? t('budgetcheck', 'Used for scheduled dates that do not set their own amount.')
						: t('budgetcheck', 'Enter the amount for each occurrence.');
					if (scheduleMode && scheduleRows.children.length === 0) {
						addScheduleRow('', '', false);
					}
					syncScheduleStatus();
					if (syncRealignUiRef) syncRealignUiRef();
				};
				freqSelect.addEventListener('change', syncScheduleUi);
				syncScheduleUi();
				const isActiveInput = C.createElement('input', {
					type: 'checkbox',
					name: 'isActive',
					value: '1',
					checked: rule ? !!rule.isActive : true,
				});
				form.appendChild(C.createElement('label', { class: 'bc-field bc-field--full-width bc-field--boolean' }, [
					C.createElement('span', { class: 'bc-field__label', text: t('budgetcheck', 'Rule status') }),
					C.createElement('span', { class: 'bc-boolean-control' }, [
						isActiveInput,
						C.createElement('span', {
							class: 'bc-boolean-control__text',
							text: t('budgetcheck', 'Rule is active'),
						}),
					]),
					C.createElement('span', {
						class: 'bc-field__hint',
						text: t('budgetcheck', 'Inactive rules stay listed but cannot generate new planned entries.'),
					}),
				]));
				let realignToggle = null;
				let realignDateInput = null;
				let realignDateWrap = null;
				let realignPreview = null;
				if (isEdit) {
					realignToggle = C.createElement('input', {
						type: 'checkbox',
						name: 'realignNextDue',
						value: '1',
					});
					realignDateInput = C.createElement('input', {
						type: 'date',
						name: 'realignFromDate',
						class: 'bc-input',
						autocomplete: 'off',
						value: rule ? String(rule.startDate) : Dates.isoDate(new Date()),
						attrs: { lang: Ws.htmlLang },
					});
					const realignModeHint = C.createElement('span', {
						class: 'bc-field__hint',
						text: t('budgetcheck', 'When enabled, the next due date is reset to this date when you save.'),
					});
					realignDateWrap = C.createElement('label', { class: 'bc-field', hidden: true }, [
						C.createElement('span', { class: 'bc-field__label', text: t('budgetcheck', 'Realign from date') }),
						realignDateInput,
						realignModeHint,
					]);
					const syncRealignModeHint = () => {
						realignModeHint.textContent = freqSelect.value === 'schedule'
							? t('budgetcheck', 'When enabled, the next due date jumps to the first scheduled date on or after this day when you save.')
							: t('budgetcheck', 'When enabled, the next due date is reset to this date when you save.');
					};
					freqSelect.addEventListener('change', syncRealignModeHint);
					syncRealignModeHint();
					realignPreview = C.createElement('span', { class: 'bc-field__hint' });
					const realignControl = C.createElement('label', { class: 'bc-field bc-field--full-width bc-field--boolean' }, [
						C.createElement('span', { class: 'bc-field__label', text: t('budgetcheck', 'Schedule alignment') }),
						C.createElement('span', { class: 'bc-boolean-control' }, [
							realignToggle,
							C.createElement('span', {
								class: 'bc-boolean-control__text',
								text: t('budgetcheck', 'Reset upcoming due date to the new schedule'),
							}),
						]),
						realignPreview,
					]);
					form.appendChild(realignControl);
					form.appendChild(realignDateWrap);
					const syncRealignUi = () => {
						const enabled = !!realignToggle.checked;
						realignDateWrap.hidden = !enabled;
						if (!enabled) {
							realignPreview.textContent = t('budgetcheck', 'Current next due date stays at {date}.')
								.replace('{date}', Dates.formatDisplayDate(rule.nextDueDate, Ws.htmlLang));
							return;
						}
						const raw = (realignDateInput.value || '').trim();
						if (!Dates.isIsoCalendarDay(raw)) {
							realignPreview.textContent = t('budgetcheck', 'Select a valid realign date.');
							return;
						}
						if (freqSelect.value === 'schedule') {
							const scheduleDates = Array.from(scheduleRows.children).map((scheduleRow) => {
								return String(scheduleRow.querySelector('[data-bc-schedule-date]')?.value || '').trim();
							}).filter((d) => Dates.isIsoCalendarDay(d));
							const snapped = snapScheduleDateOnOrAfter(scheduleDates, raw);
							if (snapped === null) {
								realignPreview.textContent = t('budgetcheck', 'No scheduled date on or after the realign date.');
							} else {
								realignPreview.textContent = t('budgetcheck', 'After saving, next due date will be {date}.')
									.replace('{date}', Dates.formatDisplayDate(snapped, Ws.htmlLang));
							}
							return;
						}
						realignPreview.textContent = t('budgetcheck', 'After saving, next due date will be {date}.')
							.replace('{date}', Dates.formatDisplayDate(raw, Ws.htmlLang));
					};
					syncRealignUiRef = syncRealignUi;
					realignToggle.addEventListener('change', syncRealignUi);
					realignDateInput.addEventListener('input', syncRealignUi);
					freqSelect.addEventListener('change', syncRealignUi);
					syncRealignUi();
				}

				form._collect = () => {
					const scheduleMode = freqSelect.value === 'schedule';
					const postingMode = (form.querySelector('input[name="postingMode"]:checked') || {}).value || 'book';
					const payload = {
						workspaceId: Ws.workspace.id,
						title: titleInput.value.trim(),
						direction: directionSelect.value,
						categoryId: catSelect.value ? Number.parseInt(catSelect.value, 10) : 0,
						amount: amountInput.value,
						frequency: freqSelect.value,
						intervalCount: freqSelect.value === 'custom_interval' ? (Number.parseInt(intervalSelect.value, 10) || 2) : 1,
						postingMode: postingMode === 'plan' ? 'plan' : 'book',
						isActive: isActiveInput.checked,
						realignNextDue: !!(realignToggle && realignToggle.checked),
						realignFromDate: realignDateInput ? realignDateInput.value.trim() : '',
					};
					if (scheduleMode) {
						payload.schedule = Array.from(scheduleRows.children).map((row) => ({
							date: String(row.querySelector('[data-bc-schedule-date]')?.value || '').trim(),
							amount: String(row.querySelector('[data-bc-schedule-amount]')?.value || '').trim(),
						}));
					} else {
						payload.startDate = startInput.value.trim();
						payload.endDate = endInput.value.trim();
					}
					return payload;
				};
				return form;
			},
			onSubmit: async ({ close, body }) => {
				const form = body;
				const payload = form && form._collect ? form._collect() : null;
				if (!payload) return false;
				const scheduleMode = payload.frequency === 'schedule';
				if (scheduleMode) {
					const cleaned = [];
					const seen = new Set();
					for (const row of (payload.schedule || [])) {
						const date = String(row.date || '').trim();
						const amount = String(row.amount || '').trim();
						if (date === '' && amount === '') continue;
						if (date === '' || !Dates.isIsoCalendarDay(date)) {
							Msg.announce(t('budgetcheck', 'Every scheduled row needs a valid date.'), 'error');
							return false;
						}
						if (seen.has(date)) {
							Msg.announce(
								t('budgetcheck', 'The date {date} is listed twice.').replace('{date}', Dates.formatDisplayDate(date, Ws.htmlLang)),
								'error'
							);
							return false;
						}
						seen.add(date);
						if (amount !== '') {
							try {
								Money.parseHuman(amount, decimals);
							} catch (e) {
								Msg.announce(e.message, 'error');
								return false;
							}
						}
						cleaned.push({ date, amount });
					}
					if (cleaned.length === 0) {
						Msg.announce(t('budgetcheck', 'Add at least one scheduled date.'), 'error');
						return false;
					}
					if (cleaned.length > RECURRING_MAX_SCHEDULE_ENTRIES) {
						Msg.announce(
							t('budgetcheck', 'A schedule can include at most {count} dates.')
								.replace('{count}', String(RECURRING_MAX_SCHEDULE_ENTRIES)),
							'error'
						);
						return false;
					}
					payload.schedule = cleaned;
				} else {
					const endRaw = String(payload.endDate || '').trim();
					if (!Dates.isIsoCalendarDay(payload.startDate) || (endRaw !== '' && !Dates.isIsoCalendarDay(endRaw))) {
						Msg.announce(t('budgetcheck', 'Invalid calendar date.'), 'error');
						return false;
					}
					payload.startDate = String(payload.startDate).trim();
					payload.endDate = endRaw;
					if (payload.endDate !== '' && payload.endDate < payload.startDate) {
						Msg.announce(t('budgetcheck', 'Invalid calendar date.'), 'error');
						return false;
					}
					if (payload.endDate !== '' && payload.endDate === payload.startDate) {
						const proceed = await C.confirmDialog({
							title: t('budgetcheck', 'Same start and end date?'),
							body: t('budgetcheck', 'Only one planned booking can be created on this date. Clear the end date if you want the rule to repeat on your schedule.'),
							confirmLabel: isEdit ? t('budgetcheck', 'Save changes') : t('budgetcheck', 'Add rule'),
						});
						if (!proceed) {
							return false;
						}
					}
				}
				try {
					Money.parseHuman(payload.amount, decimals);
				} catch (e) {
					Msg.announce(e.message, 'error');
					return false;
				}
				if (isEdit && payload.realignNextDue) {
					const realignRaw = String(payload.realignFromDate || '').trim();
					if (!Dates.isIsoCalendarDay(realignRaw)) {
						Msg.announce(t('budgetcheck', 'Select a valid realign date.'), 'error');
						return false;
					}
					if (scheduleMode) {
						const lastDate = payload.schedule.reduce((max, e) => (e.date > max ? e.date : max), '');
						if (lastDate !== '' && realignRaw > lastDate) {
							Msg.announce(t('budgetcheck', 'No scheduled date on or after the realign date.'), 'error');
							return false;
						}
					} else {
						if (realignRaw < payload.startDate) {
							Msg.announce(t('budgetcheck', 'Realign date must not be before start date.'), 'error');
							return false;
						}
						if (payload.endDate !== '' && realignRaw > payload.endDate) {
							Msg.announce(t('budgetcheck', 'Realign date must not be after end date.'), 'error');
							return false;
						}
					}
					payload.nextDueDate = realignRaw;
				}
				delete payload.realignNextDue;
				delete payload.realignFromDate;
				try {
					if (isEdit) {
						await Api.put('/apps/budgetcheck/api/recurring-rules/' + rule.id, payload);
						Msg.announce(t('budgetcheck', 'Rule updated.'), 'success');
					} else {
						await Api.post('/apps/budgetcheck/api/recurring-rules', payload);
						Msg.announce(t('budgetcheck', 'Rule created.'), 'success');
					}
					loadRecurring();
					close(true);
				} catch (err) {
					Msg.handleApiError(err, { reloadOnConflict: false });
					return false;
				}
			},
		});
	}

	async function deleteRecurring(rule) {
		if (!Ws.canManage) {
			Msg.announce(t('budgetcheck', 'Only managers can delete recurring rules.'), 'error');
			return;
		}
		const ok = await C.confirmDialog({
			title: t('budgetcheck', 'Delete this rule?'),
			body: t('budgetcheck', 'Existing transactions generated from this rule remain.'),
			confirmLabel: t('budgetcheck', 'Delete'),
			danger: true,
		});
		if (!ok) return;
		try {
			await Api.del('/apps/budgetcheck/api/recurring-rules/' + rule.id);
			Msg.announce(t('budgetcheck', 'Rule deleted.'), 'success');
			loadRecurring();
		} catch (err) {
			Msg.handleApiError(err);
		}
	}

	async function generateRecurring(rule, options = {}) {
		try {
			const fullPeriod = !!options.fullPeriod;
			if (fullPeriod && !Ws.canManage) {
				Msg.announce(t('budgetcheck', 'Only managers can create or edit recurring rules.'), 'error');
				return;
			}
			const dueCatchUp = !!options.dueCatchUp;
			const body = fullPeriod ? { mode: 'full_period' } : (dueCatchUp ? { mode: 'due' } : {});
			const response = await Api.post(
				'/apps/budgetcheck/api/recurring-rules/' + rule.id + '/generate',
				body
			);
			if (fullPeriod || dueCatchUp) {
				const count = Number.parseInt(String(response?.generated?.count || 0), 10) || 0;
				const skippedClosed = Number.parseInt(String(response?.generated?.skippedClosed || 0), 10) || 0;
				const asPlanned = !!(response?.generated?.asPlanned);
				let message;
				let kind = 'success';
				if (count === 0) {
					if (skippedClosed > 0) {
						message = t('budgetcheck', 'Nothing was booked — the due date falls in a closed month. Reopen the month to book it.');
						kind = 'warning';
					} else {
						message = t('budgetcheck', 'Nothing new to add — everything due is already on Transactions.');
					}
				} else if (asPlanned) {
					message = count === 1
						? t('budgetcheck', '1 planned reminder added.')
						: t('budgetcheck', '{count} planned reminders added.').replace('{count}', String(count));
				} else {
					message = count === 1
						? t('budgetcheck', '1 transaction booked.')
						: t('budgetcheck', '{count} transactions booked.').replace('{count}', String(count));
				}
				if (count > 0 && skippedClosed > 0) {
					message += ' ' + n('budgetcheck', '%n occurrence skipped — the month is closed.', '{count} occurrences skipped — the month is closed.', skippedClosed, { count: skippedClosed });
					kind = 'warning';
				}
				Msg.announce(message, kind);
			} else {
				const isPlan = rule.postingMode === 'plan';
				Msg.announce(
					isPlan
						? t('budgetcheck', 'Planned reminder added.')
						: t('budgetcheck', 'Transaction booked.'),
					'success'
				);
			}
			loadRecurring();
		} catch (err) {
			Msg.handleApiError(err);
		}
	}

	async function generateAllDueRecurring() {
		if (!Ws.workspace) return;
		try {
			const response = await Api.post('/apps/budgetcheck/api/recurring-rules/generate-due', {
				workspaceId: Ws.workspace.id,
			});
			const g = response?.generated || {};
			const count = Number.parseInt(String(g.generated || 0), 10) || 0;
			const rules = Number.parseInt(String(g.rulesProcessed || 0), 10) || 0;
			const skippedClosed = Number.parseInt(String(g.skippedClosed || 0), 10) || 0;
			const errCount = Array.isArray(g.errors) ? g.errors.length : 0;
			let message;
			let kind = 'success';
			if (count === 0 && rules === 0) {
				message = t('budgetcheck', 'Nothing is due right now.');
			} else if (count === 0) {
				if (skippedClosed > 0) {
					message = t('budgetcheck', 'Nothing was booked — occurrences fell into closed months. Reopen a month to book them.');
					kind = 'warning';
				} else {
					message = t('budgetcheck', 'Nothing new to add — everything due is already on Transactions.');
				}
			} else {
				message = n('budgetcheck', 'Added %n entry across {rules} rules.', 'Added {count} entries across {rules} rules.', count, { count: count, rules: rules });
			}
			if (count > 0 && skippedClosed > 0) {
				message += ' ' + n('budgetcheck', '%n occurrence skipped — the month is closed.', '{count} occurrences skipped — the month is closed.', skippedClosed, { count: skippedClosed });
				kind = 'warning';
			}
			if (errCount > 0) {
				message += ' ' + n('budgetcheck', '%n rule needed attention.', '{count} rules needed attention.', errCount, { count: errCount });
			}
			Msg.announce(message, errCount > 0 ? 'error' : kind);
			loadRecurring();
		} catch (err) {
			Msg.handleApiError(err);
		}
	}

	function setVal(form, name, value) {
		const el = form.querySelector('[name="' + name + '"]');
		if (el) el.value = value === null || value === undefined ? '' : value;
	}
	function getVal(form, name) {
		const el = form.querySelector('[name="' + name + '"]');
		return el ? String(el.value || '') : '';
	}
	function wrap(form, label, control, hint = '') {
		const children = [
			C.createElement('span', { class: 'bc-field__label', text: label }),
			control,
		];
		if (hint) {
			const hintId = 'bc-field-hint-' + Math.random().toString(36).slice(2);
			children.push(C.createElement('span', { id: hintId, class: 'bc-field__hint', text: hint }));
			if (control && typeof control.setAttribute === 'function') {
				const current = control.getAttribute('aria-describedby');
				control.setAttribute('aria-describedby', current ? (current + ' ' + hintId) : hintId);
			}
		}
		const wrapper = C.createElement('label', { class: 'bc-field' }, children);
		form.appendChild(wrapper);
	}

	// ------------------------------------------------------------------
	//  Payees (US-100): list + create + rename + merge + deactivate.
	// ------------------------------------------------------------------

	async function loadPayees() {
		const tbody = document.querySelector('[data-bc-payee-rows]');
		if (!tbody) return;
		try {
			const data = await Api.get('/apps/budgetcheck/api/payees', {
				workspaceId: Ws.workspace.id,
				includeInactive: '1',
			});
			tbody.replaceChildren();
			const list = data.payees || [];
			list.forEach((p) => tbody.appendChild(renderPayeeRow(p)));
			if (list.length === 0) {
				tbody.appendChild(C.createElement('tr', null, [
					C.createElement('td', { attrs: { colspan: '4' }, class: 'bc-loading', text: t('budgetcheck', 'No payees yet — they appear when bookings name a payee.') }),
				]));
			}
		} catch (err) {
			Msg.handleApiError(err);
		}
		document.querySelectorAll('[data-bc-action="open-create-payee"]').forEach((btn) => {
			btn.addEventListener('click', () => { void openPayeeModal(null); });
		});
	}

	function renderPayeeRow(p) {
		const tr = C.createElement('tr');
		tr.appendChild(C.createElement('td', { text: p.name, attrs: { 'data-cell': t('budgetcheck', 'Name') } }));
		tr.appendChild(C.createElement('td', { text: p.bookingCount === null || p.bookingCount === undefined ? '—' : String(p.bookingCount), attrs: { 'data-cell': t('budgetcheck', 'Bookings') } }));
		tr.appendChild(C.createElement('td', { text: p.isActive ? t('budgetcheck', 'Active') : t('budgetcheck', 'Inactive'), attrs: { 'data-cell': t('budgetcheck', 'Status') } }));
		if (Ws.canManage) {
			const actions = C.createElement('td', { class: 'bc-table-actions-cell' });
			const group = C.createElement('div', {
				class: 'bc-table-actions',
				attrs: { role: 'group', 'aria-label': t('budgetcheck', 'Actions for {title}').replace('{title}', p.name) },
			});
			const edit = C.createElement('button', { type: 'button', class: 'button', text: t('budgetcheck', 'Edit') });
			edit.addEventListener('click', () => { void openPayeeModal(p); });
			group.appendChild(edit);
			if (p.isActive) {
				const off = C.createElement('button', { type: 'button', class: 'button danger', text: t('budgetcheck', 'Deactivate') });
				off.addEventListener('click', () => { void deactivatePayee(p); });
				group.appendChild(off);
			}
			actions.appendChild(group);
			tr.appendChild(actions);
		}
		return tr;
	}

	async function openPayeeModal(payee) {
		const isEdit = !!payee;
		let allPayees = [];
		try {
			const data = await Api.get('/apps/budgetcheck/api/payees', { workspaceId: Ws.workspace.id });
			allPayees = data.payees || [];
		} catch (err) {
			Msg.handleApiError(err);
			return;
		}
		C.openModal({
			title: isEdit ? t('budgetcheck', 'Edit payee') : t('budgetcheck', 'New payee'),
			primaryLabel: isEdit ? t('budgetcheck', 'Save changes') : t('budgetcheck', 'Add payee'),
			render: () => {
				const form = C.createElement('form', { class: 'bc-form-grid bc-modal__form' });
				const name = C.createElement('input', { type: 'text', name: 'name', class: 'bc-input', maxlength: 180, required: true, value: payee ? payee.name : '' });
				wrap(form, t('budgetcheck', 'Name'), name, t('budgetcheck', 'The counterparty name as it appears on bookings.'));
				if (isEdit) {
					const mergeSelect = C.createElement('select', { name: 'mergeTargetId', class: 'bc-input' });
					mergeSelect.appendChild(C.createElement('option', { value: '', text: t('budgetcheck', 'Keep as separate payee') }));
					allPayees.filter((p) => String(p.id) !== String(payee.id)).forEach((p) => {
						mergeSelect.appendChild(C.createElement('option', { value: String(p.id), text: t('budgetcheck', 'Merge into: {name}').replace('{name}', p.name) }));
					});
					wrap(form, t('budgetcheck', 'Merge'), mergeSelect, t('budgetcheck', 'Merge this payee into another one — all bookings move and this payee is removed. Cannot be undone.'));
				}
				return form;
			},
			onSubmit: async ({ body: form }) => {
				const mergeTargetId = form.querySelector('[name="mergeTargetId"]')?.value || '';
				if (isEdit && mergeTargetId) {
					const target = allPayees.find((p) => String(p.id) === mergeTargetId);
					const ok = await C.confirmDialog({
						body: t('budgetcheck', 'Merge {source} into {target}? All bookings move and {source} is removed.')
							.replace('{source}', payee.name)
							.replace('{target}', target ? target.name : ''),
						confirmLabel: t('budgetcheck', 'Merge'),
						danger: true,
					});
					if (!ok) {
						return false;
					}
					await Api.put('/apps/budgetcheck/api/payees/' + payee.id, { action: 'mergeInto', targetId: Number(mergeTargetId) });
				} else if (isEdit) {
					await Api.put('/apps/budgetcheck/api/payees/' + payee.id, { name: form.querySelector('[name="name"]').value.trim() });
				} else {
					await Api.post('/apps/budgetcheck/api/payees', {
						workspaceId: Ws.workspace.id,
						name: form.querySelector('[name="name"]').value.trim(),
					});
				}
				loadPayees();
				return true;
			},
		});
	}

	async function deactivatePayee(p) {
		try {
			await Api.put('/apps/budgetcheck/api/payees/' + p.id, { isActive: false });
			Msg.announce(t('budgetcheck', 'Payee deactivated.'), 'success');
			loadPayees();
		} catch (err) {
			Msg.handleApiError(err);
		}
	}

	// ------------------------------------------------------------------
	//  Categorization rules (US-103): CRUD + CAS + backfill preview/apply.
	// ------------------------------------------------------------------

	async function loadCatRules() {
		const tbody = document.querySelector('[data-bc-catrule-rows]');
		if (!tbody) return;
		try {
			const data = await Api.get('/apps/budgetcheck/api/categorization-rules', { workspaceId: Ws.workspace.id });
			tbody.replaceChildren();
			const rules = data.rules || [];
			rules.forEach((r) => tbody.appendChild(renderCatRuleRow(r)));
			if (rules.length === 0) {
				tbody.appendChild(C.createElement('tr', null, [
					C.createElement('td', { attrs: { colspan: '9' }, class: 'bc-loading', text: t('budgetcheck', 'No rules yet. Rules fill in the category on import and offer suggestions in the editor.') }),
				]));
			}
		} catch (err) {
			Msg.handleApiError(err);
		}
		document.querySelectorAll('[data-bc-action="open-create-rule"]').forEach((btn) => {
			btn.addEventListener('click', () => { void openCatRuleModal(null); });
		});
		document.querySelectorAll('[data-bc-action="backfill-rules-preview"]').forEach((btn) => {
			btn.addEventListener('click', () => { void runBackfill(true); });
		});
		const exportLink = document.querySelector('[data-bc-rules-export]');
		if (exportLink && Ws.workspace) {
			exportLink.href = OC.generateUrl('/apps/budgetcheck/api/categorization-rules/export?workspaceId={workspaceId}', {
				workspaceId: Ws.workspace.id,
			});
		}
	}

	function catRuleFieldLabel(field) {
		return { title: t('budgetcheck', 'Title'), payee: t('budgetcheck', 'Payee'), notes: t('budgetcheck', 'Notes') }[field] || field;
	}
	function catRuleMatchLabel(m) {
		return { contains: t('budgetcheck', 'contains'), equals: t('budgetcheck', 'equals'), starts_with: t('budgetcheck', 'starts with') }[m] || m;
	}
	function catRuleDirectionLabel(d) {
		return { any: t('budgetcheck', 'Any'), income: t('budgetcheck', 'Income'), expense: t('budgetcheck', 'Expense') }[d] || d;
	}

	function renderCatRuleRow(r) {
		const tr = C.createElement('tr');
		tr.appendChild(C.createElement('td', { text: String(r.priority), attrs: { 'data-cell': t('budgetcheck', 'Priority') } }));
		tr.appendChild(C.createElement('td', { text: catRuleFieldLabel(r.matchField), attrs: { 'data-cell': t('budgetcheck', 'Field') } }));
		tr.appendChild(C.createElement('td', { text: catRuleMatchLabel(r.matchType) + (r.useRegex ? ' (regex)' : ''), attrs: { 'data-cell': t('budgetcheck', 'Match') } }));
		tr.appendChild(C.createElement('td', { text: r.pattern, attrs: { 'data-cell': t('budgetcheck', 'Pattern') } }));
		tr.appendChild(C.createElement('td', { text: catRuleDirectionLabel(r.direction), attrs: { 'data-cell': t('budgetcheck', 'Direction') } }));
		tr.appendChild(C.createElement('td', { text: r.categoryName || ('#' + r.categoryId), attrs: { 'data-cell': t('budgetcheck', 'Category') } }));
		tr.appendChild(C.createElement('td', { text: String(r.hitCount), attrs: { 'data-cell': t('budgetcheck', 'Hits') } }));
		tr.appendChild(C.createElement('td', { text: r.isActive ? t('budgetcheck', 'Active') : t('budgetcheck', 'Inactive'), attrs: { 'data-cell': t('budgetcheck', 'Status') } }));
		if (Ws.canManage) {
			const actions = C.createElement('td', { class: 'bc-table-actions-cell' });
			const group = C.createElement('div', {
				class: 'bc-table-actions',
				attrs: { role: 'group', 'aria-label': t('budgetcheck', 'Actions for rule {title}').replace('{title}', r.pattern) },
			});
			const edit = C.createElement('button', { type: 'button', class: 'button', text: t('budgetcheck', 'Edit') });
			edit.addEventListener('click', () => { void openCatRuleModal(r); });
			group.appendChild(edit);
			if (r.isActive) {
				const off = C.createElement('button', { type: 'button', class: 'button danger', text: t('budgetcheck', 'Deactivate') });
				off.addEventListener('click', () => { void deactivateCatRule(r); });
				group.appendChild(off);
			}
			actions.appendChild(group);
			tr.appendChild(actions);
		}
		return tr;
	}

	async function openCatRuleModal(rule) {
		const isEdit = !!rule;
		let categories = [];
		try {
			const data = await Api.get('/apps/budgetcheck/api/categories', { workspaceId: Ws.workspace.id });
			categories = (data.categories || []).filter((c) => c.isActive);
		} catch (err) {
			Msg.handleApiError(err);
			return;
		}
		C.openModal({
			title: isEdit ? t('budgetcheck', 'Edit rule') : t('budgetcheck', 'New rule'),
			primaryLabel: isEdit ? t('budgetcheck', 'Save changes') : t('budgetcheck', 'Add rule'),
			render: () => {
				const form = C.createElement('form', { class: 'bc-form-grid bc-modal__form' });
				const fieldSelect = C.createElement('select', { name: 'matchField', class: 'bc-input' }, [
					C.createElement('option', { value: 'title', text: t('budgetcheck', 'Title') }),
					C.createElement('option', { value: 'payee', text: t('budgetcheck', 'Payee') }),
					C.createElement('option', { value: 'notes', text: t('budgetcheck', 'Notes') }),
				]);
				if (rule) fieldSelect.value = rule.matchField;
				wrap(form, t('budgetcheck', 'Match field'), fieldSelect, t('budgetcheck', 'Which booking field the pattern is checked against.'));
				const typeSelect = C.createElement('select', { name: 'matchType', class: 'bc-input' }, [
					C.createElement('option', { value: 'contains', text: t('budgetcheck', 'contains') }),
					C.createElement('option', { value: 'equals', text: t('budgetcheck', 'equals') }),
					C.createElement('option', { value: 'starts_with', text: t('budgetcheck', 'starts with') }),
				]);
				if (rule) typeSelect.value = rule.matchType;
				wrap(form, t('budgetcheck', 'Match type'), typeSelect, t('budgetcheck', 'Literal text matching — case and spacing are normalized automatically.'));
				const pattern = C.createElement('input', { type: 'text', name: 'pattern', class: 'bc-input', maxlength: 255, required: true, value: rule ? rule.pattern : '' });
				wrap(form, t('budgetcheck', 'Pattern'), pattern, t('budgetcheck', 'Text the field must match — for example ‘REWE’ or ‘salary’.'));
				const directionSelect = C.createElement('select', { name: 'direction', class: 'bc-input' }, [
					C.createElement('option', { value: 'any', text: t('budgetcheck', 'Any direction') }),
					C.createElement('option', { value: 'income', text: t('budgetcheck', 'Income only') }),
					C.createElement('option', { value: 'expense', text: t('budgetcheck', 'Expense only') }),
				]);
				if (rule) directionSelect.value = rule.direction;
				wrap(form, t('budgetcheck', 'Direction'), directionSelect, t('budgetcheck', 'Limit the rule to income or expense bookings.'));
				const catSelect = C.createElement('select', { name: 'categoryId', class: 'bc-input', required: true });
				categories.forEach((c) => {
					catSelect.appendChild(C.createElement('option', { value: String(c.id), text: c.name + ' (' + c.type + ')' }));
				});
				if (rule) catSelect.value = String(rule.categoryId);
				wrap(form, t('budgetcheck', 'Category'), catSelect, t('budgetcheck', 'The category applied when the rule matches.'));
				const prio = C.createElement('input', { type: 'number', name: 'priority', class: 'bc-input', step: '1', value: rule ? rule.priority : 100 });
				wrap(form, t('budgetcheck', 'Priority'), prio, t('budgetcheck', 'Lower numbers win when several rules could match.'));
				const regexRow = C.createElement('label', { class: 'bc-field bc-field--full-width bc-field--boolean' });
				regexRow.appendChild(C.createElement('span', { class: 'bc-field__label', text: t('budgetcheck', 'Advanced') }));
				const regexBool = C.createElement('span', { class: 'bc-boolean-control' });
				const regexInput = C.createElement('input', { type: 'checkbox', name: 'useRegex', value: '1' });
				regexInput.checked = !!(rule && rule.useRegex);
				regexBool.appendChild(regexInput);
				regexBool.appendChild(C.createElement('span', { class: 'bc-boolean-control__text', text: t('budgetcheck', 'Treat pattern as regular expression (advanced)') }));
				regexRow.appendChild(regexBool);
				form.appendChild(regexRow);
				return form;
			},
			onSubmit: async ({ body: form }) => {
				const payload = {
					workspaceId: Ws.workspace.id,
					matchField: form.querySelector('[name="matchField"]').value,
					matchType: form.querySelector('[name="matchType"]').value,
					pattern: form.querySelector('[name="pattern"]').value.trim(),
					direction: form.querySelector('[name="direction"]').value,
					categoryId: Number(form.querySelector('[name="categoryId"]').value),
					priority: Number(form.querySelector('[name="priority"]').value) || 100,
					useRegex: form.querySelector('[name="useRegex"]').checked,
				};
				if (isEdit) {
					payload.version = rule.version;
					await Api.put('/apps/budgetcheck/api/categorization-rules/' + rule.id, payload);
				} else {
					await Api.post('/apps/budgetcheck/api/categorization-rules', payload);
				}
				loadCatRules();
				return true;
			},
		});
	}

	async function deactivateCatRule(r) {
		try {
			await Api.post('/apps/budgetcheck/api/categorization-rules/' + r.id + '/deactivate', {});
			Msg.announce(t('budgetcheck', 'Rule deactivated.'), 'success');
			loadCatRules();
		} catch (err) {
			Msg.handleApiError(err);
		}
	}

	async function runBackfill(dryRun) {
		const hint = document.querySelector('[data-bc-backfill-result]');
		try {
			const res = await Api.post('/apps/budgetcheck/api/categorization-rules/backfill', {
				workspaceId: Ws.workspace.id,
				dryRun: dryRun,
			});
			const r = res.result || {};
			if (dryRun) {
				const msg = t('budgetcheck', 'Preview: {matched} of {scanned} uncategorized bookings would be filled. Apply now?')
					.replace('{matched}', String(r.matched || 0))
					.replace('{scanned}', String(r.scanned || 0));
				if (hint) hint.textContent = msg;
				if ((r.matched || 0) > 0) {
					const ok = await C.confirmDialog({
						body: msg,
						confirmLabel: t('budgetcheck', 'Apply'),
					});
					if (ok) {
						await runBackfill(false);
					}
				}
			} else {
				Msg.announce(t('budgetcheck', 'Applied rules to {count} bookings.').replace('{count}', String(r.updated || 0)), 'success');
			}
		} catch (err) {
			Msg.handleApiError(err);
		}
	}

	// ------------------------------------------------------------------
	//  Notifications (US-400): per-user alert preferences.
	// ------------------------------------------------------------------

	async function loadAlertPrefs() {
		const form = document.querySelector('[data-bc-alert-prefs-form]');
		if (!form || !Ws.workspace) return;
		try {
			const res = await Api.get('/apps/budgetcheck/api/workspaces/' + Ws.workspace.id + '/alert-preferences');
			const p = res.preferences || {};
			const master = form.querySelector('[data-bc-alert-master]');
			if (master) master.checked = !!p.alertsEnabled;
			const types = p.types || {};
			const map = { typeBudget: 'budget', typeRecurring: 'recurring', typeDigest: 'digest', typeSavings: 'savings' };
			Object.keys(map).forEach((key) => {
				const input = form.querySelector('[name="' + key + '"][type="checkbox"]');
				if (input) input.checked = types[map[key]] !== false;
			});
			const threshold = form.querySelector('[data-bc-alert-threshold]');
			if (threshold && p.thresholdPercent) threshold.value = String(p.thresholdPercent);
			const qs = form.querySelector('[name="quietStart"]');
			const qe = form.querySelector('[name="quietEnd"]');
			if (qs && p.quietStart) qs.value = p.quietStart;
			if (qe && p.quietEnd) qe.value = p.quietEnd;
			const email = form.querySelector('[name="emailEnabled"][type="checkbox"]');
			if (email) email.checked = p.emailEnabled === true;
			const widget = form.querySelector('[name="dashboardWidgetEnabled"][type="checkbox"]');
			if (widget) widget.checked = p.dashboardWidgetEnabled !== false;
		} catch (err) {
			Msg.handleApiError(err);
		}
	}

	function wireAlertPrefsForm() {
		const form = document.querySelector('[data-bc-alert-prefs-form]');
		if (!form) return;
		form.addEventListener('submit', async (ev) => {
			ev.preventDefault();
			const checked = (name) => !!form.querySelector('[name="' + name + '"][type="checkbox"]')?.checked;
			const payload = {
				alertsEnabled: checked('alertsEnabled'),
				typeBudget: checked('typeBudget'),
				typeRecurring: checked('typeRecurring'),
				typeDigest: checked('typeDigest'),
				typeSavings: checked('typeSavings'),
				thresholdPercent: Number(form.querySelector('[data-bc-alert-threshold]')?.value) || 80,
				quietStart: form.querySelector('[name="quietStart"]')?.value || '',
				quietEnd: form.querySelector('[name="quietEnd"]')?.value || '',
				emailEnabled: checked('emailEnabled'),
				dashboardWidgetEnabled: checked('dashboardWidgetEnabled'),
			};
			try {
				await Api.put('/apps/budgetcheck/api/workspaces/' + Ws.workspace.id + '/alert-preferences', payload);
				Msg.announce(t('budgetcheck', 'Notification settings saved.'), 'success');
			} catch (err) {
				Msg.handleApiError(err);
			}
		});
	}

	// ------------------------------------------------------------------
	//  Alert log (NH-04): the member's own fired alerts.
	// ------------------------------------------------------------------

	async function loadAlertLog() {
		const tbody = document.querySelector('[data-bc-alertlog-rows]');
		if (!tbody || !Ws.workspace) return;
		try {
			const res = await Api.get('/apps/budgetcheck/api/workspaces/' + Ws.workspace.id + '/alerts', { limit: 100 });
			tbody.replaceChildren();
			const alerts = res.alerts || [];
			const typeLabels = {
				budget: t('budgetcheck', 'Budget threshold'),
				recurring: t('budgetcheck', 'Recurring'),
				digest: t('budgetcheck', 'Digest'),
				savings: t('budgetcheck', 'Savings'),
			};
			alerts.forEach((a) => {
				const tr = C.createElement('tr');
				tr.appendChild(C.createElement('td', {
					text: Dates && Dates.formatDisplayDateTime ? Dates.formatDisplayDateTime(a.firedAt) : String(a.firedAt),
					attrs: { 'data-cell': t('budgetcheck', 'When') },
				}));
				tr.appendChild(C.createElement('td', { text: typeLabels[a.type] || a.type, attrs: { 'data-cell': t('budgetcheck', 'Type') } }));
				tr.appendChild(C.createElement('td', { text: a.subject, attrs: { 'data-cell': t('budgetcheck', 'Alert') } }));
				tbody.appendChild(tr);
			});
			if (alerts.length === 0) {
				tbody.appendChild(C.createElement('tr', null, [
					C.createElement('td', { attrs: { colspan: '3' }, class: 'bc-loading', text: t('budgetcheck', 'No alerts yet.') }),
				]));
			}
		} catch (err) {
			Msg.handleApiError(err);
		}
	}

	function boot(deps) {
		Api = deps.Api;
		Msg = deps.Messaging;
		C = deps.Components;
		Money = deps.Money;
		Dates = deps.Dates;
		Ws = deps.Workspace;
		SpecialsView = deps.SpecialsView || null;
		EntityPicker = deps.EntityPicker || null;
		CatalogPickers = deps.CatalogPickers || null;
		if (typeof state !== 'undefined' && state && Object.prototype.hasOwnProperty.call(state, 'yearMonth') && state.yearMonth == null && typeof initialYearMonth === 'function') {
			state.yearMonth = initialYearMonth();
		}
		if (typeof dashState !== 'undefined' && dashState && Object.prototype.hasOwnProperty.call(dashState, 'yearMonth') && dashState.yearMonth == null && typeof initialYearMonth === 'function') {
			dashState.yearMonth = initialYearMonth();
		}
		pageInit();
	}

	if (!window.BudgetCheck || typeof window.BudgetCheck.onReady !== 'function') {
		return;
	}
	window.BudgetCheck.onReady(boot, {
		required: ['Api', 'Messaging', 'Components', 'Money', 'Dates', 'Workspace'],
		optional: ['SpecialsView', 'EntityPicker', 'CatalogPickers'],
	});

})();
