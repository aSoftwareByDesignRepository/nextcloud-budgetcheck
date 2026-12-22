<?php

declare(strict_types=1);

namespace OCA\BudgetCheck\Tests\Unit\Controller;

use OCA\BudgetCheck\Controller\MobileApiController;
use OCA\BudgetCheck\Exception\AccessDeniedException;
use OCA\BudgetCheck\Service\FireService;
use OCA\BudgetCheck\Service\AccessControlService;
use OCA\BudgetCheck\Service\BookingStatusService;
use OCA\BudgetCheck\Service\CategoryService;
use OCA\BudgetCheck\Service\MobileIdempotencyService;
use OCA\BudgetCheck\Service\RateLimitService;
use OCA\BudgetCheck\Service\RecurringRuleService;
use OCA\BudgetCheck\Service\SummaryService;
use OCA\BudgetCheck\Service\TransactionAttachmentService;
use OCA\BudgetCheck\Service\TransactionExportService;
use OCA\BudgetCheck\Service\TransactionService;
use OCA\BudgetCheck\Service\WorkspaceService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Authentication\Token\IProvider;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Behavioral gates: free bootstrap (no license) and cookie-only mutations → JSON 403.
 */
final class MobileApiControllerBehaviorTest extends TestCase
{
	/** @var IRequest&MockObject */
	private IRequest $request;
	/** @var AccessControlService&MockObject */
	private AccessControlService $access;
	/** @var IUserSession&MockObject */
	private IUserSession $userSession;
	/** @var IUserManager&MockObject */
	private IUserManager $userManager;
	/** @var TransactionService&MockObject */
	private TransactionService $transactions;
	/** @var TransactionExportService&MockObject */
	private TransactionExportService $transactionExport;

	private MobileApiController $controller;

	protected function setUp(): void
	{
		parent::setUp();
		$this->request = $this->createMock(IRequest::class);
		$this->access = $this->createMock(AccessControlService::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->transactions = $this->createMock(TransactionService::class);
		$this->transactionExport = $this->createMock(TransactionExportService::class);

		$alice = $this->createMock(IUser::class);
		$alice->method('getUID')->willReturn('alice');
		$alice->method('getDisplayName')->willReturn('Alice');
		$this->userSession->method('getUser')->willReturn($alice);
		$this->userManager->method('checkPassword')->willReturnCallback(
			static function (string $login, string $pass) use ($alice) {
				if ($login === 'alice' && $pass === 'app-password') {
					return $alice;
				}
				return false;
			}
		);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s): string => $s);

