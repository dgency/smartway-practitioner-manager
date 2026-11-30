<?php
/**
 * Role helpers: the existing `practitioner` role, staff detection, role snapshot and restore, admin capability.
 *
 * @package Smartway_Practitioner_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The plugin never creates, edits or removes a role DEFINITION. It only adds or removes the existing
 * `practitioner` role on individual users (WP_User::add_role / remove_role), always on a user loaded with
 * get_userdata() (never the current-user object, which the design's "View shop as" changes in memory).
 */
class SPM_Roles {

	/** The approved-practitioner role (created by the existing site, not by this plugin). */
	const ROLE = 'practitioner';

	/** The retail role removed on approval and given back when a revoked user has no role left. */
	const CUSTOMER = 'customer';

	/** Capability for every admin page and action of the plugin. */
	const CAP = 'manage_smartway_practitioners';

	/**
	 * Capabilities that make a role a staff (privileged) role. Such roles are never given back by restore() and never
	 * saved in prev_roles by the sync hooks, so the approval path only ever restores retail-level roles.
	 */
	const STAFF_CAPS = array( 'edit_posts', 'manage_woocommerce', 'list_users', 'promote_users', 'edit_users', 'create_users', 'manage_options', self::CAP );

	/**
	 * Service hook-up (nothing to hook).
	 *
	 * @return void
	 */
	public function init(): void {}

	/**
	 * True when the practitioner role exists on this site.
	 *
	 * @return bool
	 */
	public static function role_exists(): bool {
		return (bool) get_role( self::ROLE );
	}

	/**
	 * Gives the admin capability to the administrator role (no-op when it already has it).
	 *
	 * @return void
	 */
	public static function add_cap(): void {
		$role = get_role( 'administrator' );
		if ( $role && ! $role->has_cap( self::CAP ) ) {
			$role->add_cap( self::CAP );
		}
	}

	/**
	 * Removes the admin capability from every role (uninstall only).
	 *
	 * @return void
	 */
	public static function remove_cap(): void {
		$roles = wp_roles();
		foreach ( array_keys( $roles->roles ) as $name ) {
			$role = get_role( $name );
			if ( $role && $role->has_cap( self::CAP ) ) {
				$role->remove_cap( self::CAP );
			}
		}
	}

	/**
	 * Loads a fresh WP_User from an ID or a user object.
	 *
	 * @param int|WP_User $user User.
	 * @return WP_User|null
	 */
	public static function load( $user ): ?WP_User {
		$id = $user instanceof WP_User ? (int) $user->ID : (int) $user;
		if ( $id <= 0 ) {
			return null;
		}
		$fresh = get_userdata( $id );
		return $fresh instanceof WP_User ? $fresh : null;
	}

	/**
	 * Staff accounts: users who can edit posts, or the design plugin's dxd_is_staff() when it exists.
	 *
	 * @param int|WP_User $user User.
	 * @return bool
	 */
	public static function is_staff( $user ): bool {
		$user = self::load( $user );
		if ( ! $user ) {
			return false;
		}
		if ( user_can( $user, 'edit_posts' ) ) {
			return true;
		}
		return function_exists( 'dxd_is_staff' ) && (bool) dxd_is_staff( $user );
	}

