<?php
/**
 * Shared page header + two-level navigation (sections, then the pages of
 * the current section).
 *
 * @package WPNextGenMigration
 * @var string $slug  Current page slug.
 * @var string $theme Current theme preference.
 */

use WPNextGenMigration\Admin\Admin;

defined( 'ABSPATH' ) || exit;

$wpngm_groups  = Admin::groups();
$wpngm_current = Admin::group_of( $slug );
$wpngm_pages   = Admin::pages();
?>
<header class="wpngm-header">
	<div class="wpngm-brand">
		<span class="dashicons dashicons-shield-alt" aria-hidden="true"></span>
		<h1><?php esc_html_e( 'WP NextGEN Migration', 'wp-nextgen-migration' ); ?></h1>
		<span class="wpngm-version">v<?php echo esc_html( WPNGM_VERSION ); ?></span>
		<?php if ( isset( $c ) && $c->get( 'pro' )->is_active() ) : ?>
			<span class="wpngm-edition wpngm-edition-pro">Pro</span>
		<?php else : ?>
			<span class="wpngm-edition">Lite</span>
		<?php endif; ?>
	</div>
	<label class="wpngm-theme-toggle">
		<span class="screen-reader-text"><?php esc_html_e( 'Color theme', 'wp-nextgen-migration' ); ?></span>
		<select id="wpngm-theme" data-current="<?php echo esc_attr( $theme ); ?>">
			<option value="auto" <?php selected( $theme, 'auto' ); ?>><?php esc_html_e( 'Theme: System', 'wp-nextgen-migration' ); ?></option>
			<option value="light" <?php selected( $theme, 'light' ); ?>><?php esc_html_e( 'Theme: Light', 'wp-nextgen-migration' ); ?></option>
			<option value="dark" <?php selected( $theme, 'dark' ); ?>><?php esc_html_e( 'Theme: Dark', 'wp-nextgen-migration' ); ?></option>
		</select>
	</label>
</header>
<nav class="wpngm-nav" aria-label="<?php esc_attr_e( 'Sections', 'wp-nextgen-migration' ); ?>">
	<?php foreach ( $wpngm_groups as $wpngm_gid => $wpngm_g ) : ?>
		<?php $wpngm_href = '' !== $wpngm_g['landing'] ? Admin::page_url( $wpngm_g['landing'] ) : (string) $wpngm_g['links'][0]['url']; ?>
		<a href="<?php echo esc_url( $wpngm_href ); ?>" class="<?php echo $wpngm_gid === $wpngm_current ? 'is-active' : ''; ?>" <?php echo $wpngm_gid === $wpngm_current ? 'aria-current="true"' : ''; ?>><?php echo esc_html( $wpngm_g['label'] ); ?></a>
	<?php endforeach; ?>
</nav>
<?php $wpngm_sub = $wpngm_groups[ $wpngm_current ] ?? null; ?>
<?php if ( $wpngm_sub && ( count( $wpngm_sub['pages'] ) > 1 || $wpngm_sub['links'] ) ) : ?>
	<nav class="wpngm-subnav" aria-label="<?php echo esc_attr( $wpngm_sub['label'] ); ?>">
		<?php foreach ( $wpngm_sub['pages'] as $wpngm_p ) : ?>
			<a href="<?php echo esc_url( Admin::page_url( $wpngm_p ) ); ?>" class="<?php echo $wpngm_p === $slug ? 'is-active' : ''; ?>" <?php echo $wpngm_p === $slug ? 'aria-current="page"' : ''; ?>><?php echo esc_html( $wpngm_pages[ $wpngm_p ]['title'] ); ?></a>
		<?php endforeach; ?>
		<?php foreach ( $wpngm_sub['links'] as $wpngm_l ) : ?>
			<a href="<?php echo esc_url( (string) $wpngm_l['url'] ); ?>"><?php echo esc_html( (string) $wpngm_l['title'] ); ?></a>
		<?php endforeach; ?>
	</nav>
<?php endif; ?>
<div class="wpngm-live" role="status" aria-live="polite"></div>
