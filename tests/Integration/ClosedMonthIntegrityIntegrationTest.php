<?php

declare(strict_types=1);

namespace OCA\BudgetCheck\Tests\Integration;

use OCA\BudgetCheck\AppInfo\Application;
use OCA\BudgetCheck\Exception\AccessDeniedException;
use OCA\BudgetCheck\Service\AccessControlService;
use OCA\BudgetCheck\Service\BudgetService;
use OCA\BudgetCheck\Service\CategoryService;
use OCA\BudgetCheck\Service\RecurringRuleService;
use OCA\BudgetCheck\Service\SavingsTargetService;
use OCA\BudgetCheck\Service\SnapshotService;
use OCA\BudgetCheck\Service\TransactionService;
use OCA\BudgetCheck\Service\WorkspaceDeletionService;
use OCA\BudgetCheck\Service\WorkspaceService;
use OCP\IConfig;
use OCP\IUserManager;
use Test\TestCase;

/**
 * A closed month is immutable evidence: every write that can change its
 * snapshot-hashed figures must be refused until a manager reopens it.
 *
 * Complements ClosedMonthWriteLockTest (transactions/budgets) with the paths
 * that previously slipped through: tax mode, savings target, workspace
 * savings defaults, budget defaults and category accounting flags.
 */
final class ClosedMonthIntegrityIntegrationTest extends TestCase
{
	private const OWNER = 'bc_closed_owner';
	private const PASSWORD = 'bc-closed-pass-8kQ!';
	private const MONTH = '2026-06';

	private ?string $prevAppAdmins = null;
	private ?int $workspaceId = null;

	/** @var list<array{id:int,name:string}> */
	private array $extraWorkspaces = [];

	protected function setUp(): void
	{
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped (run inside Docker).');
		}
		/** @var IConfig $config */
		$config = \OC::$server->get(IConfig::class);
		$this->prevAppAdmins = $config->getAppValue(Application::APP_ID, AccessControlService::KEY_APP_ADMINS, '[]');
		$admins = json_decode($this->prevAppAdmins, true);
		$admins = is_array($admins) ? $admins : [];
		if (!in_array(self::OWNER, $admins, true)) {
			$admins[] = self::OWNER;
		}
		$config->setAppValue(Application::APP_ID, AccessControlService::KEY_APP_ADMINS, json_encode($admins, JSON_THROW_ON_ERROR));

