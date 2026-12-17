<?php
namespace MarchePotier;
defined( 'ABSPATH' ) || exit;

final class Review {
	public static function hooks(): void {
		CsvExport::hooks();
		add_action( 'admin_menu', static function () {
			$hook = add_submenu_page( 'marche-potier', 'Gestion des candidatures', 'Gestion des candidatures', 'marcpo_review_applications', 'marcpo-gestion', array( self::class, 'table' ), 2 );
			add_action( 'load-' . $hook, static function () {
				add_screen_option( 'per_page', array( 'label' => 'Nombre d’éléments par page', 'default' => 25, 'option' => 'marcpo_applications_per_page' ) );
			} );
		} );
		add_filter( 'set_screen_option_marcpo_applications_per_page', static function ( $status, $option, $value ) {
			return Jury::can_review() ? max( 1, min( 999, (int) $value ) ) : false;
		}, 10, 3 );
		add_filter( 'views_edit-marcpo_candidature', static function ( array $views ): array {
			if ( current_user_can( 'marcpo_manage_applications' ) ) {
				$views = array( 'marcpo_management' => '<a href="' . esc_url( admin_url( 'admin.php?page=marcpo-gestion' ) ) . '">← Gestion des candidatures</a>' ) + $views;
			}
			return $views;
		} );
		// La suppression native conserve ses contrôles ; seul le retour change.
		add_filter( 'wp_redirect', static function ( string $location ): string {
			if ( ! is_admin() || ! current_user_can( 'marcpo_manage_applications' ) ) { return $location; }
			$parts = wp_parse_url( $location );
			if ( ! is_array( $parts ) || ( $parts['path'] ?? '' ) !== wp_parse_url( admin_url( 'edit.php' ), PHP_URL_PATH ) ) { return $location; }
			parse_str( $parts['query'] ?? '', $query );
			if ( 'marcpo_candidature' !== ( $query['post_type'] ?? '' ) ) { return $location; }
			foreach ( array( 'trashed', 'deleted' ) as $action ) {
				if ( isset( $query[ $action ] ) && is_scalar( $query[ $action ] ) && absint( $query[ $action ] ) > 0 ) {
					return add_query_arg( 'marcpo_' . $action, absint( $query[ $action ] ), admin_url( 'admin.php?page=marcpo-gestion' ) );
				}
			}
			return $location;
		} );
		add_action( 'admin_post_marcpo_review_decision', array( self::class, 'save_decision' ) );
		add_action( 'wp_ajax_marcpo_viewer', array( self::class, 'ajax_viewer' ) );
		add_action( 'admin_enqueue_scripts', static function () {
			if ( 'marcpo-historique' === ( Request::query( 'page' ) ?? '' ) ) {
				wp_enqueue_style( 'marcpo-history', plugins_url( '../assets/history.css', __FILE__ ), array(), '0.19.2.1' );
				return;
			}
			if ( ! in_array( Request::query( 'page' ) ?? '', array( 'marcpo-gestion', 'marcpo-dossier' ), true ) ) { return; }
			if ( 'marcpo-dossier' === ( Request::query( 'page' ) ?? '' ) ) {
				wp_enqueue_style( 'marcpo-viewer', plugins_url( '../assets/viewer.css', __FILE__ ), array(), '0.19.7' );
				wp_enqueue_script( 'marcpo-viewer', plugins_url( '../assets/viewer.js', __FILE__ ), array(), '0.19.11', true );
			}
			wp_enqueue_style( 'marcpo-review', plugins_url( '../assets/review.css', __FILE__ ), array(), '0.19.7' );
			wp_enqueue_script( 'marcpo-review', plugins_url( '../assets/review.js', __FILE__ ), array(), '0.19.1', true );
		} );
	}

