<?php

declare(strict_types=1);

namespace OCA\BudgetCheck\Controller;

use OCA\BudgetCheck\AppInfo\Application;
use OCA\BudgetCheck\Capabilities;
use OCA\BudgetCheck\Exception\AccessDeniedException;
use OCA\BudgetCheck\Exception\BudgetCheckException;
use OCA\BudgetCheck\Exception\ConflictException;
use OCA\BudgetCheck\Exception\IdempotencyMismatchException;
use OCA\BudgetCheck\Exception\InternalErrorException;
use OCA\BudgetCheck\Exception\NotAuthenticatedException;
use OCA\BudgetCheck\Exception\NotFoundException;
use OCA\BudgetCheck\Exception\RateLimitExceededException;
use OCA\BudgetCheck\Exception\ValidationException;
use OCA\BudgetCheck\Exception\WorkspaceTypeMismatchException;
use OCA\BudgetCheck\Service\AccessControlService;
use OCA\BudgetCheck\Service\BookingStatusService;
use OCA\BudgetCheck\Service\CategoryService;
use OCA\BudgetCheck\Service\FireService;
use OCA\BudgetCheck\Service\MobileErrorCodes;
use OCA\BudgetCheck\Service\MobileHomeKpi;
use OCA\BudgetCheck\Service\MobileIdempotencyService;
use OCA\BudgetCheck\Service\MobileMutationChannel;
use OCA\BudgetCheck\Service\RateLimitService;
use OCA\BudgetCheck\Service\RecurringRuleService;
use OCA\BudgetCheck\Service\SummaryService;
use OCA\BudgetCheck\Service\TransactionAttachmentService;
use OCA\BudgetCheck\Service\TransactionExportService;
use OCA\BudgetCheck\Service\TransactionService;
use OCA\BudgetCheck\Service\WorkspaceService;
use OCA\BudgetCheck\Service\WorkspaceDeletionService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\StreamResponse;
use OCP\Authentication\Exceptions\ExpiredTokenException;
use OCP\Authentication\Exceptions\InvalidTokenException;
use OCP\Authentication\Exceptions\WipeTokenException;
use OCP\Authentication\Token\IProvider;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use OCP\AppFramework\Http\Attribute\PublicPage;

/**
 * Free BudgetCheck Mobile API (`/api/mobile/v1/*`).
 *
 * - No license / seat / payment-required gates (COMPANION-APP.md v2.0).
 * - Mutations: NoCSRFRequired for validated Basic app-password; cookie sessions
 *   must pass IRequest::passesCSRFCheck() (assertSafeMutationChannel).
 *   Junk Bearer/Basic headers must not skip CSRF for a cookie session.
 *   Login Flow / CLI app passwords authenticate via IProvider::getToken —
 *   checkPassword alone rejects them (same posture as ProjectCheck Mobile).
 * - ACL, CAS version, closed-month, tax, IDOR: identical to web services.
 */
