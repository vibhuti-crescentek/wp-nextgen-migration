<?php
declare(strict_types=1);

namespace WPNextGenMigration\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WPNextGenMigration\Pro\FeatureCatalog;
use WPNextGenMigration\Pro\NotEntitledException;
use WPNextGenMigration\Pro\NullProBridge;
use WPNextGenMigration\Pro\ProBridge;
use WPNextGenMigration\Pro\ProLinks;

final class ProSeamsTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['wpngm_test_filters']['wpngm_purchase_url'] );
	}

	public function test_catalog_has_exactly_the_spec_feature_ids(): void {
		$expected = array(
			'ai_migration_planner', 'migration_rehearsal', 'migration_drift_detection', 'advanced_migration_recovery',
			'intelligent_backup_scheduler', 'incremental_backup', 'backup_integrity_monitoring', 'immutable_backup_protection',
			'ai_threatguard', 'ransomware_detection', 'ai_incident_investigator', 'ai_recovery_assistant',
			'website_digital_twin', 'ai_health_intelligence', 'smart_restore', 'selective_restore',
			'ai_operations_agent', 'multi_site_management', 'agency_reporting', 'white_label_reports', 'pre_update_backup',
		);
		$ids = array_keys( FeatureCatalog::all() );
		sort( $ids );
		sort( $expected );
		self::assertSame( $expected, $ids );
		self::assertTrue( FeatureCatalog::is_known( 'ai_threatguard' ) );
		self::assertFalse( FeatureCatalog::is_known( 'made_up' ) );
	}

	public function test_only_released_features_are_marked_available(): void {
		$available = array_keys( array_filter( FeatureCatalog::all(), static fn( $f ) => $f['available'] ) );
		sort( $available );
		self::assertSame( array( 'advanced_migration_recovery', 'agency_reporting', 'ai_health_intelligence', 'ai_incident_investigator', 'ai_migration_planner', 'ai_operations_agent', 'ai_recovery_assistant', 'ai_threatguard', 'backup_integrity_monitoring', 'immutable_backup_protection', 'incremental_backup', 'intelligent_backup_scheduler', 'migration_drift_detection', 'migration_rehearsal', 'multi_site_management', 'pre_update_backup', 'ransomware_detection', 'selective_restore', 'smart_restore', 'website_digital_twin', 'white_label_reports' ), $available );
		foreach ( FeatureCatalog::all() as $f ) {
			self::assertNotSame( '', $f['label'] );
			self::assertNotSame( '', $f['description'] );
		}
	}

	public function test_null_bridge_locks_everything(): void {
		$b = new NullProBridge();
		self::assertInstanceOf( ProBridge::class, $b );
		self::assertFalse( $b->is_active() );
		foreach ( array_keys( FeatureCatalog::all() ) as $id ) {
			self::assertFalse( $b->allows( $id ) );
			self::assertSame( 'locked', $b->state( $id ) );
			self::assertNotSame( '', $b->message( $id ) );
		}
	}

	public function test_purchase_url_carries_feature_and_is_empty_when_unconfigured(): void {
		self::assertSame( '', ProLinks::purchase_url( 'ai_threatguard' ) );
		$GLOBALS['wpngm_test_filters']['wpngm_purchase_url'] = 'https://shop.example/buy?plan=pro';
		$url = ProLinks::purchase_url( 'ai_threatguard' );
		self::assertStringStartsWith( 'https://shop.example/buy?plan=pro&', $url );
		self::assertStringContainsString( 'feature=ai_threatguard', $url );
		self::assertStringContainsString( 'utm_source=plugin', $url );
		self::assertStringNotContainsString( 'feature=', ProLinks::purchase_url() );
	}

	public function test_purchase_url_rejects_non_http_schemes(): void {
		$GLOBALS['wpngm_test_filters']['wpngm_purchase_url'] = 'javascript:alert(1)';
		self::assertSame( '', ProLinks::purchase_url( 'ai_threatguard' ) );
	}

	public function test_not_entitled_exception_names_feature(): void {
		$e = new NotEntitledException( 'incremental_backup' );
		self::assertSame( 'incremental_backup', $e->feature() );
		self::assertSame( 403, $e->getCode() );
	}
}