	public static function photos( int $id, string $target = '', bool $captions = false ): void {
		$files = Records::data( $id )['files'] ?? array();
		echo '<div class="marcpo-review-photos">';
		$found = false;
		foreach ( array( 'product1', 'product2', 'product3', 'stand' ) as $slot ) {
			if ( empty( $files[ $slot ] ) ) { continue; }
			$found = true; $url = PrivateFiles::url( $id, $slot );
			if ( $captions ) { echo '<figure>'; }
			echo '<a href="' . esc_url( $target ?: $url ) . '"' . ( $target ? '' : ' data-marcpo-viewer="image" data-label="' . esc_attr( PrivateFiles::slots()[ $slot ] ) . '" target="_blank" rel="noopener"' ) . '><img loading="lazy" src="' . esc_url( $url ) . '" alt="' . esc_attr( PrivateFiles::slots()[ $slot ] ) . '"></a>';
			if ( $captions ) { echo '<figcaption>' . esc_html( PrivateFiles::slots()[ $slot ] ) . '</figcaption></figure>'; }
		}
		if ( ! $found ) { echo '<p>Aucune photo.</p>'; }
		echo '</div>';
		if ( $captions && ! $target ) { SocialImages::render( $id ); }
	}

	public static function highlights( array $activity ): void {
		$schema = Fields::activity();
		echo '<dl class="marcpo-examiner-facts">';
		foreach ( array( 'production' => 'Production', 'technique' => 'Techniques', 'stand_length' => 'Stand demandé' ) as $key => $label ) {
			$values = (array) ( $activity[ $key ] ?? array() );
			$value = implode( ', ', array_filter( array_map( static fn( $item ) => $schema[ $key ][3][ $item ] ?? $item, $values ) ) );
			if ( ! empty( $activity[ $key . '_other' ] ) ) { $value .= ( $value ? ' · ' : '' ) . $activity[ $key . '_other' ]; }
			if ( 'stand_length' === $key && '' !== $value ) { $value .= ' m'; }
			echo '<div><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( '' !== $value ? $value : 'Non renseigné' ) . '</dd></div>';
		}
		echo '</dl>';
	}

	/** Masque uniquement les lignes vides dans les rubriques secondaires du dossier. */
	public static function details_summary( array $schema, array $data ): void {
		$data = Fields::normalize_status( $data );
		$schema = array_filter( $schema, static fn( $key ) => isset( $data[ $key ] ) && '' !== $data[ $key ] && array() !== $data[ $key ], ARRAY_FILTER_USE_KEY );
		if ( ! $schema ) { echo '<p>Aucune information renseignée.</p>'; return; }
		Fields::summary( $schema, $data );
	}

	public static function decision_form( int $id ): void {
		if ( ! current_user_can( 'marcpo_manage_applications' ) || ! current_user_can( 'marcpo_select_applications' ) ) { return; }
		if ( null !== Request::query( 'marcpo_decision_saved' ) ) { echo '<div class="notice notice-success inline"><p>Sélection enregistrée.</p></div>'; }
		// Le nom de l’édition accompagne le sélecteur : un même dossier peut changer d’édition et la liste mélange plusieurs marchés.
		$data = Records::data( $id );
		$edition_id = (int) ( $data['edition_id'] ?? 0 );
		$edition_title = $edition_id ? (string) get_the_title( $edition_id ) : '';
		echo '<p class="marcpo-decision-edition"><strong>Sélection pour l’édition :</strong><br><span>' . esc_html( '' !== $edition_title ? $edition_title : 'non renseignée' ) . '</span></p>';
		echo '<form method="post" action="' . esc_url( add_query_arg( Records::list_context(), admin_url( 'admin-post.php' ) ) ) . '" class="marcpo-review-decision"><input type="hidden" name="action" value="marcpo_review_decision"><input type="hidden" name="candidature" value="' . esc_attr( $id ) . '">';
		wp_nonce_field( 'marcpo_review_decision_' . $id );
		echo '<label class="screen-reader-text" for="marcpo-review-decision">Sélection pour cette édition</label><select id="marcpo-review-decision" name="decision">';
		foreach ( Records::decisions() as $key => $label ) { echo '<option value="' . esc_attr( $key ) . '" ' . selected( $data['decision'] ?? 'pending', $key, false ) . '>' . esc_html( $label ) . '</option>'; }
		echo '</select> <button class="button button-primary">Enregistrer la sélection</button></form>';
	}