class MobileApiController extends Controller
{
	public function __construct(
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly IUserManager $userManager,
		private readonly IProvider $tokenProvider,
		private readonly AccessControlService $access,
		private readonly WorkspaceService $workspaces,
		private readonly WorkspaceDeletionService $workspaceDeletion,
		private readonly CategoryService $categories,
		private readonly TransactionService $transactions,
		private readonly BookingStatusService $bookingStatuses,
		private readonly SummaryService $summaries,
		private readonly RecurringRuleService $recurring,
		private readonly MobileIdempotencyService $idempotency,
		private readonly RateLimitService $rateLimit,
		private readonly TransactionAttachmentService $attachments,
		private readonly TransactionExportService $transactionExport,
		private readonly IL10N $l10n,
		private readonly LoggerInterface $logger,
		private readonly ?\OCA\BudgetCheck\Service\PayeeService $payees = null,
		private readonly ?\OCA\BudgetCheck\Service\AnalyticsService $analytics = null,
		private readonly ?\OCP\ICacheFactory $cacheFactory = null,
		private readonly ?\OCP\IAppConfig $appConfig = null,
		private readonly ?\OCA\BudgetCheck\Agent\AgentContext $agentContext = null,
		private readonly ?FireService $fire = null,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function bootstrap(): JSONResponse
	{
		return $this->safe(function (string $userId): array {
			$user = $this->userSession->getUser();
			$displayName = $user?->getDisplayName() ?? $userId;
			return [
				'serverTime' => (new \DateTimeImmutable('now'))->format(\DateTimeInterface::ATOM),
				'companion' => [
					'min' => Capabilities::COMPANION_MIN,
					'api' => Capabilities::COMPANION_API,
				],
				'user' => [
					'uid' => $userId,
					'displayName' => $displayName,
				],
				'capabilities' => [
					'offlineCreate' => true,
					'tax' => true,
					'recurringSuggestions' => true,
					'attachments' => true,
					'transactionsExport' => true,
					'yearlyCategoryCompare' => true,
					'payees' => true,
					'categorizationRules' => true,
					'monthForecast' => true,
					'fireSummary' => $this->fire !== null,
					'topPayees' => true,
					'canCreateWorkspace' => $this->access->canCreateAnyWorkspace($userId),
					'canCreateStandardWorkspace' => $this->access->canCreateWorkspace($userId, AccessControlService::PRIVACY_STANDARD),
					'canCreatePrivateWorkspace' => $this->access->canCreateWorkspace($userId, AccessControlService::PRIVACY_PRIVATE),
				],
			];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	public function listWorkspaces(): JSONResponse
	{
		return $this->safe(function (string $userId): array {
			$includeInactive = $this->boolParam('includeInactive');
			$workspaces = $this->workspaces->listForUser($userId, $includeInactive);
			$visibleIds = array_map(static fn (array $w): int => (int)$w['id'], $workspaces);
			// PRIVATE-WORKSPACES AC-14: never hand out ids the caller cannot open.
			$favorites = array_values(array_map('intval', array_intersect($this->access->favoriteWorkspaceIds($userId), $visibleIds)));
			$favSet = array_fill_keys($favorites, true);
			$out = [];
			foreach ($workspaces as $ws) {
				$id = (int)$ws['id'];
				$out[] = $this->mobileWorkspaceRow($ws, isset($favSet[$id]));
			}
			return [
				'workspaces' => $out,
				'lastUsedWorkspaceId' => in_array($this->access->lastUsedWorkspace($userId), $visibleIds, true) ? $this->access->lastUsedWorkspace($userId) : null,
				'favoriteWorkspaceIds' => $favorites,
				'canCreateWorkspace' => $this->access->canCreateAnyWorkspace($userId),
				'canCreateStandardWorkspace' => $this->access->canCreateWorkspace($userId, AccessControlService::PRIVACY_STANDARD),
				'canCreatePrivateWorkspace' => $this->access->canCreateWorkspace($userId, AccessControlService::PRIVACY_PRIVATE),
			];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function createWorkspace(): JSONResponse
	{
		return $this->safe(function (string $userId): array {
			$this->assertSafeMutationChannel();
			$payload = $this->payload();
			$privacyMode = $this->access->normalisePrivacyMode(
				$payload['privacyMode'] ?? $payload['privacy_mode'] ?? AccessControlService::PRIVACY_STANDARD
			);
			if (!$this->access->canCreateWorkspace($userId, $privacyMode)) {
				throw new AccessDeniedException();
			}
			$this->rateLimit->assertAllowed($userId, 'workspace_create', 10, 600);
			$payload['privacyMode'] = $privacyMode;
			$workspace = $this->workspaces->createWorkspace($userId, $payload);
			return [
				'workspace' => $this->mobileWorkspaceRow($workspace, false),
				'canCreateWorkspace' => $this->access->canCreateAnyWorkspace($userId),
				'canCreateStandardWorkspace' => $this->access->canCreateWorkspace($userId, AccessControlService::PRIVACY_STANDARD),
				'canCreatePrivateWorkspace' => $this->access->canCreateWorkspace($userId, AccessControlService::PRIVACY_PRIVATE),
			];
		});
	}

	/**
	 * Update workspace fields exposed to the companion.
	 *
	 * Privacy + FIRE-invested surface: companions must not mutate
	 * currency/timezone/project dates or full FIRE settings via this channel
	 * (those stay on web settings). Privacy transitions and invested writes
	 * still run through WorkspaceService guards (manager, row lock).
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function updateWorkspace(int $workspaceId): JSONResponse
	{
		return $this->safe(function (string $userId) use ($workspaceId): array {
			$this->assertSafeMutationChannel();
			$workspaceId = $this->validateId($workspaceId);
			$payload = $this->payload();
			$patch = [];
			if (array_key_exists('privacyMode', $payload) || array_key_exists('privacy_mode', $payload)) {
				$patch['privacyMode'] = $this->access->normalisePrivacyMode(
					$payload['privacyMode'] ?? $payload['privacy_mode']
				);
			}
			// FIRE tracker: mobile may record today's invested total (and only
			// that). Same WorkspaceService validation + snapshot hook as web.
			if (array_key_exists('fireInvestedMinor', $payload)) {
				$patch['fireInvestedMinor'] = $payload['fireInvestedMinor'];
			}
			if ($patch === []) {
				throw new ValidationException('No supported fields to update. Send privacyMode or fireInvestedMinor.');
			}
			$this->rateLimit->assertAllowed($userId, 'workspace_update', 30, 300);
			$workspace = $this->workspaces->updateWorkspace($workspaceId, $userId, $patch);
			$favorites = $this->access->favoriteWorkspaceIds($userId);
			$isFavorite = in_array($workspaceId, array_map('intval', $favorites), true);
			return [
				'workspace' => $this->mobileWorkspaceRow($workspace, $isFavorite),
			];
		});
	}

	#[NoAdminRequired]

	/**
	 * Hard-delete a workspace (manager only). Same cascade as web
	 * {@see WorkspaceDeletionService::deleteWorkspace}; requires exact confirmName.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function deleteWorkspace(int $workspaceId): JSONResponse
	{
		return $this->safe(function (string $userId) use ($workspaceId): array {
			$this->assertSafeMutationChannel();
			$workspaceId = $this->validateId($workspaceId);
			$payload = $this->payload();
			$confirmName = (string)($payload['confirmName'] ?? $payload['confirm_name'] ?? '');
			$this->rateLimit->assertAllowed($userId, 'workspace_delete', 5, 3600);
			$result = $this->workspaceDeletion->deleteWorkspace($workspaceId, $userId, $confirmName);
			return [
				'deleted' => true,
				'id' => (int)$result['id'],
				'name' => (string)$result['name'],
				'type' => (string)$result['type'],
			];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	public function home(int $workspaceId): JSONResponse
	{
		return $this->safe(function (string $userId) use ($workspaceId): array {
			$workspaceId = $this->validateId($workspaceId);
			$workspace = $this->workspaces->getForUser($workspaceId, $userId);
			$this->access->rememberLastUsedWorkspace($userId, $workspaceId);
			$type = (string)$workspace['type'];
			if ($type === WorkspaceService::TYPE_HOUSEHOLD) {
				$timeScope = strtolower(trim((string)$this->request->getParam('scope', 'month')));
				if ($timeScope === '') {
					$timeScope = 'month';
				}
				if (!in_array($timeScope, ['month', 'year', 'all'], true)) {
					throw new ValidationException('scope must be month, year, or all.');
				}

				$ym = null;
				$year = null;
				$fromYm = null;
				$toYm = null;
				if ($timeScope === 'month') {
					$ym = (string)$this->request->getParam('yearMonth', '');
					if ($ym === '') {
						$ym = (string)($workspace['activeCalendarYearMonth'] ?? date('Y-m'));
					}
					$summary = $this->summaries->household($workspaceId, $userId, $ym);
					$fromYm = $ym;
					$toYm = $ym;
				} elseif ($timeScope === 'year') {
					$yearRaw = $this->request->getParam('year', date('Y'));
					$yearStr = is_scalar($yearRaw) ? trim((string)$yearRaw) : '';
					if ($yearStr === '') {
						$yearStr = date('Y');
					}
					if (!preg_match('/^\d{4}$/', $yearStr)) {
						throw new ValidationException('year must be a four-digit calendar year.');
					}
					$year = (int)$yearStr;
					$maxYear = (int)date('Y') + 1;
					if ($year < 1900 || $year > $maxYear) {
						throw new ValidationException('year must be between 1900 and next year.');
					}
					$fromYm = sprintf('%04d-01', $year);
					$toYm = sprintf('%04d-12', $year);
					$summary = $this->summaries->householdSpan($workspaceId, $userId, $fromYm, $toYm, true);
				} else {
					$bounds = $this->transactions->ledgerYearMonthBounds($workspaceId);
					$fromYm = $bounds['firstYearMonth'] ?? (string)($workspace['activeCalendarYearMonth'] ?? date('Y-m'));
					$toYm = $bounds['lastYearMonth'] ?? $fromYm;
					if ($fromYm > $toYm) {
						$fromYm = $toYm;
					}
					$summary = $this->summaries->householdSpan($workspaceId, $userId, $fromYm, $toYm, false);
				}

				$summary['warnings'] = $this->localizeWarnings($summary['warnings'] ?? []);
				$totals = is_array($summary['totals'] ?? null) ? $summary['totals'] : [];
				$available = $this->envelopeMinor($totals['availableAfterSavings'] ?? null);
				$income = $this->envelopeMinor($totals['income'] ?? null);
				$expense = $this->envelopeMinor($totals['expense'] ?? null);
				$net = $this->envelopeMinor($totals['netResult'] ?? null);
				return [
					'scope' => [
						'workspaceId' => $workspaceId,
						'name' => (string)$workspace['name'],
						'type' => $type,
						'role' => (string)$workspace['role'],
						'timeScope' => $timeScope,
						'yearMonth' => $ym,
						'year' => $year,
						'fromYearMonth' => $fromYm,
						'toYearMonth' => $toYm,
						'timezone' => (string)$workspace['timezone'],
						'currencyCode' => (string)$workspace['currencyCode'],
						'currencyDecimals' => (int)($workspace['currencyDecimals'] ?? 2),
						'taxModeEnabled' => (bool)$workspace['taxModeEnabled'],
					],
					'dominantKpi' => [
						'key' => MobileHomeKpi::dominantKey($type, false),
						'label' => $this->l10n->t('Available after savings'),
						'amountMinor' => $available,
					],
					'secondary' => [
						'incomeMinor' => $income,
						'expenseMinor' => $expense,
						'netMinor' => $net,
					],
					'budgetChips' => $this->budgetChipsFromSummary($summary),
					'warnings' => $summary['warnings'],
					'summary' => $summary,
					'redactionLocked' => $this->redactionLocked(),
				];
			}

			$ym = $this->request->getParam('yearMonth');
			$ym = is_string($ym) && $ym !== '' ? $ym : null;
			$summary = $this->summaries->projectPeriod($workspaceId, $userId, $ym);
			$summary['warnings'] = $this->localizeWarnings($summary['warnings'] ?? []);
			$allTime = is_array($summary['allTime'] ?? null) ? $summary['allTime'] : [];
			$cap = $workspace['projectTotalCapMinor'] ?? null;
			$spend = $this->envelopeMinor($allTime['expense'] ?? null);
			if ($spend === 0 && isset($allTime['expenseMinor'])) {
				$spend = (int)$allTime['expenseMinor'];
			}
			$incomeAll = $this->envelopeMinor($allTime['income'] ?? null);
			$headroom = $cap !== null ? ((int)$cap - $spend) : null;
			return [
				'scope' => [
					'workspaceId' => $workspaceId,
					'name' => (string)$workspace['name'],
					'type' => $type,
					'role' => (string)$workspace['role'],
					'projectStartDate' => $workspace['projectStartDate'] ?? null,
					'projectEndDate' => $workspace['projectEndDate'] ?? null,
					'billingStartDate' => $workspace['billingStartDate'] ?? null,
					'billingEndDate' => $workspace['billingEndDate'] ?? null,
					'yearMonth' => $ym,
					'timezone' => (string)$workspace['timezone'],
					'currencyCode' => (string)$workspace['currencyCode'],
					'currencyDecimals' => (int)($workspace['currencyDecimals'] ?? 2),
					'taxModeEnabled' => (bool)$workspace['taxModeEnabled'],
				],
				'dominantKpi' => [
					'key' => MobileHomeKpi::dominantKey($type, $cap !== null),
					'label' => $cap !== null
						? $this->l10n->t('Spend vs cap')
						: $this->l10n->t('Spend to date'),
					'amountMinor' => $spend,
					'capMinor' => $cap !== null ? (int)$cap : null,
					'headroomMinor' => $headroom,
				],
				'secondary' => [
					'incomeMinor' => $incomeAll,
					'expenseMinor' => $spend,
				],
				'budgetChips' => $this->budgetChipsFromSummary($summary),
				'warnings' => $summary['warnings'],
				'summary' => $summary,
				'redactionLocked' => $this->redactionLocked(),
			];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	public function monthlySummary(int $workspaceId): JSONResponse
	{
		return $this->safe(function (string $userId) use ($workspaceId): array {
			$workspaceId = $this->validateId($workspaceId);
			$workspace = $this->workspaces->getForUser($workspaceId, $userId);
			$ym = (string)$this->request->getParam('yearMonth', '');
			if ($ym === '') {
				$ym = (string)($workspace['activeCalendarYearMonth'] ?? date('Y-m'));
			}
			$summary = $this->summaries->household($workspaceId, $userId, $ym);
			$summary['warnings'] = $this->localizeWarnings($summary['warnings'] ?? []);
			$totals = is_array($summary['totals'] ?? null) ? $summary['totals'] : [];
			$budget = is_array($summary['budget'] ?? null) ? $summary['budget'] : [];
			return [
				'yearMonth' => (string)($summary['yearMonth'] ?? $ym),
				'isClosed' => (bool)($summary['isClosed'] ?? false),
				'currencyCode' => (string)$workspace['currencyCode'],
				'currencyDecimals' => (int)($workspace['currencyDecimals'] ?? 2),
				'incomeMinor' => $this->envelopeMinor($totals['income'] ?? null),
				'expenseMinor' => $this->envelopeMinor($totals['expense'] ?? null),
				'netMinor' => $this->envelopeMinor($totals['netResult'] ?? null),
				'availableAfterSavingsMinor' => $this->envelopeMinor($totals['availableAfterSavings'] ?? null),
				'budgetPlannedMinor' => $this->envelopeMinor($budget['plannedTotal'] ?? null),
				'budgetActualMinor' => $this->envelopeMinor($budget['actualTotal'] ?? null),
				'budgetRemainingMinor' => $this->envelopeMinor($budget['remaining'] ?? null),
				'budgetChips' => $this->budgetChipsFromSummary($summary),
				'warnings' => $summary['warnings'],
			];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	public function yearlySummary(int $workspaceId): JSONResponse
	{
		return $this->safe(function (string $userId) use ($workspaceId): array {
			$workspaceId = $this->validateId($workspaceId);
			$workspace = $this->workspaces->getForUser($workspaceId, $userId);
			$yearParam = $this->request->getParam('year');
			$year = is_numeric($yearParam) ? (int)$yearParam : (int)date('Y');
			$summary = $this->summaries->yearly($workspaceId, $userId, $year);
			$totals = is_array($summary['totals'] ?? null) ? $summary['totals'] : [];
			$monthsIn = is_array($summary['months'] ?? null) ? $summary['months'] : [];
			$months = [];
			foreach ($monthsIn as $row) {
				if (!is_array($row)) {
					continue;
				}
				$months[] = [
					'yearMonth' => (string)($row['yearMonth'] ?? ''),
					'incomeMinor' => $this->envelopeMinor($row['income'] ?? null),
					'expenseMinor' => $this->envelopeMinor($row['expense'] ?? null),
					'netMinor' => $this->envelopeMinor($row['netResult'] ?? null),
					'availableAfterSavingsMinor' => $this->envelopeMinor($row['availableAfterSavings'] ?? null),
					'overBudget' => (bool)($row['overBudget'] ?? false),
					'budgetOverspentMinor' => $this->envelopeMinor(
						is_array($row['budget'] ?? null) ? (($row['budget']['overspent'] ?? null)) : null
					),
					'isClosed' => (bool)($row['isClosed'] ?? false),
				];
			}
			return [
				'year' => (int)($summary['year'] ?? $year),
				'currencyCode' => (string)$workspace['currencyCode'],
				'currencyDecimals' => (int)($workspace['currencyDecimals'] ?? 2),
				'incomeMinor' => $this->envelopeMinor($totals['income'] ?? null),
				'expenseMinor' => $this->envelopeMinor($totals['expense'] ?? null),
				'netMinor' => $this->envelopeMinor($totals['netResult'] ?? null),
				'overBudgetMonths' => (int)($totals['overBudgetMonths'] ?? 0),
				'months' => $months,
			];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	public function yearlyCategoryCompare(int $workspaceId): JSONResponse
	{
		return $this->safe(function (string $userId) use ($workspaceId): array {
			$workspaceId = $this->validateId($workspaceId);
			// Strict 4-digit years — same contract as the web endpoint (spec:
			// '2e3', ' 2025', 'abc' are 400s, never silently coerced; equal
			// years are a 400 raised inside the service).
			$year = $this->strictYearParam('year', (int)date('Y'));
			$compareYear = $this->strictYearParam('compareYear', $year - 1);
			$compare = $this->summaries->yearlyCategoryCompare($workspaceId, $userId, $year, $compareYear);
			$categories = [];
			foreach ((array)($compare['categories'] ?? []) as $row) {
				$months = [];
				foreach ((array)($row['months'] ?? []) as $m) {
					$months[] = [
						'month' => (int)($m['month'] ?? 0),
						'yearActualMinor' => $this->envelopeMinor(($m['year'] ?? [])['actual'] ?? null),
						'yearSpecialsMinor' => $this->envelopeMinor(($m['year'] ?? [])['specials'] ?? null),
						'compareActualMinor' => $this->envelopeMinor(($m['compareYear'] ?? [])['actual'] ?? null),
						'compareSpecialsMinor' => $this->envelopeMinor(($m['compareYear'] ?? [])['specials'] ?? null),
					];
				}
				$categories[] = [
					'categoryId' => (int)$row['categoryId'],
					'name' => (string)$row['name'],
					'direction' => (string)$row['direction'],
					'isActive' => (bool)$row['isActive'],
					'isSavingsTransfer' => (bool)$row['isSavingsTransfer'],
					'yearActualMinor' => $this->envelopeMinor($row['year']['actual'] ?? null),
					'yearSpecialsMinor' => $this->envelopeMinor($row['year']['specials'] ?? null),
					'yearPlannedMinor' => $this->envelopeMinor($row['year']['planned'] ?? null),
					'yearEntryCount' => (int)($row['year']['entryCount'] ?? 0),
					'compareActualMinor' => $this->envelopeMinor($row['compareYear']['actual'] ?? null),
					'compareSpecialsMinor' => $this->envelopeMinor($row['compareYear']['specials'] ?? null),
					'comparePlannedMinor' => $this->envelopeMinor($row['compareYear']['planned'] ?? null),
					'compareEntryCount' => (int)($row['compareYear']['entryCount'] ?? 0),
					'deltaMinor' => $this->envelopeMinor($row['delta']['absolute'] ?? null),
					'deltaPercent' => $row['delta']['percent'] ?? null,
					'deltaKind' => (string)$row['delta']['kind'],
					'months' => $months,
				];
			}
			return [
				'year' => $year,
				'compareYear' => $compareYear,
				'currencyCode' => (string)($compare['workspace']['currencyCode'] ?? 'EUR'),
				'currencyDecimals' => (int)($compare['workspace']['currencyDecimals'] ?? 2),
				'categories' => $categories,
			];
		});
	}

	/** Same strict year rule as ApiController::strictYearParam — kept local so the mobile contract cannot drift silently. */
	private function strictYearParam(string $name, int $default): int
	{
		$raw = $this->request->getParam($name);
		if ($raw === null || $raw === '') {
			return $default;
		}
		$raw = (string)$raw;
		if (!preg_match('/^\d{4}$/', $raw)) {
			throw new \InvalidArgumentException($name . ' must be a 4-digit year.');
		}
		return (int)$raw;
	}

	/**
	 * Active payees for the transaction form's picker — additive mirror of the
	 * web /api/payees search (spec: payee-and-categorization-rules §8).
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	public function listPayees(int $workspaceId): JSONResponse
	{
		return $this->safe(function (string $userId) use ($workspaceId): array {
			$workspaceId = $this->validateId($workspaceId);
			$this->workspaces->getForUser($workspaceId, $userId);
			$search = (string)$this->request->getParam('search', '');
			$payees = $this->payees === null ? []
				: $this->payees->searchForWorkspace($workspaceId, $userId, $search, 50);
			return ['payees' => $payees];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	public function monthForecast(int $workspaceId): JSONResponse
	{
		return $this->safe(function (string $userId) use ($workspaceId): array {
			$workspaceId = $this->validateId($workspaceId);
			$this->workspaces->getForUser($workspaceId, $userId);
			return ['forecast' => $this->analytics->monthForecast($workspaceId, $userId)];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	public function fireSummary(int $workspaceId): JSONResponse
	{
		return $this->safe(function (string $userId) use ($workspaceId): array {
			$workspaceId = $this->validateId($workspaceId);
			$this->workspaces->getForUser($workspaceId, $userId);
			if ($this->fire === null) {
				throw new InternalErrorException();
			}
			return ['fire' => $this->fire->summary($workspaceId, $userId)];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	public function topPayees(int $workspaceId): JSONResponse
	{
		return $this->safe(function (string $userId) use ($workspaceId): array {
			$workspaceId = $this->validateId($workspaceId);
			$this->workspaces->getForUser($workspaceId, $userId);
			$period = (string)$this->request->getParam('period', 'month');
			$direction = (string)$this->request->getParam('direction', 'expense');
			$limit = (int)$this->request->getParam('limit', 10);
			return ['result' => $this->analytics->topPayees($workspaceId, $userId, $period, $direction, $limit)];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	public function periodSummary(int $workspaceId): JSONResponse
	{
		return $this->safe(function (string $userId) use ($workspaceId): array {
			$workspaceId = $this->validateId($workspaceId);
			$workspace = $this->workspaces->getForUser($workspaceId, $userId);
			$ym = $this->stringParam('yearMonth');
			$summary = $this->summaries->projectPeriod($workspaceId, $userId, $ym);
			$summary['warnings'] = $this->localizeWarnings($summary['warnings'] ?? []);
			$totals = is_array($summary['totals'] ?? null) ? $summary['totals'] : [];
			$allTime = is_array($summary['allTime'] ?? null) ? $summary['allTime'] : [];
			$window = is_array($summary['window'] ?? null) ? $summary['window'] : [];
			$cap = $workspace['projectTotalCapMinor'] ?? null;
			$spend = $this->envelopeMinor($allTime['expense'] ?? null);
			$headroom = $cap !== null ? ((int)$cap - $spend) : null;
			return [
				'yearMonth' => $summary['yearMonth'] ?? null,
				'window' => [
					'from' => (string)($window['from'] ?? ''),
					'to' => (string)($window['to'] ?? ''),
				],
				'currencyCode' => (string)$workspace['currencyCode'],
				'currencyDecimals' => (int)($workspace['currencyDecimals'] ?? 2),
				'projectStartDate' => $workspace['projectStartDate'] ?? null,
				'projectEndDate' => $workspace['projectEndDate'] ?? null,
				'billingStartDate' => $workspace['billingStartDate'] ?? null,
				'billingEndDate' => $workspace['billingEndDate'] ?? null,
				'incomeMinor' => $this->envelopeMinor($totals['income'] ?? null),
				'expenseMinor' => $this->envelopeMinor($totals['expense'] ?? null),
				'netMinor' => $this->envelopeMinor($totals['netResult'] ?? null),
				'allTimeIncomeMinor' => $this->envelopeMinor($allTime['income'] ?? null),
				'allTimeExpenseMinor' => $spend,
				'capMinor' => $cap !== null ? (int)$cap : null,
				'headroomMinor' => $headroom,
				'budgetChips' => $this->budgetChipsFromSummary($summary),
				'warnings' => $summary['warnings'],
			];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	public function listCategories(int $workspaceId): JSONResponse
	{
		return $this->safe(function (string $userId) use ($workspaceId): array {
			$workspaceId = $this->validateId($workspaceId);
			$this->workspaces->getForUser($workspaceId, $userId);
			return [
				'categories' => $this->categories->listForWorkspace($workspaceId, $userId, false),
			];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	public function listBookingStatuses(int $workspaceId): JSONResponse
	{
		return $this->safe(function (string $userId) use ($workspaceId): array {
			$workspaceId = $this->validateId($workspaceId);
			return [
				'bookingStatuses' => $this->bookingStatuses->listForWorkspace($workspaceId, $userId, false),
			];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	public function listTransactions(int $workspaceId): JSONResponse
	{
		return $this->safe(function (string $userId) use ($workspaceId): array {
			$workspaceId = $this->validateId($workspaceId);
			$workspace = $this->workspaces->getForUser($workspaceId, $userId);
			$filters = [
				'from' => $this->stringParam('from'),
				'to' => $this->stringParam('to'),
				'categoryId' => $this->intParamOrNull('categoryId'),
				'q' => $this->stringParam('q'),
				'uncategorized' => $this->boolParamOrNull('uncategorized'),
				'statusId' => $this->intParamOrNull('statusId'),
				'limit' => (int)$this->request->getParam('limit', 50),
				'offset' => (int)$this->request->getParam('offset', 0),
			];
			// Companion contract: `transactions` is a row array. Never nest the web
			// pagination envelope here — clients call .map and would hard-fail.
			$list = $this->transactions->listForWorkspace($workspaceId, $userId, $filters, $workspace);
			$items = is_array($list['items'] ?? null) ? $list['items'] : [];
			$categoryNames = $this->categoryNameMap($workspaceId, $userId);
			$enriched = [];
			foreach ($items as $row) {
				if (!is_array($row)) {
					continue;
				}
				$cid = (int)($row['categoryId'] ?? 0);
				if ($cid > 0 && !isset($row['categoryName']) && isset($categoryNames[$cid])) {
					$row['categoryName'] = $categoryNames[$cid];
				}
				$enriched[] = $row;
			}
			return [
				'transactions' => $enriched,
				'total' => (int)($list['total'] ?? count($enriched)),
				'limit' => (int)($list['limit'] ?? 50),
				'offset' => (int)($list['offset'] ?? 0),
			];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	public function getTransaction(int $workspaceId, int $txId): JSONResponse
	{
		return $this->safe(function (string $userId) use ($workspaceId, $txId): array {
			$workspaceId = $this->validateId($workspaceId);
			$txId = $this->validateId($txId);
			$workspace = $this->workspaces->getForUser($workspaceId, $userId);
			$existing = $this->transactions->loadForWorkspace($txId, $workspaceId);
			if ($existing === null || $existing['deleted_at'] !== null) {
				throw new NotFoundException('Transaction not found.');
			}
			$tx = $this->transactions->loadHydrated($txId, (string)$workspace['currencyCode']);
			return ['transaction' => $tx];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	public function createTransaction(int $workspaceId): JSONResponse
	{
		return $this->safe(function (string $userId) use ($workspaceId): array {
			$workspaceId = $this->validateId($workspaceId);
			$this->assertSafeMutationChannel();
			$payload = $this->mobileTransactionWritePayload();
			$payload['workspaceId'] = $workspaceId;
			$this->rateLimit->assertAllowed($userId, 'mobile_transaction_write', 240, 300);

			// Required: without a key, concurrent/retried POSTs double-book (Atlas Lens 1 proof).
			$idemKey = trim((string)$this->request->getHeader('Idempotency-Key'));
			if ($idemKey === '') {
				// Agent/MCP contract channel: clientRequestId is the declared
				// idempotency mechanism — honour it when the header is absent.
				$idemKey = trim((string)($this->request->getParam('clientRequestId')
					?? $this->request->getParam('client_request_id')
					?? ''));
			}
			if ($idemKey === '') {
				throw new \InvalidArgumentException('Idempotency-Key header is required for create.');
			}
			$requestHash = MobileIdempotencyService::hashPayload($payload);
			// Authorization before the idempotency claim/replay: a revoked
			// member must never replay a stored response body (post-revocation
			// read of transaction data).
			$workspace = $this->workspaces->getForUser($workspaceId, $userId);
			$replay = $this->idempotency->claimOrReplay($userId, $workspaceId, $idemKey, $requestHash);
			if ($replay !== null) {
				return $replay['body'];
			}

			try {
				$category = $this->resolveCategory((int)($payload['categoryId'] ?? 0), $workspaceId);
				$bookingStatus = $this->resolveBookingStatus($payload['bookingStatusId'] ?? null, $workspaceId, $workspace);
				$tx = $this->transactions->create($workspaceId, $userId, $payload, $workspace, $category, $bookingStatus);
			} catch (\Throwable $e) {
				$this->idempotency->releaseClaim($userId, $workspaceId, $idemKey);
				throw $e;
			}
			$body = ['transaction' => $tx];
			$this->idempotency->completeClaim($userId, $workspaceId, $idemKey, $requestHash, ['ok' => true] + $body, 200);
			return $body;
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	public function updateTransaction(int $workspaceId, int $txId): JSONResponse
	{
		return $this->safe(function (string $userId) use ($workspaceId, $txId): array {
			$workspaceId = $this->validateId($workspaceId);
			$txId = $this->validateId($txId);
			$this->assertSafeMutationChannel();
			$payload = $this->mobileTransactionWritePayload(true);
			$this->rateLimit->assertAllowed($userId, 'mobile_transaction_write', 240, 300);
			$workspace = $this->workspaces->getForUser($workspaceId, $userId);
			$existing = $this->transactions->loadForWorkspace($txId, $workspaceId);
			if ($existing === null) {
				throw new NotFoundException('Transaction not found.');
			}
			$categoryId = isset($payload['categoryId'])
				? (int)$payload['categoryId']
				: (int)$existing['category_id'];
			$category = $this->resolveCategory($categoryId, $workspaceId);
			$bookingStatus = array_key_exists('bookingStatusId', $payload)
				? $this->resolveBookingStatus($payload['bookingStatusId'], $workspaceId, $workspace)
				: null;
			return [
				'transaction' => $this->transactions->update($txId, $userId, $payload, $workspace, $category, $bookingStatus),
			];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	public function deleteTransaction(int $workspaceId, int $txId): JSONResponse
	{
		return $this->safe(function (string $userId) use ($workspaceId, $txId): array {
			$workspaceId = $this->validateId($workspaceId);
			$txId = $this->validateId($txId);
			$this->assertSafeMutationChannel();
			$this->rateLimit->assertAllowed($userId, 'mobile_transaction_write', 240, 300);
			$workspace = $this->workspaces->getForUser($workspaceId, $userId);
			$existing = $this->transactions->loadForWorkspace($txId, $workspaceId);
			if ($existing === null) {
				throw new NotFoundException('Transaction not found.');
			}
			$payload = $this->payload();
			if (!array_key_exists('version', $payload) || $payload['version'] === null || $payload['version'] === '') {
				throw new \InvalidArgumentException('version is required for deletes.');
			}
			$expectedVersion = (int)$payload['version'];
			$this->transactions->delete($txId, $userId, $workspace, $expectedVersion);
			return ['deleted' => true, 'id' => $txId];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	public function listRecurringSuggestions(int $workspaceId): JSONResponse
	{
		return $this->safe(function (string $userId) use ($workspaceId): array {
			$workspaceId = $this->validateId($workspaceId);
			$workspace = $this->workspaces->getForUser($workspaceId, $userId);
			$rules = $this->recurring->listForWorkspace($workspaceId, $userId, (string)$workspace['currencyCode']);
			$suggestions = [];
			foreach ($rules as $rule) {
				if (!(bool)($rule['isActive'] ?? $rule['is_active'] ?? true)) {
					continue;
				}
				$amountMinor = (int)($rule['amountMinor'] ?? $rule['amount_minor'] ?? 0);
				if ($amountMinor < 1 && isset($rule['amount']) && is_array($rule['amount'])) {
					$amountMinor = (int)($rule['amount']['minor'] ?? 0);
				}
				$suggestions[] = [
					'id' => (int)($rule['id'] ?? 0),
					'title' => (string)($rule['title'] ?? $rule['name'] ?? ''),
					'direction' => (string)($rule['direction'] ?? ''),
					'amountMinor' => $amountMinor,
					'categoryId' => (int)($rule['categoryId'] ?? $rule['category_id'] ?? 0),
					'nextDueDate' => $rule['nextDueDate'] ?? $rule['next_due_date'] ?? null,
					'frequency' => (string)($rule['frequency'] ?? ''),
					'postingMode' => (string)($rule['postingMode'] ?? $rule['posting_mode'] ?? RecurringRuleService::POSTING_PLAN),
				];
			}
			return ['suggestions' => $suggestions];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function applyRecurringSuggestion(int $workspaceId, int $ruleId): JSONResponse
	{
		return $this->safe(function (string $userId) use ($workspaceId, $ruleId): array {
			$workspaceId = $this->validateId($workspaceId);
			$ruleId = $this->validateId($ruleId);
			$this->assertSafeMutationChannel();
			$workspace = $this->workspaces->getForUser($workspaceId, $userId);
			$this->rateLimit->assertAllowed($userId, 'mobile_recurring_apply', 60, 300);
			$ownerWs = $this->recurring->ownerWorkspaceId($ruleId);
			if ($ownerWs === null || $ownerWs !== $workspaceId) {
				throw new AccessDeniedException();
			}
			$ruleRow = $this->recurring->loadHydrated($ruleId, (string)$workspace['currencyCode']);
			$category = $this->resolveCategory((int)$ruleRow['categoryId'], $workspaceId);
			$today = $this->recurring->workspaceTodayIso($workspace);
			$nextDue = (string)($ruleRow['nextDueDate'] ?? '');
			if ($nextDue !== '' && $nextDue <= $today) {
				$batch = $this->recurring->generateDue($ruleId, $userId, $workspace, $this->transactions, $category);
				if ((int)($batch['count'] ?? 0) < 1) {
					// Nothing was written — a null transaction must never read as
					// a successful apply (dutycheck suggest-fill class).
					throw new \InvalidArgumentException(
						(int)($batch['skippedClosed'] ?? 0) > 0
							? 'Month is closed. Reopen it before generating this due date.'
							: 'An entry already exists for the next due date.'
					);
				}
				$ids = is_array($batch['transactionIds'] ?? null) ? $batch['transactionIds'] : [];
				$firstId = isset($ids[0]) ? (int)$ids[0] : 0;
				$transaction = $firstId > 0
					? $this->transactions->loadForWorkspace($firstId, $workspaceId)
					: null;
				return [
					'generated' => $batch,
					'transaction' => $transaction,
				];
			}
			$created = $this->recurring->generate($ruleId, $userId, $workspace, $this->transactions, $category);
			return ['transaction' => $created];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	public function listTransactionAttachments(int $workspaceId, int $txId): JSONResponse
	{
		return $this->safe(function (string $userId) use ($workspaceId, $txId): array {
			$workspaceId = $this->validateId($workspaceId);
			$txId = $this->validateId($txId);
			$this->workspaces->getForUser($workspaceId, $userId);
			$tx = $this->transactions->loadForWorkspace($txId, $workspaceId);
			if ($tx === null) {
				throw new NotFoundException('Transaction not found.');
			}
			return [
				'attachments' => $this->attachments->listForTransaction($txId, $userId),
			];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function uploadTransactionAttachment(int $workspaceId, int $txId): JSONResponse
	{
		return $this->safe(function (string $userId) use ($workspaceId, $txId): array {
			$workspaceId = $this->validateId($workspaceId);
			$txId = $this->validateId($txId);
			$this->assertSafeMutationChannel();
			$this->workspaces->getForUser($workspaceId, $userId);
			$tx = $this->transactions->loadForWorkspace($txId, $workspaceId);
			if ($tx === null) {
				throw new NotFoundException('Transaction not found.');
			}
			$this->rateLimit->assertAllowed($userId, 'mobile_transaction_attachment_write', 120, 300);
			$file = $this->request->getUploadedFile('file');
			if (!is_array($file)) {
				throw new \InvalidArgumentException($this->missingUploadMessage());
			}
			$attachment = $this->attachments->upload($txId, $userId, $file);
			return ['attachment' => $attachment];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function deleteTransactionAttachment(int $workspaceId, int $attachmentId): JSONResponse
	{
		return $this->safe(function (string $userId) use ($workspaceId, $attachmentId): array {
			$workspaceId = $this->validateId($workspaceId);
			$attachmentId = $this->validateId($attachmentId);
			$this->assertSafeMutationChannel();
			$this->workspaces->getForUser($workspaceId, $userId);
			$this->rateLimit->assertAllowed($userId, 'mobile_transaction_attachment_write', 120, 300);
			$this->attachments->deleteInWorkspace($attachmentId, $userId, $workspaceId);
			return ['deleted' => true, 'id' => $attachmentId];
		});
	}

	/**
	 * Stream attachment bytes for the companion (Basic/Bearer). Workspace-bound
	 * to close IDOR across workspaces. Not a JSON envelope — binary body.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function downloadTransactionAttachment(int $workspaceId, int $attachmentId): StreamResponse|DataDisplayResponse
	{
		try {
			$userId = $this->requireUid();
			$workspaceId = $this->validateId($workspaceId);
			$attachmentId = $this->validateId($attachmentId);
			$this->workspaces->getForUser($workspaceId, $userId);
			$this->rateLimit->assertAllowed($userId, 'mobile_transaction_attachment_read', 600, 300);
			$requestInline = $this->request->getParam('inline') === '1'
				|| $this->request->getParam('inline') === 'true';
			$resolved = $this->attachments->resolveForDeliveryInWorkspace(
				$attachmentId,
				$userId,
				$workspaceId,
				$requestInline,
			);
			$row = $resolved['row'];
			$safeName = $this->attachments->sanitizeContentDispositionFilename((string)$row['original_name']);

			$response = new StreamResponse($resolved['filePath']);
			$response->addHeader('Content-Type', (string)$row['mime_type']);
			$response->addHeader('Content-Disposition', $resolved['disposition'] . '; filename="' . $safeName . '"');
			$response->addHeader('Content-Length', (string)((int)$row['file_size']));
			$response->addHeader('X-Content-Type-Options', 'nosniff');
			$response->addHeader('Cache-Control', 'private, no-store, must-revalidate');
			$response->addHeader('Pragma', 'no-cache');
			if ($resolved['disposition'] === 'inline') {
				$response->setContentSecurityPolicy(new ContentSecurityPolicy());
			}
			return $response;
		} catch (\InvalidArgumentException $e) {
			return $this->downloadError($e->getMessage(), Http::STATUS_BAD_REQUEST);
		} catch (RateLimitExceededException) {
			return $this->downloadError(
				'Too many requests. Please wait a moment and try again.',
				Http::STATUS_TOO_MANY_REQUESTS,
			);
		} catch (NotAuthenticatedException) {
			return $this->downloadError('Authentication required.', Http::STATUS_UNAUTHORIZED);
		} catch (AccessDeniedException) {
			return $this->downloadError('Access denied.', Http::STATUS_FORBIDDEN);
		} catch (\Throwable) {
			return $this->downloadError('Attachment could not be loaded.', Http::STATUS_NOT_FOUND);
		}
	}

	/**
	 * CSV/ODS export of the ledger for the companion (Basic/Bearer), same
	 * "what you see" filter subset as {@see listTransactions}. Read-only GET —
	 * no mutation channel required. Binary body, not the JSON envelope.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function exportTransactions(int $workspaceId): DataDownloadResponse|DataDisplayResponse
	{
		try {
			$userId = $this->requireUid();
			$workspaceId = $this->validateId($workspaceId);
			$this->rateLimit->assertAllowed($userId, 'mobile_transactions_export', 20, 300);
			$format = (string)$this->request->getParam('format', TransactionExportService::FORMAT_CSV);
			$filters = array_filter([
				'from' => $this->stringParam('from'),
				'to' => $this->stringParam('to'),
				'categoryId' => $this->intParamOrNull('categoryId'),
				'statusId' => $this->intParamOrNull('statusId'),
				'q' => $this->stringParam('q'),
				'uncategorized' => $this->boolParamOrNull('uncategorized'),
			], static fn ($value): bool => $value !== null);
			$file = $this->transactionExport->build($workspaceId, $userId, $format, $filters);
			$response = new DataDownloadResponse($file['content'], $file['filename'], $file['mimeType']);
			$response->addHeader('X-Content-Type-Options', 'nosniff');
			$response->addHeader('Cache-Control', 'private, no-store, must-revalidate');
			return $response;
		} catch (\InvalidArgumentException $e) {
			return $this->downloadError($e->getMessage(), Http::STATUS_BAD_REQUEST);
		} catch (RateLimitExceededException) {
			return $this->downloadError(
				'Too many requests. Please wait a moment and try again.',
				Http::STATUS_TOO_MANY_REQUESTS,
			);
		} catch (NotAuthenticatedException) {
			return $this->downloadError('Authentication required.', Http::STATUS_UNAUTHORIZED);
		} catch (AccessDeniedException) {
			return $this->downloadError('Access denied.', Http::STATUS_FORBIDDEN);
		} catch (\Throwable $e) {
			$logMessage = 'MobileApiController::exportTransactions failed: ' . $e->getMessage();
			\OCP\Log\logger('budgetcheck')->error($logMessage, ['exception' => $e]);
			return $this->downloadError('Export could not be created.', Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	private function downloadError(string $message, int $status): DataDisplayResponse
	{
		$response = new DataDisplayResponse($this->l10n->t($message), $status);
		$response->addHeader('X-Content-Type-Options', 'nosniff');
		return $response;
	}

	/**
	 * Mutations accept a valid CSRF requesttoken OR Basic credentials that
	 * authenticate as the already-bound session user (companion app password).
	 *
	 * Junk `Authorization: Bearer x` / `Basic junk` MUST NOT bypass CSRF —
	 * that would let a same-site attacker ride the victim's browser cookie.
	 */
	private function assertSafeMutationChannel(): void
	{
		// Scoped agent token (D-01): AgentAuthMiddleware already authenticated
		// and scoped this request — the session-CSRF/Basic rungs do not apply.
		if ($this->agentContext !== null && $this->agentContext->isArmed()) {
			return;
		}
		$csrfPassed = $this->request->passesCSRFCheck();
		$basicValidated = $csrfPassed ? false : $this->authorizationBasicAuthenticatesCurrentUser();
		if (!MobileMutationChannel::isSafe($csrfPassed, $basicValidated)) {
			throw new AccessDeniedException();
		}
	}

	/**
	 * Scoped agent token requests carry no session: the armed request-scoped
	 * principal wins over the session user (explicit credential beats a
	 * foreign cookie — same posture as ProjectCheck requireUid).
	 */
	private function requireUid(): string
	{
		if ($this->agentContext !== null && $this->agentContext->isArmed()) {
			return (string)$this->agentContext->uid();
		}
		return $this->access->currentUserId();
	}

	/**
	 * True only when Authorization Basic credentials authenticate as the
	 * current session UID — either via login password (checkPassword) or a
	 * Login Flow / CLI app password (IProvider::getToken). Forged Bearer or
	 * Basic shape alone must not skip CSRF.
	 */
	private function authorizationBasicAuthenticatesCurrentUser(): bool
	{
		$auth = trim((string)$this->request->getHeader('Authorization'));
		if (preg_match('/^Basic\s+(\S+)$/i', $auth, $m) !== 1) {
			return false;
		}
		$decoded = base64_decode($m[1], true);
		if ($decoded === false || !str_contains($decoded, ':')) {
			return false;
		}
		[$login, $secret] = explode(':', $decoded, 2);
		if ($login === '' || $secret === '') {
			return false;
		}
		$current = $this->userSession->getUser();
		if ($current === null) {
			return false;
		}

		$authed = $this->userManager->checkPassword($login, $secret);
		if ($authed !== false) {
			return hash_equals($current->getUID(), $authed->getUID());
		}

		try {
			$token = $this->tokenProvider->getToken($secret);
		} catch (InvalidTokenException|ExpiredTokenException|WipeTokenException) {
			return false;
		}

		if (!hash_equals($current->getUID(), $token->getUID())) {
			return false;
		}

		// Bind the Basic login name to the token (UID or loginName used at mint).
		return hash_equals($token->getUID(), $login)
			|| hash_equals($token->getLoginName(), $login);
	}

	/**
	 * @param callable(string):array $operation
	 */
	private function safe(callable $operation): JSONResponse
	{
		try {
			$userId = $this->requireUid();
			$result = $operation($userId);
			if ($result instanceof JSONResponse) {
				return $result;
			}
			return $this->ok(is_array($result) ? $result : []);
		} catch (ValidationException $e) {
			return new JSONResponse([
				'ok' => false,
				'message' => $this->l10n->t($e->getMessage()),
				'error' => [
					'code' => 'VALIDATION',
					'fields' => array_map(fn (string $m): string => $this->l10n->t($m), $e->getFields()),
				],
			], Http::STATUS_BAD_REQUEST);
		} catch (\InvalidArgumentException $e) {
			$code = MobileErrorCodes::fromInvalidArgument($e->getMessage());
			$status = MobileErrorCodes::httpStatusFor($code);
			return $this->error($e->getMessage(), $status, $code);
		} catch (WorkspaceTypeMismatchException $e) {
			return new JSONResponse([
				'ok' => false,
				'message' => $this->l10n->t('This operation does not apply to this workspace type.'),
				'error' => [
					'code' => 'NOT_APPLICABLE_FOR_WORKSPACE_TYPE',
					'workspaceType' => $e->getActualType(),
					'expectedType' => $e->getExpectedType(),
					'operation' => $e->getOperation(),
				],
			], 422);
		} catch (NotAuthenticatedException $e) {
			return $this->error('Authentication required.', Http::STATUS_UNAUTHORIZED, 'not_authenticated');
		} catch (NotFoundException $e) {
			return $this->error($e->getMessage() !== '' ? $e->getMessage() : 'Resource not found.', Http::STATUS_NOT_FOUND, 'NOT_FOUND');
		} catch (AccessDeniedException $e) {
			return $this->error('Access denied.', Http::STATUS_FORBIDDEN, 'FORBIDDEN');
		} catch (RateLimitExceededException $e) {
			return $this->error('Too many requests. Please wait a moment and try again.', 429, 'rate_limit_exceeded');
		} catch (IdempotencyMismatchException $e) {
			return $this->error('Idempotency key was reused with a different request.', Http::STATUS_CONFLICT, 'IDEMPOTENCY_MISMATCH');
		} catch (ConflictException $e) {
			return $this->error($e->getMessage(), Http::STATUS_CONFLICT, strtoupper($e->getErrorCode()));
		} catch (InternalErrorException $e) {
			$this->logger->warning('budgetcheck mobile internal_error', ['exception' => $e]);
			return $this->error('Request could not be completed.', Http::STATUS_INTERNAL_SERVER_ERROR, 'internal_error');
		} catch (BudgetCheckException $e) {
			$this->logger->warning('budgetcheck mobile domain exception', ['exception' => $e]);
			return $this->error('Request could not be completed.', Http::STATUS_INTERNAL_SERVER_ERROR, 'internal_error');
		} catch (\Throwable $e) {
			$this->logger->warning('budgetcheck mobile unexpected error', ['exception' => $e]);
			return $this->error('Request could not be completed.', Http::STATUS_INTERNAL_SERVER_ERROR, 'internal_error');
		}
	}

	private function ok(array $data): JSONResponse
	{
		return new JSONResponse(['ok' => true] + $data);
	}

	private function error(string $message, int $status, string $code): JSONResponse
	{
		$localized = $this->l10n->t($message);
		return new JSONResponse([
			'ok' => false,
			'message' => $localized,
			'error' => [
				'code' => $code,
				'message' => $localized,
			],
		], $status);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function payload(): array
	{
		$params = $this->request->getParams();
		return is_array($params) ? $params : [];
	}

	/**
	 * PHP silently drops the whole request body once it exceeds
	 * post_max_size — $_POST and $_FILES both come back empty despite a
	 * real payload arriving. A plain "no file" message would send users
	 * chasing the wrong cause, so report the limit when the body was
	 * dropped rather than absent.
	 */
	private function missingUploadMessage(): string
	{
		$multipart = str_starts_with(
			strtolower($this->request->getHeader('CONTENT_TYPE')),
			'multipart/form-data'
		);
		$hasBody = (int)$this->request->getHeader('CONTENT_LENGTH') > 0;
		return ($multipart && $hasBody && $_FILES === [] && $_POST === [])
			? 'The file exceeds the maximum upload size configured on this server.'
			: 'No file was uploaded.';
	}

	/**
	 * Allowlisted companion write fields only.
	 *
	 * Nextcloud Request::getParams() merges GET + POST + URL params, so a crafted
	 * query string could otherwise inject planned/recurring/budget/externalRef
	 * into TransactionService::create even though the mobile client never sends them.
	 *
	 * @return array<string, mixed>
	 */
	private function mobileTransactionWritePayload(bool $forUpdate = false): array
	{
		$raw = $this->payload();
		$keys = [
			'direction',
			'title',
			'bookingDate',
			'amountMinor',
			'amount',
			'categoryId',
			'notes',
			'isSpecial',
			'bookingStatusId',
			'payeeId',
			'payeeName',
			'entryAmountBasis',
			'vatRateBp',
		];
		if ($forUpdate) {
			$keys[] = 'version';
			// externalRef is import/bank-dedupe only — never writable via mobile companion.
		}
		$out = [];
		foreach ($keys as $key) {
			if (array_key_exists($key, $raw)) {
				$out[$key] = $raw[$key];
			}
		}
		return $out;
	}

	private function validateId(int $id): int
	{
		if ($id < 1) {
			throw new \InvalidArgumentException('Invalid id.');
		}
		return $id;
	}

	private function stringParam(string $name): ?string
	{
		$value = $this->request->getParam($name);
		if ($value === null || $value === '') {
			return null;
		}
		return (string)$value;
	}

	private function intParamOrNull(string $name): ?int
	{
		$value = $this->request->getParam($name);
		if ($value === null || $value === '') {
			return null;
		}
		if (!is_numeric($value)) {
			return null;
		}
		return (int)$value;
	}

	private function boolParam(string $name): bool
	{
		$value = $this->request->getParam($name);
		if (is_bool($value)) {
			return $value;
		}
		if ($value === null || $value === '') {
			return false;
		}
		return in_array(strtolower((string)$value), ['1', 'true', 'yes', 'on'], true);
	}

	private function boolParamOrNull(string $name): ?bool
	{
		$value = $this->request->getParam($name);
		if ($value === null || $value === '') {
			return null;
		}
		if (is_bool($value)) {
			return $value;
		}
		$v = strtolower((string)$value);
		if (in_array($v, ['1', 'true', 'yes', 'on'], true)) {
			return true;
		}
		if (in_array($v, ['0', 'false', 'no', 'off'], true)) {
			return false;
		}
		return null;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function resolveCategory(int $categoryId, int $workspaceId): array
	{
		if ($categoryId < 1) {
			throw new \InvalidArgumentException('categoryId is required.');
		}
		$category = $this->categories->loadForWorkspace($categoryId, $workspaceId);
		if ($category === null) {
			throw new AccessDeniedException();
		}
		return $category;
	}

	/**
	 * @param array<string, mixed> $workspace
	 * @return array<string, mixed>|null
	 */
	private function resolveBookingStatus(mixed $statusId, int $workspaceId, array $workspace): ?array
	{
		if ($statusId === null || $statusId === '' || (is_int($statusId) && $statusId === 0) || (is_string($statusId) && trim($statusId) === '0')) {
			return null;
		}
		if (($workspace['type'] ?? null) !== WorkspaceService::TYPE_PROJECT) {
			throw new \InvalidArgumentException('Booking statuses are available only in project workspaces.');
		}
		if (!is_int($statusId) && !ctype_digit((string)$statusId)) {
			throw new \InvalidArgumentException('bookingStatusId must be an integer.');
		}
		$status = $this->bookingStatuses->loadActiveForWorkspace((int)$statusId, $workspaceId);
		if ($status === null) {
			throw new AccessDeniedException();
		}
		return $status;
	}

	/**
	 * Stable companion workspace row (list + create).
	 *
	 * @param array<string, mixed> $ws
	 * @return array<string, mixed>
	 */
	private function mobileWorkspaceRow(array $ws, bool $isFavorite): array
	{
		return [
			'id' => (int)$ws['id'],
			'name' => (string)$ws['name'],
			'type' => (string)$ws['type'],
			'currencyCode' => (string)$ws['currencyCode'],
			'currencyDecimals' => (int)($ws['currencyDecimals'] ?? 2),
			'timezone' => (string)$ws['timezone'],
			'taxModeEnabled' => (bool)($ws['taxModeEnabled'] ?? false),
			'taxBudgetBasis' => (string)($ws['taxBudgetBasis'] ?? 'gross'),
			'defaultVatRateBp' => $ws['defaultVatRateBp'] ?? null,
			'projectStartDate' => $ws['projectStartDate'] ?? null,
			'projectEndDate' => $ws['projectEndDate'] ?? null,
			'billingStartDate' => $ws['billingStartDate'] ?? null,
			'billingEndDate' => $ws['billingEndDate'] ?? null,
			'projectTotalCapMinor' => $ws['projectTotalCapMinor'] ?? null,
			'activeCalendarYearMonth' => $ws['activeCalendarYearMonth'] ?? null,
			'isFavorite' => $isFavorite,
			'role' => (string)($ws['role'] ?? AccessControlService::ROLE_VIEWER),
			'isActive' => (bool)($ws['isActive'] ?? true),
			'privacyMode' => (string)($ws['privacyMode'] ?? AccessControlService::PRIVACY_STANDARD),
			'capabilities' => $this->mobilePrivacyCapabilities($ws),
		];
	}

	/**
	 * @param array<string, mixed> $ws
	 * @return array{canManagePrivacy: bool, canAssignGroups: bool}
	 */
	private function mobilePrivacyCapabilities(array $ws): array
	{
		$caps = is_array($ws['capabilities'] ?? null) ? $ws['capabilities'] : [];
		return [
			'canManagePrivacy' => ($caps['canManagePrivacy'] ?? false) === true,
			'canAssignGroups' => ($caps['canAssignGroups'] ?? false) === true,
		];
	}

	/**
	 * Month/period category overview for mobile Home / Start dashboard.
	 * Includes budgeted categories plus expense and income categories with activity
	 * (even without a plan). `direction` lets the client filter spending vs income.
	 *
	 * @param array<string, mixed> $summary
	 * @return list<array<string, mixed>>
	 */
	private function budgetChipsFromSummary(array $summary): array
	{
		$budget = is_array($summary['budget'] ?? null) ? $summary['budget'] : [];
		$byCategory = $budget['byCategory'] ?? null;
		if (!is_array($byCategory)) {
			return [];
		}
		$chips = [];
		foreach ($byCategory as $row) {
			if (!is_array($row)) {
				continue;
			}
			$hasBudget = (bool)($row['hasBudget'] ?? false);
			$planned = $hasBudget ? $this->envelopeMinor($row['planned'] ?? null) : 0;
			$actual = $this->envelopeMinor($row['actual'] ?? null);
			$rawDirection = strtolower((string)($row['direction'] ?? 'expense'));
			$direction = $rawDirection === 'income' ? 'income' : 'expense';
			// Skip empty non-budgeted rows (no plan and no activity).
			if (!$hasBudget && $actual <= 0) {
				continue;
			}
			$chips[] = [
				'categoryId' => (int)($row['categoryId'] ?? 0),
				'categoryName' => (string)($row['name'] ?? ''),
				'plannedMinor' => $planned,
				'actualMinor' => $actual,
				'leftMinor' => $hasBudget ? ($planned - $actual) : 0,
				'hasBudget' => $hasBudget,
				'direction' => $direction,
			];
		}
		usort($chips, static function (array $a, array $b): int {
			$overA = !empty($a['hasBudget']) && (int)$a['actualMinor'] > (int)$a['plannedMinor'] ? 1 : 0;
			$overB = !empty($b['hasBudget']) && (int)$b['actualMinor'] > (int)$b['plannedMinor'] ? 1 : 0;
			if ($overA !== $overB) {
				return $overB <=> $overA;
			}
			return (int)$b['actualMinor'] <=> (int)$a['actualMinor'];
		});
		return array_slice($chips, 0, 24);
	}

	/**
	 * @return array<int, string>
	 */
	private function categoryNameMap(int $workspaceId, string $userId): array
	{
		$map = [];
		foreach ($this->categories->listForWorkspace($workspaceId, $userId, true) as $cat) {
			if (!is_array($cat)) {
				continue;
			}
			$id = (int)($cat['id'] ?? 0);
			if ($id > 0) {
				$map[$id] = (string)($cat['name'] ?? '');
			}
		}
		return $map;
	}

	private function envelopeMinor(mixed $envelope): int
	{
		if (is_array($envelope) && isset($envelope['minor'])) {
			return (int)$envelope['minor'];
		}
		if (is_int($envelope)) {
			return $envelope;
		}
		return 0;
	}

	/**
	 * @param list<array<string, mixed>> $warnings
	 * @return list<array<string, mixed>>
	 */
	private function localizeWarnings(array $warnings): array
	{
		$out = [];
		foreach ($warnings as $w) {
			$code = (string)($w['code'] ?? '');
			$meta = is_array($w['meta'] ?? null) ? $w['meta'] : [];
			$recovery = [
				'action' => 'transactions',
				'filter' => null,
			];
			switch ($code) {
				case 'budget_overspent':
					$name = (string)($meta['categoryName'] ?? '');
					$planned = max(1, (int)($meta['plannedMinor'] ?? 1));
					$actual = (int)($meta['actualMinor'] ?? 0);
					$pct = ($actual / $planned) * 100.0;
					$categoryId = (int)($meta['categoryId'] ?? 0);
					$out[] = array_merge($w, [
						'title' => $this->l10n->t('Over budget'),
						'message' => $this->l10n->t('%1$s spent %2$.0f%% of its monthly budget.', [$name, $pct]),
						'recovery' => [
							'action' => 'transactions',
							'filter' => null,
							'categoryId' => $categoryId > 0 ? $categoryId : null,
						],
					]);
					break;
				case 'budget_near_limit':
					$name = (string)($meta['categoryName'] ?? '');
					$planned = max(1, (int)($meta['plannedMinor'] ?? 1));
					$actual = (int)($meta['actualMinor'] ?? 0);
					$pct = ($actual / $planned) * 100.0;
					$categoryId = (int)($meta['categoryId'] ?? 0);
					$out[] = array_merge($w, [
						'title' => $this->l10n->t('Near budget limit'),
						'message' => $this->l10n->t('%1$s has reached %2$.0f%% of its monthly budget.', [$name, $pct]),
						'recovery' => [
							'action' => 'transactions',
							'filter' => null,
							'categoryId' => $categoryId > 0 ? $categoryId : null,
						],
					]);
					break;
				case 'uncategorized_expense':
					$count = (int)($meta['count'] ?? 0);
					$out[] = array_merge($w, [
						'title' => $this->l10n->t('Uncategorized expenses'),
						'message' => $this->l10n->n(
							'%n uncategorized expense remains without a category.',
							'%n uncategorized expenses remain without a category.',
							$count
						),
						'recovery' => ['action' => 'transactions', 'filter' => 'uncategorized'],
					]);
					break;
				case 'available_after_savings_negative':
					$out[] = array_merge($w, [
						'title' => $this->l10n->t('Tight month'),
						'message' => $this->l10n->t('Available after savings is negative this month.'),
						'recovery' => $recovery,
					]);
					break;
				case 'project_cap_exceeded':
					$out[] = array_merge($w, [
						'title' => $this->l10n->t('Over project cap'),
						'message' => $this->l10n->t('Project spending has exceeded the total cap.'),
						'recovery' => ['action' => 'home', 'filter' => null],
					]);
					break;
				case 'project_cap_near':
					$out[] = array_merge($w, [
						'title' => $this->l10n->t('Near project cap'),
						'message' => $this->l10n->t('Project spending is approaching the total cap.'),
						'recovery' => ['action' => 'home', 'filter' => null],
					]);
					break;
				default:
					$out[] = array_merge($w, [
						'title' => (string)($w['title'] ?? $this->l10n->t('Notice')),
						'message' => (string)($w['message'] ?? $code),
						'recovery' => $recovery,
					]);
			}
		}
		return $out;
	}
	/**
	 * Compact widget snapshot (SPEC NH-P2): ONE document per sync — the same
	 * data the app currently assembles, wrapped with serverNow so countdown
	 * widgets can correct device-clock skew (MH-P18). Cached 60 s per user
	 * (NFR: widget endpoint must be a single query-family, cached >=60 s).
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function widgetSnapshot(int $workspaceId): JSONResponse
	{
		return $this->safe(function (string $userId) use ($workspaceId) {
			// Hand-constructed controllers (tests) may lack the optional tail
			// deps; autowiring always injects them in production.
			$cacheFactory = $this->cacheFactory ?? \OCP\Server::get(\OCP\ICacheFactory::class);
			$cache = $cacheFactory->createDistributed('budgetcheck_wsnap');
			// Workspace scopes the cache — a per-user key without the workspaceId
			// served one workspace's payload to a multi-workspace user for 60 s.
			$key = $userId . ':' . $workspaceId . ':home';
			if (($hit = $cache->get($key)) !== null) {
				return new JSONResponse($hit);
			}
			$home = $this->home($workspaceId);
			$status = $home->getData();
			// Error envelopes pass through uncached at their real status — a
			// transient failure must not stick to the user for the TTL window.
			if (!is_array($status) || ($status['ok'] ?? false) !== true) {
				return $home;
			}
			// D-02: locked deployments force default-redacted widgets.
			$status['redactionLocked'] = $this->redactionLocked();
			$payload = [
				'ok' => true,
				'status' => $status,
				'serverNow' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM),
			];
			$cache->set($key, $payload, 60);
			return new JSONResponse($payload);
		});
	}

	/**
	 * D-02 deployment lock: admin-pinned `widget_redaction_locked` forces the
	 * companion widget redacted regardless of the user's show-values opt-in.
	 * Emitted on home() (v1 companion push seam) and widgetSnapshot (NH-P2)
	 * at the same top-level position so both consumers read one key.
	 */
	private function redactionLocked(): bool
	{
		$appConfig = $this->appConfig ?? \OCP\Server::get(\OCP\IAppConfig::class);
		return $appConfig->getValueBool(Application::APP_ID, 'widget_redaction_locked', false);
	}

}
