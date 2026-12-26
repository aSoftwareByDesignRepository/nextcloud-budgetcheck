<?php

declare(strict_types=1);

namespace OCA\BudgetCheck\Tests\Unit\Migration;

use OCA\BudgetCheck\Migration\Version1031Date20261221170000;
use PHPUnit\Framework\TestCase;

/**
 * Contract for the FIRE column-shortening migration (PRODUCT-SPEC §0.1):
 * every renamed column fits the 30-char portability ceiling and no migration
 * declares an over-long addColumn name again.
 */
final class FireColumnRenameMigrationTest extends TestCase
{
	public function testMigrationClassExistsAndUsesGuardedPerPlatformRename(): void
	{
		self::assertTrue(class_exists(Version1031Date20261221170000::class));
		$src = (string)file_get_contents(
			dirname(__DIR__, 3) . '/lib/Migration/Version1031Date20261221170000.php'
		);
		// Version1005 pattern: prefix from IConfig, existence guards, every platform.
		self::assertStringContainsString("getSystemValue('dbtableprefix'", $src);
		self::assertStringContainsString('tableExists', $src);
		// Schema introspection instead of SELECT probes: Oracle rejects >30-char
		// output column names, so column existence must be read from the schema wrapper.
		self::assertStringContainsString('schemaClosure', $src);
		self::assertStringContainsString('hasColumn', $src);
		self::assertStringNotContainsString('selectColumnFails', $src);
		self::assertStringContainsString('PLATFORM_MYSQL', $src);
		self::assertStringContainsString('PLATFORM_ORACLE', $src);
		self::assertStringContainsString('PLATFORM_POSTGRES', $src);
		self::assertStringContainsString('PLATFORM_SQLITE', $src);
		self::assertStringNotContainsString('->getPrefix()', $src);
	}

	public function testRenameMapTargetsAreShortAndDistinct(): void
	{
		$map = (new \ReflectionClassConstant(Version1031Date20261221170000::class, 'RENAMES'))->getValue();
		self::assertSame([
			'fire_annual_spending_override_minor' => 'fire_annual_override_minor',
			'fire_secure_income_monthly_minor' => 'fire_secure_monthly_minor',
			'fire_secure_income_starts_years' => 'fire_secure_starts_years',
		], $map);
		foreach ($map as $old => $new) {
			self::assertLessThanOrEqual(30, strlen($new), $new);
			self::assertGreaterThan(30, strlen($old), $old);
		}
	}

	public function testNoMigrationDeclaresAnOverLongColumn(): void
	{
		$files = glob(dirname(__DIR__, 3) . '/lib/Migration/Version*.php') ?: [];
		self::assertNotEmpty($files);
		$violations = [];
		foreach ($files as $file) {
			$src = (string)file_get_contents($file);
			if (preg_match_all("/addColumn\\(\\s*'([a-zA-Z0-9_]+)'/", $src, $matches) === false) {
				continue;
			}
			foreach ($matches[1] as $column) {
				if (strlen($column) > 30) {
					$violations[] = basename($file) . ':' . $column;
				}
			}
		}
		self::assertSame([], $violations);
	}
}