	/**
	 * True when a role DEFINITION grants a staff capability (STAFF_CAPS), e.g. administrator, editor, shop_manager.
	 * A role that no longer exists counts as privileged (it cannot be checked, so it is never given back).
	 *
	 * @param string $role Role key.
	 * @return bool
	 */
	public static function is_privileged_role( string $role ): bool {
		$definition = get_role( $role );
		if ( ! $definition ) {
			return true;
		}
		foreach ( self::STAFF_CAPS as $cap ) {
			if ( $definition->has_cap( $cap ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Only the retail-level roles of a list (no practitioner role, no staff roles).
	 *
	 * @param string[] $roles Role keys.
	 * @return string[]
	 */
	public static function retail_roles( array $roles ): array {
		$out = array();
		foreach ( $roles as $role ) {
			$role = sanitize_key( (string) $role );
			if ( '' !== $role && self::ROLE !== $role && ! self::is_privileged_role( $role ) ) {
				$out[] = $role;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Roles of a user as stored in the database.
	 *
	 * @param int|WP_User $user User.
	 * @return string[]
	 */
	public static function roles_of( $user ): array {
		$user = self::load( $user );
		return $user ? array_values( array_map( 'strval', (array) $user->roles ) ) : array();
	}

	/**
	 * True when the user (as stored) has the practitioner role.
	 *
	 * @param int|WP_User $user User.
	 * @return bool
	 */
	public static function has_practitioner_role( $user ): bool {
		return in_array( self::ROLE, self::roles_of( $user ), true );
	}

	/**
	 * Snapshot of a user's roles before a change.
	 *
	 * @param int|WP_User $user User.
	 * @return string[]
	 */
	public static function snapshot( $user ): array {
		return self::roles_of( $user );
	}

	/**
	 * JSON for the prev_roles column.
	 *
	 * @param string[] $roles Roles.
	 * @return string
	 */
	public static function encode( array $roles ): string {
		return (string) wp_json_encode( array_values( array_unique( array_map( 'sanitize_key', $roles ) ) ) );
	}

	/**
	 * Roles from a prev_roles value.
	 *
	 * @param string|null $json JSON array.
	 * @return string[]
	 */
	public static function decode( $json ): array {
		$roles = json_decode( (string) $json, true );
		return is_array( $roles ) ? array_values( array_filter( array_map( 'sanitize_key', $roles ) ) ) : array();
	}

	/**
	 * Approval role change: add practitioner, remove customer, keep every other role.
	 * Sets SPM_Approval::$busy so the sync hooks ignore the change.
	 *
	 * @param int $user_id User ID.
	 * @return array|WP_Error The roles the user had BEFORE the change.
	 */
	public static function grant( int $user_id ) {
		$user = self::load( $user_id );
		if ( ! $user ) {
			return new WP_Error( 'spm_no_user', __( 'The account no longer exists.', 'smartway-practitioner-manager' ) );
		}
		if ( ! self::role_exists() ) {
			return new WP_Error( 'spm_no_role', __( 'The practitioner role does not exist on this site, so nothing was changed.', 'smartway-practitioner-manager' ) );
		}
		$before = self::snapshot( $user );
		$was    = self::set_busy( true );
		try {
			if ( ! in_array( self::ROLE, $before, true ) ) {
				$user->add_role( self::ROLE );
			}
			if ( in_array( self::CUSTOMER, (array) $user->roles, true ) ) {
				$user->remove_role( self::CUSTOMER );
			}
		} finally {
			self::set_busy( $was );
		}
		return $before;
	}

	/**
	 * Revoke role change: remove practitioner, give back the saved roles (without practitioner, only roles that
	 * still exist, and never a staff role: see is_privileged_role()), or customer when the user has no role left.
	 *
	 * @param int      $user_id    User ID.
	 * @param string[] $prev_roles Roles saved at approval.
	 * @param string[] $skipped    Set to the saved staff roles that were NOT given back (for the event message).
	 * @return array|WP_Error The roles the user has AFTER the change.
	 */
	public static function restore( int $user_id, array $prev_roles, &$skipped = null ) {
		$skipped = array();
		$user    = self::load( $user_id );
		if ( ! $user ) {
			return new WP_Error( 'spm_no_user', __( 'The account no longer exists.', 'smartway-practitioner-manager' ) );
		}
		$was = self::set_busy( true );
		try {
			if ( in_array( self::ROLE, (array) $user->roles, true ) ) {
				$user->remove_role( self::ROLE );
			}
			foreach ( $prev_roles as $role ) {
				$role = sanitize_key( (string) $role );
				if ( '' === $role || self::ROLE === $role || ! get_role( $role ) || in_array( $role, (array) $user->roles, true ) ) {
					continue;
				}
				if ( self::is_privileged_role( $role ) ) {
					$skipped[] = $role;
					continue;
				}
				$user->add_role( $role );
			}
			if ( empty( $user->roles ) && get_role( self::CUSTOMER ) ) {
				$user->add_role( self::CUSTOMER );
			}
		} finally {
			self::set_busy( $was );
		}
		return self::roles_of( $user_id );
	}

	/**
	 * Sets SPM_Approval::$busy and returns the previous value.
	 *
	 * @param bool $busy New value.
	 * @return bool
	 */
	private static function set_busy( bool $busy ): bool {
		if ( ! class_exists( 'SPM_Approval' ) ) {
			return false;
		}
		$was                = (bool) SPM_Approval::$busy;
		SPM_Approval::$busy = $busy;
		return $was;
	}

	/**
	 * Translated names of roles, for messages.
	 *
	 * @param string[] $roles Role keys.
	 * @return string
	 */
	public static function names( array $roles ): string {
		if ( empty( $roles ) ) {
			return __( 'none', 'smartway-practitioner-manager' );
		}
		$names = wp_roles()->get_names();
		$out   = array();
		foreach ( $roles as $role ) {
			$out[] = isset( $names[ $role ] ) ? translate_user_role( $names[ $role ] ) : $role;
		}
		return implode( ', ', $out );
	}
}
