<?php
/** Intégration CLI sur le site Local nommé, emails interceptés, fixtures propres. */
if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) ) { exit( "Usage: votes-local.php <racine WordPress locale> [--keep|--cleanup]\n" ); }
$root = realpath( $argv[1] );
if ( ! $root || basename( dirname( dirname( $root ) ) ) !== 'marche-potier-test' ) { exit( "Site de test attendu.\n" ); }
define( 'DISABLE_WP_CRON', true );
// Charge exclusivement le code de cette branche, sans changer les extensions du site.
define( 'WP_PLUGIN_DIR', dirname( __DIR__ ) );
$_SERVER['HTTP_HOST'] = 'marche-potier-test.local'; $_SERVER['REQUEST_METHOD'] = 'GET';
require $root . '/wp-load.php';
if ( wp_parse_url( home_url(), PHP_URL_HOST ) !== 'marche-potier-test.local' ) { exit( "Site inattendu.\n" ); }
require dirname( __DIR__ ) . '/marche-potier.php';
use MarchePotier\{Plugin,Jury,Votes,Records,Editions,Review,Notifications,PrivateFiles,CsvExport,SubmissionLock,Blocks,MediaLibrary};
Plugin::boot(); Editions::register(); Records::register(); Blocks::register();
require_once ABSPATH . 'wp-admin/includes/user.php';
$manifest = dirname( __DIR__, 2 ) . '/review-votes-fixtures.json';
$mails = array();
add_filter( 'pre_wp_mail', static function ( $pre, $mail ) use ( &$mails ) { $mails[] = $mail; return true; }, 100, 2 );
if ( '--worker' === ( $argv[2] ?? '' ) ) {
	wp_set_current_user( (int) $argv[3] );
	$result = Votes::record( (int) $argv[4], $argv[5] );
	exit( true === $result ? 0 : 1 );
}
wp_set_current_user( 1 );
if ( ! current_user_can( 'manage_options' ) ) { exit( "Administrateur local manquant.\n" ); }
Editions::install_permissions(); Records::permissions(); Jury::install(); Votes::install();
wp_set_current_user( 0 ); wp_set_current_user( 1 );
function marcpo_cleanup( array $state ): void {
	wp_set_current_user( 1 ); $_POST = array();
	// Inclut les contenus créés dans le navigateur avec les comptes fictifs de ce test.
	if ( ! empty( $state['users'] ) ) {
		$browser_posts = get_posts( array( 'post_type' => array( 'post', 'page', 'marcpo_edition', 'marcpo_candidature' ), 'post_status' => array_values( get_post_stati() ), 'author__in' => $state['users'], 'posts_per_page' => -1 ) );
		foreach ( $browser_posts as $post ) {
			if ( 'auto-draft' === $post->post_status || str_starts_with( $post->post_title, '[TEST VOTES]' ) ) { wp_delete_post( $post->ID, true ); }
		}
	}
	foreach ( array_reverse( $state['posts'] ?? array() ) as $id ) { if ( get_post_meta( $id, '_marcpo_vote_test', true ) === $state['run'] ) { wp_delete_post( $id, true ); } }
	foreach ( $state['users'] ?? array() as $uid ) { if ( get_user_meta( $uid, '_marcpo_vote_test', true ) === $state['run'] ) { wp_delete_user( $uid ); } }
}
if ( '--cleanup' === ( $argv[2] ?? '' ) ) {
	if ( is_file( $manifest ) ) { marcpo_cleanup( json_decode( file_get_contents( $manifest ), true ) ); unlink( $manifest ); }
	exit( "Fixtures retirées.\n" );
}
if ( is_file( $manifest ) ) { exit( "Fixtures précédentes présentes : utiliser --cleanup.\n" ); }
$state = array( 'run' => wp_generate_uuid4(), 'posts' => array(), 'users' => array() ); $checks = 0;
function marcpo_state(): void { global $state, $manifest; file_put_contents( $manifest, json_encode( $state, JSON_PRETTY_PRINT ) ); }
function marcpo_check( bool $ok, string $label ): void { global $checks; if ( ! $ok ) { throw new RuntimeException( $label ); } echo 'OK ' . ++$checks . ' : ' . $label . "\n"; }
function marcpo_post( string $type, string $title ): int {
	global $state; $_POST = array();
	$id = wp_insert_post( array( 'post_type' => $type, 'post_title' => '[TEST VOTES] ' . $title, 'post_status' => 'publish' ), true );
	if ( is_wp_error( $id ) ) { throw new RuntimeException( $id->get_error_message() ); }
	update_post_meta( $id, '_marcpo_vote_test', $state['run'] ); $state['posts'][] = $id; marcpo_state(); return $id;
}
function marcpo_user( string $name, string $role ): int {
	global $state;
	$login = 'mpvote_' . substr( $state['run'], 0, 8 ) . '_' . strtolower( $name ); $password = wp_generate_password( 28, false );
	$uid = wp_insert_user( array( 'user_login' => $login, 'user_email' => $login . '@example.test', 'display_name' => $name, 'user_pass' => $password, 'role' => $role ) );
	if ( is_wp_error( $uid ) ) { throw new RuntimeException( $uid->get_error_message() ); }
	update_user_meta( $uid, '_marcpo_vote_test', $state['run'] ); $state['users'][] = $uid;
	$state['logins'][ $name ] = array( 'login' => $login, 'password' => $password ); marcpo_state(); return $uid;
}
function marcpo_config( int $edition, array $raw ): true|WP_Error {
	if ( ! SubmissionLock::acquire() ) { throw new RuntimeException( 'Verrou indisponible' ); }
	try { return Jury::configure( $edition, $raw ); } finally { SubmissionLock::release(); }
}
function marcpo_raw( int $edition ): array {
	$data = Jury::settings( $edition ); $rows = array(); $administrator = array();
	foreach ( $data['members'] as $uid => $member ) {
		$row = array( 'user_id' => (string) $uid, 'name' => $member['name'], 'email' => get_userdata( $uid )->user_email, 'active' => $member['active'] ? '1' : '0' );
		if ( 'administrator' === $member['kind'] ) { $administrator = array( 'name' => $row['name'], 'email' => $row['email'] ); } else { $rows[] = $row; }
	}
	return array( 'revision' => $data['revision'], 'mode' => $data['mode'], 'members' => $rows, 'administrator' => $administrator );
}
class MPTestDenied extends RuntimeException {}
class MPTestRedirect extends RuntimeException {}
add_filter( 'wp_die_handler', static fn() => static function ( $message ) { throw new MPTestDenied( strip_tags( (string) $message ) ); } );
function marcpo_denied( callable $fn, string $label ): void {
	$denied = false; ob_start(); try { $fn(); } catch ( MPTestDenied $e ) { $denied = true; } finally { ob_end_clean(); } marcpo_check( $denied, $label );
}
$keep = '--keep' === ( $argv[2] ?? '' ); $passed = false;
try {
	marcpo_check( get_option( 'marcpo_votes_schema_version' ) === '1', 'Table des votes installée' );
	$a = marcpo_user( 'Alice', 'subscriber' ); $b = marcpo_user( 'Bruno', 'marcpo_juror' ); $outsider = marcpo_user( 'Externe', 'subscriber' );
	$manager = marcpo_user( 'Responsable', 'marcpo_organizer' );
	$edition = marcpo_post( 'marcpo_edition', 'Jury 2098' ); $other = marcpo_post( 'marcpo_edition', 'Édition confidentielle 2099' );
	$settings = array( 'year' => '2098', 'opens' => '2020-01-01T00:00', 'closes' => '2098-12-31T23:00', 'exhibitors' => '30' );
	update_post_meta( $edition, '_marcpo_edition_settings', $settings );
	update_post_meta( $other, '_marcpo_edition_settings', array_merge( $settings, array( 'year' => '2099' ) ) );
	marcpo_check( Jury::settings( $edition )['mode'] === 'simple', 'Anciennes éditions en mode simple' );
	$raw = array( 'revision' => '', 'mode' => 'multiple', 'members' => array(
		array( 'user_id' => '0', 'name' => 'Alice', 'email' => get_userdata( $a )->user_email, 'active' => '1' ),
		array( 'user_id' => '0', 'name' => 'Bruno', 'email' => get_userdata( $b )->user_email, 'active' => '1' ),
		array( 'user_id' => '0', 'name' => 'Camille', 'email' => 'mpvote_' . substr( $state['run'], 0, 8 ) . '_camille@example.test', 'active' => '1' ),
	) );
	$raw['administrator'] = array( 'name' => 'Responsable', 'email' => get_userdata( $manager )->user_email );
	$config_result = marcpo_config( $edition, $raw );
	marcpo_check( true === $config_result, 'Organisateurs existants rattachés et nouveau compte créé' . ( is_wp_error( $config_result ) ? ' : ' . $config_result->get_error_message() : '' ) );
	$c = (int) email_exists( $raw['members'][2]['email'] ); update_user_meta( $c, '_marcpo_vote_test', $state['run'] ); $state['users'][] = $c; marcpo_state();
	marcpo_check( count( $mails ) === 1 && str_contains( $mails[0]['message'], 'action=rp' ), 'Invitation avec lien de mot de passe, email intercepté' );
	$invitation = $mails[0]; $new_user = get_userdata( $c );
	marcpo_check( $invitation['to'] === $new_user->user_email && str_contains( $invitation['subject'], 'Jury 2098' ) && str_contains( $invitation['message'], 'Bonjour Camille,' ), 'Invitation adressée au votant avec son nom et son édition' );
	marcpo_check( in_array( 'Content-Type: text/html; charset=UTF-8', $invitation['headers'], true ) && str_contains( $invitation['message'], '>Choisir mon mot de passe</a>' ), 'Invitation HTML avec bouton de choix du mot de passe' );
	marcpo_check( ! str_contains( $invitation['message'], 'POTERIE NAVARRAISE' ) && str_contains( $invitation['message'], esc_html( (string) get_bloginfo( 'name' ) ) ), 'Bandeau d’invitation construit avec le nom du site, sans marque codée en dur' );
	$visible = wp_strip_all_tags( $invitation['message'] );
	marcpo_check( str_contains( $visible, 'Votre identifiant de connexion est votre adresse email' ) && str_contains( $visible, $new_user->user_email ) && ! str_contains( $visible, $new_user->user_login ), 'Email indiqué comme identifiant, identifiant technique absent du texte visible' );
	preg_match( '/href="([^"]*action=rp[^"]*)"/', $invitation['message'], $reset_match );
	parse_str( wp_parse_url( html_entity_decode( $reset_match[1] ?? '', ENT_QUOTES, 'UTF-8' ), PHP_URL_QUERY ) ?? '', $reset_params );
	$reset_user = check_password_reset_key( $reset_params['key'] ?? '', $reset_params['login'] ?? '' );
	marcpo_check( $reset_user instanceof WP_User && $reset_user->ID === $c, 'Bouton contenant un lien de définition du mot de passe reconnu par WordPress' );
	$chosen_password = wp_generate_password( 28, true ); reset_password( $new_user, $chosen_password );
	$authenticated = wp_authenticate_email_password( null, $new_user->user_email, $chosen_password );
	marcpo_check( $authenticated instanceof WP_User && $authenticated->ID === $c && is_wp_error( check_password_reset_key( $reset_params['key'], $reset_params['login'] ) ), 'Connexion par email après choix du mot de passe ; lien consommé inutilisable' );
	// WordPress envoie aussi sa notification de changement de mot de passe, interceptée ici.
	$before_invitations = count( $mails );
	marcpo_check( get_userdata( $a )->roles === array( 'subscriber' ) && get_userdata( $c )->roles === array( 'marcpo_juror' ), 'Rôle existant conservé, nouveau rôle limité' );
	marcpo_check( is_wp_error( marcpo_config( $edition, $raw ) ), 'Édition ouverte dans un onglet ancien : conflit détecté' );
	$raw = marcpo_raw( $edition ); marcpo_check( true === marcpo_config( $edition, $raw ) && count( $mails ) === $before_invitations, 'Enregistrement sans nouvelle invitation' );
	$existing_before = get_userdata( $c ); $raw = marcpo_raw( $edition ); $raw['members'][2]['invite'] = '1';
	marcpo_check( true === marcpo_config( $edition, $raw ) && count( $mails ) === $before_invitations + 1, 'Réinvitation explicite du compte existant' );
	$reinvitation = end( $mails ); $existing_after = get_userdata( $c );
	marcpo_check( $existing_before->user_pass === $existing_after->user_pass && $existing_before->user_activation_key === $existing_after->user_activation_key && str_contains( $reinvitation['message'], '>Accéder aux candidatures</a>' ) && ! str_contains( $reinvitation['message'], 'action=rp' ), 'Réinvitation sans changement du mot de passe ni création de clé de réinitialisation' );
	$expected_login = esc_url( wp_login_url( add_query_arg( array( 'page' => 'marcpo-gestion', 'marcpo_edition' => $edition ), admin_url( 'admin.php' ) ) ) );
	marcpo_check( str_contains( $reinvitation['message'], 'href="' . $expected_login . '"' ) && str_contains( $reinvitation['message'], 'action=lostpassword' ), 'Liens vers les candidatures de la bonne édition et vers la récupération du mot de passe' );
	$raw = marcpo_raw( $edition ); marcpo_config( $edition, $raw ); marcpo_check( count( $mails ) === $before_invitations + 1, 'Enregistrer après réinvitation ne renvoie aucun email' );
	$before_jury = Jury::settings( $edition ); $_POST = array( 'marcpo_jury' => array( 'mode' => 'simple' ) ); Jury::save( $edition ); $_POST = array();
	marcpo_check( Jury::settings( $edition ) === $before_jury, 'Réglages envoyés sans nonce ignorés' );
	$raw = marcpo_raw( $edition ); $raw['members'][1]['email'] = $raw['members'][0]['email'];
	marcpo_check( is_wp_error( marcpo_config( $edition, $raw ) ), 'Doublon d’email refusé avant toute écriture' );
	$potier = marcpo_post( 'marcpo_potier', 'Identité fictive' );
	$identity = array( 'last_name' => 'Céramiste test', 'first_name' => 'Lou', 'email' => 'candidat-votes@example.test', 'city' => 'Ville de test' );
	update_post_meta( $potier, Records::META, array( 'identity' => $identity ) );
	$apps = array();
	foreach ( array( $edition, $edition, $other ) as $index => $ed ) {
		$id = marcpo_post( 'marcpo_candidature', 'Dossier ' . ( $index + 1 ) ); $apps[] = $id;
		update_post_meta( $id, Records::META, array( 'edition_id' => $ed, 'potier_id' => $potier, 'identity' => $identity, 'activity' => array( 'presentation' => 'Dossier fictif pour vérifier les votes.' ), 'internal' => array(), 'files' => array(), 'decision' => 'pending' ) );
		update_post_meta( $id, '_marcpo_edition_id', $ed ); update_post_meta( $id, '_marcpo_potier_id', $potier ); update_post_meta( $id, '_marcpo_decision', 'pending' );
	}
	[$app, $second, $hidden] = $apps;
	$state += array( 'edition' => $edition, 'app' => $app, 'second' => $second, 'hidden' => $hidden, 'alice' => $a, 'bruno' => $b, 'manager' => $manager ); marcpo_state();
	wp_set_current_user( $a );
	marcpo_check( Jury::can_view_application( $app ) && ! Jury::can_view_application( $hidden ), 'Accès limité à l’édition affectée' );
	marcpo_check( ! current_user_can( 'marcpo_manage_applications' ) && ! current_user_can( 'marcpo_manage_editions' ) && ! current_user_can( 'marcpo_select_applications' ), 'Votant sans droits de gestion ni sélection' );
	marcpo_check( ! current_user_can( 'edit_post', $app ) && ! current_user_can( 'delete_post', $app ), 'Modification native et suppression refusées' );
	marcpo_check( is_wp_error( marcpo_config( $edition, marcpo_raw( $edition ) ) ), 'Votant incapable de modifier les affectations ou le mode' );
	$_POST = array( 'candidature' => (string) $app, 'decision' => 'selected', '_wpnonce' => wp_create_nonce( 'marcpo_review_decision_' . $app ) ); $_REQUEST = $_POST;
	marcpo_denied( array( Review::class, 'save_decision' ), 'Décision finale refusée au votant même avec nonce valide' ); $_POST = array(); $_REQUEST = array();
	marcpo_check( Votes::summary( $app )['count'] === 0, 'Absence de vote distincte de zéro' );
	marcpo_check( true === Votes::record( $app, '0' ) && Votes::summary( $app )['count'] === 1 && Votes::summary( $app )['total'] === 0, 'La note zéro est comptabilisée' );
	require __DIR__ . '/personal-votes.php';
	require __DIR__ . '/vote-tracking.php';
	foreach ( array( '-1', '6', '2.5', '05', '', array( '5' ), 5 ) as $invalid ) { marcpo_check( is_wp_error( Votes::record( $app, $invalid ) ), 'Note invalide refusée : ' . json_encode( $invalid ) ); }
	marcpo_check( true === Votes::record( $app, '5' ) && Votes::summary( $app )['count'] === 1, 'Correction remplace la note sans double vote' );
	wp_set_current_user( $b ); marcpo_check( true === Votes::record( $app, '3' ) && Votes::summary( $app )['total'] === 8, 'Deux comptes gardent des notes indépendantes' );
	marcpo_check( Records::data( $app )['decision'] === 'pending', 'Les notes ne modifient pas la sélection finale' );
	$_GET = array( 'candidature' => (string) $app, 'marcpo_edition' => (string) $edition, 'marcpo_from' => 'gestion' );
	ob_start(); Records::view(); $html = ob_get_clean();
	marcpo_check( substr_count( $html, 'name="score"' ) === 1 && str_contains( $html, 'Bruno — vous' ) && str_contains( $html, '5 / 5' ), 'Un seul sélecteur personnel, autres notes visibles' );
	marcpo_check( ! str_contains( $html, 'Modifier ce dossier' ) && ! str_contains( $html, 'Enregistrer la sélection' ) && ! str_contains( $html, 'candidature=' . $hidden ), 'Actions réservées et historique interdit absents' );
	ob_start(); Review::table(); $html = ob_get_clean();
	marcpo_check( str_contains( $html, '8 points' ) && str_contains( $html, '2 vote(s) sur 4' ) && ! str_contains( $html, 'Exporter CSV' ), 'Total et participation des administrateurs et votants, accès export dans la gestion' );
	$_GET = array(); ob_start(); Records::history(); $html = ob_get_clean();
	marcpo_check( ! str_contains( $html, 'confidentielle' ), 'Historique filtré par édition autorisée' );
	$_GET = array( 'candidature' => (string) $hidden ); marcpo_denied( array( Records::class, 'view' ), 'Accès direct à un autre dossier refusé' );
	$_GET = array( 'application' => (string) $hidden, 'slot' => 'insurance' ); marcpo_denied( array( PrivateFiles::class, 'download' ), 'Pièces jointes d’une autre édition refusées' );
	marcpo_denied( array( CsvExport::class, 'download' ), 'Export CSV réservé aux responsables' );
	marcpo_check( Records::navigation_ids( array( 'marcpo_edition' => $other ) ) === array(), 'Filtre d’édition forgé sans fuite de dossiers' );
	$_POST = array( 'candidature' => (string) $app, 'score' => '4' ); $_REQUEST = $_POST;
	marcpo_denied( array( Votes::class, 'save' ), 'Vote HTTP sans nonce refusé' );
	$_POST['user_id'] = (string) $a; $_POST['_wpnonce'] = wp_create_nonce( 'marcpo_vote_' . $app ); $_REQUEST = $_POST;
	$redirect = static function () { throw new MPTestRedirect(); }; add_filter( 'wp_redirect', $redirect );
	try { Votes::save(); } catch ( MPTestRedirect $e ) {} finally { remove_filter( 'wp_redirect', $redirect ); }
	$stored = Votes::all( array( $app ) )[ $app ];
	marcpo_check( (int) $stored[ $a ]['score'] === 5 && (int) $stored[ $b ]['score'] === 4, 'Identifiant de votant forgé ignoré, seule la session compte' );
	$_POST = array(); $_GET = array(); $_REQUEST = array();
	wp_set_current_user( $outsider ); marcpo_check( is_wp_error( Votes::record( $app, '5' ) ), 'Compte non affecté refusé' );
	wp_set_current_user( 0 ); marcpo_denied( array( Review::class, 'table' ), 'Visiteur anonyme refusé' );
	wp_set_current_user( 1 ); marcpo_check( is_wp_error( Votes::record( $app, '5' ) ), 'Administrateur non inscrit au jury ne vote pas' );
	$before_dates = Editions::settings( $edition );
	update_post_meta( $edition, '_marcpo_edition_settings', array_merge( $before_dates, array( 'opens' => '2020-01-01T00:00', 'closes' => '2020-02-01T00:00' ) ) );
	wp_set_current_user( $a ); marcpo_check( ! Editions::is_open( $edition ) && true === Votes::record( $app, '1' ), 'Vote possible après la fermeture des inscriptions' );
	update_post_meta( $edition, '_marcpo_edition_settings', array_merge( $before_dates, array( 'opens' => '2098-01-01T00:00', 'closes' => '2098-02-01T00:00' ) ) );
	marcpo_check( ! Editions::is_open( $edition ) && true === Votes::record( $app, '5' ), 'Vote possible avant l’ouverture des inscriptions' );
	ob_start(); Votes::render( $app ); $html = ob_get_clean(); marcpo_check( str_contains( $html, 'name="score"' ) && ! str_contains( $html, 'Votes clôturés' ), 'Sélecteur de note disponible indépendamment des dates' );
	update_post_meta( $edition, '_marcpo_edition_settings', $before_dates );
	wp_set_current_user( 1 ); $raw = marcpo_raw( $edition ); $raw['members'][0]['active'] = '0'; marcpo_config( $edition, $raw );
	marcpo_check( Votes::summary( $app )['total'] === 4 && Votes::summary( $app )['expected'] === 3, 'Retrait : ancienne note conservée mais exclue du total' );
	wp_set_current_user( $a ); marcpo_check( ! Jury::can_view_application( $app ) && is_wp_error( Votes::record( $app, '5' ) ), 'Retrait coupe accès et vote immédiatement' );
	wp_set_current_user( 1 ); $raw = marcpo_raw( $edition ); $raw['members'][0]['active'] = '1'; $raw['mode'] = 'simple'; marcpo_config( $edition, $raw );
	wp_set_current_user( $a ); marcpo_check( is_wp_error( Votes::record( $app, '2' ) ), 'Mode simple refuse les notes' );
	ob_start(); Votes::render( $app ); $html = ob_get_clean(); marcpo_check( '' === $html && count( Votes::all( array( $app ) )[ $app ] ) === 2, 'Mode simple masque les votes sans les effacer' );
	wp_set_current_user( 1 ); $raw = marcpo_raw( $edition ); $raw['mode'] = 'multiple'; marcpo_config( $edition, $raw );
	$before_mails = count( $mails ); Notifications::send( $app );
	marcpo_check( count( $mails ) - $before_mails === 5, 'Notification candidat, administrateur et trois votants sans doublon' );
	$notification_batch = array_slice( $mails, $before_mails ); $admin_notice = null; $candidate_notice = null;
	foreach ( $notification_batch as $mail ) {
		if ( $mail['to'] === get_userdata( $manager )->user_email ) { $admin_notice = $mail; }
		if ( $mail['to'] === 'candidat-votes@example.test' ) { $candidate_notice = $mail; }
	}
	marcpo_check( $admin_notice && in_array( 'Content-Type: text/html; charset=UTF-8', $admin_notice['headers'], true ) && str_contains( $admin_notice['message'], 'Examiner le dossier' ), 'Notification responsable en HTML avec lien vers le dossier' );
	marcpo_check( $admin_notice && str_contains( $admin_notice['subject'], 'Nouvelle candidature — Céramiste test Lou' ), 'Objet organisateur : Nom Prénom du potier après « Nouvelle candidature »' );
	marcpo_check( $candidate_notice && in_array( 'Content-Type: text/plain; charset=UTF-8', $candidate_notice['headers'], true ) && ! str_contains( $candidate_notice['message'], '<html' ), 'Confirmation candidat en texte simple' );
	marcpo_check( $candidate_notice && str_contains( $candidate_notice['subject'], (string) get_bloginfo( 'name' ) ) && str_contains( $candidate_notice['subject'], 'Confirmation de candidature' ) && ! str_contains( $candidate_notice['subject'], 'Poterie Navarraise . Candidature' ), 'Objet de confirmation construit avec le nom du site, sans marque codée en dur' );
	marcpo_check( $admin_notice && ! str_contains( $admin_notice['message'], 'POTERIE NAVARRAISE' ) && str_contains( $admin_notice['message'], esc_html( (string) get_bloginfo( 'name' ) ) ), 'Bandeau de notification construit avec le nom du site, sans marque codée en dur' );
	Notifications::send( $app ); marcpo_check( count( $mails ) - $before_mails === 5, 'Notifications non répétées après un second appel' );
	// Contrat de send() : un destinataire dont le verrou est tenu est marqué occupé et send() le signale,
	// pour que queue() conserve l'événement de secours au lieu de l'effacer.
	$busy_result = false;
	marcpo_check( SubmissionLock::acquire( 'mail:' . $app . ':candidate' ), 'Verrou de notification pris pour le test de contention' );
	try { $busy_result = Notifications::send( $app ); }
	finally { SubmissionLock::release(); }
	marcpo_check( true === $busy_result && get_post_meta( $app, '_marcpo_mail_error', true ) === 'busy', 'send() signale un destinataire occupé pour conserver le secours planifié' );
	delete_post_meta( $app, '_marcpo_mail_error' );
	// Miniatures : une photo produit réelle doit apparaître en taille medium pour l’équipe, jamais pour le candidat.
	$mail_dir = wp_upload_dir();
	$mail_image = imagecreatetruecolor( 600, 900 ); imagefill( $mail_image, 0, 0, imagecolorallocate( $mail_image, 210, 180, 140 ) );
	$mail_path = trailingslashit( $mail_dir['path'] ) . 'marcpo-mail-test-' . substr( $state['run'], 0, 8 ) . '.png';
	imagepng( $mail_image, $mail_path ); imagedestroy( $mail_image );
	require_once ABSPATH . 'wp-admin/includes/image.php';
	$mail_attachment = MediaLibrary::register( $mail_path, 'image/png', 'Photo test mail', '' );
	marcpo_check( is_int( $mail_attachment ) && is_file( get_attached_file( $mail_attachment ) ), 'Média enregistré et retrouvable par get_attached_file, séparateurs Windows comme Linux' );
	$image_app = marcpo_post( 'marcpo_candidature', 'Dossier avec photo' );
	update_post_meta( $image_app, Records::META, array( 'edition_id' => $edition, 'potier_id' => $potier, 'identity' => $identity, 'activity' => array(), 'internal' => array(), 'decision' => 'pending', 'files' => array( 'product1' => array( 'attachment_id' => $mail_attachment, 'mime' => 'image/png', 'original_name' => 'photo-test.png' ) ) ) );
	update_post_meta( $image_app, '_marcpo_edition_id', $edition ); update_post_meta( $image_app, '_marcpo_potier_id', $potier ); update_post_meta( $image_app, '_marcpo_decision', 'pending' );
	$before_mails = count( $mails ); Notifications::send( $image_app );
	$image_batch = array_slice( $mails, $before_mails ); $image_admin = null; $image_candidate = null;
	foreach ( $image_batch as $mail ) {
		if ( $mail['to'] === get_userdata( $manager )->user_email ) { $image_admin = $mail; }
		if ( $mail['to'] === 'candidat-votes@example.test' ) { $image_candidate = $mail; }
	}
	$medium_url = wp_get_attachment_image_url( $mail_attachment, 'medium' );
	marcpo_check( $image_admin && substr_count( $image_admin['message'], '<img' ) === 1 && $medium_url && str_contains( $image_admin['message'], esc_url( $medium_url ) ), 'Notification HTML : une miniature de photo en taille medium, aucun justificatif' );
	marcpo_check( $image_admin && substr_count( $image_admin['message'], '>Photo de produit 1</span>' ) === 1 && ! str_contains( $image_admin['message'], 'alt="Photo de produit 1"' ), 'Libellé de photo affiché une seule fois, sans répétition en texte alternatif' );
	marcpo_check( $image_candidate && ! str_contains( $image_candidate['message'], '<img' ), 'Confirmation candidat sans image' );
	wp_delete_attachment( $mail_attachment, true ); wp_delete_post( $image_app, true );
	$failure = static fn( $pre, $mail ) => $mail['to'] === get_userdata( $b )->user_email ? false : $pre;
	add_filter( 'pre_wp_mail', $failure, 200, 2 );
	Notifications::send( $second );
	marcpo_check( get_post_meta( $second, '_marcpo_mail_jury_' . $b, true ) === 'failed' && get_post_meta( $second, '_marcpo_mail_jury_' . $c, true ) === 'accepted', 'Échec d’un email signalé, autres destinataires traités' );
	$raw = marcpo_raw( $edition ); $raw['members'][1]['invite'] = '1'; marcpo_config( $edition, $raw );
	marcpo_check( str_contains( Jury::settings( $edition )['members'][ $b ]['invitation'], 'Échec' ), 'Échec d’invitation visible dans l’édition' );
	remove_filter( 'pre_wp_mail', $failure, 200 );
	$before_mails = count( $mails ); Notifications::send( $hidden );
	marcpo_check( count( $mails ) === $before_mails + 1 && '' === Jury::contact_email( $other ), 'Aucun destinataire de secours ni ancien contact sans administrateur affecté' );
	ob_start(); Review::decision_form( $hidden ); $html = ob_get_clean();
	marcpo_check( str_contains( $html, 'Enregistrer la sélection' ), 'Sélection directe disponible au responsable en mode simple' );
	$jobs = array();
	foreach ( array( $a => '2', $b => '5' ) as $uid => $score ) {
		$pipes = array(); $process = proc_open( array( PHP_BINARY, '-c', php_ini_loaded_file(), __FILE__, $root, '--worker', (string) $uid, (string) $second, $score ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		fclose( $pipes[0] ); $jobs[] = array( $process, $pipes );
	}
	foreach ( $jobs as [$process, $pipes] ) { $out = stream_get_contents( $pipes[1] ); $err = stream_get_contents( $pipes[2] ); fclose( $pipes[1] ); fclose( $pipes[2] ); marcpo_check( proc_close( $process ) === 0, 'Vote simultané enregistré : ' . $err . $out ); }
	marcpo_check( Votes::summary( $second )['total'] === 7 && Votes::summary( $second )['count'] === 2, 'Votes simultanés sans perte ni doublon' );
	marcpo_check( Records::navigation_ids( array( 'marcpo_edition' => $edition, 'orderby' => 'points', 'order' => 'DESC' ) ) === array( $app, $second ), 'Tri numérique décroissant sur toutes les candidatures' );
	wp_trash_post( $second ); wp_set_current_user( $b ); marcpo_check( is_wp_error( Votes::record( $second, '2' ) ), 'Vote refusé sur dossier à la corbeille' );
	wp_set_current_user( 1 ); wp_untrash_post( $second );
	require __DIR__ . '/market-administrators.php';
	require __DIR__ . '/administrator-invitation.php';
	require __DIR__ . '/admin-interface.php';
	require __DIR__ . '/edition-city.php';
	require __DIR__ . '/blocks-local.php';
	require __DIR__ . '/application-sorting.php';
	require __DIR__ . '/plugin-check-regressions.php';
	$passed = true; echo "SUCCÈS : $checks vérifications. Emails interceptés.\n";
} finally {
	if ( ! $keep || ! $passed ) { marcpo_cleanup( $state ); if ( is_file( $manifest ) ) { unlink( $manifest ); } }
}
