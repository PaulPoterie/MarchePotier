<?php
namespace MarchePotier;
defined( 'ABSPATH' ) || exit;

/**
 * Export ZIP des images des candidats sélectionnés d'une édition.
 * Génération par lots AJAX, un dossier temporaire par travail et PclZip livré avec WordPress.
 * Les fichiers finaux restent dans uploads/marcpo-exports, protégés par .htaccess et index.php ;
 * le téléchargement passe par admin-post avec capacité, nonce et contrôle du chemin.
 */
final class ImageExport {
	private const DIR = 'marcpo-exports';
	private const OPTION = 'marcpo_image_exports';
	private const CHUNK = 5;
	private const JOB_TTL = HOUR_IN_SECONDS;
	private const STALE = 15 * MINUTE_IN_SECONDS;
	private const SLOTS = array( 'product1' => 'photo1', 'product2' => 'photo2', 'product3' => 'photo3', 'stand' => 'stand', 'status' => 'statut', 'insurance' => 'assurance' );
	private static string $hook = '';

	public static function hooks(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'wp_ajax_marcpo_export_images_step', array( self::class, 'ajax_step' ) );
		add_action( 'admin_post_marcpo_export_images_download', array( self::class, 'download' ) );
		add_action( 'admin_post_marcpo_export_images_delete', array( self::class, 'delete' ) );
	}

	public static function menu(): void {
		$hook = add_submenu_page( 'marche-potier', 'Export des images', 'Export des images', 'marcpo_manage_applications', 'marcpo-exports', array( self::class, 'render' ) );
		self::$hook = is_string( $hook ) ? $hook : '';
	}

	public static function assets( string $hook ): void {
		if ( '' === self::$hook || $hook !== self::$hook ) { return; }
		wp_enqueue_style( 'marcpo-image-export', plugins_url( '../assets/image-export.css', __FILE__ ), array(), '0.19.7' );
		wp_enqueue_script( 'marcpo-image-export', plugins_url( '../assets/image-export.js', __FILE__ ), array(), '0.19.7', true );
	}

	public static function render(): void {
		if ( ! current_user_can( 'marcpo_manage_applications' ) ) { wp_die( esc_html__( 'Accès refusé.', 'poterie-navarraise-market-manager' ), '', array( 'response' => 403 ) ); }
		$editions = self::editions();
		echo '<div class="wrap marcpo-image-export"><h1>Export des images des candidats sélectionnés</h1>';
		if ( null !== Request::query( 'marcpo_export_done' ) ) { echo '<div class="notice notice-success is-dismissible"><p>Export généré.</p></div>'; }
		if ( null !== Request::query( 'marcpo_export_deleted' ) ) { echo '<div class="notice notice-success is-dismissible"><p>Export supprimé.</p></div>'; }
		echo '<div class="marcpo-export-card" data-marcpo-export data-ajax="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '">';
		if ( ! $editions ) {
			echo '<p>Aucune édition ne contient de candidat sélectionné pour le moment.</p>';
		} else {
			echo '<p><label for="marcpo-export-edition"><strong>Édition</strong></label><br><select id="marcpo-export-edition">';
			foreach ( $editions as $edition ) {
				$label = $edition['title'] . ' (' . $edition['selected'] . ( null !== $edition['places'] ? '/' . $edition['places'] : '' ) . ')';
				echo '<option value="' . esc_attr( $edition['id'] ) . '" data-nonce="' . esc_attr( wp_create_nonce( 'marcpo_export_images_' . $edition['id'] ) ) . '">' . esc_html( $label ) . '</option>';
			}
			echo '</select></p><p><button type="button" class="button button-primary" data-generate>Générer le ZIP</button> <button type="button" class="button" data-cancel hidden>Annuler</button></p>';
			echo '<progress max="100" value="0" data-progress hidden></progress><p class="marcpo-export-status" data-status role="status" aria-live="polite"></p>';
		}
		echo '</div><h2>ZIP générés</h2>';
		self::render_list();
		echo '</div>';
	}

	private static function render_list(): void {
		$entries = self::entries();
		if ( ! $entries ) { echo '<p>Aucun ZIP généré pour l’instant.</p>'; return; }
		echo '<table class="widefat striped marcpo-export-table"><thead><tr><th>Édition</th><th>Contenu</th><th>Généré le</th><th>Taille</th><th>Actions</th></tr></thead><tbody>';
		foreach ( $entries as $entry ) {
			$download = wp_nonce_url( add_query_arg( array( 'action' => 'marcpo_export_images_download', 'export' => $entry['id'] ), admin_url( 'admin-post.php' ) ), 'marcpo_export_images_item_' . $entry['id'] );
			$delete = wp_nonce_url( add_query_arg( array( 'action' => 'marcpo_export_images_delete', 'export' => $entry['id'] ), admin_url( 'admin-post.php' ) ), 'marcpo_export_images_item_' . $entry['id'] );
			$content = (int) $entry['candidates'] . ' candidats, ' . (int) $entry['files'] . ' fichiers';
			if ( ! empty( $entry['missing'] ) ) { $content .= ' — ' . (int) $entry['missing'] . ' manquant(s), voir lisez-moi.txt'; }
			echo '<tr><td>' . esc_html( get_the_title( (int) $entry['edition'] ) ) . '</td><td>' . esc_html( $content ) . '</td><td>' . esc_html( wp_date( 'd/m/Y H:i', (int) strtotime( (string) $entry['created'] ) ) ) . '</td><td>' . esc_html( size_format( (int) $entry['size'] ) ) . '</td><td><a class="button" href="' . esc_url( $download ) . '">Télécharger</a> <a class="button button-link-delete" href="' . esc_url( $delete ) . '" data-marcpo-confirm="Supprimer définitivement ce ZIP ?">Supprimer</a></td></tr>';
		}
		echo '</tbody></table>';
	}

	/** Éditions visibles avec au moins un candidat sélectionné, nombre de places si renseigné. */
	private static function editions(): array {
		$posts = get_posts( array( 'post_type' => 'marcpo_edition', 'post_status' => array( 'publish', 'private' ), 'posts_per_page' => -1, 'orderby' => 'date', 'order' => 'DESC' ) );
		$list = array();
		foreach ( $posts as $post ) {
			if ( ! Jury::can_view_edition( $post->ID ) ) { continue; }
			$selected = self::selected_ids( $post->ID );
			if ( ! $selected ) { continue; }
			$places = trim( (string) ( Editions::settings( $post->ID )['exhibitors'] ?? '' ) );
			$list[] = array( 'id' => $post->ID, 'title' => get_the_title( $post ), 'selected' => count( $selected ), 'places' => ctype_digit( $places ) && (int) $places > 0 ? (int) $places : null );
		}
		return $list;
	}

	/** Sélection stricte : édition demandée, décision « selected », droits et statuts de la liste. */
	private static function selected_ids( int $edition ): array {
		return array_map( 'intval', Records::navigation_ids( array( 'marcpo_edition' => $edition, 'marcpo_decision' => 'selected' ) ) );
	}

	public static function ajax_step(): void {
		if ( ! current_user_can( 'marcpo_manage_applications' ) ) { wp_send_json_error( array( 'message' => 'Accès refusé.' ), 403 ); }
		$edition = Request::post( 'edition' );
		$nonce = Request::post( 'nonce' );
		$step = Request::post( 'step' );
		$edition = is_string( $edition ) ? absint( $edition ) : 0;
		if ( ! is_string( $nonce ) || ! wp_verify_nonce( sanitize_text_field( $nonce ), 'marcpo_export_images_' . $edition ) ) { wp_send_json_error( array( 'message' => 'Session expirée. Rechargez la page.' ), 403 ); }
		if ( 'marcpo_edition' !== get_post_type( $edition ) || ! Jury::can_view_edition( $edition ) ) { wp_send_json_error( array( 'message' => 'Édition invalide.' ), 403 ); }
		if ( null !== $step && ! in_array( $step, array( 'cancel' ), true ) ) { wp_send_json_error( array( 'message' => 'Opération invalide.' ), 400 ); }
		if ( 'cancel' === $step ) {
			if ( ! SubmissionLock::acquire( 'export:' . $edition ) ) { wp_send_json_error( array( 'message' => 'Une génération est en cours ; réessayez dans un instant.' ), 409 ); }
			try { self::cancel( $edition ); } finally { SubmissionLock::release(); }
			wp_send_json_success( array( 'done' => false, 'cancelled' => true ) );
		}
		$result = self::advance( $edition );
		if ( is_wp_error( $result ) ) { wp_send_json_error( array( 'message' => $result->get_error_message() ), 409 ); }
		wp_send_json_success( $result );
	}

	/** Génération complète hors AJAX (tests et outillage), avec la même étatisation que l'interface. */
	public static function build( int $edition ): array|\WP_Error {
		for ( $i = 0; $i < 200; ++$i ) {
			$result = self::advance( $edition );
			if ( is_wp_error( $result ) ) { return $result; }
			if ( ! empty( $result['done'] ) ) { return $result; }
		}
		return new \WP_Error( 'loop', 'Génération incomplète.' );
	}

	/** Un lot de candidats par appel ; état du travail dans un transient, écritures sous verrou. */
	private static function advance( int $edition ): array|\WP_Error {
		$key = 'marcpo_export_job_' . $edition;
		$job = get_transient( $key );
		if ( is_array( $job ) && time() - (int) $job['started'] > self::STALE ) { self::cancel( $edition ); $job = false; }
		if ( ! $job ) {
			$ids = self::selected_ids( $edition );
			if ( ! $ids ) { return new \WP_Error( 'empty', 'Aucun candidat sélectionné pour cette édition.' ); }
			$root = self::root();
			$tmp = self::tmp_dir();
			if ( is_wp_error( $root ) ) { return $root; }
			if ( is_wp_error( $tmp ) ) { return $tmp; }
			$jobid = bin2hex( random_bytes( 8 ) );
			$zip = 'export-' . self::slug( get_the_title( $edition ) ) . '-' . gmdate( 'Ymd-His' ) . '-' . $jobid . '.zip';
			$dir = $tmp . '/' . $jobid;
			if ( ! wp_mkdir_p( $dir . '/files' ) ) { return new \WP_Error( 'storage', 'Dossier temporaire indisponible.' ); }
			$job = array( 'id' => $jobid, 'edition' => $edition, 'ids' => $ids, 'cursor' => 0, 'files' => 0, 'missing' => 0, 'missing_list' => array(), 'folders' => array(), 'started' => time(), 'zip' => $zip, 'tmp' => $dir, 'user' => get_current_user_id() );
			set_transient( $key, $job, self::JOB_TTL );
		}
		if ( ! SubmissionLock::acquire( 'export:' . $edition ) ) { return new \WP_Error( 'busy', 'Une génération est déjà en cours pour cette édition.' ); }
		try {
			$total = count( $job['ids'] );
			$batch = array_slice( $job['ids'], (int) $job['cursor'], self::CHUNK );
			try { $job = self::add_batch( $job, $batch ); }
			catch ( \Throwable $error ) { self::cancel( $edition ); return new \WP_Error( 'zip', 'Création du ZIP impossible. Réessayez ; détail : ' . $error->getMessage() ); }
			$job['cursor'] = (int) $job['cursor'] + count( $batch );
			set_transient( $key, $job, self::JOB_TTL );
			if ( (int) $job['cursor'] < $total ) {
				return array( 'done' => false, 'processed' => (int) $job['cursor'], 'total' => $total, 'files' => (int) $job['files'], 'percent' => (int) round( 100 * (int) $job['cursor'] / max( 1, $total ) ) );
			}
			$entry = self::finish( $job );
			if ( is_wp_error( $entry ) ) { return $entry; }
			return array( 'done' => true, 'processed' => $total, 'total' => $total, 'files' => (int) $job['files'], 'percent' => 100, 'entry' => $entry );
		} finally { SubmissionLock::release(); }
	}

	/** Copie les fichiers d'un lot dans un dossier de travail, puis les ajoute au ZIP. */
	private static function add_batch( array $job, array $ids ): array {
		require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
		$staging = $job['tmp'] . '/files';
		$list = array();
		foreach ( $ids as $id ) {
			$folder = self::unique_folder( $job['folders'], self::person_slug( (int) $id ) );
			$job['folders'][] = $folder;
			$dir = $staging . '/' . $folder;
			if ( ! wp_mkdir_p( $dir ) ) { ++$job['missing']; $job['missing_list'][] = $folder . ' — dossier temporaire'; continue; }
			$files = self::candidate_files( (int) $id, $folder, $dir );
			$job['files'] += count( $files['added'] );
			$job['missing'] += $files['missing'];
			$job['missing_list'] = array_merge( $job['missing_list'], $files['missing_list'] );
			$list = array_merge( $list, $files['added'] );
		}
		if ( ! $list ) { return $job; }
		$zip_path = $job['tmp'] . '/export.zip';
		$zip = new \PclZip( $zip_path );
		$added = is_file( $zip_path ) ? $zip->add( $list, PCLZIP_OPT_REMOVE_PATH, $staging ) : $zip->create( $list, PCLZIP_OPT_REMOVE_PATH, $staging );
		foreach ( $list as $file ) { wp_delete_file( $file ); }
		if ( 0 === $added ) { throw new \RuntimeException( 'ZIP : ' . esc_html( (string) $zip->errorInfo( true ) ) ); }
		return $job;
	}

	/** Fichiers d'un candidat : copies sociales (repli sur l'original) et justificatifs tels quels. */
	private static function candidate_files( int $id, string $folder, string $dir ): array {
		$files = Records::data( $id )['files'] ?? array();
		$added = array(); $missing = 0; $labels = array();
		foreach ( self::SLOTS as $slot => $base ) {
			if ( empty( $files[ $slot ] ) ) { continue; }
			$photo = in_array( $slot, array( 'product1', 'product2', 'product3', 'stand' ), true );
			$social = $photo && ! empty( $files[ $slot ]['social'] );
			$original = $photo && ! $social;
			$path = PrivateFiles::path( $social ? $files[ $slot ]['social'] : $files[ $slot ] );
			if ( ! $path && $social ) { $path = PrivateFiles::path( $files[ $slot ] ); $original = true; }
			if ( ! $path ) { ++$missing; $labels[] = $folder . ' — ' . self::SLOTS[ $slot ]; continue; }
			$ext = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
			if ( ! in_array( $ext, array( 'jpg', 'jpeg', 'png', 'webp', 'pdf' ), true ) ) { $ext = 'jpg'; }
			$name = $folder . '_' . $base . ( $original ? '_original' : '' ) . '.' . $ext;
			if ( ! copy( $path, $dir . '/' . $name ) ) { ++$missing; $labels[] = $folder . ' — ' . self::SLOTS[ $slot ]; continue; }
			$added[] = $dir . '/' . $name;
		}
		return array( 'added' => $added, 'missing' => $missing, 'missing_list' => $labels );
	}

	/** Ajoute le CSV et le lisez-moi, déplace le ZIP et enregistre la ligne de la liste. */
	private static function finish( array $job ): array|\WP_Error {
		require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
		$staging = $job['tmp'] . '/files';
		$csv = $staging . '/candidats.csv';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- CSV écrit en flux dans le dossier de travail ; WP_Filesystem chargerait tout le fichier en mémoire.
		$stream = fopen( $csv, 'wb' );
		if ( ! $stream ) { return new \WP_Error( 'storage', 'CSV impossible à écrire.' ); }
		CsvExport::write( $stream, $job['ids'] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Fermeture du flux fichier ouvert juste au-dessus.
		fclose( $stream );
		$readme = $staging . '/lisez-moi.txt';
		$text = 'Export des images — ' . get_the_title( $job['edition'] ) . "\nGénéré le " . wp_date( 'd/m/Y H:i' ) . "\n\n";
		$text .= count( $job['ids'] ) . ' candidats sélectionnés, ' . (int) $job['files'] . " fichiers.\n";
		$text .= "Un dossier par candidat (Nom_Prenom) : photos Nom_Prenom_photo1.jpg, _photo2, _photo3, _stand ; justificatifs _statut et _assurance dans leur format d'origine (PDF, JPEG, PNG ou WebP).\n";
		$text .= "Les photos sont les copies 1080 × 1350 pour les réseaux sociaux ; à défaut, la photo d'origine porte le suffixe _original.\n";
		if ( $job['missing_list'] ) { $text .= "\nFichiers manquants (non inclus) :\n- " . implode( "\n- ", $job['missing_list'] ) . "\n"; }
		file_put_contents( $readme, $text );
		$zip_path = $job['tmp'] . '/export.zip';
		$zip = new \PclZip( $zip_path );
		$added = is_file( $zip_path ) ? $zip->add( array( $csv, $readme ), PCLZIP_OPT_REMOVE_PATH, $staging ) : $zip->create( array( $csv, $readme ), PCLZIP_OPT_REMOVE_PATH, $staging );
		if ( 0 === $added ) { return new \WP_Error( 'zip', 'Ajout du CSV au ZIP impossible : ' . $zip->errorInfo( true ) ); }
		$root = self::root();
		if ( is_wp_error( $root ) ) { return $root; }
		$final = $root . '/' . $job['zip'];
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Déplacement atomique dans le même dossier uploads ; aucun transfert WP_Filesystem n'est nécessaire.
		if ( ! rename( $zip_path, $final ) ) { return new \WP_Error( 'storage', 'Déplacement du ZIP impossible.' ); }
		$entry = array( 'id' => bin2hex( random_bytes( 8 ) ), 'edition' => (int) $job['edition'], 'file' => $job['zip'], 'created' => gmdate( 'c' ), 'candidates' => count( $job['ids'] ), 'files' => (int) $job['files'], 'missing' => (int) $job['missing'], 'size' => (int) filesize( $final ) );
		$entries = get_option( self::OPTION, array() );
		$entries = is_array( $entries ) ? $entries : array();
		$entries[] = $entry;
		update_option( self::OPTION, $entries, false );
		self::remove_tmp( $job );
		delete_transient( 'marcpo_export_job_' . $job['edition'] );
		return $entry;
	}

	private static function cancel( int $edition ): void {
		$job = get_transient( 'marcpo_export_job_' . $edition );
		if ( is_array( $job ) ) { self::remove_tmp( $job ); }
		delete_transient( 'marcpo_export_job_' . $edition );
	}

	private static function remove_tmp( array $job ): void {
		$dir = rtrim( (string) $job['tmp'], '/\\' );
		if ( '' === $dir || ! str_contains( wp_normalize_path( $dir ), '/marcpo-exports/' ) ) { return; }
		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Nettoyage du seul dossier de travail créé par l'export, après suppression des fichiers par wp_delete_file().
		foreach ( $items as $item ) { $item->isDir() ? rmdir( $item->getPathname() ) : wp_delete_file( $item->getPathname() ); }
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Dernier dossier vide du travail d'export.
		@rmdir( $dir );
	}

	private static function entries(): array {
		$entries = get_option( self::OPTION, array() );
		$list = array();
		foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['id'] ) || ! Jury::can_view_edition( (int) ( $entry['edition'] ?? 0 ) ) ) { continue; }
			$root = self::root();
			$file = is_wp_error( $root ) ? false : $root . '/' . basename( (string) ( $entry['file'] ?? '' ) );
			if ( ! $file || ! is_file( $file ) ) { continue; }
			$list[] = $entry;
		}
		usort( $list, static fn( $a, $b ) => strcmp( (string) ( $b['created'] ?? '' ), (string) ( $a['created'] ?? '' ) ) );
		return $list;
	}

	private static function root(): string|\WP_Error {
		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) ) { return new \WP_Error( 'storage', 'Le dossier uploads de WordPress est indisponible.' ); }
		$root = trailingslashit( $uploads['basedir'] ) . self::DIR;
		if ( ! wp_mkdir_p( $root ) || ! wp_is_writable( $root ) ) { return new \WP_Error( 'storage', 'Le dossier uploads/marcpo-exports n’est pas accessible en écriture.' ); }
		self::protect( $root );
		return wp_normalize_path( $root );
	}

	private static function tmp_dir(): string|\WP_Error {
		$root = self::root();
		if ( is_wp_error( $root ) ) { return $root; }
		$tmp = $root . '/tmp';
		if ( ! wp_mkdir_p( $tmp ) ) { return new \WP_Error( 'storage', 'Dossier temporaire indisponible.' ); }
		self::protect( $tmp );
		return $tmp;
	}

	/** Refus HTTP du dossier d'exports et index.php : le ZIP reste servi par admin-post. */
	private static function protect( string $dir ): void {
		if ( ! is_file( $dir . '/.htaccess' ) ) { file_put_contents( $dir . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" ); }
		if ( ! is_file( $dir . '/index.php' ) ) { file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); }
	}

	/** Nom de dossier et de fichier ASCII : accents retirés, tout le reste réduit à _ . */
	private static function person_slug( int $id ): string {
		$identity = Records::data( $id )['identity'] ?? array();
		$raw = remove_accents( trim( (string) ( $identity['last_name'] ?? '' ) ) . '_' . trim( (string) ( $identity['first_name'] ?? '' ) ) );
		$slug = trim( preg_replace( '/_+/', '_', preg_replace( '/[^A-Za-z0-9_-]+/', '_', $raw ) ), '_' );
		if ( '' === $slug ) { $slug = self::slug( get_the_title( $id ) ); }
		return '' !== $slug ? $slug : 'candidat_' . $id;
	}

	private static function slug( string $value ): string {
		$slug = trim( preg_replace( '/_+/', '_', preg_replace( '/[^A-Za-z0-9_-]+/', '_', remove_accents( $value ) ) ), '_' );
		return '' !== $slug ? substr( $slug, 0, 60 ) : 'edition';
	}

	private static function unique_folder( array $folders, string $folder ): string {
		$candidate = $folder; $n = 2;
		while ( in_array( $candidate, $folders, true ) ) { $candidate = $folder . '_' . $n; ++$n; }
		return $candidate;
	}

	public static function download(): void {
		if ( ! current_user_can( 'marcpo_manage_applications' ) ) { wp_die( esc_html__( 'Accès refusé.', 'poterie-navarraise-market-manager' ), '', array( 'response' => 403 ) ); }
		$id = Request::query( 'export' ); $nonce = Request::query( '_wpnonce' );
		$id = is_string( $id ) ? sanitize_text_field( $id ) : '';
		if ( ! is_string( $nonce ) || ! wp_verify_nonce( sanitize_text_field( $nonce ), 'marcpo_export_images_item_' . $id ) ) { wp_die( 'Session expirée. Rechargez la page.', '', array( 'response' => 403 ) ); }
		$entry = self::entry( $id );
		$root = self::root();
		if ( ! $entry || is_wp_error( $root ) ) { wp_die( 'Export introuvable.', '', array( 'response' => 404 ) ); }
		$path = realpath( $root . '/' . basename( (string) $entry['file'] ) );
		if ( ! $path || wp_normalize_path( dirname( $path ) ) !== $root || ! is_file( $path ) ) { wp_die( 'Fichier introuvable.', '', array( 'response' => 404 ) ); }
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'Content-Disposition: attachment; filename="' . basename( $path ) . '"' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Envoi direct du ZIP au navigateur ; WP_Filesystem ne diffuse pas un flux binaire.
		readfile( $path );
		exit;
	}

	public static function delete(): void {
		if ( ! current_user_can( 'marcpo_manage_applications' ) ) { wp_die( esc_html__( 'Accès refusé.', 'poterie-navarraise-market-manager' ), '', array( 'response' => 403 ) ); }
		$id = Request::query( 'export' ); $nonce = Request::query( '_wpnonce' );
		$id = is_string( $id ) ? sanitize_text_field( $id ) : '';
		if ( ! is_string( $nonce ) || ! wp_verify_nonce( sanitize_text_field( $nonce ), 'marcpo_export_images_item_' . $id ) ) { wp_die( 'Session expirée. Rechargez la page.', '', array( 'response' => 403 ) ); }
		$entry = self::entry( $id );
		if ( $entry ) {
			$root = self::root();
			if ( ! is_wp_error( $root ) ) {
				$path = realpath( $root . '/' . basename( (string) $entry['file'] ) );
				if ( $path && wp_normalize_path( dirname( $path ) ) === $root && is_file( $path ) ) { wp_delete_file( $path ); }
			}
			$entries = array_values( array_filter( (array) get_option( self::OPTION, array() ), static fn( $item ) => ! is_array( $item ) || ( $item['id'] ?? '' ) !== $id ) );
			update_option( self::OPTION, $entries, false );
		}
		wp_safe_redirect( add_query_arg( array( 'page' => 'marcpo-exports', 'marcpo_export_deleted' => '1' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function entry( string $id ): array|false {
		foreach ( self::entries() as $entry ) {
			if ( ( $entry['id'] ?? '' ) === $id ) { return $entry; }
		}
		return false;
	}
}