		/** @var IUserManager $users */
		$users = \OC::$server->get(IUserManager::class);
		if ($users->userExists(self::OWNER)) {
			$users->get(self::OWNER)?->delete();
		}
		$users->createUser(self::OWNER, self::PASSWORD);
	}

	protected function tearDown(): void
	{
		if (isset(\OC::$server)) {
			/** @var WorkspaceDeletionService $deletion */
			$deletion = \OC::$server->get(WorkspaceDeletionService::class);
			$targets = $this->extraWorkspaces;
			if ($this->workspaceId !== null) {
				array_unshift($targets, ['id' => $this->workspaceId, 'name' => 'Closed IT']);
			}
			foreach ($targets as $target) {
				try {
					$deletion->deleteWorkspace($target['id'], self::OWNER, $target['name']);
				} catch (\Throwable) {
					// best-effort cleanup
				}
			}
			\OC::$server->get(IUserManager::class)->get(self::OWNER)?->delete();
			if ($this->prevAppAdmins !== null) {
				\OC::$server->get(IConfig::class)->setAppValue(
					Application::APP_ID,
					AccessControlService::KEY_APP_ADMINS,
					$this->prevAppAdmins,
				);
			}
		}
		parent::tearDown();
	}

	private function household(): array
	{
		/** @var WorkspaceService $workspaces */
		$workspaces = \OC::$server->get(WorkspaceService::class);
		$ws = $workspaces->createWorkspace(self::OWNER, [
			'name' => 'Closed IT',
			'type' => 'household',
			'currencyCode' => 'EUR',
			'primaryPlanningYear' => 2026,
		]);
		$this->workspaceId = (int)$ws['id'];
		return $ws;
	}

	private function category(int $workspaceId): array
	{
		/** @var CategoryService $categories */
		$categories = \OC::$server->get(CategoryService::class);
		return $categories->create($workspaceId, self::OWNER, ['name' => 'Groceries', 'type' => 'expense']);
	}

	private function expectClosed(callable $fn): void
	{
		try {
			$fn();
			$this->fail('expected a closed-month rejection');
		} catch (\InvalidArgumentException $e) {
			self::assertStringContainsStringIgnoringCase('closed', $e->getMessage());
		}
	}

	public function testForeignRuleAndBudgetIdsAreRejected(): void
	{
		$wsA = $this->household();
		$catA = $this->category((int)$wsA['id']);
		/** @var WorkspaceService $workspaces */
		$workspaces = \OC::$server->get(WorkspaceService::class);
		$wsB = $workspaces->createWorkspace(self::OWNER, [
			'name' => 'Closed IT B',
			'type' => 'household',
			'currencyCode' => 'EUR',
			'primaryPlanningYear' => 2026,
		]);
		$this->extraWorkspaces[] = ['id' => (int)$wsB['id'], 'name' => 'Closed IT B'];
		$catB = $this->category((int)$wsB['id']);

		/** @var RecurringRuleService $recurring */
		$recurring = \OC::$server->get(RecurringRuleService::class);
		$rule = $recurring->create((int)$wsB['id'], self::OWNER, [
			'direction' => 'expense',
			'title' => 'Rent B',
			'amountMinor' => 1000,
			'frequency' => 'monthly',
			'intervalCount' => 1,
			'startDate' => '2026-01-01',
		], $wsB, $catB);
		/** @var BudgetService $budgets */
		$budgets = \OC::$server->get(BudgetService::class);
		$budgets->bulkUpsert((int)$wsB['id'], self::OWNER, '2026-06', [
			['categoryId' => (int)$catB['id'], 'plannedMinor' => 1000],
		], $wsB);
		$qb = \OC::$server->get(\OCP\IDBConnection::class)->getQueryBuilder();
		$qb->select('id')->from('bc_budgets')
			->where($qb->expr()->eq('workspace_id', $qb->createNamedParameter((int)$wsB['id'], \PDO::PARAM_INT)));
		$res = $qb->executeQuery();
		$budgetId = (int)($res->fetch()['id'] ?? 0);
		$res->closeCursor();
		self::assertGreaterThan(0, $budgetId);

		/** @var TransactionService $transactions */
		$transactions = \OC::$server->get(TransactionService::class);
		foreach ([['recurringRuleId' => (int)$rule['id']], ['budgetId' => $budgetId]] as $foreign) {
			try {
				$transactions->create((int)$wsA['id'], self::OWNER, array_merge([
					'direction' => 'expense',
					'amountMinor' => 100,
					'bookingDate' => '2026-06-10',
					'categoryId' => (int)$catA['id'],
					'isPlanned' => true,
					'title' => 'probe',
				], $foreign), $wsA, $catA);
				$this->fail('expected a foreign reference to be rejected: ' . json_encode($foreign));
			} catch (AccessDeniedException) {
				self::assertTrue(true);
			}
		}
	}

	public function testEveryHashedWritePathRefusesAClosedMonth(): void
	{
		$ws = $this->household();
		$wsId = (int)$ws['id'];
		$cat = $this->category($wsId);
		/** @var SnapshotService $snapshots */
		$snapshots = \OC::$server->get(SnapshotService::class);
		$snapshots->close($wsId, self::OWNER, self::MONTH);
		self::assertTrue($snapshots->isMonthClosed($wsId, self::MONTH));

		/** @var SavingsTargetService $savings */
		$savings = \OC::$server->get(SavingsTargetService::class);
		$this->expectClosed(fn () => $savings->save($wsId, self::OWNER, [
			'yearMonth' => self::MONTH,
			'targetMode' => 'absolute',
			'targetMinor' => 500000,
		], 'EUR'));

		/** @var WorkspaceService $workspaces */
		$workspaces = \OC::$server->get(WorkspaceService::class);
		$this->expectClosed(fn () => $workspaces->updateTaxMode($wsId, self::OWNER, [
			'taxModeEnabled' => true,
			'taxBudgetBasis' => 'net',
		]));
		$this->expectClosed(fn () => $workspaces->updateWorkspace($wsId, self::OWNER, [
			'defaultSavingsTargetMode' => 'absolute',
			'defaultSavingsTargetMinor' => 100000,
		]));

		/** @var CategoryService $categories */
		$categories = \OC::$server->get(CategoryService::class);
		$this->expectClosed(fn () => $categories->update((int)$cat['id'], self::OWNER, [
			'isSavingsTransfer' => true,
		]));

		/** @var BudgetService $budgets */
		$budgets = \OC::$server->get(BudgetService::class);
		$this->expectClosed(fn () => $budgets->bulkUpsertDefaults($wsId, self::OWNER, [
			['categoryId' => (int)$cat['id'], 'plannedMinor' => 10000],
		], $ws));

		// Reopen restores editing: the guard is a lock, not a dead end.
		$snapshots->reopen($wsId, self::OWNER, self::MONTH);
		self::assertFalse($snapshots->isMonthClosed($wsId, self::MONTH));
		$updated = $workspaces->updateTaxMode($wsId, self::OWNER, [
			'taxModeEnabled' => true,
			'taxBudgetBasis' => 'net',
		]);
		self::assertTrue((bool)$updated['taxModeEnabled']);
	}
}