	public static function save_decision(): void {
		if ( ! current_user_can( 'marcpo_manage_applications' ) || ! current_user_can( 'marcpo_select_applications' ) ) { wp_die( 'Accès refusé.', '', array( 'response' => 403 ) ); }
		$id = (int) ( Request::post( 'candidature' ) ?? 0 );
		$nonce = Request::post( '_wpnonce' ); // Request::post unslashes exactly once and rejects non-string values.
		if ( null === $nonce || ! wp_verify_nonce( sanitize_text_field( $nonce ), 'marcpo_review_decision_' . $id ) ) { wp_die( 'Session expirée. Rechargez la page.', '', array( 'response' => 403 ) ); }
		$decision = Request::post( 'decision' ) ?? '';
		if ( ! is_string( $decision ) || ! isset( Records::decisions()[ $decision ] ) || 'marcpo_candidature' !== get_post_type( $id ) || ! in_array( get_post_status( $id ), array( 'publish', 'private', 'draft', 'pending', 'future' ), true ) ) { wp_die( 'Candidature ou décision invalide.', '', array( 'response' => 400 ) ); }
		if ( ! SubmissionLock::acquire( 'decision:' . $id ) ) { wp_die( 'Un enregistrement est en cours. Réessayez.', '', array( 'response' => 409 ) ); }
		try {
			$data = Records::data( $id );
			if ( empty( $data['potier_id'] ) ) { wp_die( 'Complétez d’abord ce dossier.', '', array( 'response' => 400 ) ); }
			$data['decision'] = $decision;
			update_post_meta( $id, Records::META, wp_slash( $data ) );
			if ( Records::data( $id ) !== $data ) { wp_die( 'Enregistrement impossible.', '', array( 'response' => 500 ) ); }
			update_post_meta( $id, '_marcpo_decision', $decision );
			if ( get_post_meta( $id, '_marcpo_decision', true ) !== $decision ) { wp_die( 'Index de sélection non enregistré. Réessayez.', '', array( 'response' => 500 ) ); }
		} finally { SubmissionLock::release(); }
		wp_safe_redirect( add_query_arg( 'marcpo_decision_saved', '1', Records::view_url( $id, Records::list_context() ) ), 303 );
		exit;
	}

	/**
	 * Données de la visionneuse pour un dossier : nom du potier, fichiers visibles et voisins.
	 * Le contexte de liste est relu par l'appelant AJAX après vérification du nonce et des droits.
	 */
	public static function viewer_payload( int $id ): array|\WP_Error {
		if ( 'marcpo_candidature' !== get_post_type( $id ) || ! Jury::can_view_application( $id ) ) { return new \WP_Error( 'access', 'Accès refusé.' ); }
		$data = Records::data( $id );
		$identity = $data['identity'] ?? array();
		$name = trim( ( $identity['first_name'] ?? '' ) . ' ' . ( $identity['last_name'] ?? '' ) );
		$files = array();
		foreach ( array( 'product1', 'product2', 'product3', 'stand', 'status', 'insurance' ) as $slot ) {
			if ( empty( $data['files'][ $slot ] ) ) { continue; }
			$url = PrivateFiles::url( $id, $slot );
			if ( '' === $url ) { continue; }
			$pdf = 'application/pdf' === ( $data['files'][ $slot ]['mime'] ?? '' );
			$files[] = array( 'label' => PrivateFiles::slots()[ $slot ], 'url' => $url, 'type' => $pdf ? 'pdf' : 'image', 'preview' => $pdf ? add_query_arg( 'marcpo_inline', '1', $url ) : $url );
		}
		$nav = Records::navigation_targets( $id );
		$edition = (int) ( $data['edition_id'] ?? 0 );
		return array(
			'id' => $id,
			'name' => '' !== $name ? $name : (string) get_the_title( $id ),
			'edition' => $edition ? Blocks::edition_label( $edition ) : '',
			'url' => Records::view_url( $id, $nav['context'] ),
			'position' => false !== $nav['position'] ? (int) $nav['position'] + 1 : 0,
			'total' => (int) $nav['total'],
			'prev' => $nav['prev'],
			'next' => $nav['next'],
			'files' => $files,
		);
	}

