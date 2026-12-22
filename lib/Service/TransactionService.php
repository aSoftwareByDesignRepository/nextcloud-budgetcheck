<?php

declare(strict_types=1);

namespace OCA\BudgetCheck\Service;

use OCA\BudgetCheck\Exception\AccessDeniedException;
use OCA\BudgetCheck\Exception\ConflictException;
use OCA\BudgetCheck\Exception\ValidationException;
use OCA\BudgetCheck\Support\StrictBool;
use OCA\BudgetCheck\Exception\InternalErrorException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * Ledger entries (income and expense transactions).
 *
 * Invariants enforced for every write:
 *  - The workspace must exist and the actor must hold at least the contributor
 *    role. (Viewers can only read.)
 *  - The category must belong to the same workspace. Cross-workspace IDs are
 *    rejected with a generic `access_denied` to defeat IDOR probing.
 *  - Category direction must match the transaction direction.
 *  - amount_minor > 0; sign comes from `direction`.
 *  - For project workspaces, the booking date must lie inside the project window.
 *  - Tax fields are only accepted when the workspace has tax_mode enabled.
 *    When disabled, any tax payload is rejected (§7 / §13.7 of the spec).
 *  - Updates require the same `version` the client read; otherwise we throw a
 *    409 to signal optimistic-locking conflict.
 *
 * Soft delete: setting `deleted_at` removes the row from list queries and
 * summaries while keeping it as evidence for auditing/snapshots.
 */
class TransactionService
{
	public const DIRECTION_INCOME = 'income';
	public const DIRECTION_EXPENSE = 'expense';
	private const DIRECTIONS = [self::DIRECTION_INCOME, self::DIRECTION_EXPENSE];

	public const BASIS_SIMPLE = 'simple';
	public const BASIS_NET = 'net';
	public const BASIS_GROSS = 'gross';
	private const BASES = [self::BASIS_SIMPLE, self::BASIS_NET, self::BASIS_GROSS];

	public function __construct(
		private IDBConnection $db,
		private AccessControlService $access,
		private MoneyService $money,
		private ITimeFactory $timeFactory,
		private AuditLogService $audit,
		private CategoryService $categories,
		private BookingStatusService $bookingStatuses,
		private ?TransactionAttachmentService $attachments = null,
	) {
	}

