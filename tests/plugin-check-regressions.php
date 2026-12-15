<?php
/** Runs inside votes-local.php, with its isolated fixtures and intercepted emails. */
use MarchePotier\{Request,PublicForm,Fields,Gallery,VoteTracking,Records,Votes,MediaLibrary,CsvExport,Review,SubmissionLock,Blocks};

$saved_get = $_GET; $saved_post = $_POST; $saved_server = $_SERVER;
try {
	$search = "L'atelier d’Élodie \\ grès";
	$_GET = wp_slash( array( 's' => $search, 'marcpo_sort' => 'name_asc', 'marcpo_edition' => (string) $edition ) );
	marcpo_check( Records::list_context()['s'] === $search, 'Recherche HTTP : apostrophes, accents et antislash conservés après un seul unslash' );
	$_GET = array( 'marcpo_edition' => array( '1' ), 'marcpo_sort' => '<b>points_desc</b>' );
	$invalid_context = Records::list_context();
	marcpo_check( ! isset( $invalid_context['marcpo_edition'] ) && ! isset( $invalid_context['orderby'] ), 'Paramètres de navigation malformés refusés' );
	wp_set_current_user( $a );
	marcpo_denied( array( VoteTracking::class, 'render' ), 'Tableau au lieu d’un ID édition refusé dans le suivi' );
	foreach ( array( '<b>5</b>', '5.0', ' 5', '6', array( '5' ), "5\\" ) as $bad ) {
		$_POST = wp_slash( array( 'score' => $bad ) );
		marcpo_check( is_wp_error( Votes::record( $app, Request::post( 'score' ) ) ), 'Note HTTP malformée refusée sans conversion' );
	}
	marcpo_check( Votes::all( array() ) === array(), 'Lecture SQL de votes vide sans requête IN invalide' );
	foreach ( array( 'email' => array( 'bad name@example.test', array( 'candidate@example.test' ) ), 'website' => array( 'javascript:alert(1)', 'https://example.test/ bad' ) ) as $field => $bad_values ) {
		foreach ( $bad_values as $bad ) { marcpo_check( is_wp_error( Fields::validate( array( $field => $bad ), Fields::identity() ) ), 'Coordonnée invalide refusée avant nettoyage : ' . $field ); }
	}
	$clean = Fields::validate( array( 'last_name' => "O'Neil \\ atelier", 'email' => "o'neil+atelier@example.test", 'website' => 'https://example.test/?a=1&b=2', 'address' => "<b>12 rue du Four</b>\nBayonne" ), Fields::identity() );
	marcpo_check( ! is_wp_error( $clean ) && "O'Neil \\ atelier" === $clean['last_name'] && "o'neil+atelier@example.test" === $clean['email'] && 'https://example.test/?a=1&b=2' === $clean['website'] && "12 rue du Four\nBayonne" === $clean['address'], 'Nettoyage adapté : apostrophe, antislash, email, URL et retours à la ligne préservés' );
	marcpo_check( $clean === Fields::validate( $clean, Fields::identity() ), 'Validation des coordonnées idempotente entre la réception HTTP et la sauvegarde' );
	$loose = Fields::validate( array( 'website' => 'www.monatelier.fr', 'facebook' => 'facebook.com/monatelier', 'instagram' => '@monatelier' ), Fields::identity() );
	marcpo_check( ! is_wp_error( $loose ) && 'www.monatelier.fr' === $loose['website'] && 'facebook.com/monatelier' === $loose['facebook'] && 'https://www.instagram.com/monatelier/' === $loose['instagram'], 'Liens saisis sans schéma acceptés et nom de compte Instagram complété' );
	ob_start(); Fields::summary( array( 'website' => array( 'Site web', 'link', false ) ), array( 'website' => 'mon atelier de poterie' ) ); $summary = ob_get_clean();
	marcpo_check( ! str_contains( $summary, '<a ' ) && str_contains( $summary, 'mon atelier de poterie' ), 'Lien libre non reconnu affiché en texte, jamais transformé en ancre' );
	$display = Fields::for_display( array( 'last_name' => '<b>Atelier</b>', 'email' => array( 'bad' ), 'unknown' => 'secret' ), Fields::identity() );
	marcpo_check( 'Atelier' === $display['last_name'] && '' === $display['email'] && ! isset( $display['unknown'] ), 'Réaffichage limité aux champs connus et valides, malgré un champ voisin malformé' );
	foreach ( array( array( 'aaf_member' => '<b>yes</b>' ), array( 'production' => array( array( 'bijoux' ) ) ), array( 'stand_length' => 'dog' ) ) as $bad ) {
		marcpo_check( is_wp_error( Fields::validate( $bad, Fields::activity() ) ), 'Choix, tableaux imbriqués et longueur numérique refusés sans conversion implicite' );
	}
	$file = array( 'name' => 'local.php', 'type' => 'image/jpeg', 'size' => 1, 'error' => UPLOAD_ERR_OK, 'tmp_name' => __FILE__ );
	foreach ( array( $file, array_replace( $file, array( 'name' => array( 'photo.jpg' ) ) ), array_replace( $file, array( 'error' => '0' ) ), array_replace( $file, array( 'size' => -1 ) ) ) as $bad ) {
		marcpo_check( is_wp_error( MediaLibrary::store( array( 'product1' => $bad ), true ) ), 'Fichier local ou descripteur malformé refusé avant stockage' );
	}
	marcpo_check( array() === MediaLibrary::validate_uploads( array( 'unexpected' => $file ) ), 'Emplacement de fichier inconnu ignoré' );
	wp_set_current_user( 1 );
	foreach ( array( array( 'nested' ), 'invalid' ) as $bad_nonce ) {
		$_POST = array( 'candidature' => (string) $app, '_wpnonce' => $bad_nonce, 'decision' => 'selected', 'score' => '5' ); $_GET = array( '_wpnonce' => $bad_nonce );
		marcpo_denied( array( Votes::class, 'save' ), 'Nonce malformé refusé par le traitement des votes' );
		marcpo_denied( array( Review::class, 'save_decision' ), 'Nonce malformé refusé par le traitement des décisions' );
		marcpo_denied( array( CsvExport::class, 'download' ), 'Nonce malformé refusé par le téléchargement CSV' );
	}
	$_SERVER['REMOTE_ADDR'] = '2001:db8::1';
	marcpo_check( Request::remote_address() === '2001:db8::1', 'IPv6 acceptée pour la limitation des tentatives' );
	$_SERVER['REMOTE_ADDR'] = array( '127.0.0.1' ); $_SERVER['CONTENT_LENGTH'] = array( '12' ); $_SERVER['REQUEST_METHOD'] = 'DELETE';
	marcpo_check( Request::remote_address() === 'unknown' && Request::content_length() === PHP_INT_MAX && Request::method() === 'INVALID', 'Métadonnées HTTP malformées gérées sans erreur de type' );
	$values = new ReflectionProperty( PublicForm::class, 'values' ); $before_values = $values->getValue();
	$malicious = '\"><script>alert(1)</script>&';
	$values->setValue( null, array( 'identity' => array( 'last_name' => $malicious ), 'activity' => array( 'presentation' => '</textarea><script>alert(2)</script>', 'professional_status' => 'artisan', 'production' => array( 'bijoux' ) ) ) );
	try {
		$render = new ReflectionMethod( PublicForm::class, 'render_group' );
		ob_start(); $render->invoke( null, Fields::identity(), 'identity', 'Coordonnées' ); $render->invoke( null, Fields::activity(), 'activity', 'Activité' ); $markup = ob_get_clean();
		marcpo_check( ! str_contains( $markup, '<script>' ) && str_contains( $markup, esc_attr( $malicious ) ), 'Rendu du formulaire échappe les valeurs et les fermetures de balise' );
		marcpo_check( str_contains( $markup, 'name="marcpo_record[activity][presentation]" required' ) && str_contains( $markup, 'data-parent="production" data-choice="autre"' ) && str_contains( $markup, 'aria-describedby="marcpo-presentation-help marcpo-presentation-count"' ), 'Attributs du formulaire, conditions et aides conservés' );
		marcpo_check( 1 === preg_match( '/value="bijoux"\s+checked=/', $markup ) && 1 === preg_match( '/value="artisan"\s+selected=/', $markup ), 'Cases multiples et choix sélectionnés conservés' );
	} finally { $values->setValue( null, $before_values ); }
	$icon = new ReflectionMethod( Gallery::class, 'render_icon' );
	ob_start(); $icon->invoke( null, 'website' ); $svg = ob_get_clean();
	marcpo_check( str_contains( $svg, '<svg viewBox=' ) && str_contains( $svg, '<circle' ), 'Icône SVG locale conservée' );

	// Representative bounded dataset: more than one page, multiple editions already exist.
	wp_set_current_user( 1 ); $_POST = array();
	$perf_edition = marcpo_post( 'marcpo_edition', 'Profilage métadonnées' ); $perf_ids = array();
	for ( $n = 0; $n < 60; ++$n ) {
		$id = marcpo_post( 'marcpo_candidature', 'Profilage ' . $n ); $perf_ids[] = $id;
		update_post_meta( $id, '_marcpo_edition_id', $perf_edition );
		update_post_meta( $id, Records::META, array( 'edition_id' => $perf_edition, 'identity' => array( 'email' => 'candidate' . $n . '@example.test' ) ) );
		wp_cache_delete( $id, 'post_meta' );
	}
	$meta_reads = 0;
	$observe = static function ( $sql ) use ( &$meta_reads ) { if ( str_contains( $sql, 'SELECT post_id, meta_key, meta_value FROM' ) ) { ++$meta_reads; } return $sql; };
	add_filter( 'query', $observe ); $started = microtime( true );
	try { $duplicate = PublicForm::duplicate( $perf_edition, 'candidate59@example.test' ); } finally { remove_filter( 'query', $observe ); }
	marcpo_check( $duplicate && $meta_reads === 1, 'Doublons : 60 dossiers examinés avec une seule lecture groupée des métadonnées' );
	echo sprintf( "PROFIL : 60 dossiers, %d requête de métadonnées, %.1f ms.\n", $meta_reads, 1000 * ( microtime( true ) - $started ) );
	marcpo_check( ! PublicForm::duplicate( $perf_edition, 'candidate59@example.test', $perf_ids[59] ), 'Le contrôle de doublon exclut exactement le dossier en cours' );

	// Visionneuse : nom du potier, fichiers et dossiers voisins pour la navigation sans fermer le diaporama.
	$viewer = Review::viewer_payload( $app );
	marcpo_check( is_array( $viewer ) && $app === $viewer['id'] && '' !== $viewer['name'] && is_array( $viewer['files'] ) && is_string( $viewer['prev'] ) && is_string( $viewer['next'] ) && is_string( $viewer['url'] ), 'Visionneuse : nom du potier, fichiers et dossiers voisins fournis' );
	marcpo_check( isset( $viewer['edition'] ) && is_string( $viewer['edition'] ) && Blocks::edition_label( $edition ) === $viewer['edition'] && str_contains( $viewer['edition'], '(' ), 'Visionneuse : nom de l’édition avec son année dans le titre' );
	wp_set_current_user( 0 );
	$viewer_denied = Review::viewer_payload( $app );
	wp_set_current_user( 1 );
	marcpo_check( is_wp_error( $viewer_denied ) && 'access' === $viewer_denied->get_error_code(), 'Visionneuse refusée sans droits sur le dossier' );

	// La navigation de la visionneuse reste dans le filtrage de la liste (édition, décision, recherche, tri).
	$keep_get = $_GET;
	$_GET = wp_slash( array( 'page' => 'marcpo-dossier', 'candidature' => (string) $app, 'marcpo_edition' => (string) $edition ) );
	$filtered = Review::viewer_payload( $app );
	$outside = null;
	$_GET = wp_slash( array( 'page' => 'marcpo-dossier', 'candidature' => (string) $app, 'marcpo_edition' => (string) $perf_edition ) );
	$outside = Review::viewer_payload( $app );
	$_GET = $keep_get;
	$expected_ids = Records::navigation_ids( array( 'marcpo_edition' => $edition ) );
	$only_edition = $expected_ids && array_reduce( $expected_ids, static fn( bool $ok, int $id ): bool => $ok && $edition === (int) get_post_meta( $id, '_marcpo_edition_id', true ), true );
	marcpo_check( is_array( $filtered ) && $only_edition && count( $expected_ids ) === $filtered['total'] && count( $expected_ids ) < 61, 'Navigation de la visionneuse : le total ne contient que les dossiers de l’édition filtrée' );
	marcpo_check( is_array( $outside ) && 0 === $outside['position'] && '' === $outside['prev'] && '' === $outside['next'], 'Dossier hors du filtre : aucune navigation vers une autre édition' );
	foreach ( array( 'prev', 'next' ) as $direction ) {
		if ( '' === $filtered[ $direction ] ) { continue; }
		parse_str( (string) wp_parse_url( $filtered[ $direction ], PHP_URL_QUERY ), $target );
		$other = (int) ( $target['candidature'] ?? 0 );
		marcpo_check( $edition === (int) ( $target['marcpo_edition'] ?? 0 ) && $edition === (int) get_post_meta( $other, '_marcpo_edition_id', true ), 'Dossier voisin (' . $direction . ') dans la même édition filtrée' );
	}

	// Verrous par portée : deux candidats différents ne se sérialisent plus, un verrou mort est repris.
	global $wpdb;
	marcpo_check( '_marcpo_submission_lock' === SubmissionLock::name( 'global' ) && SubmissionLock::name( 'record:1' ) !== SubmissionLock::name( 'record:2' ), 'Portées de verrou distinctes, nom global historique conservé' );
	$orphan_scope = 'apply:verrou-orphelin@example.test'; $orphan_name = SubmissionLock::name( $orphan_scope );
	$wpdb->delete( $wpdb->options, array( 'option_name' => $orphan_name ) );
	$wpdb->insert( $wpdb->options, array( 'option_name' => $orphan_name, 'option_value' => str_repeat( 'a', 64 ) . ':' . ( time() - HOUR_IN_SECONDS ), 'autoload' => 'no' ) );
	marcpo_check( SubmissionLock::acquire( $orphan_scope ), 'Verrou orphelin d’une heure repris sans attendre' );
	$owned_orphan = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $orphan_name ) );
	SubmissionLock::release();
	marcpo_check( '' !== $owned_orphan && ! str_starts_with( $owned_orphan, str_repeat( 'a', 64 ) ) && null === $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $orphan_name ) ), 'Reprise sous un nouveau propriétaire puis libération' );
	$fresh_scope = 'apply:verrou-frais@example.test'; $fresh_name = SubmissionLock::name( $fresh_scope ); $fresh_value = str_repeat( 'b', 64 ) . ':' . time();
	$wpdb->delete( $wpdb->options, array( 'option_name' => $fresh_name ) );
	$wpdb->insert( $wpdb->options, array( 'option_name' => $fresh_name, 'option_value' => $fresh_value, 'autoload' => 'no' ) );
	$short_wait = static fn() => 0.2;
	add_filter( 'marcpo_lock_wait_seconds', $short_wait );
	try { $stolen = SubmissionLock::acquire( $fresh_scope ); } finally { remove_filter( 'marcpo_lock_wait_seconds', $short_wait ); }
	marcpo_check( ! $stolen && $fresh_value === $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $fresh_name ) ), 'Un verrou frais n’est pas volé' );
	$wpdb->delete( $wpdb->options, array( 'option_name' => $fresh_name ) );
} finally { $_GET = $saved_get; $_POST = $saved_post; $_SERVER = $saved_server; wp_set_current_user( 1 ); }
