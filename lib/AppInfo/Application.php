<?php

declare(strict_types=1);

namespace OCA\BudgetCheck\AppInfo;

use OCP\Lock\ILockingProvider;
use OCP\Files\IRootFolder;
use OCP\App\IAppManager;
use OCA\BudgetCheck\BackgroundJob\RecurringDueJob;
use OCA\BudgetCheck\Capabilities;
use OCA\BudgetCheck\Service\MobileIdempotencyService;
use OCA\BudgetCheck\Service\UpgradeBackupService;
use OCA\BudgetCheck\Repair\BackupBeforeUpdate;
use OCA\BudgetCheck\Listener\GroupDeletedListener;
use OCA\BudgetCheck\Listener\UserDeletedListener;
use OCA\BudgetCheck\Repair\EnsureBudgetCheckSchema;
use OCA\BudgetCheck\Repair\EnsureAgentTables;
use OCA\BudgetCheck\Repair\PruneOrphanedChildRows;
use OCA\BudgetCheck\Repair\UninstallAgentTables;
use OCA\BudgetCheck\Repair\UninstallDropTables;
use OCA\BudgetCheck\Middleware\AppAccessMiddleware;
use OCA\BudgetCheck\Service\AccessControlService;
use OCA\BudgetCheck\Support\NavGate;
use OCA\BudgetCheck\Service\AuditLogService;
use OCA\BudgetCheck\Service\BudgetService;
use OCA\BudgetCheck\Service\BudgetPlannedService;
use OCA\BudgetCheck\Service\BookingStatusService;
use OCA\BudgetCheck\Service\CategoryService;
use OCA\BudgetCheck\Service\HouseholdYearlyExportService;
use OCA\BudgetCheck\Service\ImportPreferencesService;
use OCA\BudgetCheck\Service\SummaryViewPreferencesService;
use OCA\BudgetCheck\Service\LocaleFormatService;
use OCA\BudgetCheck\Service\CurrencyCatalog;
use OCA\BudgetCheck\Service\MoneyService;
use OCA\BudgetCheck\Service\RateLimitService;
use OCA\BudgetCheck\Service\RecurringRuleService;
use OCA\BudgetCheck\Service\SavingsTargetService;
use OCA\BudgetCheck\Service\SnapshotService;
use OCA\BudgetCheck\Service\SummaryService;
use OCA\BudgetCheck\Service\TimezoneCatalog;
use OCA\BudgetCheck\Service\TransactionImportService;
use OCA\BudgetCheck\Service\TransactionService;
use OCA\BudgetCheck\Service\TransactionAttachmentService;
use OCA\BudgetCheck\Service\TransactionExportService;
use OCA\BudgetCheck\Service\WarningEngine;
use OCA\BudgetCheck\Service\WorkspaceService;
use OCA\BudgetCheck\Service\WorkspaceDeletionService;
use OCA\BudgetCheck\Settings\AdminSettings;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\INavigationManager;
use OCP\L10N\IFactory;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\User\Events\UserDeletedEvent;
use OCA\BudgetCheck\Repair\VerifyDeployedTree;

/**
 * BudgetCheck application bootstrap.
 *
 * - Registers all services explicitly so wiring is deterministic across PHP/NC versions.
 * - Shared frontend assets (CSS + common JS) are registered from
 *   {@see \OCA\BudgetCheck\Controller\PageController::page()} so every in-app
 *   view loads globals before the page module (path-based boot detection is
 *   unreliable across servers and custom_apps URL layouts).
 * - Adds the Files-style sidebar navigation entry only for users that pass
 *   {@see AccessControlService::canUseApp} (authenticated user, plus optional
 *   directory restriction and app/system administrator bypass). UI hiding is convenience only;
 *   server enforcement lives in the access middleware and per-route service checks.
 */
class Application extends App implements IBootstrap
{
	public const APP_ID = 'budgetcheck';

	public function __construct()
	{
		parent::__construct(self::APP_ID);
	}

