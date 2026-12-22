<?php

declare(strict_types=1);

namespace OCA\BudgetCheck\Service;

use OCA\BudgetCheck\AppInfo\Application;
use OCA\BudgetCheck\Exception\AccessDeniedException;
use OCA\BudgetCheck\Exception\ConflictException;
use OCA\BudgetCheck\Exception\ValidationException;
use OCA\BudgetCheck\Support\StrictBool;
use OCA\BudgetCheck\Migration\BudgetCheckTableCatalog;
use OCA\BudgetCheck\Exception\InternalErrorException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;

/**
 * Workspace lifecycle: list/create/update plus member CRUD.
 * Hard-delete lives in {@see WorkspaceDeletionService} (typed confirm + cascade).
 *
 * Critical invariants enforced here:
 *  - Workspace `type` is required at creation and immutable after.
 *  - Household workspaces force `fiscal_year_start_month = 1` and reject any
 *    project-only payload field. Project workspaces require both project dates,
 *    end >= start, and reject the household-only `auto_copy_prev_month`
 *    knob (which only makes sense in a calendar-month rhythm).
 *  - The creator becomes a workspace manager in the same DB transaction so we
 *    cannot end up with an orphaned workspace nobody can edit.
 *  - Project date changes are rejected when existing transactions would fall
 *    outside the new window (orphan-prevention).
 *  - Private workspaces disable app-admin break-glass, forbid group assignment,
 *    and may be owned by a single individual manager (last-manager floor only).
 *    Orphan after the last manager account is gone is recoverable only via host/DB.
 */
class WorkspaceService
{
	public const TYPE_HOUSEHOLD = 'household';
	public const TYPE_PROJECT = 'project';

	private const TYPES = [self::TYPE_HOUSEHOLD, self::TYPE_PROJECT];

	/** DB column for API `autoCopyBudgetsFromPreviousMonth` (≤30 chars for portability). */
	private const COL_AUTO_COPY_PREV_MONTH = 'auto_copy_prev_month';

	/** Former column name before migration; hydrate accepts during upgrade. */
	private const LEGACY_COL_AUTO_COPY_PREV_MONTH = 'auto_copy_budgets_from_previous_month';

	private const TAX_BUDGET_BASES = ['net', 'gross'];
	private const SAVINGS_TARGET_MODES = ['percentage', 'absolute', 'hybrid'];

	/** FIRE mode (fire-mode-2026-12-10): opt-in household gimmick, off by default. */
	public const FIRE_DEFAULT_WITHDRAWAL_BP = 400;
	public const FIRE_DEFAULT_RETURN_BP = 700;
	public const FIRE_WITHDRAWAL_MIN_BP = 100;
	public const FIRE_WITHDRAWAL_MAX_BP = 1000;
	public const FIRE_RETURN_MIN_BP = 0;
	public const FIRE_RETURN_MAX_BP = 1500;
	public const FIRE_COAST_MIN_YEARS = 1;
	public const FIRE_COAST_MAX_YEARS = 60;
	public const FIRE_EXCLUDED_MAX = 50;
	/** Inflation assumption (bp) used only for the years-to-go projection. */
	public const FIRE_INFLATION_DEFAULT_BP = 200;
	public const FIRE_INFLATION_MIN_BP = 0;
	public const FIRE_INFLATION_MAX_BP = 1000;
	/** Retirement-plan bounds (spec fire-planning-model-2026-12-21). */
	public const FIRE_PLAN_MAX_LINES = 20;
	public const FIRE_PLAN_LABEL_MAX = 80;
	public const FIRE_PLAN_LINE_ABS_MAX_MINOR = 10_000_000_000_000;
	public const FIRE_SECURE_INCOME_MAX_MINOR = 10_000_000_000_000;
	public const FIRE_PENSION_START_MAX_YEARS = 60;

	/** @var list<string> */
	private const FIRE_FIELDS = [
		'fireModeEnabled',
		'fireWithdrawalRateBp',
		'fireExpectedReturnBp',
		'fireInvestedMinor',
		'fireAnnualSpendingOverrideMinor',
		'fireNumberOverrideMinor',
		'fireCoastHorizonYears',
		'fireExcludedCategoryIds',
		'fireRetirementLines',
		'fireSecureIncomeMonthlyMinor',
		'fireSecureIncomeStartsYears',
		'fireInflationBp',
	];