		$this->controller = new MobileApiController(
			$this->request,
			$this->userSession,
			$this->userManager,
			$this->createMock(IProvider::class),
			$this->access,
			$this->createMock(WorkspaceService::class),
			$this->createMock(\OCA\BudgetCheck\Service\WorkspaceDeletionService::class),
			$this->createMock(CategoryService::class),
			$this->transactions,
			$this->createMock(BookingStatusService::class),
			$this->createMock(SummaryService::class),
			$this->createMock(RecurringRuleService::class),
			$this->createMock(MobileIdempotencyService::class),
			$this->createMock(RateLimitService::class),
			$this->createMock(TransactionAttachmentService::class),
			$this->transactionExport,
			$l10n,
			$this->createMock(LoggerInterface::class),
		);
	}

	public function testBootstrapIsFreeWithoutLicenseFields(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');
		$user = $this->createMock(IUser::class);
		$user->method('getDisplayName')->willReturn('Alice');
		$this->userSession->method('getUser')->willReturn($user);

		$response = $this->controller->bootstrap();
		self::assertInstanceOf(JSONResponse::class, $response);
		self::assertSame(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		self::assertTrue($data['ok']);
		self::assertArrayHasKey('companion', $data);
		self::assertArrayHasKey('capabilities', $data);
		self::assertArrayNotHasKey('license', $data);
		self::assertArrayNotHasKey('licensed', $data);
		self::assertArrayNotHasKey('seats', $data);
		self::assertArrayNotHasKey('bdc2', $data);
		self::assertSame('alice', $data['user']['uid']);
		self::assertTrue($data['capabilities']['offlineCreate']);
		self::assertArrayNotHasKey('push', $data['capabilities']);
		self::assertArrayHasKey('canCreateWorkspace', $data['capabilities']);
	}

	public function testCreateWorkspaceRequiresAppAdminForStandard(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');
		$this->access->method('normalisePrivacyMode')->willReturn('standard');
		$this->access->method('canCreateWorkspace')->with('alice', 'standard')->willReturn(false);
		$this->request->method('getHeader')->willReturnCallback(
			static function (string $name): string {
				if (strcasecmp($name, 'Authorization') === 0) {
					return 'Basic ' . base64_encode('alice:app-password');
				}
				return '';
			}
		);
		$this->request->method('getParam')->willReturn(null);
		$this->request->method('getParams')->willReturn(['name' => 'Nope', 'type' => 'household']);

		$workspaces = $this->createMock(WorkspaceService::class);
		$workspaces->expects(self::never())->method('createWorkspace');
		$l10n = $this->createMock(IL10N::class);
		$controller = new MobileApiController(
			$this->request,
			$this->userSession,
			$this->userManager,
			$this->createMock(IProvider::class),
			$this->access,
			$workspaces,
			$this->createMock(\OCA\BudgetCheck\Service\WorkspaceDeletionService::class),
			$this->createMock(CategoryService::class),
			$this->transactions,
			$this->createMock(BookingStatusService::class),
			$this->createMock(SummaryService::class),
			$this->createMock(RecurringRuleService::class),
			$this->createMock(MobileIdempotencyService::class),
			$this->createMock(RateLimitService::class),
			$this->createMock(TransactionAttachmentService::class),
			$this->createMock(\OCA\BudgetCheck\Service\TransactionExportService::class),
			$l10n,
			$this->createMock(LoggerInterface::class),
		);

		$response = $controller->createWorkspace();
		self::assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		self::assertSame('FORBIDDEN', $response->getData()['error']['code']);
	}

	public function testCreatePrivateWorkspaceAllowedWhenDoorPasser(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');
		$this->access->method('normalisePrivacyMode')->willReturn('private');
		$this->access->method('canCreateWorkspace')->willReturnCallback(
			static fn (string $uid, string $mode): bool => $uid === 'alice' && $mode === 'private'
		);
		$this->access->method('canCreateAnyWorkspace')->with('alice')->willReturn(true);
		$this->request->method('getHeader')->willReturnCallback(
			static function (string $name): string {
				if (strcasecmp($name, 'Authorization') === 0) {
					return 'Basic ' . base64_encode('alice:app-password');
				}
				return '';
			}
		);
		$this->request->method('getParam')->willReturn(null);
		$this->request->method('getParams')->willReturn([
			'name' => 'Home',
			'type' => 'household',
			'privacyMode' => 'private',
			'primaryPlanningYear' => 2026,
		]);

		$workspaces = $this->createMock(WorkspaceService::class);
		$workspaces->expects(self::once())
			->method('createWorkspace')
			->with('alice', self::callback(static function (array $payload): bool {
				return ($payload['privacyMode'] ?? null) === 'private';
			}))
			->willReturn([
				'id' => 9,
				'name' => 'Home',
				'type' => 'household',
				'privacyMode' => 'private',
				'role' => 'manager',
				'currencyCode' => 'EUR',
				'currencyDecimals' => 2,
				'timezone' => 'Europe/Berlin',
			]);
		$rate = $this->createMock(RateLimitService::class);
		$rate->expects(self::once())->method('assertAllowed');
		$l10n = $this->createMock(IL10N::class);
		$controller = new MobileApiController(
			$this->request,
			$this->userSession,
			$this->userManager,
			$this->createMock(IProvider::class),
			$this->access,
			$workspaces,
			$this->createMock(\OCA\BudgetCheck\Service\WorkspaceDeletionService::class),
			$this->createMock(CategoryService::class),
			$this->transactions,
			$this->createMock(BookingStatusService::class),
			$this->createMock(SummaryService::class),
			$this->createMock(RecurringRuleService::class),
			$this->createMock(MobileIdempotencyService::class),
			$rate,
			$this->createMock(TransactionAttachmentService::class),
			$this->createMock(\OCA\BudgetCheck\Service\TransactionExportService::class),
			$l10n,
			$this->createMock(LoggerInterface::class),
		);

		$response = $controller->createWorkspace();
		self::assertSame(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		self::assertTrue($data['ok']);
		self::assertSame('private', $data['workspace']['privacyMode']);
	}

	public function testUpdateWorkspacePrivacyMode(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');
		$this->access->method('normalisePrivacyMode')->willReturn('private');
		$this->access->method('favoriteWorkspaceIds')->with('alice')->willReturn([9]);
		$this->request->method('getHeader')->willReturnCallback(
			static function (string $name): string {
				if (strcasecmp($name, 'Authorization') === 0) {
					return 'Basic ' . base64_encode('alice:app-password');
				}
				return '';
			}
		);
		$this->request->method('getParam')->willReturn(null);
		$this->request->method('getParams')->willReturn([
			'privacyMode' => 'private',
		]);

		$workspaces = $this->createMock(WorkspaceService::class);
		$workspaces->expects(self::once())
			->method('updateWorkspace')
			->with(9, 'alice', self::callback(static function (array $payload): bool {
				return ($payload['privacyMode'] ?? null) === 'private'
					&& count($payload) === 1;
			}))
			->willReturn([
				'id' => 9,
				'name' => 'Home',
				'type' => 'household',
				'privacyMode' => 'private',
				'role' => 'manager',
				'currencyCode' => 'EUR',
				'currencyDecimals' => 2,
				'timezone' => 'Europe/Berlin',
				'capabilities' => [
					'canManagePrivacy' => true,
					'canAssignGroups' => false,
				],
			]);
		$rate = $this->createMock(RateLimitService::class);
		$rate->expects(self::once())->method('assertAllowed');
		$l10n = $this->createMock(IL10N::class);
		$controller = new MobileApiController(
			$this->request,
			$this->userSession,
			$this->userManager,
			$this->createMock(IProvider::class),
			$this->access,
			$workspaces,
			$this->createMock(\OCA\BudgetCheck\Service\WorkspaceDeletionService::class),
			$this->createMock(CategoryService::class),
			$this->transactions,
			$this->createMock(BookingStatusService::class),
			$this->createMock(SummaryService::class),
			$this->createMock(RecurringRuleService::class),
			$this->createMock(MobileIdempotencyService::class),
			$rate,
			$this->createMock(TransactionAttachmentService::class),
			$this->createMock(\OCA\BudgetCheck\Service\TransactionExportService::class),
			$l10n,
			$this->createMock(LoggerInterface::class),
		);

		$response = $controller->updateWorkspace(9);
		self::assertSame(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		self::assertTrue($data['ok']);
		self::assertSame('private', $data['workspace']['privacyMode']);
		self::assertTrue($data['workspace']['isFavorite']);
		self::assertTrue($data['workspace']['capabilities']['canManagePrivacy']);
		self::assertFalse($data['workspace']['capabilities']['canAssignGroups']);
	}

	/** Tracker NN-FT-03: mobile fire-summary is member-gated, capability dynamic. */
	public function testFireSummaryReturnsServerSummaryForMember(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');
		$workspaces = $this->createMock(WorkspaceService::class);
		$workspaces->method('getForUser')->willReturn(['id' => 9, 'type' => 'household']);
		$fire = $this->createMock(FireService::class);
		$fire->method('summary')->with(9, 'alice')->willReturn(['enabled' => true, 'history' => []]);
		$controller = $this->controllerWithFire($workspaces, $fire);

		$response = $controller->fireSummary(9);
		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertTrue($response->getData()['fire']['enabled']);
	}

	public function testFireSummaryDeniedForNonMemberNeverCallsService(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');
		$workspaces = $this->createMock(WorkspaceService::class);
		$workspaces->method('getForUser')->willThrowException(new AccessDeniedException());
		$fire = $this->createMock(FireService::class);
		$fire->expects(self::never())->method('summary');
		$controller = $this->controllerWithFire($workspaces, $fire);

		$response = $controller->fireSummary(9);
		self::assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	public function testBootstrapFireSummaryCapabilityFollowsWiring(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');
		$workspaces = $this->createMock(WorkspaceService::class);

		$unwired = $this->controller->bootstrap();
		self::assertFalse($unwired->getData()['capabilities']['fireSummary']);

		$wired = $this->controllerWithFire($workspaces, $this->createMock(FireService::class))->bootstrap();
		self::assertTrue($wired->getData()['capabilities']['fireSummary']);
	}

	public function testUpdateWorkspaceForwardsFireInvestedMinorOnly(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');
		$this->access->method('favoriteWorkspaceIds')->with('alice')->willReturn([]);
		$this->request->method('getHeader')->willReturnCallback(
			static function (string $name): string {
				if (strcasecmp($name, 'Authorization') === 0) {
					return 'Basic ' . base64_encode('alice:app-password');
				}
				return '';
			}
		);
		$this->request->method('getParam')->willReturn(null);
		$this->request->method('getParams')->willReturn(['fireInvestedMinor' => 26_000_000]);

		$workspaces = $this->createMock(WorkspaceService::class);
		$workspaces->expects(self::once())
			->method('updateWorkspace')
			->with(9, 'alice', self::callback(static function (array $payload): bool {
				return ($payload['fireInvestedMinor'] ?? null) === 26_000_000
					&& count($payload) === 1;
			}))
			->willReturn([
				'id' => 9,
				'name' => 'Home',
				'type' => 'household',
				'privacyMode' => 'standard',
				'role' => 'manager',
				'currencyCode' => 'EUR',
				'currencyDecimals' => 2,
				'timezone' => 'Europe/Berlin',
				'capabilities' => [
					'canManagePrivacy' => false,
					'canAssignGroups' => false,
				],
			]);
		$controller = $this->controllerWithFire($workspaces, $this->createMock(FireService::class));

		$response = $controller->updateWorkspace(9);
		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertTrue($response->getData()['ok']);
	}

	private function controllerWithFire(WorkspaceService $workspaces, FireService $fire): MobileApiController
	{
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s): string => $s);
		return new MobileApiController(
			$this->request,
			$this->userSession,
			$this->userManager,
			$this->createMock(IProvider::class),
			$this->access,
			$workspaces,
			$this->createMock(\OCA\BudgetCheck\Service\WorkspaceDeletionService::class),
			$this->createMock(CategoryService::class),
			$this->transactions,
			$this->createMock(BookingStatusService::class),
			$this->createMock(SummaryService::class),
			$this->createMock(RecurringRuleService::class),
			$this->createMock(MobileIdempotencyService::class),
			$this->createMock(RateLimitService::class),
			$this->createMock(TransactionAttachmentService::class),
			$this->createMock(TransactionExportService::class),
			$l10n,
			$this->createMock(LoggerInterface::class),
			fire: $fire,
		);
	}

	public function testDeleteWorkspaceRequiresConfirmNameAndCallsDeletionService(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');
		$this->request->method('getHeader')->willReturnCallback(
			static function (string $name): string {
				if (strcasecmp($name, 'Authorization') === 0) {
					return 'Basic ' . base64_encode('alice:app-password');
				}
				return '';
			}
		);
		$this->request->method('getParam')->willReturn(null);
		$this->request->method('getParams')->willReturn(['confirmName' => 'Alpha']);

		$deletion = $this->createMock(\OCA\BudgetCheck\Service\WorkspaceDeletionService::class);
		$deletion->expects(self::once())
			->method('deleteWorkspace')
			->with(9, 'alice', 'Alpha')
			->willReturn([
				'deleted' => true,
				'id' => 9,
				'name' => 'Alpha',
				'type' => 'project',
				'impact' => [],
			]);
		$rate = $this->createMock(RateLimitService::class);
		$rate->expects(self::once())->method('assertAllowed')
			->with('alice', 'workspace_delete', 5, 3600);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s): string => $s);

		$controller = new MobileApiController(
			$this->request,
			$this->userSession,
			$this->userManager,
			$this->createMock(IProvider::class),
			$this->access,
			$this->createMock(WorkspaceService::class),
			$deletion,
			$this->createMock(CategoryService::class),
			$this->transactions,
			$this->createMock(BookingStatusService::class),
			$this->createMock(SummaryService::class),
			$this->createMock(RecurringRuleService::class),
			$this->createMock(MobileIdempotencyService::class),
			$rate,
			$this->createMock(TransactionAttachmentService::class),
			$this->createMock(\OCA\BudgetCheck\Service\TransactionExportService::class),
			$l10n,
			$this->createMock(LoggerInterface::class),
		);

		$response = $controller->deleteWorkspace(9);
		self::assertSame(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		self::assertTrue($data['ok']);
		self::assertTrue($data['deleted']);
		self::assertSame(9, $data['id']);
		self::assertSame('Alpha', $data['name']);
	}

	public function testUpdateWorkspaceRejectsEmptyPatch(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');
		$this->request->method('getHeader')->willReturnCallback(
			static function (string $name): string {
				if (strcasecmp($name, 'Authorization') === 0) {
					return 'Basic ' . base64_encode('alice:app-password');
				}
				return '';
			}
		);
		$this->request->method('getParam')->willReturn(null);
		$this->request->method('getParams')->willReturn([
			'name' => 'ignored',
		]);
		$workspaces = $this->createMock(WorkspaceService::class);
		$workspaces->expects(self::never())->method('updateWorkspace');
		$l10n = $this->createMock(IL10N::class);
		$controller = new MobileApiController(
			$this->request,
			$this->userSession,
			$this->userManager,
			$this->createMock(IProvider::class),
			$this->access,
			$workspaces,
			$this->createMock(\OCA\BudgetCheck\Service\WorkspaceDeletionService::class),
			$this->createMock(CategoryService::class),
			$this->transactions,
			$this->createMock(BookingStatusService::class),
			$this->createMock(SummaryService::class),
			$this->createMock(RecurringRuleService::class),
			$this->createMock(MobileIdempotencyService::class),
			$this->createMock(RateLimitService::class),
			$this->createMock(TransactionAttachmentService::class),
			$this->createMock(\OCA\BudgetCheck\Service\TransactionExportService::class),
			$l10n,
			$this->createMock(LoggerInterface::class),
		);

		$response = $controller->updateWorkspace(9);
		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		self::assertSame('VALIDATION', $response->getData()['error']['code']);
	}

	public function testMonthlySummaryMapsMinorUnits(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');
		$this->request->method('getParam')->willReturnCallback(
			static function (string $name, $default = null) {
				return $name === 'yearMonth' ? '2026-07' : $default;
			}
		);

		$workspaces = $this->createMock(WorkspaceService::class);
		$workspaces->method('getForUser')->willReturn([
			'id' => 1,
			'name' => 'Home',
			'type' => 'household',
			'role' => 'manager',
			'currencyCode' => 'EUR',
			'currencyDecimals' => 2,
			'activeCalendarYearMonth' => '2026-07',
		]);
		$summaries = $this->createMock(SummaryService::class);
		$summaries->expects(self::once())
			->method('household')
			->with(1, 'alice', '2026-07')
			->willReturn([
				'yearMonth' => '2026-07',
				'isClosed' => false,
				'totals' => [
					'income' => ['minor' => 10000],
					'expense' => ['minor' => 4000],
					'netResult' => ['minor' => 6000],
					'availableAfterSavings' => ['minor' => 5000],
				],
				'budget' => [
					'plannedTotal' => ['minor' => 3000],
					'actualTotal' => ['minor' => 2000],
					'remaining' => ['minor' => 1000],
					'byCategory' => [],
				],
				'warnings' => [],
			]);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s): string => $s);
		$controller = new MobileApiController(
			$this->request,
			$this->userSession,
			$this->userManager,
			$this->createMock(IProvider::class),
			$this->access,
			$workspaces,
			$this->createMock(\OCA\BudgetCheck\Service\WorkspaceDeletionService::class),
			$this->createMock(CategoryService::class),
			$this->transactions,
			$this->createMock(BookingStatusService::class),
			$summaries,
			$this->createMock(RecurringRuleService::class),
			$this->createMock(MobileIdempotencyService::class),
			$this->createMock(RateLimitService::class),
			$this->createMock(TransactionAttachmentService::class),
			$this->createMock(\OCA\BudgetCheck\Service\TransactionExportService::class),
			$l10n,
			$this->createMock(LoggerInterface::class),
		);

		$response = $controller->monthlySummary(1);
		self::assertSame(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		self::assertTrue($data['ok']);
		self::assertSame('2026-07', $data['yearMonth']);
		self::assertSame(10000, $data['incomeMinor']);
		self::assertSame(4000, $data['expenseMinor']);
		self::assertSame(5000, $data['availableAfterSavingsMinor']);
	}

	public function testPeriodSummaryRejectsHouseholdViaService(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');
		$this->request->method('getParam')->willReturn(null);

		$workspaces = $this->createMock(WorkspaceService::class);
		$workspaces->method('getForUser')->willReturn([
			'id' => 2,
			'name' => 'Home',
			'type' => 'household',
			'currencyCode' => 'EUR',
			'currencyDecimals' => 2,
		]);
		$summaries = $this->createMock(SummaryService::class);
		$summaries->expects(self::once())
			->method('projectPeriod')
			->willThrowException(new \OCA\BudgetCheck\Exception\WorkspaceTypeMismatchException('project', 'household', 'project_period_summary'));

		$l10n = $this->createMock(IL10N::class);
		$controller = new MobileApiController(
			$this->request,
			$this->userSession,
			$this->userManager,
			$this->createMock(IProvider::class),
			$this->access,
			$workspaces,
			$this->createMock(\OCA\BudgetCheck\Service\WorkspaceDeletionService::class),
			$this->createMock(CategoryService::class),
			$this->transactions,
			$this->createMock(BookingStatusService::class),
			$summaries,
			$this->createMock(RecurringRuleService::class),
			$this->createMock(MobileIdempotencyService::class),
			$this->createMock(RateLimitService::class),
			$this->createMock(TransactionAttachmentService::class),
			$this->createMock(\OCA\BudgetCheck\Service\TransactionExportService::class),
			$l10n,
			$this->createMock(LoggerInterface::class),
		);

		$response = $controller->periodSummary(2);
		self::assertSame(422, $response->getStatus());
		self::assertSame('NOT_APPLICABLE_FOR_WORKSPACE_TYPE', $response->getData()['error']['code']);
	}

	public function testCookieOnlyCreateReturnsJsonForbiddenNotUncaught(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');
		$this->request->method('getHeader')->willReturnCallback(
			static function (string $name): string {
				// Session cookie auth without Authorization / requesttoken
				return '';
			}
		);
		$this->request->method('passesCSRFCheck')->willReturn(false);
		$this->request->method('getParam')->willReturn(null);
		$this->request->method('getParams')->willReturn([]);

		$this->transactions->expects(self::never())->method('create');

		$response = $this->controller->createTransaction(1);
		self::assertInstanceOf(JSONResponse::class, $response);
		self::assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$data = $response->getData();
		self::assertFalse($data['ok']);
		self::assertSame('FORBIDDEN', $data['error']['code']);
		self::assertSame('Access denied.', $data['message']);
		self::assertSame('Access denied.', $data['error']['message']);
	}

	public function testForgedRequesttokenWithoutValidCsrfIsForbidden(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');
		$this->request->method('getHeader')->willReturnCallback(
			static function (string $name): string {
				return $name === 'requesttoken' ? 'forged-not-validated' : '';
			}
		);
		$this->request->method('passesCSRFCheck')->willReturn(false);
		$this->request->method('getParam')->willReturn('forged-not-validated');
		$this->request->method('getParams')->willReturn([]);

		$this->transactions->expects(self::never())->method('create');

		$response = $this->controller->createTransaction(1);
		self::assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		self::assertSame('FORBIDDEN', $response->getData()['error']['code']);
	}

	public function testMissingTransactionReturnsJsonNotFound(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');
		$workspaces = $this->createMock(WorkspaceService::class);
		$workspaces->expects(self::once())
			->method('getForUser')
			->with(1, 'alice')
			->willReturn([
				'id' => 1,
				'name' => 'Home',
				'type' => 'household',
				'role' => 'contributor',
				'currencyCode' => 'EUR',
			]);
		$this->transactions->expects(self::once())
			->method('loadForWorkspace')
			->with(99, 1)
			->willReturn(null);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s): string => $s);
		$controller = new MobileApiController(
			$this->request,
			$this->userSession,
			$this->userManager,
			$this->createMock(IProvider::class),
			$this->access,
			$workspaces,
			$this->createMock(\OCA\BudgetCheck\Service\WorkspaceDeletionService::class),
			$this->createMock(CategoryService::class),
			$this->transactions,
			$this->createMock(BookingStatusService::class),
			$this->createMock(SummaryService::class),
			$this->createMock(RecurringRuleService::class),
			$this->createMock(MobileIdempotencyService::class),
			$this->createMock(RateLimitService::class),
			$this->createMock(TransactionAttachmentService::class),
			$this->createMock(\OCA\BudgetCheck\Service\TransactionExportService::class),
			$l10n,
			$this->createMock(LoggerInterface::class),
		);

		$response = $controller->getTransaction(1, 99);
		self::assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$data = $response->getData();
		self::assertFalse($data['ok']);
		self::assertSame('NOT_FOUND', $data['error']['code']);
		self::assertSame('Transaction not found.', $data['error']['message']);
	}

	public function testCookieOnlyDeleteReturnsJsonForbidden(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');
		$this->request->method('getHeader')->willReturn('');
		$this->request->method('passesCSRFCheck')->willReturn(false);
		$this->request->method('getParam')->willReturn(null);
		$this->request->method('getParams')->willReturn(['version' => 1]);

		$this->transactions->expects(self::never())->method('delete');

		$response = $this->controller->deleteTransaction(1, 9);
		self::assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$data = $response->getData();
		self::assertFalse($data['ok']);
		self::assertSame('FORBIDDEN', $data['error']['code']);
	}

	public function testInvalidWorkspaceIdReturnsValidationJsonNotUncaught(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');

		$response = $this->controller->home(0);
		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$data = $response->getData();
		self::assertFalse($data['ok']);
		self::assertSame('VALIDATION', $data['error']['code']);
	}

	public function testBasicAuthCreateWorkspaceGateRunsBeforeIdempotencyClaim(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');
		$this->request->method('getHeader')->willReturnCallback(
			static function (string $name): string {
				if (strcasecmp($name, 'Authorization') === 0) {
					return 'Basic ' . base64_encode('alice:app-password');
				}
				if (strcasecmp($name, 'Idempotency-Key') === 0) {
					return 'test-idem-key-1';
				}
				return '';
			}
		);
		$this->request->method('getParam')->willReturn(null);
		$this->request->method('getParams')->willReturn([
			'categoryId' => 1,
			'title' => 'Coffee',
			'amountMinor' => 350,
			'direction' => 'expense',
			'bookingDate' => '2026-07-01',
		]);

		$workspaces = $this->createMock(WorkspaceService::class);
		// Workspace/authz gate throws AccessDenied BEFORE the idempotency claim —
		// a revoked member must never reach claimOrReplay (replay would return
		// a stored transaction body post-revocation).
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s): string => $s);
		$rate = $this->createMock(RateLimitService::class);
		$rate->expects(self::once())->method('assertAllowed');
		$idem = $this->createMock(MobileIdempotencyService::class);
		$idem->expects(self::never())->method('claimOrReplay');

		$controller = new MobileApiController(
			$this->request,
			$this->userSession,
			$this->userManager,
			$this->createMock(IProvider::class),
			$this->access,
			$workspaces,
			$this->createMock(\OCA\BudgetCheck\Service\WorkspaceDeletionService::class),
			$this->createMock(CategoryService::class),
			$this->transactions,
			$this->createMock(BookingStatusService::class),
			$this->createMock(SummaryService::class),
			$this->createMock(RecurringRuleService::class),
			$idem,
			$rate,
			$this->createMock(TransactionAttachmentService::class),
			$this->createMock(\OCA\BudgetCheck\Service\TransactionExportService::class),
			$l10n,
			$this->createMock(LoggerInterface::class),
		);

		$workspaces->expects(self::once())
			->method('getForUser')
			->with(1, 'alice')
			->willThrowException(new \OCA\BudgetCheck\Exception\AccessDeniedException());

		$response = $controller->createTransaction(1);
		// Channel passed; ACL denied → still JSON 403 (proves channel did not reject first)
		self::assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		self::assertSame('FORBIDDEN', $response->getData()['error']['code']);
	}

	public function testCreateTransactionStripsPlannedAndQueryMassAssignment(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');
		$this->request->method('getHeader')->willReturnCallback(
			static function (string $name): string {
				if (strcasecmp($name, 'Authorization') === 0) {
					return 'Basic ' . base64_encode('alice:app-password');
				}
				if (strcasecmp($name, 'Idempotency-Key') === 0) {
					return 'test-idem-key-strip';
				}
				return '';
			}
		);
		$this->request->method('getParam')->willReturn(null);
		// Merged GET+POST as Nextcloud Request::getParams() would — attacker query fields
		// must not reach TransactionService::create.
		$this->request->method('getParams')->willReturn([
			'categoryId' => 1,
			'title' => 'Coffee',
			'amountMinor' => 350,
			'direction' => 'expense',
			'bookingDate' => '2026-07-01',
			'isPlanned' => 1,
			'recurringRuleId' => 99,
			'budgetId' => 7,
			'externalRef' => 'evil-ref',
			'created_by' => 'admin',
		]);

		$workspaces = $this->createMock(WorkspaceService::class);
		$workspaces->method('getForUser')->willReturn([
			'id' => 1,
			'name' => 'Home',
			'type' => 'household',
			'role' => 'contributor',
			'currencyCode' => 'EUR',
		]);
		$categories = $this->createMock(CategoryService::class);
		$categories->method('loadForWorkspace')->willReturn([
			'id' => 1,
			'workspace_id' => 1,
			'name' => 'Food',
			'type' => 'expense',
			'isActive' => true,
			'isSpecial' => false,
		]);
		$transactions = $this->createMock(TransactionService::class);
		$transactions->expects(self::once())
			->method('create')
			->with(
				1,
				'alice',
				self::callback(static function (array $payload): bool {
					return ($payload['title'] ?? null) === 'Coffee'
						&& ($payload['amountMinor'] ?? null) === 350
						&& ($payload['workspaceId'] ?? null) === 1
						&& !array_key_exists('isPlanned', $payload)
						&& !array_key_exists('recurringRuleId', $payload)
						&& !array_key_exists('budgetId', $payload)
						&& !array_key_exists('externalRef', $payload)
						&& !array_key_exists('created_by', $payload);
				}),
				self::anything(),
				self::anything(),
				null
			)
			->willReturn([
				'id' => 42,
				'title' => 'Coffee',
				'amountMinor' => 350,
				'version' => 1,
			]);
		$rate = $this->createMock(RateLimitService::class);
		$rate->expects(self::once())->method('assertAllowed');
		$idem = $this->createMock(MobileIdempotencyService::class);
		$idem->expects(self::once())->method('claimOrReplay')->willReturn(null);
		$idem->expects(self::once())->method('completeClaim');
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s): string => $s);
		$controller = new MobileApiController(
			$this->request,
			$this->userSession,
			$this->userManager,
			$this->createMock(IProvider::class),
			$this->access,
			$workspaces,
			$this->createMock(\OCA\BudgetCheck\Service\WorkspaceDeletionService::class),
			$categories,
			$transactions,
			$this->createMock(BookingStatusService::class),
			$this->createMock(SummaryService::class),
			$this->createMock(RecurringRuleService::class),
			$idem,
			$rate,
			$this->createMock(TransactionAttachmentService::class),
			$this->createMock(\OCA\BudgetCheck\Service\TransactionExportService::class),
			$l10n,
			$this->createMock(LoggerInterface::class),
		);

		$response = $controller->createTransaction(1);
		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertTrue($response->getData()['ok']);
	}

	public function testCreateTransactionRequiresIdempotencyKey(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');
		$this->request->method('getHeader')->willReturnCallback(
			static function (string $name): string {
				if (strcasecmp($name, 'Authorization') === 0) {
					return 'Basic ' . base64_encode('alice:app-password');
				}
				return '';
			}
		);
		$this->request->method('getParam')->willReturn(null);
		$this->request->method('getParams')->willReturn([
			'categoryId' => 1,
			'title' => 'Coffee',
			'amountMinor' => 350,
			'direction' => 'expense',
			'bookingDate' => '2026-07-01',
		]);
		$rate = $this->createMock(RateLimitService::class);
		$rate->expects(self::once())->method('assertAllowed');
		$idem = $this->createMock(MobileIdempotencyService::class);
		$idem->expects(self::never())->method('claimOrReplay');
		$this->transactions->expects(self::never())->method('create');
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s): string => $s);
		$controller = new MobileApiController(
			$this->request,
			$this->userSession,
			$this->userManager,
			$this->createMock(IProvider::class),
			$this->access,
			$this->createMock(WorkspaceService::class),
			$this->createMock(\OCA\BudgetCheck\Service\WorkspaceDeletionService::class),
			$this->createMock(CategoryService::class),
			$this->transactions,
			$this->createMock(BookingStatusService::class),
			$this->createMock(SummaryService::class),
			$this->createMock(RecurringRuleService::class),
			$idem,
			$rate,
			$this->createMock(TransactionAttachmentService::class),
			$this->createMock(\OCA\BudgetCheck\Service\TransactionExportService::class),
			$l10n,
			$this->createMock(LoggerInterface::class),
		);
		$response = $controller->createTransaction(1);
		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		self::assertStringContainsString('Idempotency-Key', (string)$response->getData()['message']);
	}


	public function testUpdateTransactionStripsExternalRefMassAssignment(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');
		$this->request->method('getHeader')->willReturnCallback(
			static function (string $name): string {
				if (strcasecmp($name, 'Authorization') === 0) {
					return 'Basic ' . base64_encode('alice:app-password');
				}
				return '';
			}
		);
		$this->request->method('getParam')->willReturn(null);
		$this->request->method('getParams')->willReturn([
			'version' => 1,
			'title' => 'Coffee',
			'amountMinor' => 350,
			'direction' => 'expense',
			'bookingDate' => '2026-07-01',
			'categoryId' => 1,
			'externalRef' => 'BANK-HIJACK',
		]);

		$workspaces = $this->createMock(WorkspaceService::class);
		$workspaces->method('getForUser')->willReturn([
			'id' => 1,
			'name' => 'Home',
			'type' => 'household',
			'role' => 'contributor',
			'currencyCode' => 'EUR',
		]);
		$categories = $this->createMock(CategoryService::class);
		$categories->method('loadForWorkspace')->willReturn([
			'id' => 1,
			'workspace_id' => 1,
			'name' => 'Food',
			'type' => 'expense',
			'isActive' => true,
			'isSpecial' => false,
		]);
		$transactions = $this->createMock(TransactionService::class);
		$transactions->method('loadForWorkspace')->willReturn([
			'id' => 42,
			'workspace_id' => 1,
			'category_id' => 1,
			'title' => 'Coffee',
			'amount_minor' => 350,
			'version' => 1,
		]);
		$transactions->expects(self::once())
			->method('update')
			->with(
				42,
				'alice',
				self::callback(static function (array $payload): bool {
					return ($payload['title'] ?? null) === 'Coffee'
						&& ($payload['version'] ?? null) === 1
						&& !array_key_exists('externalRef', $payload);
				}),
				self::anything(),
				self::anything(),
				null
			)
			->willReturn([
				'id' => 42,
				'title' => 'Coffee',
				'amountMinor' => 350,
				'version' => 2,
			]);
		$rate = $this->createMock(RateLimitService::class);
		$rate->expects(self::once())->method('assertAllowed');
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s): string => $s);

		$controller = new MobileApiController(
			$this->request,
			$this->userSession,
			$this->userManager,
			$this->createMock(IProvider::class),
			$this->access,
			$workspaces,
			$this->createMock(\OCA\BudgetCheck\Service\WorkspaceDeletionService::class),
			$categories,
			$transactions,
			$this->createMock(BookingStatusService::class),
			$this->createMock(SummaryService::class),
			$this->createMock(RecurringRuleService::class),
			$this->createMock(MobileIdempotencyService::class),
			$rate,
			$this->createMock(TransactionAttachmentService::class),
			$this->createMock(\OCA\BudgetCheck\Service\TransactionExportService::class),
			$l10n,
			$this->createMock(LoggerInterface::class),
		);

		$response = $controller->updateTransaction(1, 42);
		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertTrue($response->getData()['ok']);
	}

	public function testYearlySummaryMapsMonths(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');
		$this->request->method('getParam')->willReturnCallback(
			static function (string $name, $default = null) {
				return $name === 'year' ? '2026' : $default;
			}
		);

		$workspaces = $this->createMock(WorkspaceService::class);
		$workspaces->method('getForUser')->willReturn([
			'id' => 1,
			'name' => 'Home',
			'type' => 'household',
			'currencyCode' => 'EUR',
			'currencyDecimals' => 2,
		]);
		$summaries = $this->createMock(SummaryService::class);
		$summaries->expects(self::once())
			->method('yearly')
			->with(1, 'alice', 2026)
			->willReturn([
				'year' => 2026,
				'totals' => [
					'income' => ['minor' => 12000],
					'expense' => ['minor' => 5000],
					'netResult' => ['minor' => 7000],
					'overBudgetMonths' => 1,
				],
				'months' => [[
					'yearMonth' => '2026-01',
					'income' => ['minor' => 1000],
					'expense' => ['minor' => 400],
					'netResult' => ['minor' => 600],
					'availableAfterSavings' => ['minor' => 500],
					'overBudget' => true,
					'budget' => [
						'overspent' => ['minor' => 150],
					],
					'isClosed' => false,
				]],
			]);

		$l10n = $this->createMock(IL10N::class);
		$controller = new MobileApiController(
			$this->request,
			$this->userSession,
			$this->userManager,
			$this->createMock(IProvider::class),
			$this->access,
			$workspaces,
			$this->createMock(\OCA\BudgetCheck\Service\WorkspaceDeletionService::class),
			$this->createMock(CategoryService::class),
			$this->transactions,
			$this->createMock(BookingStatusService::class),
			$summaries,
			$this->createMock(RecurringRuleService::class),
			$this->createMock(MobileIdempotencyService::class),
			$this->createMock(RateLimitService::class),
			$this->createMock(TransactionAttachmentService::class),
			$this->createMock(\OCA\BudgetCheck\Service\TransactionExportService::class),
			$l10n,
			$this->createMock(LoggerInterface::class),
		);

		$response = $controller->yearlySummary(1);
		self::assertSame(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		self::assertSame(2026, $data['year']);
		self::assertSame(12000, $data['incomeMinor']);
		self::assertCount(1, $data['months']);
		self::assertTrue($data['months'][0]['overBudget']);
		self::assertSame(150, $data['months'][0]['budgetOverspentMinor']);
	}

	public function testCookieOnlyCreateWorkspaceReturnsJsonForbidden(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');
		$this->access->method('isAppAdmin')->willReturn(true);
		$this->request->method('getHeader')->willReturn('');
		$this->request->method('passesCSRFCheck')->willReturn(false);
		$this->request->method('getParam')->willReturn(null);
		$this->request->method('getParams')->willReturn(['name' => 'X', 'type' => 'household']);

		$workspaces = $this->createMock(WorkspaceService::class);
		$workspaces->expects(self::never())->method('createWorkspace');
		$l10n = $this->createMock(IL10N::class);
		$controller = new MobileApiController(
			$this->request,
			$this->userSession,
			$this->userManager,
			$this->createMock(IProvider::class),
			$this->access,
			$workspaces,
			$this->createMock(\OCA\BudgetCheck\Service\WorkspaceDeletionService::class),
			$this->createMock(CategoryService::class),
			$this->transactions,
			$this->createMock(BookingStatusService::class),
			$this->createMock(SummaryService::class),
			$this->createMock(RecurringRuleService::class),
			$this->createMock(MobileIdempotencyService::class),
			$this->createMock(RateLimitService::class),
			$this->createMock(TransactionAttachmentService::class),
			$this->createMock(\OCA\BudgetCheck\Service\TransactionExportService::class),
			$l10n,
			$this->createMock(LoggerInterface::class),
		);

		$response = $controller->createWorkspace();
		self::assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		self::assertSame('FORBIDDEN', $response->getData()['error']['code']);
	}

	public function testMonthlySummaryRejectsProjectViaService(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');
		$this->request->method('getParam')->willReturn('2026-07');

		$workspaces = $this->createMock(WorkspaceService::class);
		$workspaces->method('getForUser')->willReturn([
			'id' => 3,
			'name' => 'Build',
			'type' => 'project',
			'currencyCode' => 'EUR',
			'currencyDecimals' => 2,
			'activeCalendarYearMonth' => null,
		]);
		$summaries = $this->createMock(SummaryService::class);
		$summaries->expects(self::once())
			->method('household')
			->willThrowException(new \OCA\BudgetCheck\Exception\WorkspaceTypeMismatchException('household', 'project', 'monthly_summary'));

		$l10n = $this->createMock(IL10N::class);
		$controller = new MobileApiController(
			$this->request,
			$this->userSession,
			$this->userManager,
			$this->createMock(IProvider::class),
			$this->access,
			$workspaces,
			$this->createMock(\OCA\BudgetCheck\Service\WorkspaceDeletionService::class),
			$this->createMock(CategoryService::class),
			$this->transactions,
			$this->createMock(BookingStatusService::class),
			$summaries,
			$this->createMock(RecurringRuleService::class),
			$this->createMock(MobileIdempotencyService::class),
			$this->createMock(RateLimitService::class),
			$this->createMock(TransactionAttachmentService::class),
			$this->createMock(\OCA\BudgetCheck\Service\TransactionExportService::class),
			$l10n,
			$this->createMock(LoggerInterface::class),
		);

		$response = $controller->monthlySummary(3);
		self::assertSame(422, $response->getStatus());
		self::assertSame('NOT_APPLICABLE_FOR_WORKSPACE_TYPE', $response->getData()['error']['code']);
	}

	public function testHomeYearScopeUsesHouseholdSpan(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');
		$this->request->method('getParam')->willReturnCallback(
			static function (string $name, $default = null) {
				return match ($name) {
					'scope' => 'year',
					'year' => '2025',
					default => $default,
				};
			}
		);

		$workspaces = $this->createMock(WorkspaceService::class);
		$workspaces->method('getForUser')->willReturn([
			'id' => 1,
			'name' => 'Home',
			'type' => 'household',
			'role' => 'manager',
			'currencyCode' => 'EUR',
			'currencyDecimals' => 2,
			'timezone' => 'UTC',
			'taxModeEnabled' => false,
			'activeCalendarYearMonth' => '2026-07',
		]);
		$this->access->method('rememberLastUsedWorkspace');

		$summaries = $this->createMock(SummaryService::class);
		$summaries->expects(self::once())
			->method('householdSpan')
			->with(1, 'alice', '2025-01', '2025-12', true)
			->willReturn([
				'yearMonth' => null,
				'fromYearMonth' => '2025-01',
				'toYearMonth' => '2025-12',
				'isClosed' => false,
				'totals' => [
					'income' => ['minor' => 10000],
					'expense' => ['minor' => 4000],
					'netResult' => ['minor' => 6000],
					'availableAfterSavings' => ['minor' => 5000],
				],
				'budget' => [
					'plannedTotal' => ['minor' => 0],
					'actualTotal' => ['minor' => 0],
					'remaining' => ['minor' => 0],
					'byCategory' => [],
				],
				'warnings' => [],
			]);
		$summaries->expects(self::never())->method('household');

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s): string => $s);
		$controller = new MobileApiController(
			$this->request,
			$this->userSession,
			$this->userManager,
			$this->createMock(IProvider::class),
			$this->access,
			$workspaces,
			$this->createMock(\OCA\BudgetCheck\Service\WorkspaceDeletionService::class),
			$this->createMock(CategoryService::class),
			$this->transactions,
			$this->createMock(BookingStatusService::class),
			$summaries,
			$this->createMock(RecurringRuleService::class),
			$this->createMock(MobileIdempotencyService::class),
			$this->createMock(RateLimitService::class),
			$this->createMock(TransactionAttachmentService::class),
			$this->createMock(\OCA\BudgetCheck\Service\TransactionExportService::class),
			$l10n,
			$this->createMock(LoggerInterface::class),
		);

		$response = $controller->home(1);
		self::assertSame(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		self::assertSame('year', $data['scope']['timeScope']);
		self::assertSame(2025, $data['scope']['year']);
		self::assertSame(5000, $data['dominantKpi']['amountMinor']);
	}

	public function testHomeAllScopeUsesLedgerBounds(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');
		$this->request->method('getParam')->willReturnCallback(
			static function (string $name, $default = null) {
				return $name === 'scope' ? 'all' : $default;
			}
		);

		$workspaces = $this->createMock(WorkspaceService::class);
		$workspaces->method('getForUser')->willReturn([
			'id' => 1,
			'name' => 'Home',
			'type' => 'household',
			'role' => 'manager',
			'currencyCode' => 'EUR',
			'currencyDecimals' => 2,
			'timezone' => 'UTC',
			'taxModeEnabled' => false,
			'activeCalendarYearMonth' => '2026-07',
		]);
		$this->access->method('rememberLastUsedWorkspace');

		$this->transactions->expects(self::once())
			->method('ledgerYearMonthBounds')
			->with(1)
			->willReturn(['firstYearMonth' => '2024-03', 'lastYearMonth' => '2026-02']);

		$summaries = $this->createMock(SummaryService::class);
		$summaries->expects(self::once())
			->method('householdSpan')
			->with(1, 'alice', '2024-03', '2026-02', false)
			->willReturn([
				'yearMonth' => null,
				'fromYearMonth' => '2024-03',
				'toYearMonth' => '2026-02',
				'isClosed' => false,
				'totals' => [
					'income' => ['minor' => 20000],
					'expense' => ['minor' => 8000],
					'netResult' => ['minor' => 12000],
					'availableAfterSavings' => ['minor' => 12000],
				],
				'budget' => [
					'plannedTotal' => ['minor' => 0],
					'actualTotal' => ['minor' => 0],
					'remaining' => ['minor' => 0],
					'byCategory' => [],
				],
				'warnings' => [],
			]);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s): string => $s);
		$controller = new MobileApiController(
			$this->request,
			$this->userSession,
			$this->userManager,
			$this->createMock(IProvider::class),
			$this->access,
			$workspaces,
			$this->createMock(\OCA\BudgetCheck\Service\WorkspaceDeletionService::class),
			$this->createMock(CategoryService::class),
			$this->transactions,
			$this->createMock(BookingStatusService::class),
			$summaries,
			$this->createMock(RecurringRuleService::class),
			$this->createMock(MobileIdempotencyService::class),
			$this->createMock(RateLimitService::class),
			$this->createMock(TransactionAttachmentService::class),
			$this->createMock(\OCA\BudgetCheck\Service\TransactionExportService::class),
			$l10n,
			$this->createMock(LoggerInterface::class),
		);

		$response = $controller->home(1);
		self::assertSame(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		self::assertSame('all', $data['scope']['timeScope']);
		self::assertSame('2024-03', $data['scope']['fromYearMonth']);
		self::assertSame('2026-02', $data['scope']['toYearMonth']);
	}

	public function testHomeRejectsMalformedYear(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');
		$this->request->method('getParam')->willReturnCallback(
			static function (string $name, $default = null) {
				return match ($name) {
					'scope' => 'year',
					'year' => '2025e0',
					default => $default,
				};
			}
		);

		$workspaces = $this->createMock(WorkspaceService::class);
		$workspaces->method('getForUser')->willReturn([
			'id' => 1,
			'name' => 'Home',
			'type' => 'household',
			'role' => 'manager',
			'currencyCode' => 'EUR',
			'currencyDecimals' => 2,
			'timezone' => 'UTC',
			'taxModeEnabled' => false,
			'activeCalendarYearMonth' => '2026-07',
		]);
		$this->access->method('rememberLastUsedWorkspace');

		$summaries = $this->createMock(SummaryService::class);
		$summaries->expects(self::never())->method('householdSpan');

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s): string => $s);
		$controller = new MobileApiController(
			$this->request,
			$this->userSession,
			$this->userManager,
			$this->createMock(IProvider::class),
			$this->access,
			$workspaces,
			$this->createMock(\OCA\BudgetCheck\Service\WorkspaceDeletionService::class),
			$this->createMock(CategoryService::class),
			$this->transactions,
			$this->createMock(BookingStatusService::class),
			$summaries,
			$this->createMock(RecurringRuleService::class),
			$this->createMock(MobileIdempotencyService::class),
			$this->createMock(RateLimitService::class),
			$this->createMock(TransactionAttachmentService::class),
			$this->createMock(\OCA\BudgetCheck\Service\TransactionExportService::class),
			$l10n,
			$this->createMock(LoggerInterface::class),
		);

		$response = $controller->home(1);
		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		self::assertSame('VALIDATION', $response->getData()['error']['code']);
	}

	public function testExportTransactionsReturnsDownloadResponse(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');
		$this->request->method('getParam')->willReturnCallback(
			static fn (string $name, mixed $default = null) => $default
		);
		$this->transactionExport->expects(self::once())
			->method('build')
			->with(7, 'alice', 'csv', [])
			->willReturn([
				'filename' => 'books_transactions_2026-10-07.csv',
				'mimeType' => 'text/csv; charset=utf-8',
				'content' => "bookingDate,title\n2026-10-07,Groceries\n",
			]);

		$response = $this->controller->exportTransactions(7);
		self::assertInstanceOf(\OCP\AppFramework\Http\DataDownloadResponse::class, $response);
		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame('nosniff', $response->getHeaders()['X-Content-Type-Options'] ?? null);
	}

	public function testExportTransactionsPassesFiltersThrough(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');
		$params = [
			'format' => 'ods',
			'from' => '2026-01-01',
			'to' => '2026-12-31',
			'categoryId' => '5',
			'statusId' => '3',
			'q' => 'beer',
			'uncategorized' => '1',
		];
		$this->request->method('getParam')->willReturnCallback(
			static fn (string $name, mixed $default = null) => $params[$name] ?? $default
		);
		$this->transactionExport->expects(self::once())
			->method('build')
			->with(7, 'alice', 'ods', [
				'from' => '2026-01-01',
				'to' => '2026-12-31',
				'categoryId' => 5,
				'statusId' => 3,
				'q' => 'beer',
				'uncategorized' => true,
			])
			->willReturn(['filename' => 'f.ods', 'mimeType' => 'x', 'content' => 'c']);

		$response = $this->controller->exportTransactions(7);
		self::assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testExportTransactionsRejectsBadFormat(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');
		$this->request->method('getParam')->willReturnCallback(
			static fn (string $name, mixed $default = null) => $name === 'format' ? 'xls' : $default
		);
		$this->transactionExport->method('build')
			->willThrowException(new \InvalidArgumentException('Unsupported export format.'));

		$response = $this->controller->exportTransactions(7);
		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	public function testExportTransactionsDeniesNonMember(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');
		$this->request->method('getParam')->willReturnCallback(
			static fn (string $name, mixed $default = null) => $default
		);
		$this->transactionExport->method('build')
			->willThrowException(new \OCA\BudgetCheck\Exception\AccessDeniedException());

		$response = $this->controller->exportTransactions(7);
		self::assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	public function testExportTransactionsRateLimited(): void
	{
		$this->access->method('currentUserId')->willReturn('alice');
		$this->request->method('getParam')->willReturnCallback(
			static fn (string $name, mixed $default = null) => $default
		);
		$rateLimit = $this->createMock(RateLimitService::class);
		$rateLimit->method('assertAllowed')
			->willThrowException(new \OCA\BudgetCheck\Exception\RateLimitExceededException());

		$l10n = $this->createMock(IL10N::class);
		$controller = new MobileApiController(
			$this->request,
			$this->userSession,
			$this->userManager,
			$this->createMock(IProvider::class),
			$this->access,
			$this->createMock(WorkspaceService::class),
			$this->createMock(\OCA\BudgetCheck\Service\WorkspaceDeletionService::class),
			$this->createMock(CategoryService::class),
			$this->transactions,
			$this->createMock(BookingStatusService::class),
			$this->createMock(SummaryService::class),
			$this->createMock(RecurringRuleService::class),
			$this->createMock(MobileIdempotencyService::class),
			$rateLimit,
			$this->createMock(TransactionAttachmentService::class),
			$this->transactionExport,
			$l10n,
			$this->createMock(LoggerInterface::class),
		);

		$response = $controller->exportTransactions(7);
		self::assertSame(Http::STATUS_TOO_MANY_REQUESTS, $response->getStatus());
	}

}
