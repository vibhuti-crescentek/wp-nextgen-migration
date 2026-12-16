<?php
/**
 * The catalog of Pro feature identifiers (entitlement ids). Shared by Lite
 * (locked cards, upgrade links) and Pro (entitlement checks). "available"
 * means the feature is implemented in this release; the others are
 * reserved ids shown as "coming soon".
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Pro;

final class FeatureCatalog {

	/** Implemented in this release. */
	private const RELEASED = array( 'incremental_backup', 'pre_update_backup', 'ai_migration_planner', 'migration_rehearsal', 'migration_drift_detection', 'ai_threatguard', 'ransomware_detection', 'ai_incident_investigator', 'ai_recovery_assistant', 'multi_site_management', 'agency_reporting', 'white_label_reports', 'website_digital_twin', 'ai_health_intelligence', 'smart_restore', 'selective_restore', 'ai_operations_agent', 'backup_integrity_monitoring', 'immutable_backup_protection', 'intelligent_backup_scheduler', 'advanced_migration_recovery' );

	/** @return array<string, array{label: string, description: string, group: string, available: bool}> */
	public static function all(): array {
		$f = array(
			'ai_migration_planner'         => array( 'migration', __( 'AI Migration Planner', 'wp-nextgen-migration' ), __( 'Analyses both environments and produces a step-by-step migration plan with risk estimates.', 'wp-nextgen-migration' ) ),
			'migration_rehearsal'          => array( 'migration', __( 'Migration Rehearsal', 'wp-nextgen-migration' ), __( 'Dry-run a migration and get a readiness score before touching the destination.', 'wp-nextgen-migration' ) ),
			'migration_drift_detection'    => array( 'migration', __( 'Migration Drift Detection', 'wp-nextgen-migration' ), __( 'Compares source and destination after migration and reports what differs.', 'wp-nextgen-migration' ) ),
			'advanced_migration_recovery'  => array( 'migration', __( 'Advanced Migration Recovery', 'wp-nextgen-migration' ), __( 'Checkpointed, resumable migrations with guided recovery.', 'wp-nextgen-migration' ) ),
			'intelligent_backup_scheduler' => array( 'backup', __( 'Intelligent Backup Scheduler', 'wp-nextgen-migration' ), __( 'Recommends backup schedules from site activity and change frequency.', 'wp-nextgen-migration' ) ),
			'incremental_backup'           => array( 'backup', __( 'Incremental & Differential Backups', 'wp-nextgen-migration' ), __( 'Back up only the files that changed since the previous backup.', 'wp-nextgen-migration' ) ),
			'pre_update_backup'            => array( 'backup', __( 'Pre-Update Backups', 'wp-nextgen-migration' ), __( 'Automatically backs up a plugin or theme right before WordPress updates it.', 'wp-nextgen-migration' ) ),
			'backup_integrity_monitoring'  => array( 'backup', __( 'Backup Integrity Monitoring', 'wp-nextgen-migration' ), __( 'Periodic integrity checks and a backup reliability score.', 'wp-nextgen-migration' ) ),
			'immutable_backup_protection'  => array( 'backup', __( 'Immutable Backup Protection', 'wp-nextgen-migration' ), __( 'Object lock and protected deletion so a compromised admin cannot erase recovery points.', 'wp-nextgen-migration' ) ),
			'ai_threatguard'               => array( 'security', __( 'AI ThreatGuard', 'wp-nextgen-migration' ), __( 'Attack-aware backups: detects suspicious changes and preserves known-good recovery points.', 'wp-nextgen-migration' ) ),
			'ransomware_detection'         => array( 'security', __( 'Ransomware Detection', 'wp-nextgen-migration' ), __( 'Detects mass file modification and backup deletion attempts.', 'wp-nextgen-migration' ) ),
			'ai_incident_investigator'     => array( 'security', __( 'AI Incident Investigator', 'wp-nextgen-migration' ), __( 'Explains what happened, when it started and what changed.', 'wp-nextgen-migration' ) ),
			'ai_recovery_assistant'        => array( 'security', __( 'AI Recovery Assistant', 'wp-nextgen-migration' ), __( 'Builds a recovery plan with the recommended clean restore point.', 'wp-nextgen-migration' ) ),
			'website_digital_twin'         => array( 'intelligence', __( 'Website Digital Twin', 'wp-nextgen-migration' ), __( 'A continuously updated technical profile of your site for predictions and drift detection.', 'wp-nextgen-migration' ) ),
			'ai_health_intelligence'       => array( 'intelligence', __( 'AI Health Intelligence', 'wp-nextgen-migration' ), __( 'Health score, conflict prediction and performance diagnostics with clear fixes.', 'wp-nextgen-migration' ) ),
			'smart_restore'                => array( 'restore', __( 'Smart Restore', 'wp-nextgen-migration' ), __( 'Recommends the safest restore point and previews conflicts before restoring.', 'wp-nextgen-migration' ) ),
			'selective_restore'            => array( 'restore', __( 'Selective Restore', 'wp-nextgen-migration' ), __( 'Restore individual files, folders, tables, plugins or themes.', 'wp-nextgen-migration' ) ),
			'ai_operations_agent'          => array( 'intelligence', __( 'AI Operations Agent', 'wp-nextgen-migration' ), __( 'Ask in plain language; actions run through approved, audited tools only.', 'wp-nextgen-migration' ) ),
			'multi_site_management'        => array( 'agency', __( 'Multi-Site Management', 'wp-nextgen-migration' ), __( 'Manage backups, health and alerts for many sites from one dashboard.', 'wp-nextgen-migration' ) ),
			'agency_reporting'             => array( 'agency', __( 'Agency Reporting', 'wp-nextgen-migration' ), __( 'Scheduled client reports on backups, health and security.', 'wp-nextgen-migration' ) ),
			'white_label_reports'          => array( 'agency', __( 'White-Label Reports', 'wp-nextgen-migration' ), __( 'Reports carrying your agency branding.', 'wp-nextgen-migration' ) ),
		);
		$out = array();
		foreach ( $f as $id => $row ) {
			$out[ $id ] = array(
				'label'       => $row[1],
				'description' => $row[2],
				'group'       => $row[0],
				'available'   => in_array( $id, self::RELEASED, true ),
			);
		}
		return $out;
	}

	public static function is_known( string $feature ): bool {
		return 1 === preg_match( '/^[a-z0-9_]{1,64}$/', $feature ) && isset( self::all()[ $feature ] );
	}

	/** @return list<string> */
	public static function ids(): array {
		return array_keys( self::all() );
	}
}
