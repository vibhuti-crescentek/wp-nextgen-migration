<?php
/**
 * Table definitions. Tables use the network base prefix so a multisite
 * network has one set of tables (backups and jobs are network-level).
 *
 * dbDelta formatting rules apply: one column per line, two spaces after
 * PRIMARY KEY, "KEY" rather than "INDEX".
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Database;

final class Schema {

	public const TABLES = array( 'jobs', 'logs', 'audit_log', 'locks', 'backups', 'imports', 'schedules', 'destinations', 'backup_copies' );

	public static function table( string $name ): string {
		global $wpdb;
		if ( ! in_array( $name, self::TABLES, true ) ) {
			throw new \InvalidArgumentException( 'Unknown table.' );
		}
		return $wpdb->base_prefix . 'wpngm_' . $name;
	}

	/** @return array<string, string> table => CREATE TABLE statement */
	public static function definitions(): array {
		global $wpdb;
		$c = $wpdb->get_charset_collate();

		return array(
			'jobs'      => 'CREATE TABLE ' . self::table( 'jobs' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uuid char(36) NOT NULL,
  type varchar(64) NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'queued',
  priority tinyint(3) unsigned NOT NULL DEFAULT 10,
  payload longtext NULL,
  checkpoint longtext NULL,
  progress decimal(5,2) NOT NULL DEFAULT 0.00,
  message varchar(255) NOT NULL DEFAULT '',
  attempts smallint(5) unsigned NOT NULL DEFAULT 0,
  max_attempts smallint(5) unsigned NOT NULL DEFAULT 3,
  available_at datetime NOT NULL,
  locked_by varchar(64) NULL,
  locked_until datetime NULL,
  cancel_requested tinyint(1) NOT NULL DEFAULT 0,
  error text NULL,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  started_at datetime NULL,
  updated_at datetime NOT NULL,
  finished_at datetime NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uuid (uuid),
  KEY status_available (status,available_at),
  KEY type_status (type,status)
) $c;",
			'logs'      => 'CREATE TABLE ' . self::table( 'logs' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  job_id bigint(20) unsigned NULL,
  level varchar(10) NOT NULL,
  channel varchar(32) NOT NULL,
  message text NOT NULL,
  context longtext NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY created_at (created_at),
  KEY job_id (job_id),
  KEY level_channel (level,channel)
) $c;",
			'audit_log' => 'CREATE TABLE ' . self::table( 'audit_log' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_at datetime NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  ip varchar(45) NOT NULL DEFAULT '',
  action varchar(64) NOT NULL,
  object_type varchar(32) NOT NULL DEFAULT '',
  object_id varchar(64) NOT NULL DEFAULT '',
  result varchar(16) NOT NULL,
  details longtext NULL,
  prev_hash varchar(96) NOT NULL,
  hash varchar(96) NOT NULL,
  PRIMARY KEY  (id),
  KEY created_at (created_at),
  KEY action (action)
) $c;",
			'locks'     => 'CREATE TABLE ' . self::table( 'locks' ) . " (
  name varchar(100) NOT NULL,
  owner varchar(64) NOT NULL,
  expires_at datetime NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (name)
) $c;",
			'backups'   => 'CREATE TABLE ' . self::table( 'backups' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uuid char(36) NOT NULL,
  type varchar(20) NOT NULL,
  trigger_source varchar(20) NOT NULL DEFAULT 'manual',
  status varchar(20) NOT NULL DEFAULT 'pending',
  label varchar(191) NOT NULL DEFAULT '',
  parent_id bigint(20) unsigned NULL,
  components text NULL,
  size_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
  file_count int(10) unsigned NOT NULL DEFAULT 0,
  archive_path varchar(1024) NOT NULL DEFAULT '',
  manifest_hash char(64) NOT NULL DEFAULT '',
  format_version smallint(5) unsigned NOT NULL DEFAULT 1,
  encrypted tinyint(1) NOT NULL DEFAULT 0,
  key_id varchar(32) NOT NULL DEFAULT '',
  verified tinyint(1) NOT NULL DEFAULT 0,
  verified_at datetime NULL,
  protected tinyint(1) NOT NULL DEFAULT 0,
  clean_status varchar(16) NOT NULL DEFAULT 'unknown',
  job_id bigint(20) unsigned NULL,
  error text NULL,
  warnings text NULL,
  mode varchar(16) NOT NULL DEFAULT 'full',
  schedule_id bigint(20) unsigned NULL,
  portable tinyint(1) NOT NULL DEFAULT 0,
  kdf text NULL,
  key_material text NULL,
  source_site varchar(255) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  completed_at datetime NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uuid (uuid),
  KEY status_created (status,created_at),
  KEY parent_id (parent_id),
  KEY schedule_id (schedule_id)
) $c;",
			'imports'   => 'CREATE TABLE ' . self::table( 'imports' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uuid char(36) NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'uploading',
  source varchar(10) NOT NULL DEFAULT 'upload',
  filename varchar(255) NOT NULL DEFAULT '',
  size_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
  received_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
  backup_uuid char(36) NOT NULL DEFAULT '',
  backup_id bigint(20) unsigned NULL,
  job_id bigint(20) unsigned NULL,
  portable tinyint(1) NOT NULL DEFAULT 0,
  error text NULL,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uuid (uuid),
  KEY status (status)
) $c;",
			'schedules' => 'CREATE TABLE ' . self::table( 'schedules' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(191) NOT NULL DEFAULT '',
  enabled tinyint(1) NOT NULL DEFAULT 1,
  frequency varchar(20) NOT NULL DEFAULT 'daily',
  time_of_day char(5) NOT NULL DEFAULT '03:00',
  weekday tinyint(3) unsigned NOT NULL DEFAULT 0,
  monthday tinyint(3) unsigned NOT NULL DEFAULT 1,
  interval_hours smallint(5) unsigned NOT NULL DEFAULT 24,
  backup longtext NULL,
  retention text NULL,
  next_run_at datetime NULL,
  last_run_at datetime NULL,
  last_status varchar(20) NOT NULL DEFAULT '',
  last_backup_id bigint(20) unsigned NULL,
  last_job_id bigint(20) unsigned NULL,
  failures smallint(5) unsigned NOT NULL DEFAULT 0,
  since_full smallint(5) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY due (enabled,next_run_at)
) $c;",
			'destinations'  => 'CREATE TABLE ' . self::table( 'destinations' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(191) NOT NULL DEFAULT '',
  type varchar(20) NOT NULL,
  config longtext NULL,
  enabled tinyint(1) NOT NULL DEFAULT 1,
  auto_sync tinyint(1) NOT NULL DEFAULT 0,
  keep_remote smallint(5) unsigned NOT NULL DEFAULT 0,
  last_test_at datetime NULL,
  last_status varchar(20) NOT NULL DEFAULT '',
  last_error text NULL,
  usage_used bigint(20) unsigned NULL,
  usage_total bigint(20) unsigned NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY enabled (enabled)
) $c;",
			'backup_copies' => 'CREATE TABLE ' . self::table( 'backup_copies' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  backup_id bigint(20) unsigned NULL,
  backup_uuid char(36) NOT NULL,
  destination_id bigint(20) unsigned NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'pending',
  remote_path varchar(1024) NOT NULL DEFAULT '',
  bytes bigint(20) unsigned NOT NULL DEFAULT 0,
  job_id bigint(20) unsigned NULL,
  uploaded_at datetime NULL,
  locked_until datetime NULL,
  error text NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY backup_dest (backup_uuid,destination_id),
  KEY backup_id (backup_id),
  KEY destination_id (destination_id)
) $c;",
		);
	}
}
