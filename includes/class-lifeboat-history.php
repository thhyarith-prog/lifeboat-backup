<?php
/**
 * Backup history: what exists locally and on each cloud destination.
 *
 * @package Lifeboat_Backup
 */

defined( 'ABSPATH' ) || exit;

class Lifeboat_History {

	const OPTION = 'lifeboat_history';
	const MAX    = 300;

	public static function all() {
		$h = get_option( self::OPTION, array() );
		$h = is_array( $h ) ? $h : array();
		foreach ( $h as $id => $e ) {
			if ( ! is_array( $e ) || empty( $e['id'] ) || ! isset( $e['time'], $e['components'], $e['files'] ) || ! is_numeric( $e['time'] ) || ! is_array( $e['components'] ) || ! is_array( $e['files'] ) ) {
				unset( $h[ $id ] ); // One damaged line must not take the whole list down.
				continue;
			}
			$h[ $id ]['kind']   = self::kind( $e['components'] );
			$h[ $id ]['remote'] = isset( $e['remote'] ) ? (array) $e['remote'] : array();
		}
		return self::newest_first( $h );
	}

	private static function newest_first( array $h ) {
		uasort(
			$h,
			function ( $a, $b ) {
				return (int) $b['time'] <=> (int) $a['time'];
			}
		);
		return $h;
	}

	public static function get( $id ) {
		$h = self::all();
		return isset( $h[ $id ] ) ? $h[ $id ] : null;
	}

	public static function put( array $entry ) {
		$h                 = self::all();
		$h[ $entry['id'] ] = $entry;
		if ( count( $h ) > self::MAX ) {
			$h = array_slice( self::newest_first( $h ), 0, self::MAX, true );
		}
		update_option( self::OPTION, $h, false );
	}

	public static function remove( $id ) {
		$h = self::all();
		unset( $h[ $id ] );
		update_option( self::OPTION, $h, false );
	}

	public static function local_dir( $id ) {
		return Lifeboat_Util::backup_dir() . '/' . sanitize_file_name( $id );
	}

	public static function has_local( $id ) {
		return is_file( self::local_dir( $id ) . '/manifest.json' );
	}

	/** Pick up backups found on disk that are missing from the history (e.g. after a DB restore). */
	public static function sync_local() {
		Lifeboat_Bundle::adopt_dropped();
		$job     = Lifeboat_Runner::job();
		$running = Lifeboat_Runner::is_active( $job ) ? $job['id'] : '';
		$h       = self::all();
		$changed = false;
		foreach ( (array) glob( Lifeboat_Util::backup_dir() . '/*/manifest.json' ) as $mf ) {
			$m = Lifeboat_Util::read_json( $mf );
			if ( ! $m || empty( $m['id'] ) || isset( $h[ $m['id'] ] ) ) {
				continue;
			}
			try {
				Lifeboat_Bundle::check( $m );
			} catch ( Throwable $e ) {
				continue; // Not a backup of ours, or damaged.
			}
			$h[ $m['id'] ] = self::entry_from_manifest( $m );
			$changed       = true;
		}
		foreach ( $h as $id => $e ) {
			$local = self::has_local( $id );
			if ( $local !== ! empty( $e['local'] ) ) {
				$h[ $id ]['local'] = $local;
				$changed           = true;
			}
			// Nothing left anywhere (finished and pruned, or an abandoned attempt): drop it,
			// unless it is the backup currently being written.
			if ( ! $local && empty( $e['remote'] ) && $id !== $running ) {
				unset( $h[ $id ] );
				$changed = true;
			}
		}
		if ( $changed ) {
			update_option( self::OPTION, $h, false );
		}
	}

	public static function entry_from_manifest( array $m ) {
		$files = array();
		$size  = 0;
		foreach ( $m['parts'] as $name => $p ) {
			$files[ $name ] = array(
				'size'      => $p['size'],
				'sha1'      => isset( $p['sha1'] ) ? $p['sha1'] : '',
				'component' => $p['component'],
				'enc'       => ! empty( $p['enc'] ),
			);
			$size          += $p['size'];
		}
		$bundle = ! empty( $m['bundle'] ) ? sanitize_file_name( $m['bundle'] ) : '';
		if ( $bundle ) {
			// One file. Its archives are checked one by one against the checksums in the manifest.
			$real  = @filesize( self::local_dir( $m['id'] ) . '/' . $bundle ); // phpcs:ignore
			$size  = $real ? $real : $size;
			$files = array(
				$bundle => array(
					'size'      => $size,
					'sha1'      => '',
					'component' => 'all',
					'enc'       => ! empty( $m['encryption'] ),
				),
			);
		}
		return array(
			'id'         => $m['id'],
			'time'       => $m['time'],
			'trigger'    => isset( $m['trigger'] ) ? $m['trigger'] : 'manual',
			'components' => $m['components'],
			'kind'       => self::kind( $m['components'] ),
			'files'      => $files,
			'bundle'     => $bundle,
			'size'       => $size,
			'local'      => true,
			'remote'     => array(),
			'status'     => 'done',
			'site'       => isset( $m['home'] ) ? $m['home'] : '',
			'encryption' => isset( $m['encryption'] ) ? $m['encryption'] : null,
		);
	}

	/** Kept separately: database only, "full" (with the uploads), and quick ones without uploads. */
	public static function kind( array $components ) {
		if ( array( 'db' ) === array_values( $components ) ) {
			return 'db';
		}
		return in_array( 'uploads', $components, true ) ? 'full' : 'partial';
	}
}
