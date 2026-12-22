<?php

declare(strict_types=1);

return [
	'routes' => [
		// Page (HTML) routes — workspace-scoped via ?workspaceId= query param.
		// Type-aware redirects are enforced server-side (see PageController).
		['name' => 'page#index',        'url' => '/',             'verb' => 'GET'],
		['name' => 'page#dashboard',    'url' => '/dashboard',    'verb' => 'GET'],
		['name' => 'page#transactions', 'url' => '/transactions', 'verb' => 'GET'],
		['name' => 'page#import',       'url' => '/import',       'verb' => 'GET'],
		['name' => 'page#budgets',      'url' => '/budgets',      'verb' => 'GET'],
		['name' => 'page#monthly',      'url' => '/monthly',      'verb' => 'GET'],
		['name' => 'page#period',       'url' => '/period',       'verb' => 'GET'],
		['name' => 'page#yearly',       'url' => '/yearly',       'verb' => 'GET'],
		['name' => 'page#fire',         'url' => '/fire',         'verb' => 'GET'],
		['name' => 'page#workspaceOverview', 'url' => '/workspaces', 'verb' => 'GET'],
		['name' => 'page#settings',     'url' => '/settings',     'verb' => 'GET'],
		['name' => 'page#getTheApp',    'url' => '/get-the-app',  'verb' => 'GET'],
		// Keep the requirement literal (route files load without the app autoloader).
		// tests/Unit/Controller/WorkspaceSettingsPagesContractTest pins it to WorkspaceSettingsSectionCatalog::routeRequirement().
		['name' => 'page#settingsSection', 'url' => '/settings/{section}', 'verb' => 'GET',
			'requirements' => ['section' => 'planning-view|workspace|tax|fire|categories|payees|categorization-rules|budget-defaults|booking-statuses|members|recurring|notifications|alerts|help']],
		['name' => 'page#appSettings',  'url' => '/app-settings', 'verb' => 'GET'],
		// Keep the requirement literal (route files load without the app autoloader).
		// tests/Unit/Controller/AppSettingsPagesContractTest pins it to AppSettingsSectionCatalog::routeRequirement().
		['name' => 'page#appSettingsSection', 'url' => '/app-settings/{section}', 'verb' => 'GET',
			'requirements' => ['section' => 'access|admins|defaults|agent|transfer|support']],
		['name' => 'export#categorizationRules', 'url' => '/api/categorization-rules/export', 'verb' => 'GET'],
		['name' => 'export#householdYearly', 'url' => '/export/household-yearly', 'verb' => 'GET'],
		['name' => 'export#projectPeriod', 'url' => '/export/project-period', 'verb' => 'GET'],
['name' => 'export#transactions', 'url' => '/export/transactions', 'verb' => 'GET'],

		// JSON workspace + member routes
		['name' => 'api#listWorkspaces',     'url' => '/api/workspaces',                   'verb' => 'GET'],
		['name' => 'api#createWorkspace',    'url' => '/api/workspaces',                   'verb' => 'POST'],
		// Strict integer ids: without 'requirements' the AppFramework coerces
		// '2e3'->2000, '2.9'->2, ' 5'->5 before validateId() runs (bc-m1).
		['name' => 'api#getWorkspace',       'url' => '/api/workspaces/{id}',              'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
		['name' => 'api#updateWorkspace',    'url' => '/api/workspaces/{id}',              'verb' => 'PUT', 'requirements' => ['id' => '\\d+']],
		['name' => 'api#previewWorkspaceDelete', 'url' => '/api/workspaces/{id}/delete-impact', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
		['name' => 'api#deleteWorkspace',    'url' => '/api/workspaces/{id}',              'verb' => 'DELETE', 'requirements' => ['id' => '\\d+']],
		['name' => 'api#updateTaxMode',      'url' => '/api/workspaces/{id}/tax-mode',     'verb' => 'PUT', 'requirements' => ['id' => '\\d+']],
		['name' => 'api#getWorkspaceFavorites', 'url' => '/api/workspace-favorites', 'verb' => 'GET'],
		['name' => 'api#saveWorkspaceFavorites', 'url' => '/api/workspace-favorites', 'verb' => 'PUT'],
		['name' => 'api#listBookingStatuses', 'url' => '/api/booking-statuses', 'verb' => 'GET'],
		['name' => 'api#createBookingStatus', 'url' => '/api/booking-statuses', 'verb' => 'POST'],
		['name' => 'api#updateBookingStatus', 'url' => '/api/booking-statuses/{id}', 'verb' => 'PUT', 'requirements' => ['id' => '\\d+']],
		['name' => 'api#deactivateBookingStatus', 'url' => '/api/booking-statuses/{id}/deactivate', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
		['name' => 'api#listMembers',        'url' => '/api/workspaces/{id}/members',      'verb' => 'GET', 'requirements' => ['id' => '\\d+']],
		['name' => 'api#addMember',          'url' => '/api/workspaces/{id}/members',      'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
		['name' => 'api#updateMember',       'url' => '/api/workspace-members/{id}',       'verb' => 'PUT', 'requirements' => ['id' => '\\d+']],
		['name' => 'api#removeMember',       'url' => '/api/workspace-members/{id}',       'verb' => 'DELETE', 'requirements' => ['id' => '\\d+']],
		['name' => 'api#addGroupMember',     'url' => '/api/workspaces/{id}/group-members', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
		['name' => 'api#updateGroupMember',  'url' => '/api/workspace-group-members/{id}',  'verb' => 'PUT', 'requirements' => ['id' => '\\d+']],
		['name' => 'api#removeGroupMember',  'url' => '/api/workspace-group-members/{id}',  'verb' => 'DELETE', 'requirements' => ['id' => '\\d+']],

		// Categories
		['name' => 'api#listCategories',     'url' => '/api/categories',                   'verb' => 'GET'],
		['name' => 'api#createCategory',     'url' => '/api/categories',                   'verb' => 'POST'],
		['name' => 'api#updateCategory',     'url' => '/api/categories/{id}',              'verb' => 'PUT', 'requirements' => ['id' => '\\d+']],
		['name' => 'api#deactivateCategory', 'url' => '/api/categories/{id}/deactivate',   'verb' => 'POST', 'requirements' => ['id' => '\\d+']],

		// Transactions
		['name' => 'api#listTransactions',   'url' => '/api/transactions',                 'verb' => 'GET'],
		['name' => 'api#createTransaction',  'url' => '/api/transactions',                 'verb' => 'POST'],
		['name' => 'api#previewTransactionImport', 'url' => '/api/transactions/import/preview', 'verb' => 'POST'],
		['name' => 'api#commitTransactionImport', 'url' => '/api/transactions/import/commit', 'verb' => 'POST'],
		['name' => 'api#getImportPreferences', 'url' => '/api/workspaces/{workspaceId}/import-preferences', 'verb' => 'GET', 'requirements' => ['workspaceId' => '\\d+']],
		['name' => 'api#saveImportPreferences', 'url' => '/api/workspaces/{workspaceId}/import-preferences', 'verb' => 'PUT', 'requirements' => ['workspaceId' => '\\d+']],
		['name' => 'api#getSummaryViewPreferences', 'url' => '/api/workspaces/{workspaceId}/summary-view-preferences', 'verb' => 'GET', 'requirements' => ['workspaceId' => '\\d+']],
		['name' => 'api#saveSummaryViewPreferences', 'url' => '/api/workspaces/{workspaceId}/summary-view-preferences', 'verb' => 'PUT', 'requirements' => ['workspaceId' => '\\d+']],
		['name' => 'api#updateTransaction',  'url' => '/api/transactions/{id}',            'verb' => 'PUT', 'requirements' => ['id' => '\\d+']],
		['name' => 'api#deleteTransaction',  'url' => '/api/transactions/{id}',            'verb' => 'DELETE', 'requirements' => ['id' => '\\d+']],
		['name' => 'api#listTransactionAttachments', 'url' => '/api/transactions/{transactionId}/attachments', 'verb' => 'GET', 'requirements' => ['transactionId' => '\\d+']],
		['name' => 'api#uploadTransactionAttachment', 'url' => '/api/transactions/{transactionId}/attachments', 'verb' => 'POST', 'requirements' => ['transactionId' => '\\d+']],
		['name' => 'api#deleteTransactionAttachment', 'url' => '/api/transaction-attachments/{id}', 'verb' => 'DELETE', 'requirements' => ['id' => '\\d+']],
		['name' => 'api#replaceTransactionAttachment', 'url' => '/api/transaction-attachments/{id}/replace', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
		['name' => 'attachment#download', 'url' => '/api/transaction-attachments/{id}', 'verb' => 'GET', 'requirements' => ['id' => '\\d+']],

		// Recurring rules
		['name' => 'api#listRecurringRules',     'url' => '/api/recurring-rules',                  'verb' => 'GET'],
		['name' => 'api#createRecurringRule',    'url' => '/api/recurring-rules',                  'verb' => 'POST'],
		['name' => 'api#updateRecurringRule',    'url' => '/api/recurring-rules/{id}',             'verb' => 'PUT', 'requirements' => ['id' => '\\d+']],
		['name' => 'api#deleteRecurringRule',    'url' => '/api/recurring-rules/{id}',             'verb' => 'DELETE', 'requirements' => ['id' => '\\d+']],
		['name' => 'api#generateFromRecurringRule', 'url' => '/api/recurring-rules/{id}/generate', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
		['name' => 'api#generateDueRecurringRules', 'url' => '/api/recurring-rules/generate-due', 'verb' => 'POST'],

		// Budgets and savings
		['name' => 'api#listBudgets',        'url' => '/api/budgets',                       'verb' => 'GET'],
		['name' => 'api#bulkUpsertBudgets',  'url' => '/api/budgets/bulk-upsert',           'verb' => 'POST'],
		['name' => 'api#generatePlannedFromBudgets', 'url' => '/api/budgets/generate-planned', 'verb' => 'POST'],
		['name' => 'api#listBudgetDefaults', 'url' => '/api/budget-defaults',               'verb' => 'GET'],
		['name' => 'api#bulkUpsertBudgetDefaults', 'url' => '/api/budget-defaults/bulk-upsert', 'verb' => 'POST'],
		['name' => 'api#getSavingsTarget',   'url' => '/api/savings-target',                'verb' => 'GET'],
		['name' => 'api#saveSavingsTarget',  'url' => '/api/savings-target',                'verb' => 'POST'],

		// Payees (normalized counterparty dimension)
		['name' => 'api#listPayees',         'url' => '/api/payees',                        'verb' => 'GET'],
		['name' => 'api#createPayee',        'url' => '/api/payees',                        'verb' => 'POST'],
		['name' => 'api#updatePayee',        'url' => '/api/payees/{id}',                   'verb' => 'PUT', 'requirements' => ['id' => '\\d+']],
		['name' => 'api#payeeMergeSuggestions', 'url' => '/api/payees/merge-suggestions',   'verb' => 'GET'],

		// Categorization rules (manager-gated writes, viewer reads)
		['name' => 'api#listCategorizationRules',    'url' => '/api/categorization-rules',  'verb' => 'GET'],
		['name' => 'api#createCategorizationRule',   'url' => '/api/categorization-rules',  'verb' => 'POST'],
		['name' => 'api#updateCategorizationRule',   'url' => '/api/categorization-rules/{id}', 'verb' => 'PUT', 'requirements' => ['id' => '\\d+']],
		['name' => 'api#deactivateCategorizationRule', 'url' => '/api/categorization-rules/{id}/deactivate', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
		['name' => 'api#backfillCategorizationRules', 'url' => '/api/categorization-rules/backfill', 'verb' => 'POST'],
		['name' => 'api#suggestCategory',    'url' => '/api/categories/suggest',            'verb' => 'GET'],

		// Analytics insights (read-only)
		['name' => 'api#categoryTrend',      'url' => '/api/category-trend',                'verb' => 'GET'],
		['name' => 'api#topPayees',          'url' => '/api/top-payees',                    'verb' => 'GET'],
		['name' => 'api#monthForecast',      'url' => '/api/month-forecast',                'verb' => 'GET'],
		['name' => 'api#fireSummary',        'url' => '/api/fire-summary',                  'verb' => 'GET'],

		// Alert preferences + alert center (per-user)
		['name' => 'api#getAlertPreferences', 'url' => '/api/workspaces/{workspaceId}/alert-preferences', 'verb' => 'GET', 'requirements' => ['workspaceId' => '\\d+']],
		['name' => 'api#saveAlertPreferences', 'url' => '/api/workspaces/{workspaceId}/alert-preferences', 'verb' => 'PUT', 'requirements' => ['workspaceId' => '\\d+']],
		['name' => 'api#listAlerts',         'url' => '/api/workspaces/{workspaceId}/alerts', 'verb' => 'GET', 'requirements' => ['workspaceId' => '\\d+']],

		// Summaries
		['name' => 'api#monthlySummary',     'url' => '/api/monthly-summary',               'verb' => 'GET'],
		['name' => 'api#monthlyClose',       'url' => '/api/monthly-close',                 'verb' => 'POST'],
		['name' => 'api#monthlyReopen',      'url' => '/api/monthly-reopen',                'verb' => 'POST'],
		['name' => 'api#yearlySummary',      'url' => '/api/yearly-summary',                'verb' => 'GET'],
		['name' => 'api#yearlyCategoryCompare', 'url' => '/api/yearly-category-compare',    'verb' => 'GET'],
		['name' => 'api#projectPeriodSummary', 'url' => '/api/project-period-summary',      'verb' => 'GET'],

		// Admin directory lookup for member assignment (manager+ scoped)
		['name' => 'api#searchUsers',        'url' => '/api/admin/users',                   'verb' => 'GET'],
		['name' => 'api#searchGroups',       'url' => '/api/admin/groups',                  'verb' => 'GET'],

		// App-wide policy (admins): app admin uids, default tz/currency
		['name' => 'api#getAppPolicy',       'url' => '/api/admin/policy',                  'verb' => 'GET'],
		['name' => 'api#saveAppPolicy',      'url' => '/api/admin/policy',                  'verb' => 'POST'],

		// ── Config & data transfer (test → production) ──────────────────
		['name' => 'transfer_api#status',    'url' => '/api/admin/transfer/status',         'verb' => 'GET'],
		['name' => 'transfer_api#export',    'url' => '/api/admin/transfer/export',         'verb' => 'POST'],
		['name' => 'transfer_api#preview',   'url' => '/api/admin/transfer/preview',        'verb' => 'POST'],
		['name' => 'transfer_api#apply',     'url' => '/api/admin/transfer/apply',          'verb' => 'POST'],
		['name' => 'transfer_api#reconcile', 'url' => '/api/admin/transfer/reconcile',      'verb' => 'POST'],

		// Free BudgetCheck Mobile companion API (COMPANION-APP.md v2.0 — no license gates)
		['name' => 'mobile_api#bootstrap', 'url' => '/api/mobile/v1/bootstrap', 'verb' => 'GET'],
		['name' => 'mobile_api#listWorkspaces', 'url' => '/api/mobile/v1/workspaces', 'verb' => 'GET'],
		['name' => 'mobile_api#createWorkspace', 'url' => '/api/mobile/v1/workspaces', 'verb' => 'POST'],
		['name' => 'mobile_api#updateWorkspace', 'url' => '/api/mobile/v1/workspaces/{workspaceId}', 'verb' => 'PUT', 'requirements' => ['workspaceId' => '\\d+']],
		['name' => 'mobile_api#deleteWorkspace', 'url' => '/api/mobile/v1/workspaces/{workspaceId}', 'verb' => 'DELETE', 'requirements' => ['workspaceId' => '\\d+']],
		['name' => 'mobile_api#home', 'url' => '/api/mobile/v1/workspaces/{workspaceId}/home', 'verb' => 'GET', 'requirements' => ['workspaceId' => '\\d+']],
		['name' => 'mobile_api#monthlySummary', 'url' => '/api/mobile/v1/workspaces/{workspaceId}/monthly-summary', 'verb' => 'GET', 'requirements' => ['workspaceId' => '\\d+']],
		['name' => 'mobile_api#yearlySummary', 'url' => '/api/mobile/v1/workspaces/{workspaceId}/yearly-summary', 'verb' => 'GET', 'requirements' => ['workspaceId' => '\\d+']],
		['name' => 'mobile_api#yearlyCategoryCompare', 'url' => '/api/mobile/v1/workspaces/{workspaceId}/yearly-category-compare', 'verb' => 'GET', 'requirements' => ['workspaceId' => '\\d+']],
		['name' => 'mobile_api#listPayees', 'url' => '/api/mobile/v1/workspaces/{workspaceId}/payees', 'verb' => 'GET', 'requirements' => ['workspaceId' => '\\d+']],
		['name' => 'mobile_api#monthForecast', 'url' => '/api/mobile/v1/workspaces/{workspaceId}/month-forecast', 'verb' => 'GET', 'requirements' => ['workspaceId' => '\\d+']],
		['name' => 'mobile_api#fireSummary', 'url' => '/api/mobile/v1/workspaces/{workspaceId}/fire-summary', 'verb' => 'GET', 'requirements' => ['workspaceId' => '\\d+']],
		['name' => 'mobile_api#topPayees', 'url' => '/api/mobile/v1/workspaces/{workspaceId}/top-payees', 'verb' => 'GET', 'requirements' => ['workspaceId' => '\\d+']],
		['name' => 'mobile_api#periodSummary', 'url' => '/api/mobile/v1/workspaces/{workspaceId}/period-summary', 'verb' => 'GET', 'requirements' => ['workspaceId' => '\\d+']],
		['name' => 'mobile_api#listCategories', 'url' => '/api/mobile/v1/workspaces/{workspaceId}/categories', 'verb' => 'GET', 'requirements' => ['workspaceId' => '\\d+']],
		['name' => 'mobile_api#listBookingStatuses', 'url' => '/api/mobile/v1/workspaces/{workspaceId}/booking-statuses', 'verb' => 'GET', 'requirements' => ['workspaceId' => '\\d+']],
		['name' => 'mobile_api#listTransactions', 'url' => '/api/mobile/v1/workspaces/{workspaceId}/transactions', 'verb' => 'GET', 'requirements' => ['workspaceId' => '\\d+']],
		['name' => 'mobile_api#exportTransactions', 'url' => '/api/mobile/v1/workspaces/{workspaceId}/transactions/export', 'verb' => 'GET', 'requirements' => ['workspaceId' => '\\d+']],
		['name' => 'mobile_api#getTransaction', 'url' => '/api/mobile/v1/workspaces/{workspaceId}/transactions/{txId}', 'verb' => 'GET', 'requirements' => ['workspaceId' => '\\d+', 'txId' => '\\d+']],
		['name' => 'mobile_api#createTransaction', 'url' => '/api/mobile/v1/workspaces/{workspaceId}/transactions', 'verb' => 'POST', 'requirements' => ['workspaceId' => '\\d+']],
		['name' => 'mobile_api#updateTransaction', 'url' => '/api/mobile/v1/workspaces/{workspaceId}/transactions/{txId}', 'verb' => 'PUT', 'requirements' => ['workspaceId' => '\\d+', 'txId' => '\\d+']],
		['name' => 'mobile_api#deleteTransaction', 'url' => '/api/mobile/v1/workspaces/{workspaceId}/transactions/{txId}', 'verb' => 'DELETE', 'requirements' => ['workspaceId' => '\\d+', 'txId' => '\\d+']],
		['name' => 'mobile_api#listRecurringSuggestions', 'url' => '/api/mobile/v1/workspaces/{workspaceId}/recurring-suggestions', 'verb' => 'GET', 'requirements' => ['workspaceId' => '\\d+']],
		['name' => 'mobile_api#applyRecurringSuggestion', 'url' => '/api/mobile/v1/workspaces/{workspaceId}/recurring-suggestions/{ruleId}/apply', 'verb' => 'POST', 'requirements' => ['workspaceId' => '\\d+', 'ruleId' => '\\d+']],
		['name' => 'mobile_api#listTransactionAttachments', 'url' => '/api/mobile/v1/workspaces/{workspaceId}/transactions/{txId}/attachments', 'verb' => 'GET', 'requirements' => ['workspaceId' => '\\d+', 'txId' => '\\d+']],
		['name' => 'mobile_api#uploadTransactionAttachment', 'url' => '/api/mobile/v1/workspaces/{workspaceId}/transactions/{txId}/attachments', 'verb' => 'POST', 'requirements' => ['workspaceId' => '\\d+', 'txId' => '\\d+']],
		['name' => 'mobile_api#deleteTransactionAttachment', 'url' => '/api/mobile/v1/workspaces/{workspaceId}/attachments/{attachmentId}', 'verb' => 'DELETE', 'requirements' => ['workspaceId' => '\\d+', 'attachmentId' => '\\d+']],
		['name' => 'mobile_api#downloadTransactionAttachment', 'url' => '/api/mobile/v1/workspaces/{workspaceId}/attachments/{attachmentId}/download', 'verb' => 'GET', 'requirements' => ['workspaceId' => '\\d+', 'attachmentId' => '\\d+']],
		['name' => 'mobile_api#widgetSnapshot', 'url' => '/api/widget-snapshot/{workspaceId}', 'verb' => 'GET', 'requirements' => ['workspaceId' => '\\d+']],

		// Agent (AI/MCP) surface. The manifest is readable by any valid
		// agent token OR a session user; token administration is session+CSRF
		// only — AgentAuthMiddleware denies agent credentials on these paths.
		['name' => 'agent_manifest#show', 'url' => '/agent/v1/manifest', 'verb' => 'GET'],
		['name' => 'agent_token#index', 'url' => '/agent/v1/tokens', 'verb' => 'GET'],
		['name' => 'agent_token#mint', 'url' => '/agent/v1/tokens', 'verb' => 'POST'],
		['name' => 'agent_token#audit', 'url' => '/agent/v1/audit', 'verb' => 'GET'],
		['name' => 'agent_token#updatePolicy', 'url' => '/agent/v1/policy', 'verb' => 'POST'],
		['name' => 'agent_token#revoke', 'url' => '/agent/v1/tokens/{id}/revoke', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
		['name' => 'agent_token#rotate', 'url' => '/agent/v1/tokens/{id}/rotate', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
		['name' => 'agent_webhook#index', 'url' => '/agent/v1/webhooks', 'verb' => 'GET'],
		['name' => 'agent_webhook#create', 'url' => '/agent/v1/webhooks', 'verb' => 'POST'],
		['name' => 'agent_webhook#delete', 'url' => '/agent/v1/webhooks/{id}', 'verb' => 'DELETE', 'requirements' => ['id' => '\\d+']],
		['name' => 'agent_webhook#test', 'url' => '/agent/v1/webhooks/{id}/test', 'verb' => 'POST', 'requirements' => ['id' => '\\d+']],
	],
];