	/** Visionneuse AJAX : nonce, droits et contexte de liste vérifiés avant toute lecture du dossier. */
	public static function ajax_viewer(): void {
		$nonce = Request::post( 'nonce' );
		if ( ! is_string( $nonce ) || ! wp_verify_nonce( sanitize_text_field( $nonce ), 'marcpo_viewer' ) ) {
			wp_send_json_error( array( 'message' => 'Session expirée. Rechargez le dossier.' ), 403 );
		}
		$requested = Request::post( 'candidature' );
		$id = is_string( $requested ) ? absint( $requested ) : 0;
		$query = Request::post( 'context' );
		$saved = $_GET;
		if ( is_string( $query ) && '' !== $query ) {
			$parsed = array();
			wp_parse_str( $query, $parsed );
			$_GET = wp_slash( $parsed );
		}
		try { $payload = self::viewer_payload( $id ); }
		finally { $_GET = $saved; }
		if ( is_wp_error( $payload ) ) { wp_send_json_error( array( 'message' => $payload->get_error_message() ), 403 ); }
		wp_send_json_success( $payload );
	}

	private static function value( array $field, mixed $value ): string {
		if ( is_array( $value ) ) { return implode( ', ', array_map( static fn( $key ) => $field[3][ $key ] ?? $key, $value ) ); }
		return (string) ( $field[3][ $value ] ?? ( '' === (string) $value ? '—' : $value ) );
	}

	/** Une information par ligne ; les précisions facultatives vides restent masquées. */
	private static function grouped_fields( array $schema, array $data, array $keys, array $labels = array() ): void {
		echo '<dl class="marcpo-review-lines">';
		foreach ( $keys as $key ) {
			$field = $schema[ $key ]; $raw = $data[ $key ] ?? '';
			if ( ( '' === $raw || array() === $raw ) && ! $field[2] ) { continue; }
			$value = self::value( $field, $raw );
			$html = nl2br( esc_html( '' !== $value ? $value : '—' ) );
			if ( ( 'url' === $field[1] || 'link' === $field[1] ) && '' !== $raw ) {
				$url = preg_match( '~^https?://~i', (string) $value ) ? esc_url( $value, array( 'http', 'https' ) ) : '';
				if ( $url ) { $html = '<a href="' . $url . '" target="_blank" rel="noopener noreferrer">' . esc_html( $value ) . '</a>'; }
			} elseif ( 'email' === $field[1] && is_email( $value ) ) {
				$html = '<a href="' . esc_url( 'mailto:' . $value ) . '">' . esc_html( $value ) . '</a>';
			} elseif ( 'tel' === $field[1] && preg_match( '/[0-9]/', $value ) ) {
				$html = '<a href="' . esc_url( 'tel:' . preg_replace( '/[^0-9+]/', '', $value ) ) . '">' . esc_html( $value ) . '</a>';
			}
			echo '<div><dt>' . esc_html( $labels[ $key ] ?? $field[0] ) . '</dt><dd>' . wp_kses( $html, array( 'a' => array( 'href' => true, 'target' => true, 'rel' => true ), 'br' => array() ) ) . '</dd></div>';
		}
		echo '</dl>';
	}