	/**
	 * @param array{from?:?string, to?:?string, categoryId?:int|null, groupKey?:?string, statusId?:int|null, q?:?string, isSpecial?:bool|null, uncategorized?:bool, includeDeleted?:bool, limit?:int, offset?:int} $filters
	 */
	public function listForWorkspace(int $workspaceId, string $userId, array $filters, array $workspace): array
	{
		$this->access->ensureMembership($workspaceId, $userId);
		$limit = max(1, min(500, (int)($filters['limit'] ?? 100)));
		$offset = max(0, (int)($filters['offset'] ?? 0));
		$qb = $this->db->getQueryBuilder();
		$qb->select('t.*')
			->selectAlias('p.name', 'payee_name')
			->from('bc_transactions', 't')
			->leftJoin('t', 'bc_payees', 'p', $qb->expr()->eq('t.payee_id', 'p.id'))
			->where($qb->expr()->eq('t.workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)));
		$window = $this->applyFiltersToTransactionQuery($qb, $workspaceId, $filters, $workspace);
		$qb->orderBy('t.booking_date', 'DESC')
			->addOrderBy('t.id', 'DESC')
			->setMaxResults($limit)
			->setFirstResult($offset);
		$result = $qb->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$rows[] = $this->hydrate($row, $workspace['currencyCode']);
		}
		$result->closeCursor();
		$rows = $this->enrichWithAttachmentCounts($rows);
		$rows = $this->enrichWithMonthClosedStatus($rows, $workspaceId);

		$total = $this->countForWorkspace($workspaceId, $filters, $workspace);
		return [
			'items' => $rows,
			'total' => $total,
			'limit' => $limit,
			'offset' => $offset,
			'window' => ['from' => $window['from'], 'to' => $window['to']],
			'analytics' => $this->analyticsForWorkspace($workspaceId, $filters, $workspace),
		];
	}

	/**
	 * Hydrated rows for the file export. Shares the exact filter pipeline with
	 * listForWorkspace so "export what you see" can never diverge from the
	 * ledger — but forces deleted rows out (a file export has no undelete view),
	 * ignores client pagination, and enforces a hard row cap so a hostile or
	 * pathological workspace cannot OOM the request.
	 *
	 * @param array<string,mixed> $filters same keys as the list endpoint
	 * @return array{items: list<array<string,mixed>>, total: int}
	 *   items is capped at $maxRows; total is the uncapped match count so the
	 *   caller can refuse with an actionable message instead of truncating.
	 */
	public function exportRows(int $workspaceId, string $userId, array $filters, array $workspace, int $maxRows): array
	{
		$this->access->ensureMembership($workspaceId, $userId);
		unset($filters['includeDeleted'], $filters['limit'], $filters['offset']);
		$total = $this->countForWorkspace($workspaceId, $filters, $workspace);
		$qb = $this->db->getQueryBuilder();
		$qb->select('t.*')
			->selectAlias('p.name', 'payee_name')
			->from('bc_transactions', 't')
			->leftJoin('t', 'bc_payees', 'p', $qb->expr()->eq('t.payee_id', 'p.id'))
			->where($qb->expr()->eq('t.workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)));
		$this->applyFiltersToTransactionQuery($qb, $workspaceId, $filters, $workspace);
		$qb->orderBy('t.booking_date', 'ASC')
			->addOrderBy('t.id', 'ASC')
			// Fetch one row beyond the cap so the caller detects "would have
			// truncated" atomically instead of trusting the earlier count.
			->setMaxResults(max(1, $maxRows) + 1);
		$result = $qb->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$rows[] = $this->hydrate($row, $workspace['currencyCode']);
		}
		$result->closeCursor();
		return ['items' => $rows, 'total' => $total];
	}

	private function countForWorkspace(int $workspaceId, array $filters, array $workspace): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'count'))
			->from('bc_transactions', 't')
			->leftJoin('t', 'bc_payees', 'p', $qb->expr()->eq('t.payee_id', 'p.id'))
			->where($qb->expr()->eq('t.workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)));
		$this->applyFiltersToTransactionQuery($qb, $workspaceId, $filters, $workspace);
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return (int)($row['count'] ?? 0);
	}

	private function analyticsForWorkspace(int $workspaceId, array $filters, array $workspace): array
	{
		$qb = $this->db->getQueryBuilder();
		// Same alias + payee join as the list/count/export queries — the shared
		// filter pipeline may reference p.name (q-search) and t.id (empty-set
		// clauses); a join-less query would 500 on "Unknown column 'p.name'".
		$qb->select('t.booking_date', 't.direction', 't.amount_minor', 't.category_id', 't.is_planned', 't.is_special')
			->from('bc_transactions', 't')
			->leftJoin('t', 'bc_payees', 'p', $qb->expr()->eq('t.payee_id', 'p.id'))
			->where($qb->expr()->eq('t.workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)));
		$window = $this->applyFiltersToTransactionQuery($qb, $workspaceId, $filters, $workspace);
		$result = $qb->executeQuery();
		$rows = [];
		$categoryIds = [];
		while ($row = $result->fetch()) {
			$rows[] = $row;
			$categoryIds[(int)$row['category_id']] = true;
		}
		$result->closeCursor();
		$meta = $this->categoryMetaByIds($workspaceId, array_keys($categoryIds));
		$income = 0;
		$expense = 0;
		$plannedIncome = 0;
		$plannedExpense = 0;
		$plannedCount = 0;
		$byGroup = [];
		$byCategory = [];
		$byMonth = [];
		foreach ($rows as $row) {
			$minor = (int)$row['amount_minor'];
			$dir = (string)$row['direction'];
			$cid = (int)$row['category_id'];
			$month = substr((string)$row['booking_date'], 0, 7);
			$isPlanned = !empty($row['is_planned']);
			if ($isPlanned) {
				$plannedCount++;
				if ($dir === self::DIRECTION_INCOME) {
					$plannedIncome += $minor;
				} else {
					$plannedExpense += $minor;
				}
				continue;
			}
			if ($dir === self::DIRECTION_INCOME) {
				$income += $minor;
			} else {
				$expense += $minor;
			}
			$catMeta = $meta[$cid] ?? ['name' => '#' . $cid, 'groupKey' => null];
			$groupKey = $catMeta['groupKey'];
			$groupBucket = $groupKey === null || $groupKey === '' ? '__none__' : $groupKey;
			if (!isset($byGroup[$groupBucket])) {
				$byGroup[$groupBucket] = ['groupKey' => $groupKey, 'income' => 0, 'expense' => 0, 'count' => 0];
			}
			$byGroup[$groupBucket]['count']++;
			if ($dir === self::DIRECTION_INCOME) {
				$byGroup[$groupBucket]['income'] += $minor;
			} else {
				$byGroup[$groupBucket]['expense'] += $minor;
			}
			if (!isset($byCategory[$cid])) {
				$byCategory[$cid] = [
					'categoryId' => $cid,
					'name' => $catMeta['name'],
					'groupKey' => $groupKey,
					'income' => 0,
					'expense' => 0,
					'count' => 0,
				];
			}
			$byCategory[$cid]['count']++;
			if ($dir === self::DIRECTION_INCOME) {
				$byCategory[$cid]['income'] += $minor;
			} else {
				$byCategory[$cid]['expense'] += $minor;
			}
			if (!isset($byMonth[$month])) {
				$byMonth[$month] = ['yearMonth' => $month, 'income' => 0, 'expense' => 0, 'count' => 0];
			}
			$byMonth[$month]['count']++;
			if ($dir === self::DIRECTION_INCOME) {
				$byMonth[$month]['income'] += $minor;
			} else {
				$byMonth[$month]['expense'] += $minor;
			}
		}
		$toEnv = fn (int $minor): array => $this->money->envelope($minor, $workspace['currencyCode']);
		$groupRows = array_values(array_map(function (array $row) use ($toEnv): array {
			$net = $row['income'] - $row['expense'];
			return [
				'groupKey' => $row['groupKey'],
				'income' => $toEnv($row['income']),
				'expense' => $toEnv($row['expense']),
				'net' => $toEnv($net),
				'count' => $row['count'],
			];
		}, $byGroup));
		usort($groupRows, static fn (array $a, array $b): int => ($b['count'] <=> $a['count']));
		$categoryRows = array_values(array_map(function (array $row) use ($toEnv): array {
			$net = $row['income'] - $row['expense'];
			return [
				'categoryId' => $row['categoryId'],
				'name' => $row['name'],
				'groupKey' => $row['groupKey'],
				'income' => $toEnv($row['income']),
				'expense' => $toEnv($row['expense']),
				'net' => $toEnv($net),
				'count' => $row['count'],
			];
		}, $byCategory));
		usort($categoryRows, static fn (array $a, array $b): int => ($b['count'] <=> $a['count']));
		$monthRows = array_values(array_map(function (array $row) use ($toEnv): array {
			$net = $row['income'] - $row['expense'];
			return [
				'yearMonth' => $row['yearMonth'],
				'income' => $toEnv($row['income']),
				'expense' => $toEnv($row['expense']),
				'net' => $toEnv($net),
				'count' => $row['count'],
			];
		}, $byMonth));
		usort($monthRows, static fn (array $a, array $b): int => strcmp($a['yearMonth'], $b['yearMonth']));
		return [
			'window' => ['from' => $window['from'], 'to' => $window['to']],
			'totals' => [
				'income' => $toEnv($income),
				'expense' => $toEnv($expense),
				'net' => $toEnv($income - $expense),
				'count' => count($rows) - $plannedCount,
				'planned' => [
					'income' => $toEnv($plannedIncome),
					'expense' => $toEnv($plannedExpense),
					'net' => $toEnv($plannedIncome - $plannedExpense),
					'count' => $plannedCount,
				],
			],
			'byGroup' => $groupRows,
			'byCategory' => $categoryRows,
			'byMonth' => $monthRows,
		];
	}

	private function applyFiltersToTransactionQuery(\OCP\DB\QueryBuilder\IQueryBuilder $qb, int $workspaceId, array $filters, array $workspace): array
	{
		if (empty($filters['includeDeleted'])) {
			$qb->andWhere($qb->expr()->isNull('deleted_at'));
		}
		[$from, $to] = $this->resolveDateWindow($workspace, $filters);
		if ($from !== null) {
			$qb->andWhere($qb->expr()->gte('booking_date', $qb->createNamedParameter($from)));
		}
		if ($to !== null) {
			$qb->andWhere($qb->expr()->lte('booking_date', $qb->createNamedParameter($to)));
		}
		$uncategorizedOnly = !empty($filters['uncategorized']);
		if ($uncategorizedOnly) {
			$uncatId = $this->categories->internalUncategorizedCategoryId($workspaceId);
			if ($uncatId === null) {
				$qb->andWhere($qb->expr()->eq('t.id', $qb->createNamedParameter(0, \PDO::PARAM_INT)));
			} else {
				$qb->andWhere($qb->expr()->eq('category_id', $qb->createNamedParameter($uncatId, \PDO::PARAM_INT)));
				$qb->andWhere($qb->expr()->eq('direction', $qb->createNamedParameter(self::DIRECTION_EXPENSE)));
			}
		} elseif (!empty($filters['categoryId'])) {
			$qb->andWhere($qb->expr()->eq('category_id', $qb->createNamedParameter((int)$filters['categoryId'], \PDO::PARAM_INT)));
		}
		$groupKey = isset($filters['groupKey']) ? trim((string)$filters['groupKey']) : '';
		if ($groupKey !== '') {
			$groupCategoryIds = $this->categoryIdsForGroupFilter($workspaceId, $groupKey);
			if ($groupCategoryIds === []) {
				$qb->andWhere($qb->expr()->eq('t.id', $qb->createNamedParameter(0, \PDO::PARAM_INT)));
			} else {
				$qb->andWhere($qb->expr()->in('category_id', $qb->createNamedParameter($groupCategoryIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
			}
		}
		if (!empty($filters['statusId'])) {
			$qb->andWhere($qb->expr()->eq('booking_status_id', $qb->createNamedParameter((int)$filters['statusId'], \PDO::PARAM_INT)));
		}
		if (isset($filters['isSpecial']) && $filters['isSpecial'] !== null) {
			$qb->andWhere($qb->expr()->eq('is_special', $qb->createNamedParameter((bool)$filters['isSpecial'], \PDO::PARAM_BOOL)));
		}
		if (!empty($filters['payeeId'])) {
			$qb->andWhere($qb->expr()->eq('payee_id', $qb->createNamedParameter((int)$filters['payeeId'], \PDO::PARAM_INT)));
		}
		if (!empty($filters['q'])) {
			$needle = '%' . $this->db->escapeLikeParameter(trim((string)$filters['q'])) . '%';
			// Payee name matches through the payee join (AC-SEARCH-1 of the
			// payee spec): title OR notes OR the linked payee's name.
			$qb->andWhere($qb->expr()->orX(
				$qb->expr()->iLike('title', $qb->createNamedParameter($needle)),
				$qb->expr()->iLike('notes', $qb->createNamedParameter($needle)),
				$qb->expr()->iLike('p.name', $qb->createNamedParameter($needle))
			));
		}
		return ['from' => $from, 'to' => $to];
	}

	/**
	 * Resolve optional payee input into a payee_id for the write path.
	 * Foreign-workspace ids collapse to access_denied (IDOR-safe); a raw name
	 * lazily creates the payee (idempotent via name_norm).
	 */
	private function resolvePayeeIdForWrite(int $workspaceId, string $userId, array $payload): ?int
	{
		$payeeId = $payload['payeeId'] ?? $payload['payee_id'] ?? null;
		$payeeName = $payload['payeeName'] ?? $payload['payee'] ?? null;
		if (($payeeId === null || $payeeId === '' || (int)$payeeId === 0)
			&& ($payeeName === null || trim((string)$payeeName) === '')) {
			return null;
		}
		$payee = $this->payeeService()->resolveForWrite($workspaceId, $userId, $payeeId, $payeeName);
		return $payee !== null ? (int)$payee['id'] : null;
	}

	/**
	 * Lazy accessor so TransactionService does not take a hard constructor
	 * dependency on the newer PayeeService (service wiring stays additive).
	 */
	private ?PayeeService $payeeServiceInstance = null;
	private function payeeService(): PayeeService
	{
		if ($this->payeeServiceInstance === null) {
			$this->payeeServiceInstance = new PayeeService(
				$this->db,
				$this->access,
				$this->timeFactory,
				$this->audit,
			);
		}
		return $this->payeeServiceInstance;
	}

	/**
	 * @param list<int> $ids
	 * @return array<int,array{name:string,groupKey:?string}>
	 */
	private function categoryMetaByIds(int $workspaceId, array $ids): array
	{
		if ($ids === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'name', 'group_key')
			->from('bc_categories')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->in('id', $qb->createNamedParameter($ids, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
		$result = $qb->executeQuery();
		$out = [];
		while ($row = $result->fetch()) {
			$out[(int)$row['id']] = [
				'name' => (string)$row['name'],
				'groupKey' => $row['group_key'] !== null ? (string)$row['group_key'] : null,
			];
		}
		$result->closeCursor();
		return $out;
	}

	/**
	 * @return list<int>
	 */
	private function categoryIdsForGroupFilter(int $workspaceId, string $groupKey): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from('bc_categories')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)));
		if ($groupKey === '__none__') {
			$qb->andWhere($qb->expr()->isNull('group_key'));
		} else {
			$qb->andWhere($qb->expr()->eq('group_key', $qb->createNamedParameter($groupKey)));
		}
		$result = $qb->executeQuery();
		$out = [];
		while ($row = $result->fetch()) {
			$out[] = (int)$row['id'];
		}
		$result->closeCursor();
		return $out;
	}

	/**
	 * First and last YYYY-MM that contain any non-deleted booking.
	 * Caller must only use this after the user is already authorized for the workspace.
	 *
	 * @return array{firstYearMonth: string|null, lastYearMonth: string|null}
	 */
	public function ledgerYearMonthBounds(int $workspaceId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias($qb->func()->min('booking_date'), 'min_d')
			->selectAlias($qb->func()->max('booking_date'), 'max_d')
			->from('bc_transactions')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->isNull('deleted_at'));
		$row = $qb->executeQuery()->fetch();
		if ($row === false || $row['min_d'] === null || $row['min_d'] === '') {
			return ['firstYearMonth' => null, 'lastYearMonth' => null];
		}
		$min = (string)$row['min_d'];
		$max = (string)$row['max_d'];

		return [
			'firstYearMonth' => substr($min, 0, 7),
			'lastYearMonth' => substr($max, 0, 7),
		];
	}

	/**
	 * Number of non-deleted rows whose booking_date falls in the calendar month {@see $yearMonth} (YYYY-MM).
	 */
	public function countBookingsInCalendarMonth(int $workspaceId, string $yearMonth): int
	{
		if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $yearMonth)) {
			return 0;
		}
		$start = $yearMonth . '-01';
		try {
			$end = (new \DateTimeImmutable($yearMonth . '-01', new \DateTimeZone('UTC')))
				->modify('last day of this month')
				->format('Y-m-d');
		} catch (\Throwable) {
			return 0;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'count'))
			->from('bc_transactions')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->isNull('deleted_at'))
			->andWhere($qb->expr()->gte('booking_date', $qb->createNamedParameter($start)))
			->andWhere($qb->expr()->lte('booking_date', $qb->createNamedParameter($end)));
		$row = $qb->executeQuery()->fetch();

