<?php
namespace MarchePotier;
defined( 'ABSPATH' ) || exit;

/**
 * Verrou par table d'options pour dépôts, fichiers, affectations, notes et réservations d’emails.
 * Il n’est pas réentrant : ne pas acquérir un second verrou dans une fonction appelée sous verrou.
 * Toujours libérer dans finally. Ce verrou ne remplace ni une transaction ni un numéro de révision.
 *
 * Chaque verrou porte une portée pour ne pas sérialiser des candidats différents :
 * « draft:<brouillon> » pour les pièces et l'état du formulaire, « apply:<email> » pour la
 * validation finale, « vote:<candidature> », « decision:<candidature> », « record:<candidature> »,
 * « edition:<édition> », « mail:<candidature>:<destinataire> ». La portée « global » conserve
 * l'ancienne ligne `_marcpo_submission_lock` pour les migrations réellement globales.
 */
final class SubmissionLock {
	private const OPTION = '_marcpo_submission_lock';
	private const OPTION_PREFIX = '_marcpo_submission_lock_';
	private static string $owner = '';
	private static string $option = '';
	private static bool $shutdown_registered = false;
	private static bool $storage_error = false;

	/** Nom de ligne stable pour une portée ; la portée globale garde le nom historique. */
	public static function name( string $scope ): string {
		return 'global' === $scope ? self::OPTION : self::OPTION_PREFIX . substr( hash( 'sha256', $scope ), 0, 32 );
	}

	/**
	 * L'index unique d'option_name arbitre les requêtes concurrentes, même avec un cache persistant.
	 * INSERT IGNORE est aussi utilisé par le verrou de WP_Upgrader et traduit par l'intégration SQLite.
	 * Un verrou plus vieux que « stale » est repris par un UPDATE conditionnel : une requête tuée
	 * (délai serveur, mémoire, coupure) ne doit pas bloquer indéfiniment le site. Une opération
	 * légitime dure des secondes ; elle ne doit jamais être volée avant ce seuil.
	 */
	public static function acquire( string $scope = 'global' ): bool {
		global $wpdb;
		self::$storage_error = false;
		if ( '' !== self::$owner ) { return false; }
		$name = self::name( $scope );
		$owner = bin2hex( random_bytes( 32 ) ) . ':' . time();
		$wait = (float) apply_filters( 'marcpo_lock_wait_seconds', 10 );
		// Un envoi de pièce dure des secondes : inutile d'immobiliser un worker dix secondes sur cette portée.
		if ( str_starts_with( $scope, 'draft:' ) ) { $wait = min( $wait, max( 1.0, (float) apply_filters( 'marcpo_lock_draft_wait_seconds', 3 ) ) ); }
		$stale = max( 60, (int) apply_filters( 'marcpo_lock_stale_seconds', 600 ) );
		// Un envoi de pièce dure des secondes : un verrou de brouillon abandonné est repris plus vite.
		if ( str_starts_with( $scope, 'draft:' ) ) { $stale = min( $stale, max( 30, (int) apply_filters( 'marcpo_lock_draft_stale_seconds', 120 ) ) ); }
		$deadline = microtime( true ) + max( 0.0, $wait );
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic insert-only mutex in a private, non-autoloaded option; never read or modify through an option cache.
			$result = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, $name, $owner, 'no' ) );
			if ( false === $result ) { self::$storage_error = true; return false; }
			if ( 1 === $result || self::take_stale( $name, $owner, $stale ) ) {
				self::$owner = $owner;
				self::$option = $name;
				if ( ! self::$shutdown_registered ) { register_shutdown_function( array( self::class, 'release' ) ); self::$shutdown_registered = true; }
				return true;
			}
			if ( microtime( true ) >= $deadline ) { return false; }
			usleep( 50000 );
		} while ( true );
	}
	/** Reprend une ligne orpheline par comparaison de l'ancienne valeur ; ne vole jamais un verrou frais. */
	private static function take_stale( string $name, string $owner, int $stale ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the exact stored value bypassing the option cache, then updates it atomically.
		$current = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name ) );
		if ( ! is_string( $current ) || ! preg_match( '/:([0-9]{9,})$/', $current, $matches ) || time() - (int) $matches[1] < $stale ) { return false; }
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional takeover: only the process that saw this exact stale value wins.
		$updated = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $wpdb->options, $owner, $name, $current ) );
		return 1 === $updated;
	}
	/** Distingue une écriture impossible d'un verrou déjà détenu, sans exposer de détail SQL. */
	public static function error(): \WP_Error {
		return self::$storage_error
			? new \WP_Error( 'marcpo_lock_storage', __( 'Le verrou d’enregistrement est indisponible. Contactez l’administrateur du site.', 'poterie-navarraise-market-manager' ) )
			: new \WP_Error( 'marcpo_lock_busy', __( 'Un autre enregistrement est en cours. Réessayez dans quelques instants. Si le message persiste, contactez l’administrateur du site.', 'poterie-navarraise-market-manager' ) );
	}
	public static function release(): void {
		global $wpdb;
		if ( '' === self::$owner ) { return; }
		// Table mémorisée pour switch_to_blog ; seule la requête propriétaire peut libérer cette ligne.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional owner release bypasses caches and must not delete another request's lock.
		$result = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, self::$option, self::$owner ) );
		if ( false !== $result ) { self::$owner = ''; self::$option = ''; }
	}
	/** Filet de sécurité au chargement de l'administration : purge les lignes abandonnées depuis une heure. */
	public static function sweep(): void {
		global $wpdb;
		if ( get_transient( 'marcpo_lock_sweep' ) ) { return; }
		set_transient( 'marcpo_lock_sweep', 1, 10 * MINUTE_IN_SECONDS );
		$limit = max( 900, (int) apply_filters( 'marcpo_lock_sweep_seconds', HOUR_IN_SECONDS ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One indexed LIKE scan of the private lock rows, guarded by a transient.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( self::OPTION ) . '%' ) );
		foreach ( (array) $rows as $row ) {
			if ( ! preg_match( '/:([0-9]{9,})$/', (string) $row->option_value, $matches ) || time() - (int) $matches[1] < $limit ) { continue; }
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional deletion of this exact stale value only.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, $row->option_name, $row->option_value ) );
		}
	}
}
