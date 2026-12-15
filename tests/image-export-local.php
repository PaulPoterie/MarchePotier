<?php
/** Export ZIP des sélectionnés : fixtures locales, contrôle du contenu et nettoyage. */
if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) || basename( dirname( dirname( $argv[1] ) ) ) !== 'marche-potier-test' ) { exit( "Local test site required.\n" ); }
define( 'WP_PLUGIN_DIR', dirname( __DIR__ ) );
define( 'DISABLE_WP_CRON', true );
$_SERVER['HTTP_HOST'] = 'marche-potier-test.local'; $_SERVER['REQUEST_METHOD'] = 'GET';
require $argv[1] . '/wp-load.php';
require dirname( __DIR__ ) . '/marche-potier.php';
use MarchePotier\{Plugin,Editions,Records,ImageExport,SubmissionLock};

Plugin::boot(); Editions::register(); Records::register();
wp_set_current_user( 1 );
if ( ! current_user_can( 'marcpo_manage_applications' ) ) { exit( "Administrator required.\n" ); }

$checks = 0;
function export_check( bool $ok, string $label ): void { global $checks; if ( ! $ok ) { throw new RuntimeException( $label ); } echo 'OK EXPORT ' . ++$checks . ': ' . $label . "\n"; }

$run = substr( wp_generate_uuid4(), 0, 8 );
$posts = array(); $attachments = array(); $files = array(); $entry = null; $edition = 0;
try {
	$img = imagecreatetruecolor( 20, 30 ); imagefill( $img, 0, 0, imagecolorallocate( $img, 200, 120, 80 ) );
	ob_start(); imagejpeg( $img ); $jpeg = (string) ob_get_clean(); imagedestroy( $img );
	$pdf = "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF";

	$make = static function ( string $name, string $mime, string $bytes ) use ( &$attachments, &$files ): int {
		$upload = wp_upload_bits( $name, null, $bytes );
		if ( ! empty( $upload['error'] ) ) { throw new RuntimeException( 'upload: ' . $upload['error'] ); }
		$id = wp_insert_attachment( array( 'post_mime_type' => $mime, 'post_title' => $name, 'post_status' => 'inherit' ), $upload['file'], 0 );
		$attachments[] = (int) $id; $files[] = $upload['file'];
		return (int) $id;
	};
	$social = $make( 'social-' . $run . '.jpg', 'image/jpeg', $jpeg );
	$photo = $make( 'photo-' . $run . '.jpg', 'image/jpeg', $jpeg );
	$photo2 = $make( 'photo2-' . $run . '.jpg', 'image/jpeg', $jpeg );
	$status = $make( 'statut-' . $run . '.pdf', 'application/pdf', $pdf );
	$insurance = $make( 'assurance-' . $run . '.jpg', 'image/jpeg', $jpeg );

	$edition = (int) wp_insert_post( array( 'post_type' => 'marcpo_edition', 'post_status' => 'publish', 'post_title' => 'Export test ' . $run ) );
	$posts[] = $edition;
	update_post_meta( $edition, '_marcpo_edition_settings', array( 'exhibitors' => '30' ) );

	$app = static function ( array $identity, string $decision, array $files ) use ( $edition, &$posts ): int {
		$id = (int) wp_insert_post( array( 'post_type' => 'marcpo_candidature', 'post_status' => 'publish', 'post_title' => $identity['last_name'] . ' ' . $identity['first_name'] ) );
		update_post_meta( $id, Records::META, array( 'edition_id' => $edition, 'identity' => $identity, 'activity' => array(), 'decision' => $decision, 'files' => $files, 'submitted_at' => gmdate( 'c' ) ) );
		update_post_meta( $id, '_marcpo_edition_id', $edition ); update_post_meta( $id, '_marcpo_decision', $decision ); update_post_meta( $id, '_marcpo_potier_id', 0 );
		$posts[] = $id;
		return $id;
	};
	$app( array( 'last_name' => 'Dupont', 'first_name' => 'Camille', 'email' => 'camille@example.test' ), 'selected', array(
		'product1' => array( 'attachment_id' => $photo, 'mime' => 'image/jpeg', 'social' => array( 'attachment_id' => $social, 'mime' => 'image/jpeg', 'width' => 1080, 'height' => 1350 ) ),
		'status' => array( 'attachment_id' => $status, 'mime' => 'application/pdf' ),
		'insurance' => array( 'attachment_id' => $insurance, 'mime' => 'image/jpeg' ),
	) );
	$app( array( 'last_name' => 'Martin', 'first_name' => 'Luc', 'email' => 'luc@example.test' ), 'selected', array(
		'product1' => array( 'attachment_id' => $photo2, 'mime' => 'image/jpeg' ),
	) );
	$app( array( 'last_name' => 'Refuse', 'first_name' => 'Anne', 'email' => 'anne@example.test' ), 'pending', array(
		'product1' => array( 'attachment_id' => $photo, 'mime' => 'image/jpeg' ),
	) );

	$result = ImageExport::build( $edition );
	if ( is_wp_error( $result ) ) { throw new RuntimeException( 'build: ' . $result->get_error_message() ); }
	$entry = $result['entry'];
	export_check( 2 === (int) $entry['candidates'] && 4 === (int) $entry['files'], 'Deux sélectionnés et quatre fichiers annoncés' );

	$path = trailingslashit( wp_upload_dir()['basedir'] ) . 'marcpo-exports/' . $entry['file'];
	export_check( is_file( $path ), 'ZIP présent dans uploads/marcpo-exports' );

	require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
	$zip = new PclZip( $path );
	$content = $zip->listContent();
	$names = array_map( static fn( $item ) => (string) $item['filename'], (array) $content );
	$has = static fn( string $name ): bool => (bool) preg_grep( '~' . preg_quote( $name, '~' ) . '$~', $names );
	export_check( $has( 'candidats.csv' ) && $has( 'lisez-moi.txt' ), 'CSV et lisez-moi à la racine du ZIP' );
	export_check( $has( 'Dupont_Camille/Dupont_Camille_photo1.jpg' ) && $has( 'Dupont_Camille/Dupont_Camille_statut.pdf' ) && $has( 'Dupont_Camille/Dupont_Camille_assurance.jpg' ), 'Dossier Dupont_Camille : photo sociale, statut PDF et assurance image' );
	export_check( $has( 'Martin_Luc/Martin_Luc_photo1_original.jpg' ), 'Photo d’origine en secours quand la copie sociale manque' );
	export_check( ! $has( 'Refuse_Anne/Refuse_Anne_photo1.jpg' ), 'Candidat non sélectionné absent du ZIP' );

	$ascii = true; foreach ( $names as $name ) { if ( ! preg_match( '/^[\x20-\x7E]+$/', $name ) ) { $ascii = false; } }
	export_check( $ascii, 'Tous les noms de fichiers sont en ASCII' );

	$tmp = trailingslashit( wp_upload_dir()['basedir'] ) . 'marcpo-exports/tmp/extract-' . $run;
	wp_mkdir_p( $tmp );
	$zip->extract( PCLZIP_OPT_PATH, $tmp );
	$csv = (string) file_get_contents( $tmp . '/candidats.csv' );
	$lines = array_values( array_filter( preg_split( '/\r\n/', $csv ) ) );
	export_check( 3 === count( $lines ) && ! str_contains( $csv, 'Refuse' ), 'CSV limité aux deux sélectionnés' );
	export_check( str_contains( (string) file_get_contents( $tmp . '/lisez-moi.txt' ), '2 candidats sélectionnés' ), 'Lisez-moi avec le décompte' );
	foreach ( glob( $tmp . '/*' ) ?: array() as $item ) {
		if ( is_dir( $item ) ) {
			$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $item, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
			foreach ( $iterator as $file ) { $file->isDir() ? rmdir( $file->getPathname() ) : wp_delete_file( $file->getPathname() ); }
			@rmdir( $item );
		} else { wp_delete_file( $item ); }
	}
	@rmdir( $tmp );
} finally {
	SubmissionLock::release();
	if ( $entry ) {
		$path = trailingslashit( wp_upload_dir()['basedir'] ) . 'marcpo-exports/' . $entry['file'];
		if ( is_file( $path ) ) { wp_delete_file( $path ); }
		$remaining = array_values( array_filter( (array) get_option( 'marcpo_image_exports', array() ), static fn( $item ) => ( $item['id'] ?? '' ) !== $entry['id'] ) );
		update_option( 'marcpo_image_exports', $remaining, false );
	}
	delete_transient( 'marcpo_export_job_' . $edition );
	foreach ( $posts as $post ) { wp_delete_post( $post, true ); }
	foreach ( $attachments as $attachment ) { wp_delete_attachment( $attachment, true ); }
	foreach ( $files as $file ) { if ( is_file( $file ) ) { wp_delete_file( $file ); } }
}
echo "SUCCÈS : export ZIP des sélectionnés vérifié.\n";