	/** Écran de gestion : préparer une seule liste autorisée, puis rendre ses différentes zones. */
	public static function table(): void {
		if ( ! Jury::can_review() ) { wp_die( 'Accès refusé.', '', array( 'response' => 403 ) ); }
		$context = Records::list_context(); $context['marcpo_from'] = 'gestion';
		$sort = ( $context['orderby'] ?? 'submitted' ) . '_' . strtolower( $context['order'] ?? 'DESC' );
		if ( ! isset( Records::sort_options()[ $sort ] ) ) { $sort = 'submitted_desc'; unset( $context['orderby'], $context['order'] ); }
		$ids = Records::navigation_ids( $context );
		$per_page = max( 1, min( 999, (int) ( get_user_option( 'marcpo_applications_per_page' ) ?: 25 ) ) );
		$pages = max( 1, (int) ceil( count( $ids ) / $per_page ) );
		$page = min( $pages, max( 1, $context['paged'] ?? 1 ) ); $context['paged'] = $page;
		// Filtrer et trier avant de paginer : l’export et les liens Examiner partagent cet ordre.
		$page_ids = array_slice( $ids, ( $page - 1 ) * $per_page, $per_page );

		self::management_header( $context );
		self::management_filters( $context );
		echo '<div class="marcpo-management-results">';
		self::management_toolbar( $sort, count( $ids ), $page, $per_page, $pages );
		if ( ! $ids ) {
			echo '<p class="marcpo-management-empty">Aucune candidature pour ces filtres.</p></div></div>';
			return;
		}
		self::management_rows( $page_ids, $context );
		self::management_pagination( $context, $page, $pages );
		echo '</div></div>';
	}

	private static function management_header( array $context ): void {
		$trash_count = (int) ( wp_count_posts( 'marcpo_candidature', 'readable' )->trash ?? 0 );
		$trash_url = admin_url( 'edit.php?post_status=trash&post_type=marcpo_candidature' );
		$export_url = wp_nonce_url( add_query_arg( array_merge( $context, array( 'action' => 'marcpo_export_csv' ) ), admin_url( 'admin-post.php' ) ), 'marcpo_export_csv' );
		$images_url = admin_url( 'admin.php?page=marcpo-exports' );
		echo '<div class="wrap marcpo-management"><div class="marcpo-management-heading"><div><h1>Gestion des candidatures</h1><p>Retrouvez les dossiers et accédez à leur examen.</p></div>';
		if ( current_user_can( 'marcpo_manage_applications' ) ) {
			echo '<div class="marcpo-management-actions"><a class="button" href="' . esc_url( admin_url( 'post-new.php?post_type=marcpo_candidature' ) ) . '">Ajouter une candidature</a><a class="button marcpo-export-button" href="' . esc_url( $export_url ) . '">Exporter CSV</a><a class="button marcpo-export-button" href="' . esc_url( $images_url ) . '">Exporter Images</a><a class="marcpo-trash-link" href="' . esc_url( $trash_url ) . '">Corbeille (' . esc_html( (string) $trash_count ) . ')</a></div>';
		}
		echo '</div><hr class="wp-header-end">';
		if ( ! empty( Request::query( 'marcpo_trashed' ) ) ) { echo '<div class="notice notice-success"><p>Candidature(s) placée(s) dans la corbeille. Vous pouvez les restaurer depuis le bouton Corbeille.</p></div>'; }
		if ( ! empty( Request::query( 'marcpo_deleted' ) ) ) { echo '<div class="notice notice-success"><p>Candidature(s) supprimée(s) définitivement.</p></div>'; }
	}