	public function register(IRegistrationContext $context): void
	{
		$context->registerService(VerifyDeployedTree::class, function ($c): VerifyDeployedTree {
			return new VerifyDeployedTree();
		});
		// --- Cross-cutting access middleware --------------------------------
		$context->registerService(AccessControlService::class, function ($c): AccessControlService {
			return new AccessControlService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCP\IConfig::class),
				$c->query(\OCP\IGroupManager::class),
				$c->query(\OCP\IUserSession::class),
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->query(\OCP\IUserManager::class),
				$c->query(MoneyService::class),
				$c->query(\Psr\Log\LoggerInterface::class),
			);
		});

		$context->registerService(AppAccessMiddleware::class, function ($c): AppAccessMiddleware {
			return new AppAccessMiddleware(
				$c->query(\OCP\IUserSession::class),
				$c->query(AccessControlService::class),
				$c->query(\OCP\IRequest::class),
				$c->query(\Psr\Log\LoggerInterface::class),
				$c->query(\OCP\IL10N::class),
			);
		});
		$context->registerMiddleware(AppAccessMiddleware::class);

		// _shared/agent-auth pack — scoped AI-agent tokens (suite MCP contract)
		$context->registerService(\OCA\BudgetCheck\Agent\AgentManifest::class, function ($c) {
			return new \OCA\BudgetCheck\Agent\AgentManifest(
				'budgetcheck',
				\dirname(__DIR__, 2) . '/appinfo/agent-manifest.json'
			);
		});
		$context->registerService(\OCA\BudgetCheck\Agent\AgentSeatGate::class, function ($c) {
			return new \OCA\BudgetCheck\Agent\BudgetCheckAgentSeatGate(
				$c->query(AccessControlService::class)
			);
		});
		$context->registerService(\OCA\BudgetCheck\Agent\AgentAccessGate::class, function ($c) {
			return new \OCA\BudgetCheck\Agent\BudgetCheckAgentAccessGate(
				$c->query(AccessControlService::class)
			);
		});
		$context->registerService(\OCA\BudgetCheck\Middleware\AgentAuthMiddleware::class, function ($c) {
			return new \OCA\BudgetCheck\Middleware\AgentAuthMiddleware(
				$c->query(\OCP\IRequest::class),
				$c->query(\OCA\BudgetCheck\Agent\AgentContext::class),
				$c->query(\OCA\BudgetCheck\Agent\AgentTokenService::class),
				$c->query(\OCA\BudgetCheck\Agent\AgentManifest::class),
				$c->query(\OCA\BudgetCheck\Agent\AgentSeatGate::class),
				$c->query(\OCA\BudgetCheck\Agent\AgentAuditMapper::class),
				$c->query(\Psr\Log\LoggerInterface::class),
				'budgetcheck',
				$c->query(\OCA\BudgetCheck\Agent\AgentWebhookDispatcher::class),
				$c->query(\OCA\BudgetCheck\Agent\AgentAccessGate::class),
				$c->query(\OCP\L10N\IFactory::class),
			);
		});
		$context->registerMiddleware(\OCA\BudgetCheck\Middleware\AgentAuthMiddleware::class);

		// Free companion capabilities (no license fields)
		$context->registerCapability(Capabilities::class);

		// --- Utility services -----------------------------------------------
		$context->registerService(CurrencyCatalog::class, fn () => new CurrencyCatalog());
		$context->registerService(TimezoneCatalog::class, fn () => new TimezoneCatalog());
		$context->registerService(MoneyService::class, function ($c): MoneyService {
			return new MoneyService($c->query(CurrencyCatalog::class));
		});

		$context->registerService(LocaleFormatService::class, function ($c): LocaleFormatService {
			return new LocaleFormatService(
				$c->query(\OCP\L10N\IFactory::class),
				$c->query(\OCP\IDateTimeFormatter::class),
				$c->query(\OCP\IUserSession::class),
				$c->query(\OCP\IDateTimeZone::class),
				$c->query(\OCP\IConfig::class),
			);
		});

		$context->registerService(AuditLogService::class, function ($c): AuditLogService {
			return new AuditLogService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCP\IRequest::class),
				$c->query(\OCP\IConfig::class),
			);
		});

		$context->registerService(RateLimitService::class, function ($c): RateLimitService {
			return new RateLimitService(
				$c->query(\OCP\IConfig::class),
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->query(ILockingProvider::class),
				$c->query(\Psr\Log\LoggerInterface::class),
				$c->query(AuditLogService::class),
			);
		});

		// --- Domain services ------------------------------------------------
		$context->registerService(WorkspaceService::class, function ($c): WorkspaceService {
			return new WorkspaceService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(AccessControlService::class),
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->query(AuditLogService::class),
				$c->query(TimezoneCatalog::class),
				$c->query(CurrencyCatalog::class),
				$c->query(\OCP\IUserManager::class),
				$c->query(CategoryService::class),
				$c->query(MoneyService::class),
				$c->query(\OCP\IGroupManager::class),
				$c->query(SummaryViewPreferencesService::class),
			);
		});

		$context->registerService(CategoryService::class, function ($c): CategoryService {
			return new CategoryService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(AccessControlService::class),
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->query(AuditLogService::class),
			);
		});

		$context->registerService(TransactionService::class, function ($c): TransactionService {
			return new TransactionService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(AccessControlService::class),
				$c->query(MoneyService::class),
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->query(AuditLogService::class),
				$c->query(CategoryService::class),
				$c->query(BookingStatusService::class),
				$c->query(TransactionAttachmentService::class),
			);
		});

		$context->registerService(MobileIdempotencyService::class, function ($c): MobileIdempotencyService {
			return new MobileIdempotencyService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
			);
		});

		$context->registerService(\OCA\BudgetCheck\Service\TransactionBillingService::class, function ($c): \OCA\BudgetCheck\Service\TransactionBillingService {
			return new \OCA\BudgetCheck\Service\TransactionBillingService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(AccessControlService::class),
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->query(AuditLogService::class),
			);
		});

		$context->registerService(\OCA\BudgetCheck\Public\BillingReadFacade::class, function ($c): \OCA\BudgetCheck\Public\BillingReadFacade {
			return new \OCA\BudgetCheck\Public\BillingReadFacade(
				$c->query(\OCA\BudgetCheck\Service\TransactionBillingService::class),
				$c->query(IAppManager::class),
			);
		});

		$context->registerService(\OCA\BudgetCheck\Public\BillingWriteFacade::class, function ($c): \OCA\BudgetCheck\Public\BillingWriteFacade {
			return new \OCA\BudgetCheck\Public\BillingWriteFacade(
				$c->query(\OCA\BudgetCheck\Service\TransactionBillingService::class),
			);
		});

		$context->registerService(TransactionAttachmentService::class, function ($c): TransactionAttachmentService {
			return new TransactionAttachmentService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCP\Files\IRootFolder::class),
				$c->query(\OCP\IConfig::class),
				$c->query(AccessControlService::class),
				$c->query(WorkspaceService::class),
				$c->query(AuditLogService::class),
				$c->query(\OCP\IURLGenerator::class),
				$c->query(\Psr\Log\LoggerInterface::class),
			);
		});

		$context->registerService(TransactionImportService::class, function ($c): TransactionImportService {
			return new TransactionImportService(
				$c->query(CategoryService::class),
				$c->query(BookingStatusService::class),
				$c->query(TransactionService::class),
				$c->query(MoneyService::class),
				$c->query(AuditLogService::class),
				$c->query(AccessControlService::class),
				$c->query(\OCP\IDBConnection::class),
				$c->query(SnapshotService::class),
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
			);
		});

		$context->registerService(ImportPreferencesService::class, function ($c): ImportPreferencesService {
			return new ImportPreferencesService(
				$c->query(\OCP\IConfig::class),
				$c->query(AccessControlService::class),
			);
		});

		$context->registerService(SummaryViewPreferencesService::class, function ($c): SummaryViewPreferencesService {
			return new SummaryViewPreferencesService(
				$c->query(\OCP\IConfig::class),
				$c->query(AccessControlService::class),
			);
		});

		$context->registerService(WorkspaceDeletionService::class, function ($c): WorkspaceDeletionService {
			return new WorkspaceDeletionService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(AccessControlService::class),
				$c->query(WorkspaceService::class),
				$c->query(TransactionAttachmentService::class),
				$c->query(AuditLogService::class),
				$c->query(ImportPreferencesService::class),
				$c->query(SummaryViewPreferencesService::class),
				$c->query(\OCA\BudgetCheck\Service\AlertPreferencesService::class),
			);
		});

		$context->registerService(BookingStatusService::class, function ($c): BookingStatusService {
			return new BookingStatusService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(AccessControlService::class),
				$c->query(WorkspaceService::class),
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->query(AuditLogService::class),
			);
		});

		$context->registerService(BudgetPlannedService::class, function ($c): BudgetPlannedService {
			return new BudgetPlannedService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(AccessControlService::class),
				$c->query(BudgetService::class),
				$c->query(CategoryService::class),
				$c->query(TransactionService::class),
				$c->query(SnapshotService::class),
				$c->query(AuditLogService::class),
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
			);
		});

		$context->registerService(BudgetService::class, function ($c): BudgetService {
			return new BudgetService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(AccessControlService::class),
				$c->query(MoneyService::class),
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->query(AuditLogService::class),
				$c->query(CategoryService::class),
				$c->query(IFactory::class)->get(self::APP_ID),
			);
		});

		$context->registerService(SavingsTargetService::class, function ($c): SavingsTargetService {
			return new SavingsTargetService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(AccessControlService::class),
				$c->query(MoneyService::class),
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->query(AuditLogService::class),
			);
		});

		$context->registerService(RecurringRuleService::class, function ($c): RecurringRuleService {
			return new RecurringRuleService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(AccessControlService::class),
				$c->query(MoneyService::class),
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->query(AuditLogService::class),
			);
		});

		$context->registerService(RecurringDueJob::class, function ($c): RecurringDueJob {
			return new RecurringDueJob(
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->query(RecurringRuleService::class),
				$c->query(TransactionService::class),
				$c->query(CategoryService::class),
				$c->query(WorkspaceService::class),
				$c->query(\Psr\Log\LoggerInterface::class),
				$c->query(\OCP\Lock\ILockingProvider::class),
			);
		});

		// --- Payee + categorization rules (spec: payee-and-categorization-rules)
		$context->registerService(\OCA\BudgetCheck\Service\PayeeService::class, function ($c): \OCA\BudgetCheck\Service\PayeeService {
			return new \OCA\BudgetCheck\Service\PayeeService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(AccessControlService::class),
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->query(AuditLogService::class),
			);
		});

		$context->registerService(\OCA\BudgetCheck\Service\CategorizationRuleService::class, function ($c): \OCA\BudgetCheck\Service\CategorizationRuleService {
			return new \OCA\BudgetCheck\Service\CategorizationRuleService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(AccessControlService::class),
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->query(AuditLogService::class),
				$c->query(CategoryService::class),
				$c->query(\OCA\BudgetCheck\Service\PayeeService::class),
			);
		});

		// --- Analytics insights (spec: analytics-insights)
		$context->registerService(\OCA\BudgetCheck\Service\AnalyticsService::class, function ($c): \OCA\BudgetCheck\Service\AnalyticsService {
			return new \OCA\BudgetCheck\Service\AnalyticsService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(AccessControlService::class),
				$c->query(MoneyService::class),
				$c->query(SummaryService::class),
				$c->query(WorkspaceService::class),
				$c->query(CategoryService::class),
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
			);
		});

		// --- Alert notifications (spec: alert-notifications)
		$context->registerService(\OCA\BudgetCheck\Service\AlertPreferencesService::class, function ($c): \OCA\BudgetCheck\Service\AlertPreferencesService {
			return new \OCA\BudgetCheck\Service\AlertPreferencesService(
				$c->query(\OCP\IConfig::class),
				$c->query(AccessControlService::class),
				$c->query(CategoryService::class),
			);
		});
		$context->registerService(\OCA\BudgetCheck\Service\AlertDispatchService::class, function ($c): \OCA\BudgetCheck\Service\AlertDispatchService {
			return new \OCA\BudgetCheck\Service\AlertDispatchService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCP\Notification\IManager::class),
				$c->query(\OCA\BudgetCheck\Service\AlertPreferencesService::class),
				$c->query(\OCP\IURLGenerator::class),
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->query(\Psr\Log\LoggerInterface::class),
				$c->query(\OCP\Mail\IMailer::class),
				$c->query(\OCP\IUserManager::class),
			);
		});
		$context->registerService(\OCA\BudgetCheck\Service\AlertEvaluationService::class, function ($c): \OCA\BudgetCheck\Service\AlertEvaluationService {
			return new \OCA\BudgetCheck\Service\AlertEvaluationService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(SummaryService::class),
				$c->query(WorkspaceService::class),
				$c->query(\OCA\BudgetCheck\Service\AlertPreferencesService::class),
				$c->query(\OCA\BudgetCheck\Service\AlertDispatchService::class),
				$c->query(MoneyService::class),
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->query(\OCP\L10N\IFactory::class),
			);
		});
		$context->registerService(\OCA\BudgetCheck\BackgroundJob\AlertEvaluationJob::class, function ($c): \OCA\BudgetCheck\BackgroundJob\AlertEvaluationJob {
			return new \OCA\BudgetCheck\BackgroundJob\AlertEvaluationJob(
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCA\BudgetCheck\Service\AlertEvaluationService::class),
				$c->query(\OCA\BudgetCheck\Service\AlertDispatchService::class),
				$c->query(\Psr\Log\LoggerInterface::class),
				$c->query(\OCP\Lock\ILockingProvider::class),
			);
		});
		$context->registerNotifierService(\OCA\BudgetCheck\Notification\Notifier::class);

		// --- NC dashboard widget (spec: dashboard-widget)
		$context->registerService(\OCA\BudgetCheck\Dashboard\BudgetStatusWidget::class, function ($c): \OCA\BudgetCheck\Dashboard\BudgetStatusWidget {
			return new \OCA\BudgetCheck\Dashboard\BudgetStatusWidget(
				$c->query(\OCP\L10N\IFactory::class)->get(self::APP_ID),
				$c->query(\OCP\IURLGenerator::class),
				$c->query(WorkspaceService::class),
				$c->query(SummaryService::class),
				$c->query(AccessControlService::class),
				$c->query(\OCA\BudgetCheck\Service\AlertPreferencesService::class),
				$c->query(\Psr\Log\LoggerInterface::class),
			);
		});
		$context->registerDashboardWidget(\OCA\BudgetCheck\Dashboard\BudgetStatusWidget::class);
		$context->registerDashboardWidget(\OCA\BudgetCheck\Dashboard\UpcomingRecurringWidget::class);

		$context->registerService(SummaryService::class, function ($c): SummaryService {
			return new SummaryService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(AccessControlService::class),
				$c->query(MoneyService::class),
				$c->query(BudgetService::class),
				$c->query(SavingsTargetService::class),
				$c->query(WorkspaceService::class),
				$c->query(CategoryService::class),
				$c->query(WarningEngine::class),
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->query(TransactionService::class),
			);
		});
		$context->registerService(HouseholdYearlyExportService::class, function ($c): HouseholdYearlyExportService {
			return new HouseholdYearlyExportService(
				$c->query(WorkspaceService::class),
				$c->query(SummaryService::class),
				$c->query(AccessControlService::class),
				$c->query(\OCP\IDBConnection::class),
			);
		});

		$context->registerService(TransactionExportService::class, function ($c): TransactionExportService {
			return new TransactionExportService(
				$c->query(WorkspaceService::class),
				$c->query(TransactionService::class),
				$c->query(CategoryService::class),
				$c->query(BookingStatusService::class),
			);
		});

		$context->registerService(WarningEngine::class, function ($c): WarningEngine {
			return new WarningEngine(
				$c->query(MoneyService::class),
			);
		});

		$context->registerService(SnapshotService::class, function ($c): SnapshotService {
			return new SnapshotService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(AccessControlService::class),
				$c->query(WorkspaceService::class),
				$c->query(SummaryService::class),
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->query(AuditLogService::class),
			);
		});

		// Admin section entry — configures global app defaults.
		$context->registerService(AdminSettings::class, function ($c): AdminSettings {
			return new AdminSettings(
				$c->query(\OCP\IConfig::class),
				$c->query(\OCP\L10N\IFactory::class),
				$c->query(\OCP\IURLGenerator::class),
				$c->query(AccessControlService::class),
			);
		});

		$context->registerService(EnsureBudgetCheckSchema::class, function ($c): EnsureBudgetCheckSchema {
			return new EnsureBudgetCheckSchema(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCP\IConfig::class),
			);
		});

		$context->registerService(PruneOrphanedChildRows::class, function ($c): PruneOrphanedChildRows {
			return new PruneOrphanedChildRows(
				$c->query(\OCP\IDBConnection::class),
			);
		});

		$context->registerService(UninstallDropTables::class, function ($c): UninstallDropTables {
			return new UninstallDropTables(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCP\IConfig::class),
				$c->query(IRootFolder::class),
			);
		});

		$context->registerService(EnsureAgentTables::class, function ($c): EnsureAgentTables {
			return new EnsureAgentTables(
				$c->query(\OCP\IDBConnection::class),
			);
		});
		$context->registerService(UninstallAgentTables::class, function ($c): UninstallAgentTables {
			return new UninstallAgentTables(
				$c->query(\OCP\IDBConnection::class),
			);
		});
		$context->registerService(UpgradeBackupService::class, function ($c): UpgradeBackupService {
			return new UpgradeBackupService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCP\IConfig::class),
				$c->query(IRootFolder::class),
				$c->query(IAppManager::class),
				$c->query(ILockingProvider::class),
				$c->query(\Psr\Log\LoggerInterface::class),
			);
		});

		$context->registerService(BackupBeforeUpdate::class, function ($c): BackupBeforeUpdate {
			return new BackupBeforeUpdate(
				$c->query(UpgradeBackupService::class),
			);
		});

		// ── Config & data transfer (test → production) ──────────────────
		$context->registerService(\OCA\BudgetCheck\ConfigTransfer\TransferManifest::class, fn () => new \OCA\BudgetCheck\ConfigTransfer\TransferManifest());
		$context->registerService(\OCA\BudgetCheck\ConfigTransfer\TransferHooks::class, function ($c): \OCA\BudgetCheck\ConfigTransfer\TransferHooks {
			return new \OCA\BudgetCheck\ConfigTransfer\TransferHooks(
				$c->query(AccessControlService::class),
				$c->query(UpgradeBackupService::class),
				$c->query(AuditLogService::class),
				$c->query(\OCP\IUserManager::class),
				$c->query(\OCP\IGroupManager::class),
				$c->query(\Psr\Log\LoggerInterface::class),
			);
		});
		$context->registerService(\OCA\BudgetCheck\ConfigTransfer\TransferPendingStore::class, fn ($c) => new \OCA\BudgetCheck\ConfigTransfer\TransferPendingStore($c->query(IRootFolder::class), $c->query(\OCP\IConfig::class), self::APP_ID,
			$c->query(\Psr\Log\LoggerInterface::class),
		));
		$context->registerService(\OCA\BudgetCheck\ConfigTransfer\TransferReceiptStore::class, fn ($c) => new \OCA\BudgetCheck\ConfigTransfer\TransferReceiptStore($c->query(\OCP\IConfig::class), self::APP_ID));
		$context->registerService(\OCA\BudgetCheck\ConfigTransfer\TransferService::class, function ($c): \OCA\BudgetCheck\ConfigTransfer\TransferService {
			return new \OCA\BudgetCheck\ConfigTransfer\TransferService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCP\IConfig::class),
				$c->query(\OCP\IUserManager::class),
				$c->query(\OCP\IGroupManager::class),
				$c->query(IRootFolder::class),
				$c->query(IAppManager::class),
				$c->query(ILockingProvider::class),
				$c->query(\OCP\IURLGenerator::class),
				$c->query(\Psr\Log\LoggerInterface::class),
				$c->query(\OCA\BudgetCheck\ConfigTransfer\TransferManifest::class),
				$c->query(\OCA\BudgetCheck\ConfigTransfer\TransferHooks::class),
				$c->query(\OCA\BudgetCheck\ConfigTransfer\TransferPendingStore::class),
				$c->query(\OCA\BudgetCheck\ConfigTransfer\TransferReceiptStore::class),
				self::APP_ID,
				$c->query(\OCP\IAppConfig::class),
			);
		});
		$context->registerService(\OCA\BudgetCheck\BackgroundJob\TransferApplyJob::class, function ($c): \OCA\BudgetCheck\BackgroundJob\TransferApplyJob {
			return new \OCA\BudgetCheck\BackgroundJob\TransferApplyJob(
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->query(\OCA\BudgetCheck\ConfigTransfer\TransferService::class),
				$c->query(ILockingProvider::class),
				$c->query(\OCP\BackgroundJob\IJobList::class),
				$c->query(\Psr\Log\LoggerInterface::class),
			);
		});
		$context->registerService(\OCA\BudgetCheck\Controller\TransferApiController::class, function ($c): \OCA\BudgetCheck\Controller\TransferApiController {
			return new \OCA\BudgetCheck\Controller\TransferApiController(
				self::APP_ID,
				$c->query(\OCP\IRequest::class),
				$c->query(\OCA\BudgetCheck\ConfigTransfer\TransferHooks::class),
				$c->query(\OCA\BudgetCheck\ConfigTransfer\TransferService::class),
				$c->query(\OCP\BackgroundJob\IJobList::class),
				$c->query(\OCP\Security\Bruteforce\IThrottler::class),
				$c->query(\OCP\IGroupManager::class),
				$c->query(\OCP\IUserSession::class),
				$c->query(\OCP\L10N\IFactory::class),
			);
		});


		// React to permanent user deletions: remove memberships, scrub configured
		// app-admin entries. Snapshots and historical ledger rows stay intact for audit.
		$context->registerEventListener(UserDeletedEvent::class, UserDeletedListener::class);
		$context->registerEventListener(UserDeletedEvent::class, \OCA\BudgetCheck\Listener\AgentUserDeletedListener::class);

		// React to permanent group deletions: drop workspace group assignments and
		// the directory allow-list entry so authorization never references a ghost group.
		$context->registerEventListener(GroupDeletedEvent::class, GroupDeletedListener::class);
	}

	public function boot(IBootContext $context): void
	{
		$app = $context->getAppContainer();
		// Menu entry only for users with app access — the predicate runs lazily
		// inside NavigationManager::init(), i.e. after basic-auth login on OCS
		// requests. An eager check here sees no user and strips the entry.
		NavGate::register(
			$app,
			'budgetcheck.page.index',
			'app.svg',
			'BudgetCheck',
			11,
			static fn(string $uid): bool => $app->get(AccessControlService::class)->canUseApp($uid),
		);
	}
}