	public function __construct(
		private IDBConnection $db,
		private AccessControlService $access,
		private ITimeFactory $timeFactory,
		private AuditLogService $audit,
		private TimezoneCatalog $timezones,
		private CurrencyCatalog $currencies,
		private IUserManager $userManager,
		private CategoryService $categories,
		private MoneyService $money,
		private IGroupManager $groupManager,
		private SummaryViewPreferencesService $summaryViewPrefs,
	) {
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	public function listForUser(string $userId, bool $includeInactive = false): array
	{
		$ids = $this->access->workspacesForUser($userId);
		if ($ids === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from('bc_workspaces')
			->where($qb->expr()->in('id', $qb->createNamedParameter($ids, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
			->orderBy('is_active', 'DESC')
			->addOrderBy('type', 'ASC')
			->addOrderBy('name', 'ASC');
		if (!$includeInactive) {
			$qb->andWhere($qb->expr()->eq('is_active', $qb->createNamedParameter(true, \PDO::PARAM_BOOL)));
		}
		$result = $qb->executeQuery();
		$out = [];
		while ($row = $result->fetch()) {
			$workspace = $this->hydrateRow($row);
			$workspace['role'] = $this->access->role((int)$workspace['id'], $userId);
			$out[] = $this->withPrivacyCapabilities($workspace, $userId);
		}
		$result->closeCursor();
		return $out;
	}

	/**
	 * Get a single workspace and verify the caller is a member. Throws
	 * `access_denied` for non-members so non-existent and non-permitted IDs
	 * look identical to the client.
	 */
	/**
	 * Whether the workspace currency may still be changed (no ledger rows yet).
	 */
	public function currencyChangeAllowed(int $workspaceId): bool
	{
		return $this->countTransactions($workspaceId) === 0;
	}

	public function getForUser(int $workspaceId, string $userId): array
	{
		if ($workspaceId < 1) {
			throw new \InvalidArgumentException('workspaceId is required.');
		}
		$workspace = $this->loadById($workspaceId);
		if ($workspace === null) {
			throw new AccessDeniedException();
		}
		$role = $this->access->role($workspaceId, $userId);
		if ($role === null) {
			throw new AccessDeniedException();
		}
		$workspace['role'] = $role;
		return $this->withPrivacyCapabilities(
			$this->summaryViewPrefs->enrichHouseholdWorkspace($workspace, $userId),
			$userId
		);
	}

	public function createWorkspace(string $userId, array $payload): array
	{
		$type = $this->normaliseType((string)($payload['type'] ?? ''));
		if ($type === self::TYPE_PROJECT && array_key_exists('primaryPlanningYear', $payload) && $payload['primaryPlanningYear'] !== null && $payload['primaryPlanningYear'] !== '') {
			throw new \InvalidArgumentException('Project workspaces do not use primaryPlanningYear.');
		}
		$name = $this->normaliseName((string)($payload['name'] ?? ''));
		$currency = $this->normaliseCurrency((string)($payload['currencyCode'] ?? $this->access->getDefaultCurrency()));
		$timezone = $this->normaliseTimezone((string)($payload['timezone'] ?? $this->access->getDefaultTimezone()));
		$fiscalStart = $this->normaliseFiscalStartMonth((int)($payload['fiscalYearStartMonth'] ?? 1), $type);
		$autoCopy = StrictBool::field($payload, 'autoCopyBudgetsFromPreviousMonth');
		$overspendThreshold = $this->normaliseNullableMinor($payload['overspendThresholdMinor'] ?? null);
		[$defaultSavingsMode, $defaultSavingsPercentBp, $defaultSavingsMinor] = $this->normaliseSavingsDefaults($payload, $type, $currency);

		[$projectStart, $projectEnd, $projectCap, $defaultVatRate, $billingStart, $billingEnd] = $this->extractProjectFields($payload, $type);
		$primaryPlanningYear = null;
		if ($type === self::TYPE_HOUSEHOLD) {
			$primaryPlanningYear = $this->normalisePrimaryPlanningYear($payload['primaryPlanningYear'] ?? null);
		}
		$privacyMode = $this->access->normalisePrivacyMode(
			$payload['privacyMode'] ?? $payload['privacy_mode'] ?? AccessControlService::PRIVACY_STANDARD
		);
		// Defence in depth: controllers gate create, but service must not trust callers.
		if (!$this->access->canCreateWorkspace($userId, $privacyMode)) {
			throw new AccessDeniedException();
		}

		// Household workspaces must not carry project payload fields.
		if ($type === self::TYPE_HOUSEHOLD) {
			foreach (['projectStartDate', 'projectEndDate', 'projectTotalCapMinor', 'billingStartDate', 'billingEndDate'] as $forbidden) {
				if (array_key_exists($forbidden, $payload) && $payload[$forbidden] !== null && $payload[$forbidden] !== '') {
					throw new \InvalidArgumentException('Household workspaces do not accept project fields.');
				}
			}
		}

		$now = $this->utcNow();
		$this->db->beginTransaction();
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->insert('bc_workspaces')
				->values([
					'name' => $qb->createNamedParameter($name),
					'type' => $qb->createNamedParameter($type),
					'currency_code' => $qb->createNamedParameter($currency),
					'timezone' => $qb->createNamedParameter($timezone),
					'fiscal_year_start_month' => $qb->createNamedParameter($fiscalStart, \PDO::PARAM_INT),
					'tax_mode_enabled' => $qb->createNamedParameter(false, \PDO::PARAM_BOOL),
					'tax_budget_basis' => $qb->createNamedParameter('gross'),
					'overspend_threshold_minor' => $qb->createNamedParameter($overspendThreshold, $overspendThreshold === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
					self::COL_AUTO_COPY_PREV_MONTH => $qb->createNamedParameter($autoCopy, \PDO::PARAM_BOOL),
					'is_closed' => $qb->createNamedParameter(false, \PDO::PARAM_BOOL),
					'is_active' => $qb->createNamedParameter(true, \PDO::PARAM_BOOL),
					'privacy_mode' => $qb->createNamedParameter($privacyMode),
					'project_total_cap_minor' => $qb->createNamedParameter($projectCap, $projectCap === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
					'project_start_date' => $qb->createNamedParameter($projectStart),
					'project_end_date' => $qb->createNamedParameter($projectEnd),
					'billing_start_date' => $qb->createNamedParameter($billingStart),
					'billing_end_date' => $qb->createNamedParameter($billingEnd),
					'default_vat_rate_bp' => $qb->createNamedParameter($defaultVatRate, $defaultVatRate === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
					'default_savings_target_mode' => $qb->createNamedParameter($defaultSavingsMode, $defaultSavingsMode === null ? \PDO::PARAM_NULL : \PDO::PARAM_STR),
					BudgetCheckTableCatalog::COL_DEF_SAV_TGT_PCT_BP => $qb->createNamedParameter($defaultSavingsPercentBp, $defaultSavingsPercentBp === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
					'default_savings_target_minor' => $qb->createNamedParameter($defaultSavingsMinor, $defaultSavingsMinor === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
					'primary_planning_year' => $qb->createNamedParameter(
						$primaryPlanningYear,
						$primaryPlanningYear === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT
					),
					'fire_mode_enabled' => $qb->createNamedParameter(false, \PDO::PARAM_BOOL),
					'fire_withdrawal_rate_bp' => $qb->createNamedParameter(self::FIRE_DEFAULT_WITHDRAWAL_BP, \PDO::PARAM_INT),
					'fire_expected_return_bp' => $qb->createNamedParameter(self::FIRE_DEFAULT_RETURN_BP, \PDO::PARAM_INT),
					'fire_invested_minor' => $qb->createNamedParameter(null, \PDO::PARAM_NULL),
					'fire_annual_override_minor' => $qb->createNamedParameter(null, \PDO::PARAM_NULL),
					'fire_number_override_minor' => $qb->createNamedParameter(null, \PDO::PARAM_NULL),
					'fire_coast_horizon_years' => $qb->createNamedParameter(null, \PDO::PARAM_NULL),
					'fire_excluded_category_ids' => $qb->createNamedParameter(null, \PDO::PARAM_NULL),
					'created_by' => $qb->createNamedParameter($userId),
					'created_at' => $qb->createNamedParameter($now),
					'updated_at' => $qb->createNamedParameter($now),
				]);
			$qb->executeStatement();
			$id = (int)$this->db->lastInsertId('bc_workspaces');

			$mqb = $this->db->getQueryBuilder();
			$mqb->insert('bc_workspace_members')
				->values([
					'workspace_id' => $mqb->createNamedParameter($id, \PDO::PARAM_INT),
					'user_id' => $mqb->createNamedParameter($userId),
					'role' => $mqb->createNamedParameter(AccessControlService::ROLE_MANAGER),
					'created_at' => $mqb->createNamedParameter($now),
				]);
			try {
				$mqb->executeStatement();
			} catch (\Throwable $e) {
				// The (workspace_id, user_id) slot is free by construction on a
				// fresh workspace; a violation means a replayed insert — the
				// manager row already exists, so this is idempotent-benign.
				if (!$this->isUniqueConstraintViolation($e)) {
					throw $e;
				}
			}

			$this->db->commit();
		} catch (\Throwable $e) {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			if ($this->isUniqueConstraintViolation($e)) {
				throw new \InvalidArgumentException('Could not create the workspace — a conflicting write already exists.');
			}
			throw $e;
		}

		$this->access->forgetPrivacyModeCache($id);
		$workspace = $this->loadById($id);
		if ($workspace === null) {
			// Should never happen; commit succeeded above. Defensive only.
			throw new InternalErrorException();
		}
		$workspace['role'] = AccessControlService::ROLE_MANAGER;
		$this->access->rememberLastUsedWorkspace($userId, $id);
		$this->audit->record($userId, 'workspace_created', 'workspace', (string)$id, [
			'type' => $type,
			'name' => $name,
			'privacyMode' => $privacyMode,
		], $id);
		$this->categories->ensureSystemCategoriesForWorkspace($id, $userId);
		if ($type === self::TYPE_PROJECT) {
			$this->ensureDefaultBookingStatusesForWorkspace($id);
		}
		return $this->withPrivacyCapabilities($workspace, $userId);
	}

	public function updateWorkspace(int $workspaceId, string $userId, array $payload): array
	{
		$workspace = $this->getForUser($workspaceId, $userId);
		$this->access->ensureMinimumRole($workspaceId, $userId, AccessControlService::ROLE_MANAGER);
		if ($workspace['type'] === self::TYPE_PROJECT && array_key_exists('primaryPlanningYear', $payload)) {
			throw new \InvalidArgumentException('Project workspaces do not use primaryPlanningYear.');
		}

		$updates = [];
		$logChanges = [];

		if (array_key_exists('name', $payload)) {
			$name = $this->normaliseName((string)$payload['name']);
			if ($name !== $workspace['name']) {
				$updates['name'] = $name;
				$logChanges['name'] = $name;
			}
		}
		if (array_key_exists('currencyCode', $payload)) {
			$currency = $this->normaliseCurrency((string)$payload['currencyCode']);
			if ($currency !== $workspace['currencyCode']) {
				// Currency changes can change rounding semantics. We allow it
				// only if there are no transactions yet — anything else would
				// silently revalue the historical ledger.
				if ($this->countTransactions($workspaceId) > 0) {
					throw new \InvalidArgumentException('Currency cannot be changed once transactions exist.');
				}
				$updates['currency_code'] = $currency;
				$logChanges['currencyCode'] = $currency;
			}
		}
		if (array_key_exists('timezone', $payload)) {
			$timezone = $this->normaliseTimezone((string)$payload['timezone']);
			if ($timezone !== $workspace['timezone']) {
				$updates['timezone'] = $timezone;
				$logChanges['timezone'] = $timezone;
			}
		}
		if (array_key_exists('overspendThresholdMinor', $payload)) {
			$threshold = $this->normaliseNullableMinor($payload['overspendThresholdMinor']);
			if ($threshold !== $workspace['overspendThresholdMinor']) {
				$updates['overspend_threshold_minor'] = $threshold;
				$logChanges['overspendThresholdMinor'] = $threshold;
			}
		}
		if ($workspace['type'] === self::TYPE_HOUSEHOLD && array_key_exists('autoCopyBudgetsFromPreviousMonth', $payload)) {
			$autoCopy = StrictBool::field($payload, 'autoCopyBudgetsFromPreviousMonth');
			if ($autoCopy !== $workspace['autoCopyBudgetsFromPreviousMonth']) {
				$updates[self::COL_AUTO_COPY_PREV_MONTH] = $autoCopy;
				$logChanges['autoCopyBudgetsFromPreviousMonth'] = $autoCopy;
			}
		}
		if ($workspace['type'] === self::TYPE_HOUSEHOLD && array_key_exists('includeSpecialsInTotalsDefault', $payload)) {
			$includeDefault = StrictBool::field($payload, 'includeSpecialsInTotalsDefault');
			$current = (bool)($workspace['includeSpecialsInTotalsDefault'] ?? false);
			if ($includeDefault !== $current) {
				$updates['include_specials_default'] = $includeDefault;
				$logChanges['includeSpecialsInTotalsDefault'] = $includeDefault;
			}
		}
		if ($workspace['type'] === self::TYPE_HOUSEHOLD && array_key_exists('generatePlannedFromBudgetsDefault', $payload)) {
			$generateDefault = StrictBool::field($payload, 'generatePlannedFromBudgetsDefault');
			$current = (bool)($workspace['generatePlannedFromBudgetsDefault'] ?? false);
			if ($generateDefault !== $current) {
				$updates['gen_planned_budget'] = $generateDefault;
				$logChanges['generatePlannedFromBudgetsDefault'] = $generateDefault;
			}
		}
		if ($workspace['type'] === self::TYPE_HOUSEHOLD && array_key_exists('primaryPlanningYear', $payload)) {
			$py = $this->normalisePrimaryPlanningYear($payload['primaryPlanningYear']);
			$cur = array_key_exists('primaryPlanningYear', $workspace) && $workspace['primaryPlanningYear'] !== null
				? (int)$workspace['primaryPlanningYear']
				: null;
			if ($py !== $cur) {
				$updates['primary_planning_year'] = $py;
				$logChanges['primaryPlanningYear'] = $py;
			}
		}
		if ($workspace['type'] === self::TYPE_HOUSEHOLD && (
			array_key_exists('defaultSavingsTargetMode', $payload)
			|| array_key_exists('defaultSavingsTargetPercentBp', $payload)
			|| array_key_exists('defaultSavingsTargetMinor', $payload)
		)) {
			$modeRaw = array_key_exists('defaultSavingsTargetMode', $payload)
				? $payload['defaultSavingsTargetMode']
				: $workspace['defaultSavingsTargetMode'];
			$percentRaw = array_key_exists('defaultSavingsTargetPercentBp', $payload)
				? $payload['defaultSavingsTargetPercentBp']
				: $workspace['defaultSavingsTargetPercentBp'];
			$minorRaw = array_key_exists('defaultSavingsTargetMinor', $payload)
				? $payload['defaultSavingsTargetMinor']
				: $workspace['defaultSavingsTargetMinor'];
			$defaults = $this->normaliseSavingsDefaults([
				'defaultSavingsTargetMode' => $modeRaw,
				'defaultSavingsTargetPercentBp' => $percentRaw,
				'defaultSavingsTargetMinor' => $minorRaw,
			], self::TYPE_HOUSEHOLD, $workspace['currencyCode']);
			[$mode, $percentBp, $minor] = $defaults;
			if ($mode !== $workspace['defaultSavingsTargetMode']) {
				$updates['default_savings_target_mode'] = $mode;
				$logChanges['defaultSavingsTargetMode'] = $mode;
			}
			if ($percentBp !== $workspace['defaultSavingsTargetPercentBp']) {
				$updates[BudgetCheckTableCatalog::COL_DEF_SAV_TGT_PCT_BP] = $percentBp;
				$logChanges['defaultSavingsTargetPercentBp'] = $percentBp;
			}
			if ($minor !== $workspace['defaultSavingsTargetMinor']) {
				$updates['default_savings_target_minor'] = $minor;
				$logChanges['defaultSavingsTargetMinor'] = $minor;
			}
		}
		if ($workspace['type'] === self::TYPE_PROJECT) {
			$startProvided = array_key_exists('projectStartDate', $payload);
			$endProvided = array_key_exists('projectEndDate', $payload);
			if ($startProvided || $endProvided) {
				$rawStart = $startProvided ? $payload['projectStartDate'] : $workspace['projectStartDate'];
				$rawEnd = $endProvided ? $payload['projectEndDate'] : $workspace['projectEndDate'];
				$startDate = $this->parseDate((string)$rawStart, 'projectStartDate');
				$endDate = $this->parseDate((string)$rawEnd, 'projectEndDate');
				if ($endDate < $startDate) {
					throw new ValidationException(
						'projectEndDate must not be before projectStartDate.',
						['projectEndDate' => 'The end date must not be before the start date.']
					);
				}
				$updates['project_start_date'] = $startDate->format('Y-m-d');
				$updates['project_end_date'] = $endDate->format('Y-m-d');
				$logChanges['projectStartDate'] = $updates['project_start_date'];
				$logChanges['projectEndDate'] = $updates['project_end_date'];
			}
			$billingStartProvided = array_key_exists('billingStartDate', $payload);
			$billingEndProvided = array_key_exists('billingEndDate', $payload);
			if ($billingStartProvided || $billingEndProvided) {
				$billingStart = $billingStartProvided
					? $this->parseNullableDate($payload['billingStartDate'] ?? null, 'billingStartDate')
					: $this->parseNullableDate($workspace['billingStartDate'] ?? null, 'billingStartDate');
				$billingEnd = $billingEndProvided
					? $this->parseNullableDate($payload['billingEndDate'] ?? null, 'billingEndDate')
					: $this->parseNullableDate($workspace['billingEndDate'] ?? null, 'billingEndDate');
				$updates['billing_start_date'] = $billingStart?->format('Y-m-d');
				$updates['billing_end_date'] = $billingEnd?->format('Y-m-d');
				$logChanges['billingStartDate'] = $updates['billing_start_date'];
				$logChanges['billingEndDate'] = $updates['billing_end_date'];
			}
			if ($startProvided || $endProvided || $billingStartProvided || $billingEndProvided) {
				// Effective bounds must follow the same resolution the booking
				// check uses: new billing bound ?? new project bound ?? stored
				// project bound. Falling back to the stored project date here
				// would validate the wrong window when both change together.
				$effStart = $this->parseNullableDate(
					($billingStartProvided || $billingEndProvided)
						? ($updates['billing_start_date'] ?? $updates['project_start_date'] ?? $workspace['projectStartDate'])
						: ($workspace['billingStartDate'] ?? $updates['project_start_date'] ?? $workspace['projectStartDate']),
					'effectiveStart'
				);
				$effEnd = $this->parseNullableDate(
					($billingStartProvided || $billingEndProvided)
						? ($updates['billing_end_date'] ?? $updates['project_end_date'] ?? $workspace['projectEndDate'])
						: ($workspace['billingEndDate'] ?? $updates['project_end_date'] ?? $workspace['projectEndDate']),
					'effectiveEnd'
				);
				// Pin the error to the controls that form the effective window:
				// a non-null billing bound owns that side, otherwise the project
				// bound does. Mirrors the effStart/effEnd resolution above —
				// a cleared (null) billing bound must NOT pin the billing field.
				$effStartVal = ($billingStartProvided || $billingEndProvided)
					? $updates['billing_start_date']
					: ($workspace['billingStartDate'] ?? null);
				$effEndVal = ($billingStartProvided || $billingEndProvided)
					? $updates['billing_end_date']
					: ($workspace['billingEndDate'] ?? null);
				$effStartField = $effStartVal !== null ? 'billingStartDate' : 'projectStartDate';
				$effEndField = $effEndVal !== null ? 'billingEndDate' : 'projectEndDate';
				if ($effStart === null || $effEnd === null || $effEnd < $effStart) {
					throw new ValidationException(
						'billingEndDate must not be before the effective booking start date.',
						[
							$effStartField => 'The booking window start must not be after its end.',
							$effEndField => 'The booking window end must not be before its start.',
						]
					);
				}
				$this->ensureNoOrphans($workspaceId, $effStart, $effEnd, [$effStartField, $effEndField]);
			}
			if (array_key_exists('projectTotalCapMinor', $payload)) {
				$cap = $this->normaliseNullableMinor($payload['projectTotalCapMinor']);
				if ($cap !== $workspace['projectTotalCapMinor']) {
					$updates['project_total_cap_minor'] = $cap;
					$logChanges['projectTotalCapMinor'] = $cap;
				}
			}
			foreach (['defaultSavingsTargetMode', 'defaultSavingsTargetPercentBp', 'defaultSavingsTargetMinor'] as $forbidden) {
				if (array_key_exists($forbidden, $payload) && $payload[$forbidden] !== null && $payload[$forbidden] !== '') {
					throw new \InvalidArgumentException('Project workspaces do not accept default savings target fields.');
				}
			}
		} else {
			// Reject project payload fields silently arriving on a household workspace.
			foreach (['projectStartDate', 'projectEndDate', 'projectTotalCapMinor', 'billingStartDate', 'billingEndDate'] as $forbidden) {
				if (array_key_exists($forbidden, $payload) && $payload[$forbidden] !== null && $payload[$forbidden] !== '') {
					throw new \InvalidArgumentException('Household workspaces do not accept project fields.');
				}
			}
		}

		// FIRE mode: household-only opt-in (spec fire-mode-2026-12-10 §9).
		if (($workspace['type'] ?? '') === self::TYPE_PROJECT) {
			foreach (self::FIRE_FIELDS as $fireField) {
				if (array_key_exists($fireField, $payload) && $payload[$fireField] !== null && $payload[$fireField] !== '') {
					throw new \InvalidArgumentException('Project workspaces do not use FIRE settings.');
				}
			}
		} elseif ($workspace['type'] === self::TYPE_HOUSEHOLD) {
			[$fireUpdates, $fireLog] = $this->normaliseFireSettings($payload, $workspace);
			foreach ($fireUpdates as $col => $value) {
				$updates[$col] = $value;
			}
			foreach ($fireLog as $key => $value) {
				$logChanges[$key] = $value;
			}
		}

		$privacyRaw = $payload['privacyMode'] ?? $payload['privacy_mode'] ?? null;
		if ($privacyRaw !== null && $privacyRaw !== '') {
			$nextPrivacy = $this->access->normalisePrivacyMode($privacyRaw);
			$currentPrivacy = (string)($workspace['privacyMode'] ?? AccessControlService::PRIVACY_STANDARD);
			if ($nextPrivacy !== $currentPrivacy) {
				$this->assertPrivacyTransitionAllowed($workspaceId, $userId, $currentPrivacy, $nextPrivacy);
				$updates['privacy_mode'] = $nextPrivacy;
				$logChanges['privacyMode'] = $nextPrivacy;
			}
		}

		if ($updates === []) {
			return $workspace;
		}
		$updates['updated_at'] = $this->utcNow();

		// FIRE tracker: this save records a snapshot iff FIRE ends up enabled
		// with an invested amount and (the amount changed or FIRE was just
		// switched on) — spec fire-tracker-mobile MH-FT-02 / NN-FT-05. Pure
		// decision; the row is written inside the transaction below.
		$fireWasEnabled = (bool)($workspace['fireModeEnabled'] ?? false);
		$fireIsEnabled = array_key_exists('fire_mode_enabled', $updates)
			? (bool)$updates['fire_mode_enabled']
			: $fireWasEnabled;
		$fireOldInvested = isset($workspace['fireInvestedMinor']) && $workspace['fireInvestedMinor'] !== null
			? (int)$workspace['fireInvestedMinor']
			: null;
		$fireNewInvested = array_key_exists('fire_invested_minor', $updates)
			? ($updates['fire_invested_minor'] !== null ? (int)$updates['fire_invested_minor'] : null)
			: $fireOldInvested;
		$fireSnapshotDue = ($workspace['type'] ?? '') === self::TYPE_HOUSEHOLD
			&& self::fireSnapshotDue($fireWasEnabled, $fireIsEnabled, $fireOldInvested, $fireNewInvested);

		$this->db->beginTransaction();
		try {
			WorkspaceRowLock::acquire($this->db, $workspaceId);
			if (array_key_exists('default_savings_target_mode', $updates)
				|| array_key_exists(BudgetCheckTableCatalog::COL_DEF_SAV_TGT_PCT_BP, $updates)
				|| array_key_exists('default_savings_target_minor', $updates)) {
				if ($this->workspaceHasClosedMonths($workspaceId)) {
					throw new \InvalidArgumentException('Month is closed. Reopen closed months before changing savings defaults.');
				}
			}
			// Re-check privacy transition under lock when toggling confidentiality.
			if (isset($updates['privacy_mode'])) {
				$fresh = $this->loadById($workspaceId);
				if ($fresh === null) {
					throw new AccessDeniedException();
				}
				$currentPrivacy = (string)($fresh['privacyMode'] ?? AccessControlService::PRIVACY_STANDARD);
				$nextPrivacy = (string)$updates['privacy_mode'];
				if ($nextPrivacy !== $currentPrivacy) {
					$this->assertPrivacyTransitionAllowed($workspaceId, $userId, $currentPrivacy, $nextPrivacy);
				} else {
					unset($updates['privacy_mode'], $logChanges['privacyMode']);
				}
			}
			$substantive = $updates;
			unset($substantive['updated_at']);
			if ($substantive === []) {
				$this->db->commit();
				return $this->getForUser($workspaceId, $userId);
			}
			$qb = $this->db->getQueryBuilder();
			$qb->update('bc_workspaces');
			foreach ($updates as $col => $value) {
				$type = match (true) {
					is_bool($value) => \PDO::PARAM_BOOL,
					is_int($value) => \PDO::PARAM_INT,
					$value === null => \PDO::PARAM_NULL,
					default => \PDO::PARAM_STR,
				};
				$qb->set($col, $qb->createNamedParameter($value, $type));
			}
			$qb->where($qb->expr()->eq('id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)));
			$qb->executeStatement();
			// No tableExists guard on the WRITE path (spec §6 Observability):
			// a failed snapshot insert must fail the whole update inside this
			// transaction — invested value and history never diverge silently.
			// (The pre-upgrade never-500 rule covers READ paths only; reads
			// degrade to history: [] in FireService::loadSnapshots.) DEV-FT-2.
			if ($fireSnapshotDue && $fireNewInvested !== null) {
				$ins = $this->db->getQueryBuilder();
				$ins->insert('bc_fire_snapshots')
					->values([
						'workspace_id' => $ins->createNamedParameter($workspaceId, \PDO::PARAM_INT),
						'invested_minor' => $ins->createNamedParameter($fireNewInvested, \PDO::PARAM_INT),
						'fire_number_minor' => $ins->createNamedParameter($this->fireNumberMinorAtSnapshot($workspaceId, $workspace, $updates), \PDO::PARAM_INT),
						'created_at' => $ins->createNamedParameter($updates['updated_at'], \PDO::PARAM_STR),
					])
					->executeStatement();
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			throw $e;
		}

		if (isset($logChanges['privacyMode'])) {
			$this->access->forgetPrivacyModeCache($workspaceId);
			$this->audit->record($userId, 'privacy_mode_changed', 'workspace', (string)$workspaceId, [
				'from' => (string)($workspace['privacyMode'] ?? AccessControlService::PRIVACY_STANDARD),
				'to' => (string)$logChanges['privacyMode'],
			], $workspaceId);
			// Also record a generic update entry without the workspace display name.
			$other = $logChanges;
			unset($other['privacyMode']);
			if ($other !== []) {
				$this->audit->record($userId, 'workspace_updated', 'workspace', (string)$workspaceId, $other, $workspaceId);
			}
		} else {
			$this->audit->record($userId, 'workspace_updated', 'workspace', (string)$workspaceId, $logChanges, $workspaceId);
		}
		return $this->getForUser($workspaceId, $userId);
	}

	/**
	 * Convert standard ↔ private with Q3/Q5 guards. Caller must already be an
	 * individual manager (app-admin bypass alone is insufficient for private).
	 */
	private function assertPrivacyTransitionAllowed(
		int $workspaceId,
		string $userId,
		string $_from,
		string $to,
	): void {
		if ($this->access->individualMemberRole($workspaceId, $userId) !== AccessControlService::ROLE_MANAGER) {
			throw new AccessDeniedException();
		}
		if ($to === AccessControlService::PRIVACY_PRIVATE) {
			if ($this->countGroupAssignments($workspaceId) > 0) {
				throw new ConflictException(
					ConflictException::CODE_WORKSPACE_HAS_GROUP_MEMBERS,
					'Remove all group assignments before making this workspace private.',
				);
			}
			// Sole manager is allowed. Last-manager invariant still prevents
			// demoting/removing the final manager while the workspace exists.
		}
	}

	public function updateTaxMode(int $workspaceId, string $userId, array $payload): array
	{
		$workspace = $this->getForUser($workspaceId, $userId);
		$this->access->ensureMinimumRole($workspaceId, $userId, AccessControlService::ROLE_MANAGER);

		$enabled = StrictBool::field($payload, 'taxModeEnabled');
		$basis = strtolower((string)($payload['taxBudgetBasis'] ?? $workspace['taxBudgetBasis']));
		if (!in_array($basis, self::TAX_BUDGET_BASES, true)) {
			throw new \InvalidArgumentException('taxBudgetBasis must be one of: ' . implode(', ', self::TAX_BUDGET_BASES) . '.');
		}
		$rateProvided = array_key_exists('defaultVatRateBp', $payload);
		$rate = $rateProvided ? $payload['defaultVatRateBp'] : $workspace['defaultVatRateBp'];
		if ($rate !== null && $rate !== '') {
			if (!is_int($rate) && !ctype_digit((string)$rate)) {
				throw new \InvalidArgumentException('defaultVatRateBp must be an integer (basis points).');
			}
			$rate = (int)$rate;
			if ($rate < MoneyService::MIN_VAT_RATE_BP || $rate > MoneyService::MAX_VAT_RATE_BP) {
				throw new \InvalidArgumentException('defaultVatRateBp out of range.');
			}
		} else {
			$rate = null;
		}

		$this->db->beginTransaction();
		try {
			WorkspaceRowLock::acquire($this->db, $workspaceId);
			// Tax mode is a snapshot-hash input: closed months must be reopened first.
			if ($this->workspaceHasClosedMonths($workspaceId)) {
				throw new \InvalidArgumentException('Month is closed. Reopen closed months before changing tax mode.');
			}

			// When disabling tax mode, we must scrub stored tax fields from existing
			// transactions so future calculations cannot accidentally pick them up.
			// The scrub bumps `version` so a stale client cannot CAS past it.
			if (!$enabled && $workspace['taxModeEnabled']) {
				$tx = $this->db->getQueryBuilder();
				$tx->update('bc_transactions')
					->set('entry_amount_basis', $tx->createNamedParameter('simple'))
					->set('net_amount_minor', $tx->createNamedParameter(null, \PDO::PARAM_NULL))
					->set('vat_rate_bp', $tx->createNamedParameter(null, \PDO::PARAM_NULL))
					->set('vat_amount_minor', $tx->createNamedParameter(null, \PDO::PARAM_NULL))
					->set('gross_amount_minor', $tx->createNamedParameter(null, \PDO::PARAM_NULL))
					->set('tax_calculation_locked', $tx->createNamedParameter(false, \PDO::PARAM_BOOL))
					->set('updated_by', $tx->createNamedParameter($userId))
					->set('updated_at', $tx->createNamedParameter($this->utcNow()))
					->set('version', $tx->createFunction('version + 1'))
					->where($tx->expr()->eq('workspace_id', $tx->createNamedParameter($workspaceId, \PDO::PARAM_INT)));
				$tx->executeStatement();
			}

			$qb = $this->db->getQueryBuilder();
			$qb->update('bc_workspaces')
				->set('tax_mode_enabled', $qb->createNamedParameter($enabled, \PDO::PARAM_BOOL))
				->set('tax_budget_basis', $qb->createNamedParameter($basis))
				->set('default_vat_rate_bp', $qb->createNamedParameter($rate, $rate === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT))
				->set('updated_at', $qb->createNamedParameter($this->utcNow()))
				->where($qb->expr()->eq('id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)));
			$qb->executeStatement();
			$this->db->commit();
		} catch (\Throwable $e) {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			throw $e;
		}

		$this->audit->record($userId, 'workspace_tax_mode_updated', 'workspace', (string)$workspaceId, [
			'enabled' => $enabled,
			'basis' => $basis,
			'defaultRateBp' => $rate,
		], $workspaceId);
		return $this->getForUser($workspaceId, $userId);
	}

	/**
	 * List both individual members and group assignments of a workspace.
	 *
	 * Each row carries a `type` discriminator (`user` or `group`). User rows
	 * keep their historical shape; group rows expose `groupId` plus a
	 * best-effort `memberCount`. The two id spaces are independent
	 * (`bc_workspace_members.id` vs `bc_workspace_groups.id`), so clients must
	 * use the type-specific endpoints when mutating.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function listMembers(int $workspaceId, string $userId): array
	{
		$this->getForUser($workspaceId, $userId);
		$rows = [];

		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from('bc_workspace_members')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)))
			->orderBy('role', 'ASC');
		$result = $qb->executeQuery();
		while ($row = $result->fetch()) {
			$user = $this->userManager->get((string)$row['user_id']);
			$rows[] = [
				'type' => 'user',
				'id' => (int)$row['id'],
				'workspaceId' => (int)$row['workspace_id'],
				'userId' => (string)$row['user_id'],
				'displayName' => $user !== null ? $user->getDisplayName() : (string)$row['user_id'],
				'enabled' => $user !== null ? $user->isEnabled() : false,
				'role' => (string)$row['role'],
				'createdAt' => (string)$row['created_at'],
			];
		}
		$result->closeCursor();

		$gq = $this->db->getQueryBuilder();
		$gq->select('*')
			->from('bc_workspace_groups')
			->where($gq->expr()->eq('workspace_id', $gq->createNamedParameter($workspaceId, \PDO::PARAM_INT)))
			->orderBy('role', 'ASC')
			->addOrderBy('gid', 'ASC');
		$gResult = $gq->executeQuery();
		while ($row = $gResult->fetch()) {
			$gid = (string)$row['gid'];
			$group = $this->groupManager->get($gid);
			$memberCount = null;
			if ($group !== null) {
				$count = $group->count();
				$memberCount = is_int($count) ? max(0, $count) : null;
			}
			$rows[] = [
				'type' => 'group',
				'id' => (int)$row['id'],
				'workspaceId' => (int)$row['workspace_id'],
				'groupId' => $gid,
				'displayName' => $group !== null ? $group->getDisplayName() : $gid,
				'exists' => $group !== null,
				'memberCount' => $memberCount,
				'role' => (string)$row['role'],
				'createdAt' => (string)$row['created_at'],
			];
		}
		$gResult->closeCursor();

		return $rows;
	}

	public function addMember(int $workspaceId, string $userId, array $payload): array
	{
		$this->access->ensureMinimumRole($workspaceId, $userId, AccessControlService::ROLE_MANAGER);
		$candidate = trim((string)($payload['userId'] ?? ''));
		if ($candidate === '') {
			throw new \InvalidArgumentException('userId is required.');
		}
		if ($this->userManager->get($candidate) === null) {
			throw new \InvalidArgumentException('Unknown user.');
		}
		$role = $this->normaliseRole((string)($payload['role'] ?? AccessControlService::ROLE_VIEWER));
		$this->db->beginTransaction();
		try {
			// Serialize against concurrent workspace delete (no FKs) and
			// concurrent double-adds — the unique check must run under the lock.
			WorkspaceRowLock::acquire($this->db, $workspaceId);
			// Conflict only on an existing *direct* membership. A user may already
			// reach the workspace through a group; adding an individual role on top
			// (e.g. promoting one person to manager) is legitimate, and the
			// effective role is the strongest of the two.
			if ($this->individualMemberId($workspaceId, $candidate) !== null) {
				throw new \InvalidArgumentException('User is already a member of this workspace.');
			}
			$qb = $this->db->getQueryBuilder();
			$qb->insert('bc_workspace_members')
				->values([
					'workspace_id' => $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT),
					'user_id' => $qb->createNamedParameter($candidate),
					'role' => $qb->createNamedParameter($role),
					'created_at' => $qb->createNamedParameter($this->utcNow()),
				]);
			try {
				$qb->executeStatement();
			} catch (\Throwable $e) {
				if (!$this->isUniqueConstraintViolation($e)) {
					throw $e;
				}
				throw new \InvalidArgumentException('User is already a member of this workspace.');
			}
			$this->audit->record($userId, 'workspace_member_added', 'workspace_member', $candidate, ['role' => $role], $workspaceId);
			$this->db->commit();
		} catch (\Throwable $e) {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			if ($this->isUniqueConstraintViolation($e)) {
				throw new \InvalidArgumentException('User is already a member of this workspace.');
			}
			throw $e;
		}
		return $this->listMembers($workspaceId, $userId);
	}

	public function updateMember(int $memberId, string $userId, array $payload): array
	{
		$row = $this->loadMember($memberId);
		if ($row === null) {
			throw new AccessDeniedException();
		}
		$workspaceId = (int)$row['workspace_id'];
		$this->access->ensureMinimumRole($workspaceId, $userId, AccessControlService::ROLE_MANAGER);
		$role = $this->normaliseRole((string)($payload['role'] ?? $row['role']));

		$this->db->beginTransaction();
		try {
			WorkspaceRowLock::acquire($this->db, $workspaceId);
			$fresh = $this->loadMember($memberId);
			if ($fresh === null || (int)$fresh['workspace_id'] !== $workspaceId) {
				throw new AccessDeniedException();
			}
			// Last-manager floor under lock (avoids concurrent demote races).
			if ($role !== AccessControlService::ROLE_MANAGER && (string)$fresh['role'] === AccessControlService::ROLE_MANAGER) {
				$this->ensureNotLastManager($workspaceId, (int)$fresh['id']);
			}
			$qb = $this->db->getQueryBuilder();
			$qb->update('bc_workspace_members')
				->set('role', $qb->createNamedParameter($role))
				->where($qb->expr()->eq('id', $qb->createNamedParameter($memberId, \PDO::PARAM_INT)));
			$qb->executeStatement();
			$this->db->commit();
		} catch (\Throwable $e) {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			throw $e;
		}
		$this->audit->record($userId, 'workspace_member_updated', 'workspace_member', (string)$row['user_id'], ['role' => $role], $workspaceId);
		return $this->listMembers($workspaceId, $userId);
	}

	public function removeMember(int $memberId, string $userId): array
	{
		$row = $this->loadMember($memberId);
		if ($row === null) {
			throw new AccessDeniedException();
		}
		$workspaceId = (int)$row['workspace_id'];
		$this->access->ensureMinimumRole($workspaceId, $userId, AccessControlService::ROLE_MANAGER);

		$this->db->beginTransaction();
		try {
			WorkspaceRowLock::acquire($this->db, $workspaceId);
			$fresh = $this->loadMember($memberId);
			if ($fresh === null || (int)$fresh['workspace_id'] !== $workspaceId) {
				throw new AccessDeniedException();
			}
			if ((string)$fresh['role'] === AccessControlService::ROLE_MANAGER) {
				$this->ensureNotLastManager($workspaceId, (int)$fresh['id']);
			}
			$qb = $this->db->getQueryBuilder();
			$qb->delete('bc_workspace_members')
				->where($qb->expr()->eq('id', $qb->createNamedParameter($memberId, \PDO::PARAM_INT)));
			$qb->executeStatement();
			$this->db->commit();
		} catch (\Throwable $e) {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			throw $e;
		}
		$this->access->forgetLastUsedWorkspace((string)$row['user_id'], $workspaceId);
		$this->audit->record($userId, 'workspace_member_removed', 'workspace_member', (string)$row['user_id'], [], $workspaceId);
		return $this->listMembers($workspaceId, $userId);
	}

	private function loadMember(int $memberId): ?array
	{
		if ($memberId < 1) {
			return null;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from('bc_workspace_members')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($memberId, \PDO::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : $row;
	}

	/**
	 * Id of the user's direct membership row in this workspace, or null. Used to
	 * detect a real duplicate without being confused by group-derived roles.
	 */
	private function individualMemberId(int $workspaceId, string $userId): ?int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from('bc_workspace_members')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : (int)$row['id'];
	}

	// ------------------------------------------------------------------
	//  Group members
	//
	//  A group can be granted viewer or contributor only. Managers stay
	//  individual accounts (see AccessControlService::GROUP_ASSIGNABLE_ROLES and
	//  the last-manager protection above, which therefore needs no change).
	// ------------------------------------------------------------------

	public function addGroupMember(int $workspaceId, string $userId, array $payload): array
	{
		$this->access->ensureMinimumRole($workspaceId, $userId, AccessControlService::ROLE_MANAGER);
		if ($this->access->privacyMode($workspaceId) === AccessControlService::PRIVACY_PRIVATE) {
			throw new ConflictException(
				ConflictException::CODE_PRIVATE_WORKSPACE_GROUPS_FORBIDDEN,
				'Private workspaces allow individual members only. Groups cannot be assigned.',
			);
		}
		$gid = trim((string)($payload['groupId'] ?? ''));
		if ($gid === '') {
			throw new \InvalidArgumentException('groupId is required.');
		}
		$group = $this->groupManager->get($gid);
		if ($group === null) {
			throw new \InvalidArgumentException('Unknown group.');
		}
		$role = $this->normaliseGroupRole((string)($payload['role'] ?? AccessControlService::ROLE_VIEWER));
		$this->db->beginTransaction();
		try {
			// Serialize against concurrent workspace delete (no FKs) and
			// concurrent double-assignments — the check must run under the lock.
			WorkspaceRowLock::acquire($this->db, $workspaceId);
			if ($this->groupAssignmentId($workspaceId, $gid) !== null) {
				throw new \InvalidArgumentException('This group is already assigned to the workspace.');
			}
			$qb = $this->db->getQueryBuilder();
			$qb->insert('bc_workspace_groups')
				->values([
					'workspace_id' => $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT),
					'gid' => $qb->createNamedParameter($gid),
					'role' => $qb->createNamedParameter($role),
					'created_at' => $qb->createNamedParameter($this->utcNow()),
				]);
			try {
				$qb->executeStatement();
			} catch (\Throwable $e) {
				if (!$this->isUniqueConstraintViolation($e)) {
					throw $e;
				}
				throw new \InvalidArgumentException('This group is already assigned to the workspace.');
			}
			$this->audit->record($userId, 'workspace_group_added', 'workspace_group', $gid, ['role' => $role], $workspaceId);
			$this->db->commit();
		} catch (\Throwable $e) {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			if ($this->isUniqueConstraintViolation($e)) {
				throw new \InvalidArgumentException('This group is already assigned to the workspace.');
			}
			throw $e;
		}
		return $this->listMembers($workspaceId, $userId);
	}

	public function updateGroupMember(int $groupMemberId, string $userId, array $payload): array
	{
		$row = $this->loadGroupMember($groupMemberId);
		if ($row === null) {
			throw new AccessDeniedException();
		}
		$workspaceId = (int)$row['workspace_id'];
		$this->access->ensureMinimumRole($workspaceId, $userId, AccessControlService::ROLE_MANAGER);
		if ($this->access->privacyMode($workspaceId) === AccessControlService::PRIVACY_PRIVATE) {
			throw new ConflictException(
				ConflictException::CODE_PRIVATE_WORKSPACE_GROUPS_FORBIDDEN,
				'Private workspaces allow individual members only. Groups cannot be assigned.',
			);
		}
		$role = $this->normaliseGroupRole((string)($payload['role'] ?? $row['role']));
		$qb = $this->db->getQueryBuilder();
		$qb->update('bc_workspace_groups')
			->set('role', $qb->createNamedParameter($role))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($groupMemberId, \PDO::PARAM_INT)));
		$qb->executeStatement();
		$this->audit->record($userId, 'workspace_group_updated', 'workspace_group', (string)$row['gid'], ['role' => $role], $workspaceId);
		return $this->listMembers($workspaceId, $userId);
	}

	public function removeGroupMember(int $groupMemberId, string $userId): array
	{
		$row = $this->loadGroupMember($groupMemberId);
		if ($row === null) {
			throw new AccessDeniedException();
		}
		$workspaceId = (int)$row['workspace_id'];
		$this->access->ensureMinimumRole($workspaceId, $userId, AccessControlService::ROLE_MANAGER);
		$qb = $this->db->getQueryBuilder();
		$qb->delete('bc_workspace_groups')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($groupMemberId, \PDO::PARAM_INT)));
		$qb->executeStatement();
		$this->audit->record($userId, 'workspace_group_removed', 'workspace_group', (string)$row['gid'], [], $workspaceId);
		return $this->listMembers($workspaceId, $userId);
	}

	private function loadGroupMember(int $groupMemberId): ?array
	{
		if ($groupMemberId < 1) {
			return null;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from('bc_workspace_groups')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($groupMemberId, \PDO::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : $row;
	}

	private function groupAssignmentId(int $workspaceId, string $gid): ?int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from('bc_workspace_groups')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('gid', $qb->createNamedParameter($gid)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : (int)$row['id'];
	}

	private function normaliseGroupRole(string $role): string
	{
		$role = strtolower(trim($role));
		if (!in_array($role, AccessControlService::GROUP_ASSIGNABLE_ROLES, true)) {
			throw new \InvalidArgumentException('Groups can be viewers or contributors only. Assign managers to individual people.');
		}
		return $role;
	}

	private function ensureNotLastManager(int $workspaceId, int $memberIdBeingChanged): void
	{
		$remaining = $this->countIndividualManagers($workspaceId, $memberIdBeingChanged);
		if ($remaining === 0) {
			throw new \InvalidArgumentException('Cannot remove or downgrade the last workspace manager. Promote another member first.');
		}
	}

	private function countIndividualManagers(int $workspaceId, ?int $excludeMemberId = null): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'count'))
			->from('bc_workspace_members')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('role', $qb->createNamedParameter(AccessControlService::ROLE_MANAGER)));
		if ($excludeMemberId !== null) {
			$qb->andWhere($qb->expr()->neq('id', $qb->createNamedParameter($excludeMemberId, \PDO::PARAM_INT)));
		}
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return (int)($row['count'] ?? 0);
	}

	private function countGroupAssignments(int $workspaceId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'count'))
			->from('bc_workspace_groups')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return (int)($row['count'] ?? 0);
	}

	/**
	 * @param array<string, mixed> $workspace
	 * @return array<string, mixed>
	 */
	private function withPrivacyCapabilities(array $workspace, string $userId): array
	{
		$privacy = (string)($workspace['privacyMode'] ?? AccessControlService::PRIVACY_STANDARD);
		$individualManager = $this->access->individualMemberRole((int)$workspace['id'], $userId)
			=== AccessControlService::ROLE_MANAGER;
		$workspace['capabilities'] = [
			'canManagePrivacy' => $individualManager,
			'canAssignGroups' => $individualManager && $privacy !== AccessControlService::PRIVACY_PRIVATE,
		];
		return $workspace;
	}

	public function loadById(int $workspaceId): ?array
	{
		if ($workspaceId < 1) {
			return null;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from('bc_workspaces')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : $this->hydrateRow($row);
	}

	private function hydrateRow(array $row): array
	{
		$currencyCode = (string)$row['currency_code'];
		return [
			'id' => (int)$row['id'],
			'name' => (string)$row['name'],
			'type' => (string)$row['type'],
			'currencyCode' => $currencyCode,
			'currencyDecimals' => $this->money->decimalsFor($currencyCode),
			'timezone' => (string)$row['timezone'],
			'fiscalYearStartMonth' => (int)$row['fiscal_year_start_month'],
			'taxModeEnabled' => (bool)$row['tax_mode_enabled'],
			'taxBudgetBasis' => (string)$row['tax_budget_basis'],
			'overspendThresholdMinor' => $row['overspend_threshold_minor'] === null ? null : (int)$row['overspend_threshold_minor'],
			'autoCopyBudgetsFromPreviousMonth' => (bool)($row[self::COL_AUTO_COPY_PREV_MONTH]
				?? $row[self::LEGACY_COL_AUTO_COPY_PREV_MONTH]
				?? false),
			'isClosed' => (bool)$row['is_closed'],
			'isActive' => (bool)$row['is_active'],
			'privacyMode' => $this->hydratePrivacyMode($row),
			'projectTotalCapMinor' => $row['project_total_cap_minor'] === null ? null : (int)$row['project_total_cap_minor'],
			'projectStartDate' => $row['project_start_date'] !== null ? (string)$row['project_start_date'] : null,
			'projectEndDate' => $row['project_end_date'] !== null ? (string)$row['project_end_date'] : null,
			'billingStartDate' => ($row['billing_start_date'] ?? null) !== null ? (string)$row['billing_start_date'] : null,
			'billingEndDate' => ($row['billing_end_date'] ?? null) !== null ? (string)$row['billing_end_date'] : null,
			'defaultVatRateBp' => $row['default_vat_rate_bp'] === null ? null : (int)$row['default_vat_rate_bp'],
			'defaultSavingsTargetMode' => isset($row['default_savings_target_mode']) && $row['default_savings_target_mode'] !== null
				? (string)$row['default_savings_target_mode']
				: null,
			'defaultSavingsTargetPercentBp' => $this->optionalIntDbColumn(
				$row,
				BudgetCheckTableCatalog::COL_DEF_SAV_TGT_PCT_BP,
				BudgetCheckTableCatalog::COL_DEF_SAV_TGT_PCT_BP_LEGACY,
			),
			'defaultSavingsTargetMinor' => isset($row['default_savings_target_minor']) && $row['default_savings_target_minor'] !== null
				? (int)$row['default_savings_target_minor']
				: null,
			'createdBy' => (string)$row['created_by'],
			'createdAt' => (string)$row['created_at'],
			'updatedAt' => (string)$row['updated_at'],
			'activeCalendarYearMonth' => $this->activeHouseholdYearMonth((string)$row['type'], (string)$row['timezone']),
			'primaryPlanningYear' => isset($row['primary_planning_year']) && $row['primary_planning_year'] !== null
				? (int)$row['primary_planning_year']
				: null,
			'includeSpecialsInTotalsDefault' => (bool)($row['include_specials_default'] ?? false),
			'generatePlannedFromBudgetsDefault' => (bool)($row['gen_planned_budget'] ?? false),
			'fireModeEnabled' => (bool)($row['fire_mode_enabled'] ?? false),
			'fireWithdrawalRateBp' => isset($row['fire_withdrawal_rate_bp']) && $row['fire_withdrawal_rate_bp'] !== null
				? (int)$row['fire_withdrawal_rate_bp']
				: self::FIRE_DEFAULT_WITHDRAWAL_BP,
			'fireExpectedReturnBp' => isset($row['fire_expected_return_bp']) && $row['fire_expected_return_bp'] !== null
				? (int)$row['fire_expected_return_bp']
				: self::FIRE_DEFAULT_RETURN_BP,
			'fireInvestedMinor' => isset($row['fire_invested_minor']) && $row['fire_invested_minor'] !== null
				? (int)$row['fire_invested_minor']
				: null,
			'fireAnnualSpendingOverrideMinor' => isset($row['fire_annual_override_minor']) && $row['fire_annual_override_minor'] !== null
				? (int)$row['fire_annual_override_minor']
				: null,
			'fireNumberOverrideMinor' => isset($row['fire_number_override_minor']) && $row['fire_number_override_minor'] !== null
				? (int)$row['fire_number_override_minor']
				: null,
			'fireCoastHorizonYears' => isset($row['fire_coast_horizon_years']) && $row['fire_coast_horizon_years'] !== null
				? (int)$row['fire_coast_horizon_years']
				: null,
			'fireExcludedCategoryIds' => self::decodeFireExcludedCategoryIds($row['fire_excluded_category_ids'] ?? null),
			'fireRetirementLines' => self::decodeFireRetirementLines($row['fire_retirement_lines'] ?? null),
			'fireSecureIncomeMonthlyMinor' => isset($row['fire_secure_monthly_minor']) && $row['fire_secure_monthly_minor'] !== null
				? (int)$row['fire_secure_monthly_minor']
				: null,
			'fireSecureIncomeStartsYears' => isset($row['fire_secure_starts_years']) && $row['fire_secure_starts_years'] !== null
				? (int)$row['fire_secure_starts_years']
				: null,
			'fireInflationBp' => isset($row['fire_inflation_bp']) && $row['fire_inflation_bp'] !== null
				? (int)$row['fire_inflation_bp']
				: self::FIRE_INFLATION_DEFAULT_BP,
		];
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function hydratePrivacyMode(array $row): string
	{
		$mode = strtolower(trim((string)($row['privacy_mode'] ?? AccessControlService::PRIVACY_STANDARD)));
		return in_array($mode, AccessControlService::PRIVACY_MODES, true)
			? $mode
			: AccessControlService::PRIVACY_STANDARD;
	}

	private function activeHouseholdYearMonth(string $type, string $timezone): ?string
	{
		if ($type !== self::TYPE_HOUSEHOLD) {
			return null;
		}
		try {
			$tz = new \DateTimeZone($timezone);
		} catch (\Throwable) {
			$tz = new \DateTimeZone('UTC');
		}
		$now = $this->timeFactory->getDateTime('now', $tz);
		return $now->format('Y-m');
	}

	public function bookingDateInsideProjectWindow(array $workspace, \DateTimeImmutable $date): bool
	{
		if (($workspace['type'] ?? null) !== self::TYPE_PROJECT) {
			return true;
		}
		// A set billing bound replaces the project bound on that side — keep in
		// sync with TransactionService::bookingDateInsideProjectWindow.
		$startRaw = $workspace['billingStartDate'] ?? $workspace['projectStartDate'];
		$endRaw = $workspace['billingEndDate'] ?? $workspace['projectEndDate'];
		$start = $startRaw !== null ? new \DateTimeImmutable($startRaw) : null;
		$end = $endRaw !== null ? new \DateTimeImmutable($endRaw) : null;
		if ($start !== null && $date < $start) {
			return false;
		}
		if ($end !== null && $date > $end) {
			return false;
		}
		return true;
	}

	/**
	 * @param array<int, string> $fieldNames form fields the window error pins to
	 */
	private function ensureNoOrphans(int $workspaceId, \DateTimeImmutable $start, \DateTimeImmutable $end, array $fieldNames = []): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'count'))
			->from('bc_transactions')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->isNull('deleted_at'))
			->andWhere($qb->expr()->orX(
				$qb->expr()->lt('booking_date', $qb->createNamedParameter($start->format('Y-m-d'))),
				$qb->expr()->gt('booking_date', $qb->createNamedParameter($end->format('Y-m-d')))
			));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		if ((int)($row['count'] ?? 0) > 0) {
			$message = 'The new booking date window would orphan existing transactions. Move or delete them first.';
			$fields = [];
			foreach ($fieldNames as $fieldName) {
				$fields[$fieldName] = $message;
			}
			throw new ValidationException($message, $fields);
		}
	}

	private function countTransactions(int $workspaceId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'count'))
			->from('bc_transactions')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->isNull('deleted_at'));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return (int)($row['count'] ?? 0);
	}

	// ------------------------------------------------------------------
	//  Validation helpers
	// ------------------------------------------------------------------

	/**
	 * @param array<string,mixed> $row
	 */
	private function optionalIntDbColumn(array $row, string $column, string $legacyColumn): ?int
	{
		foreach ([$column, $legacyColumn] as $key) {
			if (array_key_exists($key, $row) && $row[$key] !== null && $row[$key] !== '') {
				return (int)$row[$key];
			}
		}
		return null;
	}

	private function normaliseType(string $type): string
	{
		$type = strtolower(trim($type));
		if (!in_array($type, self::TYPES, true)) {
			throw new \InvalidArgumentException('Workspace type must be one of: ' . implode(', ', self::TYPES) . '.');
		}
		return $type;
	}

	private function normaliseName(string $name): string
	{
		$name = trim($name);
		if ($name === '') {
			throw new \InvalidArgumentException('Workspace name is required.');
		}
		if (mb_strlen($name) > 120) {
			throw new \InvalidArgumentException('Workspace name must be 120 characters or fewer.');
		}
		return $name;
	}

	private function normaliseCurrency(string $currency): string
	{
		return $this->currencies->normalizeOrThrow($currency);
	}

	private function normaliseTimezone(string $timezone): string
	{
		return $this->timezones->normalizeOrThrow($timezone);
	}

	/**
	 * Calendar year anchor for household planning (budgets, monthly close, yearly overview).
	 * Defaults to the current UTC year when omitted.
	 */
	private function normalisePrimaryPlanningYear(mixed $value): int
	{
		if ($value === null || $value === '') {
			return (int)$this->timeFactory->getDateTime('now', new \DateTimeZone('UTC'))->format('Y');
		}
		if (is_string($value) && !ctype_digit(trim($value))) {
			throw new \InvalidArgumentException('primaryPlanningYear must be a whole number between 1900 and 9999.');
		}
		$y = is_int($value) ? $value : (int)(is_string($value) ? trim($value) : (string)$value);
		if ($y < 1900 || $y > 9999) {
			throw new \InvalidArgumentException('primaryPlanningYear must be between 1900 and 9999.');
		}

		return $y;
	}

	private function normaliseFiscalStartMonth(int $month, string $type): int
	{
		if ($type === self::TYPE_HOUSEHOLD) {
			return 1;
		}
		if ($month < 1 || $month > 12) {
			throw new \InvalidArgumentException('fiscalYearStartMonth must be between 1 and 12.');
		}
		return $month;
	}

	private function normaliseRole(string $role): string
	{
		$role = strtolower(trim($role));
		if (!in_array($role, [AccessControlService::ROLE_MANAGER, AccessControlService::ROLE_CONTRIBUTOR, AccessControlService::ROLE_VIEWER], true)) {
			throw new \InvalidArgumentException('Invalid role.');
		}
		return $role;
	}

	private function normaliseNullableMinor(mixed $value): ?int
	{
		if ($value === null || $value === '' || $value === false) {
			return null;
		}
		if (!is_int($value) && !ctype_digit((string)$value)) {
			throw new \InvalidArgumentException('Threshold must be a non-negative integer (minor units).');
		}
		$int = (int)$value;
		if ($int < 0) {
			throw new \InvalidArgumentException('Threshold must be a non-negative integer (minor units).');
		}
		return $int;
	}

	/**
	 * @return array{0:?string,1:?int,2:?int}
	 */
	private function normaliseSavingsDefaults(array $payload, string $type, string $currencyCode): array
	{
		if ($type !== self::TYPE_HOUSEHOLD) {
			return [null, null, null];
		}
		$modeRaw = $payload['defaultSavingsTargetMode'] ?? null;
		$percentRaw = $payload['defaultSavingsTargetPercentBp'] ?? null;
		$minorRaw = $payload['defaultSavingsTargetMinor'] ?? null;
		if ($modeRaw === null || $modeRaw === '') {
			return [null, null, null];
		}
		$mode = strtolower(trim((string)$modeRaw));
		if (!in_array($mode, self::SAVINGS_TARGET_MODES, true)) {
			throw new \InvalidArgumentException('defaultSavingsTargetMode must be one of: ' . implode(', ', self::SAVINGS_TARGET_MODES) . '.');
		}
		$percent = null;
		if ($percentRaw !== null && $percentRaw !== '') {
			if (!is_int($percentRaw) && !ctype_digit((string)$percentRaw)) {
				throw new \InvalidArgumentException('defaultSavingsTargetPercentBp must be an integer.');
			}
			$percent = (int)$percentRaw;
			if ($percent < 0 || $percent > 10000) {
				throw new \InvalidArgumentException('defaultSavingsTargetPercentBp must be between 0 and 10000.');
			}
		}
		$minor = null;
		if ($minorRaw !== null && $minorRaw !== '') {
			if (is_int($minorRaw)) {
				$minor = $minorRaw;
			} else {
				$minor = $this->money->parseHumanAmount($minorRaw, $this->money->decimalsFor($currencyCode));
			}
			if ($minor < 0) {
				throw new \InvalidArgumentException('defaultSavingsTargetMinor must be zero or positive.');
			}
		}
		if ($mode === 'percentage') {
			if ($percent === null) {
				throw new \InvalidArgumentException('defaultSavingsTargetPercentBp is required for percentage mode.');
			}
			$minor = null;
		} elseif ($mode === 'absolute') {
			if ($minor === null) {
				throw new \InvalidArgumentException('defaultSavingsTargetMinor is required for absolute mode.');
			}
			$percent = null;
		} else {
			if ($percent === null || $minor === null) {
				throw new \InvalidArgumentException('default savings hybrid mode requires both percent and amount.');
			}
		}
		return [$mode, $percent, $minor];
	}

	/**
	 * FIRE tracker snapshot decision (pure, spec fire-tracker-mobile MH-FT-02):
	 * snapshot iff FIRE ends enabled, invested ends set, and either FIRE was
	 * just switched on (baseline) or the invested amount actually changed.
	 * Clearing invested, editing while disabled, or no-op saves never snapshot.
	 */
	public static function fireSnapshotDue(bool $wasEnabled, bool $isEnabled, ?int $oldInvestedMinor, ?int $newInvestedMinor): bool
	{
		if (!$isEnabled || $newInvestedMinor === null) {
			return false;
		}
		if (!$wasEnabled) {
			return true;
		}
		return $newInvestedMinor !== $oldInvestedMinor;
	}

	/**
	 * FI basis (minor) at snapshot time, from the post-save settings.
	 *
	 * Uses the SAME model as the live hero ({@see FireService::targetMinorForWorkspace()}):
	 * retirement-plan lines, secure income and inflation included. The old
	 * spending/withdrawal-only basis drifted from the card as soon as a
	 * planning-model setting was saved. 0 when there is no basis yet (history
	 * row stays honest, progress null).
	 *
	 * @param array<string,mixed> $workspace hydrated workspace (pre-save)
	 * @param array<string,mixed> $updates   pending column updates
	 */
	private function fireNumberMinorAtSnapshot(int $workspaceId, array $workspace, array $updates): int
	{
		$after = self::fireWorkspaceAfterUpdates($workspace, $updates);

		// Own FIRE number (post-save) wins outright in the hero too.
		if (isset($after['fireNumberOverrideMinor']) && $after['fireNumberOverrideMinor'] !== null
			&& (int)$after['fireNumberOverrideMinor'] > 0) {
			return (int)$after['fireNumberOverrideMinor'];
		}

		$income = 0;
		$expense = 0;
		if (($after['fireAnnualSpendingOverrideMinor'] ?? null) === null) {
			$now = $this->timeFactory->getDateTime();
			$today = $now->format('Y-m-d');
			$start = (new \DateTimeImmutable($now->format('Y-m-01')))
				->modify('-' . (FireService::WINDOW_MONTHS - 1) . ' months')
				->format('Y-m-d');
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')->from('bc_transactions')
				->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)))
				->andWhere($qb->expr()->isNull('deleted_at'))
				->andWhere($qb->expr()->gte('booking_date', $qb->createNamedParameter($start, \PDO::PARAM_STR)))
				->andWhere($qb->expr()->lte('booking_date', $qb->createNamedParameter($today, \PDO::PARAM_STR)));
			$result = $qb->executeQuery();
			$rows = $result->fetchAll();
			$result->closeCursor();
			$excludedIds = is_array($after['fireExcludedCategoryIds'] ?? null)
				? array_values(array_map('intval', $after['fireExcludedCategoryIds']))
				: [];
			$totals = FireService::aggregateTrailing($rows, $after, $excludedIds, $today);
			$income = $totals['incomeMinor'];
			$expense = $totals['expenseMinor'];
		}

		return FireService::targetMinorForWorkspace($after, $income, $expense);
	}

	/**
	 * Post-save hydrated workspace for the snapshot basis: pending DB column
	 * updates win over the pre-save hydrated row. One mapping for every FIRE
	 * setting means a newly added column cannot silently be ignored by the
	 * recorded history.
	 *
	 * @param array<string,mixed> $workspace hydrated workspace (pre-save)
	 * @param array<string,mixed> $updates   pending column updates
	 * @return array<string,mixed>
	 */
	public static function fireWorkspaceAfterUpdates(array $workspace, array $updates): array
	{
		$after = $workspace;
		$columnToField = [
			'fire_mode_enabled' => 'fireModeEnabled',
			'fire_withdrawal_rate_bp' => 'fireWithdrawalRateBp',
			'fire_expected_return_bp' => 'fireExpectedReturnBp',
			'fire_invested_minor' => 'fireInvestedMinor',
			'fire_annual_override_minor' => 'fireAnnualSpendingOverrideMinor',
			'fire_number_override_minor' => 'fireNumberOverrideMinor',
			'fire_coast_horizon_years' => 'fireCoastHorizonYears',
			'fire_secure_monthly_minor' => 'fireSecureIncomeMonthlyMinor',
			'fire_secure_starts_years' => 'fireSecureIncomeStartsYears',
			'fire_inflation_bp' => 'fireInflationBp',
			'tax_mode_enabled' => 'taxModeEnabled',
			'tax_budget_basis' => 'taxBudgetBasis',
		];
		foreach ($columnToField as $column => $field) {
			if (array_key_exists($column, $updates)) {
				$after[$field] = $updates[$column];
			}
		}
		if (array_key_exists('fire_excluded_category_ids', $updates)) {
			$after['fireExcludedCategoryIds'] = self::decodeFireExcludedCategoryIds($updates['fire_excluded_category_ids']);
		}
		if (array_key_exists('fire_retirement_lines', $updates)) {
			$after['fireRetirementLines'] = self::decodeFireRetirementLines($updates['fire_retirement_lines']);
		}
		return $after;
	}

	/**
	 * FIRE settings diff for updateWorkspace (household only; caller gates type).
	 * Returns [dbUpdates, auditLogChanges] containing only changed columns.
	 * Unset money fields persist NULL — never coerced to 0 (spec NN-04).
	 * Range violations throw ValidationException with per-field messages so the
	 * client can pin aria-invalid on the named control (AC-VAL-1).
	 *
	 * @param array<string,mixed> $payload
	 * @param array<string,mixed> $workspace hydrated workspace row
	 * @return array{0:array<string,mixed>,1:array<string,mixed>}
	 */
	private function normaliseFireSettings(array $payload, array $workspace): array
	{
		$updates = [];
		$log = [];
		$errors = [];

		if (array_key_exists('fireModeEnabled', $payload)) {
			$enabled = StrictBool::field($payload, 'fireModeEnabled');
			if ($enabled !== (bool)($workspace['fireModeEnabled'] ?? false)) {
				$updates['fire_mode_enabled'] = $enabled;
				$log['fireModeEnabled'] = $enabled;
			}
		}

		$bpSpecs = [
			// PHP msgids escape % as %% (controllers run fields through
			// l10n->t() → vsprintf; a bare % crashes the 400 path into a 500).
			'fireWithdrawalRateBp' => ['fire_withdrawal_rate_bp', self::FIRE_WITHDRAWAL_MIN_BP, self::FIRE_WITHDRAWAL_MAX_BP, 'Withdrawal rate must be between 1%% and 10%%.'],
			'fireExpectedReturnBp' => ['fire_expected_return_bp', self::FIRE_RETURN_MIN_BP, self::FIRE_RETURN_MAX_BP, 'Expected return must be between 0%% and 15%%.'],
		];
		foreach ($bpSpecs as $field => [$column, $min, $max, $message]) {
			if (!array_key_exists($field, $payload) || $payload[$field] === null || $payload[$field] === '') {
				continue;
			}
			$value = $this->strictNonNegativeInt($payload[$field]);
			if ($value === null || $value < $min || $value > $max) {
				$errors[$field] = $message;
				continue;
			}
			$current = isset($workspace[$field]) && $workspace[$field] !== null
				? (int)$workspace[$field]
				: ($field === 'fireWithdrawalRateBp' ? self::FIRE_DEFAULT_WITHDRAWAL_BP : self::FIRE_DEFAULT_RETURN_BP);
			if ($value !== $current) {
				$updates[$column] = $value;
				$log[$field] = $value;
			}
		}

		$moneySpecs = [
			'fireInvestedMinor' => ['fire_invested_minor', false, 'Invested amount must be zero or more.'],
			'fireAnnualSpendingOverrideMinor' => ['fire_annual_override_minor', true, 'Annual spending must be more than zero — or leave it empty to use the last 12 months.'],
			'fireNumberOverrideMinor' => ['fire_number_override_minor', true, 'Your own FIRE number must be more than zero — or leave it empty to calculate it from your spending.'],
		];
		foreach ($moneySpecs as $field => [$column, $mustBePositive, $message]) {
			if (!array_key_exists($field, $payload)) {
				continue;
			}
			$raw = $payload[$field];
			if ($raw === null || $raw === '') {
				$value = null;
			} else {
				$value = $this->strictNonNegativeInt($raw);
				if ($value === null || ($mustBePositive && $value <= 0)) {
					$errors[$field] = $message;
					continue;
				}
			}
			$current = isset($workspace[$field]) && $workspace[$field] !== null ? (int)$workspace[$field] : null;
			if ($value !== $current) {
				$updates[$column] = $value;
				// Money amounts never enter audit payloads (NN-FT-02): the log
				// records that the field changed, never the amount itself.
				$log[$field] = true;
			}
		}

		// Coast horizon: optional whole years until contributions stop (1–60).
		if (array_key_exists('fireCoastHorizonYears', $payload)) {
			$raw = $payload['fireCoastHorizonYears'];
			if ($raw === null || $raw === '') {
				$value = null;
			} else {
				$value = $this->strictNonNegativeInt($raw);
				if ($value === null || $value < self::FIRE_COAST_MIN_YEARS || $value > self::FIRE_COAST_MAX_YEARS) {
					$errors['fireCoastHorizonYears'] = 'Coast horizon must be between 1 and 60 years — or empty for no Coast number.';
					$value = null;
				}
			}
			if (!isset($errors['fireCoastHorizonYears'])) {
				$current = isset($workspace['fireCoastHorizonYears']) && $workspace['fireCoastHorizonYears'] !== null
					? (int)$workspace['fireCoastHorizonYears']
					: null;
				if ($value !== $current) {
					$updates['fire_coast_horizon_years'] = $value;
					$log['fireCoastHorizonYears'] = $value;
				}
			}
		}

		// Excluded categories: costs of earning are not living costs (US-FIRE-6).
		// Structural validation is pure; workspace membership is checked via
		// CategoryService when it is injected (production DI always is).
		if (array_key_exists('fireExcludedCategoryIds', $payload)) {
			[$ids, $idsError] = self::normaliseFireExcludedIds($payload['fireExcludedCategoryIds']);
			if ($idsError !== null) {
				$errors['fireExcludedCategoryIds'] = $idsError;
			} else {
				$workspaceId = (int)($workspace['id'] ?? 0);
				if ($ids !== [] && $workspaceId > 0 && isset($this->categories)) {
					foreach ($ids as $categoryId) {
						if ($this->categories->loadForWorkspace($categoryId, $workspaceId) === null) {
							$errors['fireExcludedCategoryIds'] = 'One of the excluded categories does not belong to this workspace.';
							break;
						}
					}
				}
				if (!isset($errors['fireExcludedCategoryIds'])) {
					$current = $workspace['fireExcludedCategoryIds'] ?? [];
					$currentIds = is_array($current) ? array_values(array_map('intval', $current)) : [];
					if ($ids !== $currentIds) {
						$updates['fire_excluded_category_ids'] = $ids === [] ? null : json_encode($ids);
						$log['fireExcludedCategoryIds'] = $ids;
					}
				}
			}
		}

		// Retirement plan (spec fire-planning-model-2026-12-21): named yearly
		// deltas on top of the spending, a secure-income floor and the
		// inflation assumption for the projection. Money never enters the
		// audit payload (flag only, NN-FT-02 parity).
		if (array_key_exists('fireRetirementLines', $payload)) {
			[$lines, $linesError] = self::normaliseFireRetirementLines($payload['fireRetirementLines']);
			if ($linesError !== null) {
				$errors['fireRetirementLines'] = $linesError;
			} else {
				$current = is_array($workspace['fireRetirementLines'] ?? null) ? $workspace['fireRetirementLines'] : [];
				if ($lines !== $current) {
					$updates['fire_retirement_lines'] = $lines === []
						? null
						: json_encode($lines, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
					$log['fireRetirementLines'] = count($lines);
				}
			}
		}

		if (array_key_exists('fireSecureIncomeMonthlyMinor', $payload)) {
			$raw = $payload['fireSecureIncomeMonthlyMinor'];
			$value = null;
			if ($raw !== null && $raw !== '') {
				$value = $this->strictNonNegativeInt($raw);
				if ($value === null || $value > self::FIRE_SECURE_INCOME_MAX_MINOR) {
					$errors['fireSecureIncomeMonthlyMinor'] = 'Secure income must be a whole amount of zero or more.';
				}
			}
			if (!isset($errors['fireSecureIncomeMonthlyMinor'])) {
				$current = isset($workspace['fireSecureIncomeMonthlyMinor']) && $workspace['fireSecureIncomeMonthlyMinor'] !== null
					? (int)$workspace['fireSecureIncomeMonthlyMinor']
					: null;
				if ($value !== $current) {
					$updates['fire_secure_monthly_minor'] = $value;
					$log['fireSecureIncomeMonthlyMinor'] = true;
				}
			}
		}

		if (array_key_exists('fireSecureIncomeStartsYears', $payload)) {
			$raw = $payload['fireSecureIncomeStartsYears'];
			$value = null;
			if ($raw !== null && $raw !== '') {
				$value = $this->strictNonNegativeInt($raw);
				if ($value === null || $value > self::FIRE_PENSION_START_MAX_YEARS) {
					$errors['fireSecureIncomeStartsYears'] = 'Secure income start must be between 0 and 60 years.';
				}
			}
			if (!isset($errors['fireSecureIncomeStartsYears'])) {
				$current = isset($workspace['fireSecureIncomeStartsYears']) && $workspace['fireSecureIncomeStartsYears'] !== null
					? (int)$workspace['fireSecureIncomeStartsYears']
					: null;
				if ($value !== $current) {
					$updates['fire_secure_starts_years'] = $value;
					$log['fireSecureIncomeStartsYears'] = $value;
				}
			}
		}

		if (array_key_exists('fireInflationBp', $payload)) {
			$raw = $payload['fireInflationBp'];
			$value = self::FIRE_INFLATION_DEFAULT_BP;
			if ($raw !== null && $raw !== '') {
				$value = $this->strictNonNegativeInt($raw);
				if ($value === null || $value < self::FIRE_INFLATION_MIN_BP || $value > self::FIRE_INFLATION_MAX_BP) {
					$errors['fireInflationBp'] = 'Inflation must be between 0%% and 10%%.';
				}
			}
			if (!isset($errors['fireInflationBp'])) {
				$current = isset($workspace['fireInflationBp']) && $workspace['fireInflationBp'] !== null
					? (int)$workspace['fireInflationBp']
					: self::FIRE_INFLATION_DEFAULT_BP;
				if ($value !== $current) {
					$updates['fire_inflation_bp'] = $value;
					$log['fireInflationBp'] = $value;
				}
			}
		}

		if ($errors !== []) {
			throw new ValidationException('Invalid FIRE settings.', $errors);
		}
		return [$updates, $log];
	}

	/**
	 * Structural validation of the excluded-category list (no DB): array of
	 * positive ints, deduped in first-seen order, at most FIRE_EXCLUDED_MAX.
	 * null/''/[] mean "no exclusions" and persist as NULL (NN-04 parity).
	 *
	 * @return array{0:list<int>,1:?string}
	 */
	public static function normaliseFireExcludedIds(mixed $raw): array
	{
		if ($raw === null || $raw === '' || $raw === []) {
			return [[], null];
		}
		if (!is_array($raw)) {
			return [[], 'Excluded categories must be a list of category ids.'];
		}
		if (count($raw) > self::FIRE_EXCLUDED_MAX) {
			return [[], 'Too many excluded categories — pick at most ' . self::FIRE_EXCLUDED_MAX . '.'];
		}
		$ids = [];
		foreach ($raw as $entry) {
			if (is_string($entry) && preg_match('/^\d+$/', trim($entry))) {
				$entry = (int)trim($entry);
			}
			if (!is_int($entry) || $entry <= 0) {
				return [[], 'Excluded categories must be a list of category ids.'];
			}
			if (!in_array($entry, $ids, true)) {
				$ids[] = $entry;
			}
		}
		return [$ids, null];
	}

	/** @return list<int> */
	private static function decodeFireExcludedCategoryIds(mixed $raw): array
	{
		if (!is_string($raw) || $raw === '') {
			return [];
		}
		$decoded = json_decode($raw, true);
		if (!is_array($decoded)) {
			return [];
		}
		$ids = [];
		foreach ($decoded as $entry) {
			if (is_int($entry) && $entry > 0) {
				$ids[] = $entry;
			}
		}
		return $ids;
	}

	/**
	 * Structural validation of the retirement-plan lines (no DB): at most
	 * FIRE_PLAN_MAX_LINES entries of exactly {label, amountMinor}; label
	 * 1-80 printable characters, amount a strict int within the magnitude cap.
	 * null/''/[] mean "no plan" and persist as NULL (NN-04 parity).
	 *
	 * @return array{0: list<array{label: string, amountMinor: int}>, 1: ?string}
	 */
	public static function normaliseFireRetirementLines(mixed $raw): array
	{
		if ($raw === null || $raw === '' || $raw === []) {
			return [[], null];
		}
		if (!is_array($raw)) {
			return [[], 'Retirement plan lines must be a list.'];
		}
		if (!array_is_list($raw)) {
			return [[], 'Retirement plan lines must be a list.'];
		}
		if (count($raw) > self::FIRE_PLAN_MAX_LINES) {
			return [[], 'Too many plan lines - use at most ' . self::FIRE_PLAN_MAX_LINES . '.'];
		}
		$lines = [];
		foreach ($raw as $entry) {
			if (!is_array($entry)) {
				return [[], 'Each plan line needs a name and an amount.'];
			}
			foreach (array_keys($entry) as $key) {
				if (!in_array($key, ['label', 'amountMinor'], true)) {
					return [[], 'Each plan line needs a name and an amount.'];
				}
			}
			$label = isset($entry['label']) && is_string($entry['label']) ? trim($entry['label']) : '';
			if ($label === ''
				|| mb_strlen($label) > self::FIRE_PLAN_LABEL_MAX
				|| preg_match('/[\x00-\x1F\x7F]/u', $label)) {
				return [[], 'Each plan line needs a name of 1 to ' . self::FIRE_PLAN_LABEL_MAX . ' characters.'];
			}
			$amount = $entry['amountMinor'] ?? null;
			if (!is_int($amount) || abs($amount) > self::FIRE_PLAN_LINE_ABS_MAX_MINOR) {
				return [[], 'Each plan line needs a whole amount.'];
			}
			$lines[] = ['label' => $label, 'amountMinor' => $amount];
		}
		return [$lines, null];
	}

	/** @return list<array{label: string, amountMinor: int}> */
	private static function decodeFireRetirementLines(mixed $raw): array
	{
		if (!is_string($raw) || $raw === '') {
			return [];
		}
		$decoded = json_decode($raw, true);
		if (!is_array($decoded)) {
			return [];
		}
		$lines = [];
		foreach ($decoded as $entry) {
			if (!is_array($entry)
				|| !isset($entry['label'], $entry['amountMinor'])
				|| !is_string($entry['label'])
				|| !is_int($entry['amountMinor'])) {
				continue;
			}
			$lines[] = ['label' => $entry['label'], 'amountMinor' => $entry['amountMinor']];
		}
		return $lines;
	}

	/** Strict non-negative int: rejects floats, float-strings ("2.9"), signs, exponents. */
	private function strictNonNegativeInt(mixed $value): ?int
	{
		if (is_int($value)) {
			return $value >= 0 ? $value : null;
		}
		if (!is_string($value) || !preg_match('/^\d+$/', trim($value))) {
			return null;
		}
		return (int)trim($value);
	}

	/**
	 * @return array{0: ?string, 1: ?string, 2: ?int, 3: ?int}
	 */
	private function extractProjectFields(array $payload, string $type): array
	{
		if ($type !== self::TYPE_PROJECT) {
			return [null, null, null, null, null, null];
		}
		$startRaw = trim((string)($payload['projectStartDate'] ?? ''));
		$endRaw = trim((string)($payload['projectEndDate'] ?? ''));
		if ($startRaw === '' || $endRaw === '') {
			$missing = [];
			if ($startRaw === '') {
				$missing['projectStartDate'] = 'Project workspaces require a project start date.';
			}
			if ($endRaw === '') {
				$missing['projectEndDate'] = 'Project workspaces require a project end date.';
			}
			throw new ValidationException('Project workspaces require projectStartDate and projectEndDate.', $missing);
		}
		$start = $this->parseDate($startRaw, 'projectStartDate');
		$end = $this->parseDate($endRaw, 'projectEndDate');
		if ($end < $start) {
			throw new ValidationException(
				'projectEndDate must not be before projectStartDate.',
				['projectEndDate' => 'The end date must not be before the start date.']
			);
		}
		$billingStart = $this->parseNullableDate($payload['billingStartDate'] ?? null, 'billingStartDate');
		$billingEnd = $this->parseNullableDate($payload['billingEndDate'] ?? null, 'billingEndDate');
		if (($billingEnd ?? $end) < ($billingStart ?? $start)) {
			throw new ValidationException(
				'billingEndDate must not be before the effective booking start date.',
				[
					($billingStart !== null ? 'billingStartDate' : 'projectStartDate')
						=> 'The booking window start must not be after its end.',
					($billingEnd !== null ? 'billingEndDate' : 'projectEndDate')
						=> 'The booking window end must not be before its start.',
				]
			);
		}
		$cap = $this->normaliseNullableMinor($payload['projectTotalCapMinor'] ?? null);
		$rate = null;
		if (isset($payload['defaultVatRateBp']) && $payload['defaultVatRateBp'] !== '' && $payload['defaultVatRateBp'] !== null) {
			$rate = (int)$payload['defaultVatRateBp'];
			if ($rate < MoneyService::MIN_VAT_RATE_BP || $rate > MoneyService::MAX_VAT_RATE_BP) {
				throw new \InvalidArgumentException('defaultVatRateBp out of range.');
			}
		}
		return [
			$start->format('Y-m-d'),
			$end->format('Y-m-d'),
			$cap,
			$rate,
			$billingStart?->format('Y-m-d'),
			$billingEnd?->format('Y-m-d'),
		];
	}

	private function parseNullableDate(mixed $value, string $field): ?\DateTimeImmutable
	{
		if ($value === null || trim((string)$value) === '') {
			return null;
		}
		return $this->parseDate((string)$value, $field);
	}

	private function parseDate(string $value, string $field): \DateTimeImmutable
	{
		$value = trim($value);
		if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
			throw new ValidationException(
				'The date must be in YYYY-MM-DD format.',
				[$field => 'Invalid calendar date.']
			);
		}
		// DateTimeImmutable silently normalises impossible dates (2026-02-30 →
		// 2026-03-02); only checkdate rejects them outright.
		if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
			throw new ValidationException(
				'The date is not a valid calendar date.',
				[$field => 'Invalid calendar date.']
			);
		}
		return (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->setTime(0, 0);
	}

	/**
	 * Seam for tests and for the locked re-check; the query lives in the guard.
	 */
	protected function workspaceHasClosedMonths(int $workspaceId): bool
	{
		return ClosedMonthGuard::workspaceHasClosedMonths($this->db, $workspaceId);
	}

	private function utcNow(): string
	{
		return $this->timeFactory->getDateTime('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
	}

	private function isUniqueConstraintViolation(\Throwable $e): bool
	{
		if ($e instanceof \OCP\DB\Exception) {
			return $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION;
		}
		$previous = $e->getPrevious();
		return $e instanceof \Doctrine\DBAL\Exception\UniqueConstraintViolationException
			|| $previous instanceof \Doctrine\DBAL\Exception\UniqueConstraintViolationException;
	}

	private function ensureDefaultBookingStatusesForWorkspace(int $workspaceId): void
	{
		$defaults = [
			['name' => 'Open', 'sort' => 10],
			['name' => 'In Progress', 'sort' => 20],
			['name' => 'Blocked', 'sort' => 30],
			['name' => 'Paid', 'sort' => 40],
		];
		$now = $this->utcNow();
		foreach ($defaults as $default) {
			$qb = $this->db->getQueryBuilder();
			$qb->insert('bc_booking_statuses')
				->values([
					'workspace_id' => $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT),
					'name' => $qb->createNamedParameter($default['name']),
					'sort_order' => $qb->createNamedParameter($default['sort'], \PDO::PARAM_INT),
					// `is_done` kept false for all seeded statuses; semantics currently unused.
					'is_done' => $qb->createNamedParameter(false, \PDO::PARAM_BOOL),
					'is_active' => $qb->createNamedParameter(true, \PDO::PARAM_BOOL),
					'created_at' => $qb->createNamedParameter($now),
					'updated_at' => $qb->createNamedParameter($now),
				]);
			try {
				$qb->executeStatement();
			} catch (\Throwable $e) {
				// Concurrent seed (or a manager-created status with the same
				// name) already owns the (workspace_id, name) slot — skip.
				if (!$this->isUniqueConstraintViolation($e)) {
					throw $e;
				}
			}
		}
	}
}