	private static function management_filters( array $context ): void {
		echo '<form method="get" id="marcpo-application-filters" class="marcpo-management-filters" aria-label="Rechercher et filtrer les candidatures"><input type="hidden" name="page" value="marcpo-gestion">';
		foreach ( array( 'post_status', 'm', 'author' ) as $key ) {
			if ( isset( $context[ $key ] ) ) { echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( $context[ $key ] ) . '">'; }
		}
		echo '<div class="marcpo-filter-field"><label for="marcpo-search">Recherche</label><input type="search" id="marcpo-search" name="s" value="' . esc_attr( $context['s'] ?? '' ) . '" placeholder="Nom, atelier, email, ville…"></div>';
		Records::render_list_filters( 'marcpo_candidature', true );
		echo '<div class="marcpo-filter-field"><label for="marcpo-my-vote-filter">Ma note</label><select id="marcpo-my-vote-filter" name="marcpo_my_vote" aria-describedby="marcpo-personal-filter-help">';
		foreach ( array( '' => 'Tous (avec ou sans notes)', 'rated' => 'Déjà noté par moi', 'unrated' => 'À noter par moi' ) as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '" ' . selected( $context['marcpo_my_vote'] ?? '', $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></div><button class="button button-primary">Rechercher / Filtrer</button>';
		echo '<p class="marcpo-filter-help" id="marcpo-personal-filter-help">Le filtre « Ma note » concerne les éditions où vous participez aux votes multiples.</p></form>';
	}

	private static function management_toolbar( string $sort, int $total, int $page, int $per_page, int $pages ): void {
		echo '<div class="marcpo-review-toolbar"><div class="marcpo-results-count"><p>' . esc_html( $total ) . ' candidature(s)</p>';
		if ( $total ) { echo '<span>' . esc_html( 'Affichage ' . ( ( $page - 1 ) * $per_page + 1 ) . '–' . min( $page * $per_page, $total ) . ' · Page ' . $page . ' sur ' . $pages ) . '</span>'; }
		// Le select est hors du <form>, mais son attribut form garde filtres et tri dans le même GET.
		echo '</div><div class="marcpo-review-sort"><label for="marcpo-sort">Trier par</label><select id="marcpo-sort" name="marcpo_sort" form="marcpo-application-filters" aria-describedby="marcpo-sort-help">';
		foreach ( Records::sort_options() as $value => $label ) { echo '<option value="' . esc_attr( $value ) . '" ' . selected( $sort, $value, false ) . '>' . esc_html( $label ) . '</option>'; }
		echo '</select><span id="marcpo-sort-help" class="screen-reader-text">Le tri recharge automatiquement la liste depuis la première page. Les candidatures sans note restent en dernier pour le tri par points.</span><noscript><button class="button" form="marcpo-application-filters">Appliquer le tri</button></noscript></div></div>';
	}

	/** Les votes de la page sont chargés ensemble ; aucune requête de vote par cellule. */
	private static function management_rows( array $ids, array $context ): void {
		$columns = array( 'person' => 'Potier / édition', 'photos' => 'Photos', 'selection' => 'Sélection et points', 'identity' => 'Identité', 'contact' => 'Contact', 'presentation' => 'Présentation', 'production' => 'Production et techniques', 'status' => 'Statuts et vie associative' );
		$identity_schema = Fields::identity(); $activity_schema = Fields::activity();
		$votes = Votes::all( $ids );
		echo '<p class="marcpo-table-help" id="marcpo-table-help">Ouvrez un dossier avec <strong>Examiner</strong>. Faites défiler le tableau horizontalement pour voir toutes les informations <span aria-hidden="true">↔</span></p>';
		echo '<div class="marcpo-review-scroll" tabindex="0" role="region" aria-label="Tableau des candidatures" aria-describedby="marcpo-table-help"><table class="widefat striped marcpo-review-table"><colgroup>';
		foreach ( $columns as $key => $label ) { echo '<col class="marcpo-column-' . esc_attr( $key ) . '">'; }
		echo '</colgroup><thead><tr>';
		foreach ( $columns as $label ) { echo '<th scope="col">' . esc_html( $label ) . '</th>'; }
		echo '</tr></thead><tbody>';
		foreach ( $ids as $id ) {
			$data = Records::data( $id ); $url = Records::view_url( $id, $context );
			$identity = $data['identity'] ?? array(); $activity = Fields::normalize_status( $data['activity'] ?? array() );
			echo '<tr data-marcpo-dossier="' . esc_url( $url ) . '"><th scope="row" class="marcpo-review-person">';
			$name = trim( ( $identity['last_name'] ?? '' ) . ' ' . ( $identity['first_name'] ?? '' ) );
			echo '<strong>' . esc_html( $name ?: get_the_title( $id ) ) . '</strong>';
			if ( ! empty( $data['edition_id'] ) ) { echo '<p class="marcpo-review-edition">' . esc_html( get_the_title( $data['edition_id'] ) ) . '</p>'; }
			echo '<p class="marcpo-review-actions"><a class="button button-primary" href="' . esc_url( $url ) . '">Examiner</a>';
			if ( current_user_can( 'marcpo_manage_applications' ) ) { echo ' <a class="button" href="' . esc_url( get_edit_post_link( $id, 'raw' ) ) . '">Modifier</a>'; }
			echo '</p>';
			$submitted = ! empty( $data['submitted_at'] ) ? strtotime( $data['submitted_at'] ) : false;
			$submitted_label = false !== $submitted ? wp_date( get_option( 'date_format' ) . ' à ' . get_option( 'time_format' ), $submitted ) : ( 'public' === ( $data['source'] ?? '' ) ? 'Non renseignée' : 'Saisie interne' );
			echo '<p class="marcpo-review-submitted"><strong>Soumission :</strong><br>' . esc_html( $submitted_label ) . '</p>';
			$mine = Votes::mine( $id, $votes[ $id ] ?? array() );
			if ( null !== $mine ) {
				echo '<p class="marcpo-my-vote ' . ( null === $mine['score'] ? 'marcpo-my-vote-pending' : 'marcpo-my-vote-rated' ) . '">' . esc_html( 'Ma note (' . $mine['name'] . ') : ' ) . '<strong>' . esc_html( null === $mine['score'] ? 'À noter' : $mine['score'] . '/5' ) . '</strong></p>';
			}
			echo '</th><td>';
			self::photos( $id, $url );
			$decision = in_array( $data['decision'] ?? '', array( 'selected', 'rejected' ), true ) ? $data['decision'] : 'pending';
			echo '</td><td class="marcpo-review-selection"><p class="marcpo-selection-badge marcpo-selection-' . esc_attr( $decision ) . '">' . esc_html( Records::decisions()[ $decision ] ) . '</p>';
			$summary = Votes::summary( $id, $votes[ $id ] ?? array() );
			echo '<p class="marcpo-points">' . ( $summary['multiple'] ? '<strong>' . esc_html( $summary['count'] ? $summary['total'] . ' points' : '—' ) . '</strong><br><small>' . esc_html( $summary['count'] . ' vote(s) sur ' . $summary['expected'] ) . '</small>' : 'Sans notation' ) . '</p></td><td>';
			self::grouped_fields( $identity_schema, $identity, array( 'last_name', 'first_name', 'company', 'address' ) );
			$locality = trim( ( $identity['postcode'] ?? '' ) . ' ' . ( $identity['city'] ?? '' ) );
			$country = trim( $identity['country'] ?? '' );
			if ( '' !== $country ) { $locality .= ( '' !== $locality ? ', ' : '' ) . $country; }
			echo '<p class="marcpo-review-location">' . esc_html( '' !== $locality ? $locality : '—' ) . '</p></td><td>';
			self::grouped_fields( $identity_schema, $identity, array( 'phone', 'email', 'website', 'facebook', 'instagram' ) );
			echo '</td><td class="marcpo-review-presentation">' . nl2br( esc_html( ! empty( $activity['presentation'] ) ? $activity['presentation'] : '—' ) ) . '</td><td>';
			self::grouped_fields( $activity_schema, $activity, array( 'production', 'production_other', 'technique', 'technique_other' ) );
			echo '</td><td>';
			self::grouped_fields( $activity_schema, $activity, array( 'professional_status', 'status_other', 'aaf_member', 'association_member', 'association_names', 'association_details' ), array( 'aaf_member' => 'Ateliers d’Art de France', 'association_member' => 'Association professionnelle', 'association_names' => 'Association(s)', 'association_details' => 'Implication associative' ) );
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	private static function management_pagination( array $context, int $page, int $pages ): void {
		echo '<nav class="marcpo-review-pagination" aria-label="Pages de candidatures"><span>Page ' . esc_html( $page . ' / ' . $pages ) . '</span><div>';
		foreach ( array( $page - 1 => '← Précédente', $page + 1 => 'Suivante →' ) as $number => $label ) { if ( $number >= 1 && $number <= $pages ) { echo '<a class="button" href="' . esc_url( add_query_arg( array_merge( $context, array( 'page' => 'marcpo-gestion', 'paged' => $number ) ), admin_url( 'admin.php' ) ) ) . '">' . esc_html( $label ) . '</a> '; } }
		echo '</div></nav>';
	}
}