		return (int)($row['count'] ?? 0);
	}

	/**
	 * Resolve the (from,to) bounds we will apply to a transaction list query.
	 * Project workspaces are clamped to their date window when bounds are omitted
	 * or wider than the project. Household workspaces apply no date filter unless
	 * the client sends explicit from/to (the Transactions page defaults to this month).
	 *
	 * @return array{0:?string, 1:?string}
	 */
	private function resolveDateWindow(array $workspace, array $filters): array
	{
		$from = isset($filters['from']) && $filters['from'] !== '' ? $this->parseIsoDate((string)$filters['from'], 'from')->format('Y-m-d') : null;
		$to = isset($filters['to']) && $filters['to'] !== '' ? $this->parseIsoDate((string)$filters['to'], 'to')->format('Y-m-d') : null;

		if (($workspace['type'] ?? null) === WorkspaceService::TYPE_PROJECT) {
			// Clamp to the effective window: a billing bound replaces the
			// project bound on that side, matching booking-date validation.
			// Without this, post-project billing bookings are unreachable.
			$ws_from = $workspace['billingStartDate'] ?? $workspace['projectStartDate'];
			$ws_to = $workspace['billingEndDate'] ?? $workspace['projectEndDate'];
			if ($from === null || $from < $ws_from) {
				$from = $ws_from;
			}
			if ($to === null || $to > $ws_to) {
				$to = $ws_to;
			}
			return [$from, $to];
		}

		return [$from, $to];
	}

	public function create(int $workspaceId, string $userId, array $payload, array $workspace, array $category, ?array $bookingStatus = null): array
	{
		$this->access->ensureMinimumRole($workspaceId, $userId, AccessControlService::ROLE_CONTRIBUTOR);
		$this->validateCreatePayload($workspaceId, $userId, $payload, $workspace, $category, $bookingStatus);
		$direction = $this->normaliseDirection((string)($payload['direction'] ?? ''));
		$this->ensureCategoryMatchesDirection($category, $direction);
		$bookingDate = $this->parseIsoDate((string)($payload['bookingDate'] ?? ''), 'bookingDate');
		if (!$this->bookingDateInsideProjectWindow($workspace, $bookingDate)) {
			throw $this->projectWindowException($workspace);
		}
		$title = $this->resolveTitle((string)($payload['title'] ?? ''), $category);
		$notes = $this->normaliseNotes($payload['notes'] ?? null);
		$isSpecial = StrictBool::field($payload, 'isSpecial') || ($category['isSpecial'] ?? false);
		$externalRef = $this->normaliseExternalRef($payload['externalRef'] ?? null);
		// Optional counterparty — null keeps the column empty (the invoicing app and
		// old clients never send it; AC-COMPAT-1 of the payee spec).
		$payeeId = $this->resolvePayeeIdForWrite($workspaceId, $userId, $payload);
		$bookingStatusId = $this->resolveBookingStatusId($workspace, $bookingStatus);
		$isPlanned = StrictBool::field($payload, 'isPlanned');
		$recurringRuleId = isset($payload['recurringRuleId']) ? (int)$payload['recurringRuleId'] : null;
		if ($recurringRuleId !== null && $recurringRuleId < 1) {
			$recurringRuleId = null;
		}
		$budgetId = isset($payload['budgetId']) ? (int)$payload['budgetId'] : null;
		if ($budgetId !== null && $budgetId < 1) {
			$budgetId = null;
		}
		if ($isPlanned && $recurringRuleId === null && $budgetId === null) {
			throw new \InvalidArgumentException('Planned entries require recurringRuleId or budgetId.');
		}
		if (!$isPlanned && $budgetId !== null) {
			throw new \InvalidArgumentException('budgetId is only allowed for planned entries.');
		}
		if ($isPlanned && $recurringRuleId !== null && $budgetId !== null) {
			throw new \InvalidArgumentException('Planned entries cannot reference both recurringRuleId and budgetId.');
		}
		// Closed months are locked for every write (§12): planned placeholders
		// and real bookings alike. Project workspaces never have snapshots, so
		// this is a no-op for them. Fast path rejects without taking a lock;
		// the locked re-check below closes the close/write TOCTOU window.
		$ym = substr($bookingDate->format('Y-m-d'), 0, 7);
		$closedMessage = $isPlanned
			? 'Month is closed. Reopen it before creating planned entries.'
			: 'This booking falls into a closed month. Reopen the month before adding transactions.';
		if ($this->monthIsClosed($workspaceId, $ym)) {
			throw new \InvalidArgumentException($closedMessage);
		}
		// One live ledger row per (rule, date) — planned or real (issue #18 book mode).
		if ($recurringRuleId !== null && $this->hasLiveOccurrenceForRecurringDate($workspaceId, $recurringRuleId, $bookingDate->format('Y-m-d'))) {
			throw new \InvalidArgumentException('An entry already exists for this rule and date.');
		}
		if ($isPlanned && $budgetId !== null && $this->hasLivePlannedForBudget($workspaceId, $budgetId)) {
			throw new \InvalidArgumentException('A planned entry already exists for this budget target.');
		}

		$decimals = $this->money->decimalsFor($workspace['currencyCode']);
		$amount = $this->money->parseAmountField($payload['amount'] ?? null, $payload['amountMinor'] ?? null, $decimals);
		$taxFields = $this->resolveTaxFields($payload, $workspace, $amount, $direction);

		$now = $this->utcNow();
		$id = 0;
		$this->db->beginTransaction();
		try {
			WorkspaceRowLock::acquire($this->db, $workspaceId);
			if ($this->monthIsClosed($workspaceId, $ym)) {
				throw new \InvalidArgumentException($closedMessage);
			}
			// Cross-workspace references must never be accepted silently (§8.4):
			// a foreign rule/budget id is indistinguishable from a missing one.
			if ($recurringRuleId !== null && !$this->rowBelongsToWorkspace('bc_recurring_rules', $recurringRuleId, $workspaceId)) {
				throw new AccessDeniedException();
			}
			if ($budgetId !== null && !$this->rowBelongsToWorkspace('bc_budgets', $budgetId, $workspaceId)) {
				throw new AccessDeniedException();
			}
			// The payee was resolved before the lock — a racing merge may have
			// deleted it since; re-verify so the insert never references a row
			// that no longer exists (catalog_ref_delete_toctou).
			if ($payeeId !== null && $this->payeeService()->loadForWorkspace($payeeId, $workspaceId) === null) {
				throw new ConflictException(ConflictException::CODE_PAYEE_GONE, 'The selected payee was merged or removed. Reload and retry.');
			}
			if ($recurringRuleId !== null && $this->hasLiveOccurrenceForRecurringDate($workspaceId, $recurringRuleId, $bookingDate->format('Y-m-d'))) {
				throw new \InvalidArgumentException('An entry already exists for this rule and date.');
			}
			if ($isPlanned && $budgetId !== null && $this->hasLivePlannedForBudget($workspaceId, $budgetId)) {
				throw new \InvalidArgumentException('A planned entry already exists for this budget target.');
			}

			$qb = $this->db->getQueryBuilder();
			$qb->insert('bc_transactions')
				->values([
					'workspace_id' => $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT),
					'category_id' => $qb->createNamedParameter($category['id'], \PDO::PARAM_INT),
					'booking_date' => $qb->createNamedParameter($bookingDate->format('Y-m-d')),
					'amount_minor' => $qb->createNamedParameter($amount, \PDO::PARAM_INT),
					'direction' => $qb->createNamedParameter($direction),
					'entry_amount_basis' => $qb->createNamedParameter($taxFields['basis']),
					'net_amount_minor' => $qb->createNamedParameter($taxFields['net'], $taxFields['net'] === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
					'vat_rate_bp' => $qb->createNamedParameter($taxFields['vatRateBp'], $taxFields['vatRateBp'] === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
					'vat_amount_minor' => $qb->createNamedParameter($taxFields['vat'], $taxFields['vat'] === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
					'gross_amount_minor' => $qb->createNamedParameter($taxFields['gross'], $taxFields['gross'] === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
					'tax_calculation_locked' => $qb->createNamedParameter(false, \PDO::PARAM_BOOL),
					'title' => $qb->createNamedParameter($title),
					'notes' => $qb->createNamedParameter($notes),
					'is_special' => $qb->createNamedParameter($isSpecial, \PDO::PARAM_BOOL),
					'payee_id' => $qb->createNamedParameter($payeeId, $payeeId === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
					'external_ref' => $qb->createNamedParameter($externalRef),
					'booking_status_id' => $qb->createNamedParameter($bookingStatusId, $bookingStatusId === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
					'recurring_rule_id' => $qb->createNamedParameter($recurringRuleId, $recurringRuleId === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
					'budget_id' => $qb->createNamedParameter($budgetId, $budgetId === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
					'is_planned' => $qb->createNamedParameter($isPlanned, \PDO::PARAM_BOOL),
					'version' => $qb->createNamedParameter(1, \PDO::PARAM_INT),
					'created_by' => $qb->createNamedParameter($userId),
					'updated_by' => $qb->createNamedParameter($userId),
					'created_at' => $qb->createNamedParameter($now),
					'updated_at' => $qb->createNamedParameter($now),
					'deleted_at' => $qb->createNamedParameter(null, \PDO::PARAM_NULL),
				]);
			$qb->executeStatement();
			$id = (int)$this->db->lastInsertId('bc_transactions');
			if (!$isPlanned) {
				// Recurring generate/auto-due already owns the occurrence; never let
				// adjacent-month auto-book matching retire a sibling booking.
				$allowLiveAutoBookReplace = $recurringRuleId === null;
				(new PlannedTransactionMatchService($this->db, $this->audit, $this->timeFactory))
					->replaceMatchingPlanned(
						$workspaceId,
						$userId,
						(int)$category['id'],
						$direction,
						$amount,
						$bookingDate->format('Y-m-d'),
						$id,
						$allowLiveAutoBookReplace,
					);
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			throw $e;
		}
		$this->audit->record($userId, 'transaction_created', 'transaction', (string)$id, [
			'amountMinor' => $amount,
			'direction' => $direction,
			'date' => $bookingDate->format('Y-m-d'),
			'isPlanned' => $isPlanned,
		], $workspaceId);
		return $this->loadHydrated($id, $workspace['currencyCode']);
	}

	public function validateCreatePayload(int $workspaceId, string $userId, array $payload, array $workspace, array $category, ?array $bookingStatus = null): void
	{
		$this->access->ensureMinimumRole($workspaceId, $userId, AccessControlService::ROLE_CONTRIBUTOR);
		$direction = $this->normaliseDirection((string)($payload['direction'] ?? ''));
		$this->ensureCategoryMatchesDirection($category, $direction);
		$bookingDate = $this->parseIsoDate((string)($payload['bookingDate'] ?? ''), 'bookingDate');
		if (!$this->bookingDateInsideProjectWindow($workspace, $bookingDate)) {
			throw $this->projectWindowException($workspace);
		}
		$this->resolveTitle((string)($payload['title'] ?? ''), $category);
		$this->normaliseNotes($payload['notes'] ?? null);
		$this->normaliseExternalRef($payload['externalRef'] ?? null);
		$this->resolveBookingStatusId($workspace, $bookingStatus);

		$decimals = $this->money->decimalsFor($workspace['currencyCode']);
		$amount = $this->money->parseAmountField($payload['amount'] ?? null, $payload['amountMinor'] ?? null, $decimals);
		$this->resolveTaxFields($payload, $workspace, $amount, $direction);
	}

	public function update(int $transactionId, string $userId, array $payload, array $workspace, ?array $category = null, ?array $bookingStatus = null): array
	{
		$existing = $this->loadRow($transactionId);
		if ($existing === null || (int)$existing['workspace_id'] !== $workspace['id']) {
			throw new AccessDeniedException();
		}
		if ($existing['deleted_at'] !== null) {
			throw new \InvalidArgumentException('Transaction has been deleted.');
		}
		$this->access->ensureMinimumRole($workspace['id'], $userId, AccessControlService::ROLE_CONTRIBUTOR);

		// The month-close lock covers edits as well as creates and deletes.
		// Fast path, then exclusive workspace lock + re-check to close TOCTOU.
		$currentYm = substr((string)$existing['booking_date'], 0, 7);
		$closedEditMessage = 'This transaction belongs to a closed month. Reopen the month before editing.';
		if ($this->monthIsClosed((int)$workspace['id'], $currentYm)) {
			throw new \InvalidArgumentException($closedEditMessage);
		}

		// Optimistic locking — clients must send the version they loaded.
		if (!array_key_exists('version', $payload) || $payload['version'] === null || $payload['version'] === '') {
			throw new \InvalidArgumentException('version is required for updates.');
		}
		$expectedVersion = (int)$payload['version'];
		if ($expectedVersion !== (int)$existing['version']) {
			throw new ConflictException();
		}

		$updates = [];
		$logChanges = [];

		$direction = isset($payload['direction']) ? $this->normaliseDirection((string)$payload['direction']) : (string)$existing['direction'];
		// Resolve category last so we can validate against the new direction.
		$categoryRow = $category;
		if (isset($payload['categoryId'])) {
			$categoryRow = ['id' => (int)$payload['categoryId']];
		}
		if ($categoryRow === null) {
			$categoryRow = ['id' => (int)$existing['category_id']];
		}
		// Real lookups require the caller to pass the resolved category. The
		// controller does this already.
		if (isset($category) && (int)$category['id'] !== (int)$existing['category_id']) {
			$this->ensureCategoryMatchesDirection($category, $direction);
			$updates['category_id'] = (int)$category['id'];
			$logChanges['categoryId'] = (int)$category['id'];
		} elseif (isset($category)) {
			$this->ensureCategoryMatchesDirection($category, $direction);
		}
		if ($direction !== (string)$existing['direction']) {
			$updates['direction'] = $direction;
			$logChanges['direction'] = $direction;
		}
		if (array_key_exists('bookingDate', $payload)) {
			$bookingDate = $this->parseIsoDate((string)$payload['bookingDate'], 'bookingDate');
			if (!$this->bookingDateInsideProjectWindow($workspace, $bookingDate)) {
				throw $this->projectWindowException($workspace);
			}
			if ($bookingDate->format('Y-m-d') !== (string)$existing['booking_date']) {
				$targetYm = substr($bookingDate->format('Y-m-d'), 0, 7);
				if ($targetYm !== $currentYm && $this->monthIsClosed((int)$workspace['id'], $targetYm)) {
					throw new \InvalidArgumentException('The new booking date falls into a closed month. Reopen that month first.');
				}
				$updates['booking_date'] = $bookingDate->format('Y-m-d');
				$logChanges['bookingDate'] = $updates['booking_date'];
			}
		}
		if (array_key_exists('title', $payload)) {
			$categoryForTitle = $category;
			if ($categoryForTitle === null || !isset($categoryForTitle['name'])) {
				$categoryForTitle = ['name' => $this->loadCategoryName((int)$existing['category_id'])];
			}
			$title = $this->resolveTitle((string)$payload['title'], $categoryForTitle);
			if ($title !== (string)$existing['title']) {
				$updates['title'] = $title;
				$logChanges['title'] = $title;
			}
		}
		if (array_key_exists('notes', $payload)) {
			$notes = $this->normaliseNotes($payload['notes']);
			if ($notes !== ($existing['notes'] ?? null)) {
				$updates['notes'] = $notes;
				$logChanges['notes'] = $notes !== null;
			}
		}
		if (array_key_exists('isSpecial', $payload)) {
			$isSpecial = StrictBool::field($payload, 'isSpecial');
			if ($isSpecial !== (bool)$existing['is_special']) {
				$updates['is_special'] = $isSpecial;
				$logChanges['isSpecial'] = $isSpecial;
			}
		}
		if (array_key_exists('externalRef', $payload)) {
			$externalRef = $this->normaliseExternalRef($payload['externalRef']);
			if ($externalRef !== ($existing['external_ref'] ?? null)) {
				$updates['external_ref'] = $externalRef;
				$logChanges['externalRef'] = $externalRef;
			}
		}
		// Payee edits are explicit user input only — unrelated transaction
		// updates never re-evaluate rules (NN-04 of the payee spec).
		if (array_key_exists('payeeId', $payload) || array_key_exists('payeeName', $payload) || array_key_exists('payee', $payload)) {
			$payeeId = $this->resolvePayeeIdForWrite((int)$workspace['id'], $userId, $payload);
			if ($payeeId !== ($existing['payee_id'] !== null ? (int)$existing['payee_id'] : null)) {
				$updates['payee_id'] = $payeeId;
				$logChanges['payeeId'] = $payeeId;
			}
		}
		if (array_key_exists('bookingStatusId', $payload)) {
			$statusId = $this->resolveBookingStatusId($workspace, $bookingStatus);
			$current = $existing['booking_status_id'] === null ? null : (int)$existing['booking_status_id'];
			if ($statusId !== $current) {
				$updates['booking_status_id'] = $statusId;
				$logChanges['bookingStatusId'] = $statusId;
			}
		}

		// Amount and tax: when either is touched, recompute the whole tax row to
		// keep `net + vat = gross` invariant.
		$amountChanged = array_key_exists('amount', $payload) || array_key_exists('amountMinor', $payload);
		$taxChanged = array_key_exists('entryAmountBasis', $payload)
			|| array_key_exists('vatRateBp', $payload);
		if ($amountChanged || $taxChanged) {
			$decimals = $this->money->decimalsFor($workspace['currencyCode']);
			$amount = $amountChanged
				? $this->money->parseAmountField(
					$payload['amount'] ?? null,
					array_key_exists('amountMinor', $payload) ? $payload['amountMinor'] : null,
					$decimals,
				)
				: (int)$existing['amount_minor'];
			$basisInput = (string)($payload['entryAmountBasis'] ?? $existing['entry_amount_basis']);
			$rateInput = $payload['vatRateBp'] ?? $existing['vat_rate_bp'];
			$tax = $this->resolveTaxFields([
				'amountMinor' => $amount,
				'entryAmountBasis' => $basisInput,
				'vatRateBp' => $rateInput,
			], $workspace, $amount, $direction);
			$updates['amount_minor'] = $amount;
			$updates['entry_amount_basis'] = $tax['basis'];
			$updates['net_amount_minor'] = $tax['net'];
			$updates['vat_rate_bp'] = $tax['vatRateBp'];
			$updates['vat_amount_minor'] = $tax['vat'];
			$updates['gross_amount_minor'] = $tax['gross'];
			$logChanges['amountMinor'] = $amount;
			$logChanges['basis'] = $tax['basis'];
		}

		if ($updates === []) {
			return $this->loadHydrated($transactionId, $workspace['currencyCode']);
		}

		$updates['version'] = (int)$existing['version'] + 1;
		$updates['updated_by'] = $userId;
		$updates['updated_at'] = $this->utcNow();

		$targetYm = isset($updates['booking_date'])
			? substr((string)$updates['booking_date'], 0, 7)
			: $currentYm;

		$this->db->beginTransaction();
		try {
			WorkspaceRowLock::acquire($this->db, (int)$workspace['id']);
			if ($this->monthIsClosed((int)$workspace['id'], $currentYm)) {
				throw new \InvalidArgumentException($closedEditMessage);
			}
			// Same payee re-verify as create() — the reference was resolved
			// before the lock and a racing merge may have deleted it since.
			if (($updates['payee_id'] ?? null) !== null
				&& $this->payeeService()->loadForWorkspace((int)$updates['payee_id'], (int)$workspace['id']) === null) {
				throw new ConflictException(ConflictException::CODE_PAYEE_GONE, 'The selected payee was merged or removed. Reload and retry.');
			}
			if ($targetYm !== $currentYm && $this->monthIsClosed((int)$workspace['id'], $targetYm)) {
				throw new \InvalidArgumentException('The new booking date falls into a closed month. Reopen that month first.');
			}

			$qb = $this->db->getQueryBuilder();
			$qb->update('bc_transactions');
			foreach ($updates as $col => $value) {
				$type = match (true) {
					is_bool($value) => \PDO::PARAM_BOOL,
					is_int($value) => \PDO::PARAM_INT,
					$value === null => \PDO::PARAM_NULL,
					default => \PDO::PARAM_STR,
				};
				$qb->set($col, $qb->createNamedParameter($value, $type));
			}
			$qb->where($qb->expr()->eq('id', $qb->createNamedParameter($transactionId, \PDO::PARAM_INT)));
			$qb->andWhere($qb->expr()->eq('version', $qb->createNamedParameter((int)$existing['version'], \PDO::PARAM_INT)));
			$affected = $qb->executeStatement();
			if ($affected === 0) {
				throw new ConflictException();
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			throw $e;
		}
		$this->audit->record($userId, 'transaction_updated', 'transaction', (string)$transactionId, $logChanges, $workspace['id']);
		return $this->loadHydrated($transactionId, $workspace['currencyCode']);
	}

	public function delete(int $transactionId, string $userId, array $workspace, ?int $expectedVersion = null): bool
	{
		$existing = $this->loadRow($transactionId);
		if ($existing === null || (int)$existing['workspace_id'] !== $workspace['id']) {
			throw new AccessDeniedException();
		}
		$this->access->ensureMinimumRole($workspace['id'], $userId, AccessControlService::ROLE_CONTRIBUTOR);
		if ($existing['deleted_at'] !== null) {
			return true;
		}
		// Block deletes inside a closed month — the user must reopen first.
		$ym = substr((string)$existing['booking_date'], 0, 7);
		$closedDeleteMessage = 'This transaction belongs to a closed month. Reopen the month before editing.';
		if ($this->monthIsClosed($workspace['id'], $ym)) {
			throw new \InvalidArgumentException($closedDeleteMessage);
		}
		$currentVersion = (int)$existing['version'];
		if ($expectedVersion === null) {
			throw new \InvalidArgumentException('version is required for deletes.');
		}
		if ($expectedVersion !== $currentVersion) {
			throw new ConflictException();
		}
		$this->db->beginTransaction();
		try {
			WorkspaceRowLock::acquire($this->db, (int)$workspace['id']);
			if ($this->monthIsClosed($workspace['id'], $ym)) {
				throw new \InvalidArgumentException($closedDeleteMessage);
			}
			$qb = $this->db->getQueryBuilder();
			$qb->update('bc_transactions')
				->set('deleted_at', $qb->createNamedParameter($this->utcNow()))
				->set('updated_by', $qb->createNamedParameter($userId))
				->set('updated_at', $qb->createNamedParameter($this->utcNow()))
				->set('version', $qb->createNamedParameter($currentVersion + 1, \PDO::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createNamedParameter($transactionId, \PDO::PARAM_INT)))
				->andWhere($qb->expr()->eq('version', $qb->createNamedParameter($currentVersion, \PDO::PARAM_INT)))
				->andWhere($qb->expr()->isNull('deleted_at'));
			$affected = $qb->executeStatement();
			if ($affected === 0) {
				throw new ConflictException();
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			throw $e;
		}
		if ($this->attachments !== null) {
			$this->attachments->purgeForTransaction($transactionId);
		}
		$this->audit->record($userId, 'transaction_deleted', 'transaction', (string)$transactionId, [], $workspace['id']);
		return true;
	}

	public function loadForWorkspace(int $transactionId, int $workspaceId): ?array
	{
		$row = $this->loadRow($transactionId);
		if ($row === null || (int)$row['workspace_id'] !== $workspaceId) {
			return null;
		}
		return $row;
	}

	/**
	 * Return external references that already exist on live rows in a workspace.
	 * Used by CSV import duplicate skipping.
	 *
	 * @param list<string> $refs
	 * @return list<string>
	 */
	public function findExistingExternalRefs(int $workspaceId, array $refs): array
	{
		$clean = [];
		foreach ($refs as $ref) {
			$value = trim((string)$ref);
			if ($value !== '') {
				$clean[$value] = true;
			}
		}
		if ($clean === []) {
			return [];
		}
		$values = array_keys($clean);
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('external_ref')
			->from('bc_transactions')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->isNull('deleted_at'))
			->andWhere($qb->expr()->in('external_ref', $qb->createNamedParameter($values, \Doctrine\DBAL\Connection::PARAM_STR_ARRAY)));
		$result = $qb->executeQuery();
		$out = [];
		while ($row = $result->fetch()) {
			$ref = trim((string)($row['external_ref'] ?? ''));
			if ($ref !== '') {
				$out[] = $ref;
			}
		}
		$result->closeCursor();
		return $out;
	}

	/**
	 * Stable fingerprint for import duplicate detection (date + amount + direction + title).
	 */
	public static function importFingerprint(string $bookingDate, int $amountMinor, string $direction, string $title): string
	{
		$titleKey = mb_strtolower(preg_replace('/\s+/u', ' ', trim($title)) ?? '');
		return $bookingDate . '|' . $amountMinor . '|' . $direction . '|' . $titleKey;
	}

	/**
	 * @param list<string> $fingerprints
	 * @return list<string>
	 */
	public function findExistingFingerprintKeys(int $workspaceId, array $fingerprints): array
	{
		$wanted = [];
		foreach ($fingerprints as $fingerprint) {
			$key = trim((string)$fingerprint);
			if ($key !== '') {
				$wanted[$key] = true;
			}
		}
		if ($wanted === []) {
			return [];
		}

		$dates = [];
		foreach (array_keys($wanted) as $fingerprint) {
			$parts = explode('|', $fingerprint, 4);
			if (count($parts) === 4 && preg_match('/^\d{4}-\d{2}-\d{2}$/', $parts[0]) === 1) {
				$dates[$parts[0]] = true;
			}
		}
		if ($dates === []) {
			return [];
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('booking_date', 'amount_minor', 'direction', 'title')
			->from('bc_transactions')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->isNull('deleted_at'))
			->andWhere($qb->expr()->in('booking_date', $qb->createNamedParameter(array_keys($dates), \Doctrine\DBAL\Connection::PARAM_STR_ARRAY)));
		$result = $qb->executeQuery();
		$matches = [];
		while ($row = $result->fetch()) {
			$fingerprint = self::importFingerprint(
				(string)$row['booking_date'],
				(int)$row['amount_minor'],
				(string)$row['direction'],
				(string)$row['title'],
			);
			if (isset($wanted[$fingerprint])) {
				$matches[$fingerprint] = true;
			}
		}
		$result->closeCursor();
		return array_keys($matches);
	}

	/**
	 * Return the workspace that owns the given transaction, or null when the
	 * row does not exist. Performs no membership check; the caller must do
	 * that against the returned id (typically via {@see WorkspaceService::getForUser()}).
	 */
	public function ownerWorkspaceId(int $transactionId): ?int
	{
		$row = $this->loadRow($transactionId);
		return $row === null ? null : (int)$row['workspace_id'];
	}

	public function loadHydrated(int $transactionId, string $currencyCode): array
	{
		$row = $this->loadRow($transactionId);
		if ($row === null) {
			throw new InternalErrorException();
		}
		$tx = $this->hydrate($row, $currencyCode);
		$enriched = $this->enrichWithAttachmentCounts([$tx]);
		$enriched = $this->enrichWithMonthClosedStatus($enriched, (int)$row['workspace_id']);
		return $enriched[0] ?? $tx;
	}

	/**
	 * @param list<array<string, mixed>> $transactions
	 * @return list<array<string, mixed>>
	 */
	private function enrichWithMonthClosedStatus(array $transactions, int $workspaceId): array
	{
		if ($transactions === []) {
			return $transactions;
		}

		$months = [];
		foreach ($transactions as $tx) {
			$ym = substr((string)($tx['bookingDate'] ?? ''), 0, 7);
			if (preg_match('/^\d{4}-\d{2}$/', $ym)) {
				$months[$ym] = true;
			}
		}
		$closed = $this->closedMonthsInSet($workspaceId, array_keys($months));
		return array_map(static function (array $tx) use ($closed): array {
			$ym = substr((string)($tx['bookingDate'] ?? ''), 0, 7);
			$tx['isMonthClosed'] = isset($closed[$ym]);
			return $tx;
		}, $transactions);
	}

	/**
	 * @param list<string> $yearMonths Values in YYYY-MM format
	 * @return array<string, true>
	 */
	private function closedMonthsInSet(int $workspaceId, array $yearMonths): array
	{
		$normalized = [];
		foreach ($yearMonths as $yearMonth) {
			$ym = trim($yearMonth);
			if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym)) {
				$normalized[$ym] = true;
			}
		}
		if ($normalized === []) {
			return [];
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('year_month')
			->from('bc_monthly_snapshots')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->in('year_month', $qb->createNamedParameter(array_keys($normalized), \Doctrine\DBAL\Connection::PARAM_STR_ARRAY)));
		$result = $qb->executeQuery();
		$closed = [];
		while ($row = $result->fetch()) {
			$closed[(string)$row['year_month']] = true;
		}
		$result->closeCursor();
		return $closed;
	}

	/**
	 * @param list<array<string, mixed>> $transactions
	 * @return list<array<string, mixed>>
	 */
	private function enrichWithAttachmentCounts(array $transactions): array
	{
		if ($this->attachments === null || $transactions === []) {
			return array_map(static function (array $tx): array {
				$tx['attachmentCount'] = (int)($tx['attachmentCount'] ?? 0);
				$tx['hasAttachments'] = $tx['attachmentCount'] > 0;
				return $tx;
			}, $transactions);
		}

		$ids = array_map(static fn (array $tx): int => (int)($tx['id'] ?? 0), $transactions);
		$counts = $this->attachments->countsByTransactionIds($ids);
		return array_map(static function (array $tx) use ($counts): array {
			$count = $counts[(int)($tx['id'] ?? 0)] ?? 0;
			$tx['attachmentCount'] = $count;
			$tx['hasAttachments'] = $count > 0;
			return $tx;
		}, $transactions);
	}

	protected function loadRow(int $transactionId): ?array
	{
		if ($transactionId < 1) {
			return null;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from('bc_transactions')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($transactionId, \PDO::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : $row;
	}

	private function hydrate(array $row, string $currencyCode): array
	{
		return [
			'id' => (int)$row['id'],
			'workspaceId' => (int)$row['workspace_id'],
			'categoryId' => (int)$row['category_id'],
			'bookingDate' => (string)$row['booking_date'],
			'amount' => $this->money->envelope((int)$row['amount_minor'], $currencyCode),
			'direction' => (string)$row['direction'],
			'entryAmountBasis' => (string)$row['entry_amount_basis'],
			'net' => $row['net_amount_minor'] === null ? null : $this->money->envelope((int)$row['net_amount_minor'], $currencyCode),
			'vatRateBp' => $row['vat_rate_bp'] === null ? null : (int)$row['vat_rate_bp'],
			'vat' => $row['vat_amount_minor'] === null ? null : $this->money->envelope((int)$row['vat_amount_minor'], $currencyCode),
			'gross' => $row['gross_amount_minor'] === null ? null : $this->money->envelope((int)$row['gross_amount_minor'], $currencyCode),
			'taxCalculationLocked' => (bool)$row['tax_calculation_locked'],
			'title' => (string)$row['title'],
			'notes' => $row['notes'] !== null ? (string)$row['notes'] : null,
			'isSpecial' => (bool)$row['is_special'],
			'payeeId' => isset($row['payee_id']) && $row['payee_id'] !== null ? (int)$row['payee_id'] : null,
			'payeeName' => isset($row['payee_name']) && $row['payee_name'] !== null ? (string)$row['payee_name'] : null,
			'externalRef' => $row['external_ref'] !== null ? (string)$row['external_ref'] : null,
			'bookingStatusId' => $row['booking_status_id'] === null ? null : (int)$row['booking_status_id'],
			'recurringRuleId' => isset($row['recurring_rule_id']) && $row['recurring_rule_id'] !== null
				? (int)$row['recurring_rule_id']
				: null,
			'budgetId' => isset($row['budget_id']) && $row['budget_id'] !== null
				? (int)$row['budget_id']
				: null,
			'isPlanned' => (bool)($row['is_planned'] ?? false),
			'isBillable' => (bool)($row['is_billable'] ?? false),
			'billingStatus' => isset($row['billing_status']) ? (string)$row['billing_status'] : null,
			'version' => (int)$row['version'],
			'createdBy' => (string)$row['created_by'],
			'updatedBy' => (string)$row['updated_by'],
			'createdAt' => (string)$row['created_at'],
			'updatedAt' => (string)$row['updated_at'],
			'deletedAt' => $row['deleted_at'] !== null ? (string)$row['deleted_at'] : null,
		];
	}

	private function bookingDateInsideProjectWindow(array $workspace, \DateTimeImmutable $date): bool
	{
		if (($workspace['type'] ?? null) !== WorkspaceService::TYPE_PROJECT) {
			return true;
		}
		// A defined billing-period bound replaces the project bound on that
		// side — final invoices legitimately land after project handover.
		$startRaw = $workspace['billingStartDate'] ?? $workspace['projectStartDate'];
		$endRaw = $workspace['billingEndDate'] ?? $workspace['projectEndDate'];
		if ($startRaw !== null) {
			$start = new \DateTimeImmutable($startRaw);
			if ($date < $start) {
				return false;
			}
		}
		if ($endRaw !== null) {
			$end = new \DateTimeImmutable($endRaw);
			if ($date > $end) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The project-window rejection carries a `fields` map so the client can pin
	 * the inline error to the bookingDate control and offer a recovery link —
	 * a toast alone left users searching for the project-period setting.
	 */
	private function projectWindowException(array $workspace): ValidationException
	{
		if (($workspace['billingStartDate'] ?? null) !== null || ($workspace['billingEndDate'] ?? null) !== null) {
			return new ValidationException(
				'bookingDate must lie inside the billing period.',
				['bookingDate' => 'Pick a date inside the billing period, or adjust the billing period in workspace settings.'],
			);
		}
		return new ValidationException(
			'bookingDate must lie inside the project date window.',
			['bookingDate' => 'Pick a date inside the project period, or extend the project period in workspace settings.'],
		);
	}

	private function ensureCategoryMatchesDirection(array $category, string $direction): void
	{
		if (($category['type'] ?? '') !== $direction) {
			throw new \InvalidArgumentException('Category direction does not match transaction direction.');
		}
		if (!($category['isActive'] ?? true)) {
			throw new \InvalidArgumentException('Category is deactivated.');
		}
	}

	private function resolveBookingStatusId(array $workspace, ?array $bookingStatus): ?int
	{
		if ($bookingStatus === null) {
			return null;
		}
		if (($workspace['type'] ?? null) !== WorkspaceService::TYPE_PROJECT) {
			throw new \InvalidArgumentException('Booking statuses are available only in project workspaces.');
		}
		return (int)$bookingStatus['id'];
	}

	/**
	 * @return array{basis:string, net:?int, vat:?int, gross:?int, vatRateBp:?int}
	 */
	private function resolveTaxFields(array $payload, array $workspace, int $amount, string $direction): array
	{
		$taxModeEnabled = (bool)($workspace['taxModeEnabled'] ?? false);
		$basis = strtolower((string)($payload['entryAmountBasis'] ?? self::BASIS_SIMPLE));
		if (!in_array($basis, self::BASES, true)) {
			throw new \InvalidArgumentException('entryAmountBasis must be simple, net, or gross.');
		}

		// Reject tax payload on a non-tax workspace (§13.7).
		if (!$taxModeEnabled) {
			$forbiddenSet = false;
			foreach (['vatRateBp', 'vatAmountMinor', 'netAmountMinor', 'grossAmountMinor'] as $forbidden) {
				if (isset($payload[$forbidden]) && $payload[$forbidden] !== '' && $payload[$forbidden] !== null) {
					$forbiddenSet = true;
				}
			}
			if ($basis !== self::BASIS_SIMPLE) {
				$forbiddenSet = true;
			}
			if ($forbiddenSet) {
				throw new \InvalidArgumentException('Tax fields are not accepted because tax mode is disabled for this workspace.');
			}
			return ['basis' => self::BASIS_SIMPLE, 'net' => null, 'vat' => null, 'gross' => null, 'vatRateBp' => null];
		}

		// Tax mode enabled.
		if ($basis === self::BASIS_SIMPLE) {
			return ['basis' => self::BASIS_SIMPLE, 'net' => null, 'vat' => null, 'gross' => null, 'vatRateBp' => null];
		}

		$rateRaw = $payload['vatRateBp'] ?? ($workspace['defaultVatRateBp'] ?? null);
		if ($rateRaw === '' || $rateRaw === null) {
			throw new \InvalidArgumentException('vatRateBp is required when entryAmountBasis is net or gross.');
		}
		if (!is_int($rateRaw) && !ctype_digit((string)$rateRaw)) {
			throw new \InvalidArgumentException('vatRateBp must be an integer (basis points).');
		}
		$rate = (int)$rateRaw;
		$converted = $this->money->convertTax($amount, $rate, $basis);
		return [
			'basis' => $basis,
			'net' => $converted['net'],
			'vat' => $converted['vat'],
			'gross' => $converted['gross'],
			'vatRateBp' => $rate,
		];
	}

	protected function monthIsClosed(int $workspaceId, string $yearMonth): bool
	{
		if (!preg_match('/^\d{4}-\d{2}$/', $yearMonth)) {
			return false;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'count'))
			->from('bc_monthly_snapshots')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('year_month', $qb->createNamedParameter($yearMonth)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return (int)($row['count'] ?? 0) > 0;
	}

	/**
	 * True when the row exists inside this workspace. Table names are internal
	 * constants only, never request data.
	 */
	private function rowBelongsToWorkspace(string $table, int $id, int $workspaceId): bool
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'count'))
			->from($table)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return (int)($row['count'] ?? 0) > 0;
	}

	public function hasLivePlannedForRecurringDate(int $workspaceId, int $recurringRuleId, string $bookingDate): bool
	{
		return $this->hasLiveOccurrenceForRecurringDate($workspaceId, $recurringRuleId, $bookingDate, true);
	}

	/**
	 * Any live (non-deleted) ledger row for this rule+date, planned or real.
	 * Used as the idempotency key for recurring generation (issue #18).
	 */
	public function hasLiveOccurrenceForRecurringDate(
		int $workspaceId,
		int $recurringRuleId,
		string $bookingDate,
		?bool $plannedOnly = null,
	): bool {
		if ($recurringRuleId < 1 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $bookingDate)) {
			return false;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'count'))
			->from('bc_transactions')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('recurring_rule_id', $qb->createNamedParameter($recurringRuleId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('booking_date', $qb->createNamedParameter($bookingDate)))
			->andWhere($qb->expr()->isNull('deleted_at'));
		if ($plannedOnly === true) {
			$qb->andWhere($qb->expr()->eq('is_planned', $qb->createNamedParameter(true, \PDO::PARAM_BOOL)));
		} elseif ($plannedOnly === false) {
			$qb->andWhere($qb->expr()->eq('is_planned', $qb->createNamedParameter(false, \PDO::PARAM_BOOL)));
		}
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return (int)($row['count'] ?? 0) > 0;
	}

	/**
	 * Turn a planned recurring placeholder into a real booking (same row).
	 * Idempotent: returns null when no live planned row exists for that key.
	 *
	 * @return array<string,mixed>|null hydrated transaction, or null when nothing to promote
	 */
	public function promotePlannedRecurringOccurrence(
		int $workspaceId,
		string $userId,
		int $recurringRuleId,
		string $bookingDate,
		string $currencyCode,
	): ?array {
		$this->access->ensureMinimumRole($workspaceId, $userId, AccessControlService::ROLE_CONTRIBUTOR);
		if ($recurringRuleId < 1 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $bookingDate)) {
			return null;
		}
		$ym = substr($bookingDate, 0, 7);
		if ($this->monthIsClosed($workspaceId, $ym)) {
			throw new \InvalidArgumentException('Month is closed. Reopen it before confirming planned entries.');
		}

		$id = 0;
		$this->db->beginTransaction();
		try {
			WorkspaceRowLock::acquire($this->db, $workspaceId);
			if ($this->monthIsClosed($workspaceId, $ym)) {
				throw new \InvalidArgumentException('Month is closed. Reopen it before confirming planned entries.');
			}
			if ($this->hasLiveOccurrenceForRecurringDate($workspaceId, $recurringRuleId, $bookingDate, false)) {
				// Real booking already present — drop the planned twin if any, keep the real.
				$qbDel = $this->db->getQueryBuilder();
				$qbDel->update('bc_transactions')
					->set('deleted_at', $qbDel->createNamedParameter($this->utcNow()))
					->set('updated_by', $qbDel->createNamedParameter($userId))
					->set('updated_at', $qbDel->createNamedParameter($this->utcNow()))
					->where($qbDel->expr()->eq('workspace_id', $qbDel->createNamedParameter($workspaceId, \PDO::PARAM_INT)))
					->andWhere($qbDel->expr()->eq('recurring_rule_id', $qbDel->createNamedParameter($recurringRuleId, \PDO::PARAM_INT)))
					->andWhere($qbDel->expr()->eq('booking_date', $qbDel->createNamedParameter($bookingDate)))
					->andWhere($qbDel->expr()->eq('is_planned', $qbDel->createNamedParameter(true, \PDO::PARAM_BOOL)))
					->andWhere($qbDel->expr()->isNull('deleted_at'));
				$qbDel->executeStatement();
				$this->db->commit();
				return null;
			}

			$qb = $this->db->getQueryBuilder();
			$qb->select('id', 'version')
				->from('bc_transactions')
				->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)))
				->andWhere($qb->expr()->eq('recurring_rule_id', $qb->createNamedParameter($recurringRuleId, \PDO::PARAM_INT)))
				->andWhere($qb->expr()->eq('booking_date', $qb->createNamedParameter($bookingDate)))
				->andWhere($qb->expr()->eq('is_planned', $qb->createNamedParameter(true, \PDO::PARAM_BOOL)))
				->andWhere($qb->expr()->isNull('deleted_at'))
				->orderBy('id', 'ASC')
				->setMaxResults(1)
				->forUpdate();
			$result = $qb->executeQuery();
			$row = $result->fetch();
			$result->closeCursor();
			if ($row === false) {
				$this->db->commit();
				return null;
			}
			$id = (int)$row['id'];
			$version = (int)$row['version'];
			$now = $this->utcNow();
			$uq = $this->db->getQueryBuilder();
			$uq->update('bc_transactions')
				->set('is_planned', $uq->createNamedParameter(false, \PDO::PARAM_BOOL))
				->set('version', $uq->createNamedParameter($version + 1, \PDO::PARAM_INT))
				->set('updated_by', $uq->createNamedParameter($userId))
				->set('updated_at', $uq->createNamedParameter($now))
				->where($uq->expr()->eq('id', $uq->createNamedParameter($id, \PDO::PARAM_INT)))
				->andWhere($uq->expr()->eq('version', $uq->createNamedParameter($version, \PDO::PARAM_INT)))
				->andWhere($uq->expr()->isNull('deleted_at'));
			$affected = $uq->executeStatement();
			if ($affected !== 1) {
				throw new \RuntimeException('Concurrent update while confirming planned entry.');
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			throw $e;
		}

		$this->audit->record($userId, 'transaction_planned_confirmed', 'transaction', (string)$id, [
			'recurringRuleId' => $recurringRuleId,
			'bookingDate' => $bookingDate,
		], $workspaceId);

		return $this->loadHydrated($id, $currencyCode);
	}

	public function isMonthClosed(int $workspaceId, string $yearMonth): bool
	{
		return $this->monthIsClosed($workspaceId, $yearMonth);
	}

	public function hasLivePlannedForBudget(int $workspaceId, int $budgetId): bool
	{
		if ($budgetId < 1) {
			return false;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'count'))
			->from('bc_transactions')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('budget_id', $qb->createNamedParameter($budgetId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('is_planned', $qb->createNamedParameter(true, \PDO::PARAM_BOOL)))
			->andWhere($qb->expr()->isNull('deleted_at'));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return (int)($row['count'] ?? 0) > 0;
	}

	private function normaliseDirection(string $direction): string
	{
		$direction = strtolower(trim($direction));
		if (!in_array($direction, self::DIRECTIONS, true)) {
			throw new \InvalidArgumentException('direction must be income or expense.');
		}
		return $direction;
	}

	private function resolveTitle(string $title, array $category): string
	{
		$title = trim($title);
		if ($title === '') {
			$fallback = trim((string)($category['name'] ?? ''));
			if ($fallback === '') {
				throw new \InvalidArgumentException('title is required when the category has no name.');
			}
			$title = $fallback;
		}
		if (mb_strlen($title) > 180) {
			throw new \InvalidArgumentException('title must be 180 characters or fewer.');
		}
		return $title;
	}

	private function loadCategoryName(int $categoryId): string
	{
		if ($categoryId < 1) {
			return '';
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('name')
			->from('bc_categories')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($categoryId, \PDO::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? '' : trim((string)$row['name']);
	}

	private function normaliseTitle(string $title): string
	{
		$title = trim($title);
		if ($title === '') {
			throw new \InvalidArgumentException('title is required.');
		}
		if (mb_strlen($title) > 180) {
			throw new \InvalidArgumentException('title must be 180 characters or fewer.');
		}
		return $title;
	}

	private function normaliseNotes(mixed $notes): ?string
	{
		if ($notes === null) {
			return null;
		}
		$notes = trim((string)$notes);
		if ($notes === '') {
			return null;
		}
		if (mb_strlen($notes) > 4000) {
			throw new \InvalidArgumentException('notes must be 4000 characters or fewer.');
		}
		return $notes;
	}

	private function normaliseExternalRef(mixed $value): ?string
	{
		if ($value === null) {
			return null;
		}
		$value = trim((string)$value);
		if ($value === '') {
			return null;
		}
		if (mb_strlen($value) > 128) {
			throw new \InvalidArgumentException('externalRef must be 128 characters or fewer.');
		}
		return $value;
	}

	private function parseIsoDate(string $value, string $field): \DateTimeImmutable
	{
		$value = trim($value);
		if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
			throw new \InvalidArgumentException($field . ' must be in YYYY-MM-DD format.');
		}
		// DateTimeImmutable silently normalises impossible dates (2026-02-30 →
		// 2026-03-02); only checkdate rejects them outright.
		if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
			throw new \InvalidArgumentException($field . ' is not a valid date.');
		}
		return (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->setTime(0, 0);
	}

	private function utcNow(): string
	{
		return $this->timeFactory->getDateTime('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
	}
}
