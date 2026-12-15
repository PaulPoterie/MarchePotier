<?php
/** Schémas et validation partagés par le formulaire public, les dossiers et l’export. */
namespace MarchePotier;
defined( 'ABSPATH' ) || exit;

final class Fields {
	/**
	 * Chaque champ suit le format [libellé, type, obligatoire, choix?, condition?].
	 * Une condition [champ_parent, valeur] active la précision correspondante.
	 * validate(..., true) impose les champs obligatoires pour un dépôt public complet.
	 */
	public static function identity(): array {
		return array(
			'last_name' => array( 'Nom', 'text', true ),
			'first_name' => array( 'Prénom', 'text', true ),
			'company' => array( 'Nom d’atelier', 'text', false ),
			'address' => array( 'Adresse', 'textarea', true ),
			'postcode' => array( 'Code postal', 'text', true ),
			'city' => array( 'Ville', 'text', true ),
			'country' => array( 'Pays', 'text', true ),
			'phone' => array( 'Téléphone', 'tel', true ),
			'email' => array( 'Email', 'email', true ),
			'website' => array( 'Site web', 'link', false ),
			'facebook' => array( 'Facebook', 'link', false ),
			'instagram' => array( 'Instagram', 'link', false ),
		);
	}

	public static function activity(): array {
		return array(
			'presentation' => array( 'Présentation', 'textarea', true ),
			'production' => array( 'Production', 'multiple', true, array( 'bijoux' => 'Bijoux', 'decoratif' => 'Décoratif', 'jardin' => 'Extérieur / Jardin', 'musique' => 'Instrument de musique', 'sculpture' => 'Sculpture', 'utilitaire' => 'Utilitaire', 'autre' => 'Autre' ) ),
			'production_other' => array( 'Autre production', 'text', false, array(), array( 'production', 'autre' ) ),
			'technique' => array( 'Technique', 'multiple', true, array( 'cristallisations' => 'Cristallisations', 'bois' => 'Cuisson bois', 'faience' => 'Faïence', 'gres' => 'Grès', 'porcelaine' => 'Porcelaine', 'raku' => 'Raku', 'sigillee' => 'Sigillée', 'terre-cuite' => 'Terre cuite', 'terre-enfumee' => 'Terre enfumée', 'terre-vernissee' => 'Terre Vernissée', 'terres-melees' => 'Terres Mêlées', 'autre' => 'Autre' ) ),
			'technique_other' => array( 'Autre technique', 'text', false, array(), array( 'technique', 'autre' ) ),
			'stand_length' => array( 'Longueur du stand (m)', 'number', false ),
			'professional_status' => array( 'Statut professionnel', 'select', true, array( 'artisan' => 'Artisan, chambre des métiers', 'micro-entreprise' => 'Auto-entrepreneur, Micro-entreprise, Entreprise individuelle', 'artiste' => 'Artiste, Maison des artistes', 'autre' => 'Autres statuts et candidats installés à l’étranger' ) ),
			'status_other' => array( 'Autre statut professionnel', 'text', false, array(), array( 'professional_status', 'autre' ) ),
			'aaf_member' => array( 'Adhérent Ateliers d’Art de France', 'select', true, array( 'yes' => 'Oui', 'no' => 'Non' ) ),
			'association_member' => array( 'Adhérent association professionnelle', 'select', true, array( 'yes' => 'Oui', 'no' => 'Non' ) ),
			'association_names' => array( 'Nom de l’association(s)', 'text', false, array(), array( 'association_member', 'yes' ) ),
			'association_details' => array( 'Avez vous une implication dans la vie associative de la Céramique?', 'textarea', false ),
		);
	}

	/** Compatibilité avec les catégories utilisées avant la simplification. */
	public static function normalize_status( array $data ): array {
		if ( 'auto-entrepreneur' === ( $data['professional_status'] ?? '' ) ) { $data['professional_status'] = 'micro-entreprise'; }
		if ( 'liberal' === ( $data['professional_status'] ?? '' ) ) {
			$data['professional_status'] = 'autre';
			if ( empty( $data['status_other'] ) ) { $data['status_other'] = 'Profession libérale (hors auto-entrepreneur)'; }
		}
		return $data;
	}

	public static function internal(): array {
		return array(
			'social_date' => array( 'Date de diffusion réseaux sociaux', 'date', false ),
			'notes' => array( 'Notes internes', 'textarea', false ),
		);
	}

	/** Valide les types avant nettoyage. Les brouillons internes peuvent être incomplets. */
	public static function validate( array $raw, array $schema, bool $complete = false ): array|\WP_Error {
		$raw = self::normalize_status( $raw );
		$result = array();
		foreach ( $schema as $key => $field ) {
			$value = $raw[ $key ] ?? ( 'multiple' === $field[1] ? array() : '' );
			$error = new \WP_Error( 'marcpo_field', sprintf( 'Valeur invalide : %s.', $field[0] ) );
			if ( 'multiple' === $field[1] ) {
				if ( ! is_array( $value ) ) { return $error; }
				foreach ( $value as $choice ) {
					if ( ! is_string( $choice ) || ! isset( $field[3][ $choice ] ) ) { return $error; }
				}
				$result[ $key ] = array_values( array_unique( $value ) );
			} else {
				if ( ! is_string( $value ) ) { return $error; }
				if ( strlen( $value ) > ( 'textarea' === $field[1] ? 40000 : 4000 ) ) { return new \WP_Error( 'marcpo_length', sprintf( 'Texte trop long : %s.', $field[0] ) ); }
				$value = trim( $value );
				// Lien libre : un nom de compte Instagram connu est complété, tout autre texte est conservé tel quel.
				// Seuls les schémas non http(s) ou une URL http(s) réellement malformée sont refusés, pour ne jamais stocker javascript: ou data:.
				if ( 'instagram' === $key && '' !== $value && ! preg_match( '~^[a-z][a-z0-9+.-]*:~i', $value ) ) {
					$handle = preg_replace( '/^@/', '', $value );
					if ( preg_match( '/^[A-Za-z0-9_](?:[A-Za-z0-9_.]{0,28}[A-Za-z0-9_])?$/D', $handle ) && ! str_contains( $handle, '..' ) ) {
						$value = 'https://www.instagram.com/' . $handle . '/';
					}
				}
				if ( '' !== $value ) {
					if ( 'email' === $field[1] && ! is_email( $value ) ) { return $error; }
					if ( 'url' === $field[1] && ( ! preg_match( '~^https?://~i', $value ) || ! filter_var( $value, FILTER_VALIDATE_URL ) ) ) { return $error; }
					if ( 'link' === $field[1] && preg_match( '~^[a-z][a-z0-9+.-]*:~i', $value ) && ( ! preg_match( '~^https?://~i', $value ) || ! filter_var( $value, FILTER_VALIDATE_URL ) ) ) { return $error; }
					if ( 'select' === $field[1] && ! isset( $field[3][ $value ] ) ) { return $error; }
					if ( 'number' === $field[1] ) {
						$value = str_replace( ',', '.', $value );
						if ( ! preg_match( '/^[0-9]+(?:\.[0-9]{1,2})?$/D', $value ) || (float) $value <= 0 || (float) $value > 1000 ) { return $error; }
					}
					if ( 'date' === $field[1] && ! Editions::parse_date( $value . 'T12:00' ) ) { return $error; }
				}
				$result[ $key ] = match ( $field[1] ) {
					'email' => sanitize_email( $value ),
					'url' => sanitize_url( $value, array( 'http', 'https' ) ),
					'link' => sanitize_text_field( $value ),
					'textarea' => sanitize_textarea_field( $value ),
					default => sanitize_text_field( $value ),
				};
				if ( 'presentation' === $key && count( preg_split( '/[\s\x{FEFF}]+/u', $result[ $key ], -1, PREG_SPLIT_NO_EMPTY ) ) > 300 ) { return new \WP_Error( 'marcpo_presentation_length', 'Présentation : limitez votre texte à 300 mots maximum.' ); }
			}
			if ( $complete && $field[2] && ( '' === $result[ $key ] || array() === $result[ $key ] ) ) {
				return new \WP_Error( 'marcpo_required', sprintf( 'Champ obligatoire : %s.', $field[0] ) );
			}
		}
		foreach ( $schema as $key => $field ) {
			if ( ! isset( $field[4] ) ) { continue; }
			list( $parent, $expected ) = $field[4];
			$active = in_array( $expected, (array) ( $result[ $parent ] ?? array() ), true );
			if ( ! $active ) { $result[ $key ] = ''; }
			if ( $complete && $active && '' === $result[ $key ] ) {
				return new \WP_Error( 'marcpo_required', sprintf( 'Précision obligatoire : %s.', $field[0] ) );
			}
		}
		return $result;
	}

	/** Keep only independently valid fields for redisplay; never use this copy to accept a submission. */
	public static function for_display( array $raw, array $schema ): array {
		$result = array();
		foreach ( $schema as $key => $field ) {
			unset( $field[4] );
			$clean = self::validate( $raw, array( $key => $field ) );
			$result[ $key ] = is_wp_error( $clean ) ? ( 'multiple' === $field[1] ? array() : '' ) : $clean[ $key ];
		}
		return $result;
	}

	public static function render( array $schema, array $data, string $group ): void {
		$data = self::normalize_status( $data );
		echo '<table class="form-table" role="presentation">';
		foreach ( $schema as $key => $field ) {
			$value = $data[ $key ] ?? ( 'multiple' === $field[1] ? array() : ( 'stand_length' === $key ? '5' : '' ) );
			$name = 'marcpo_record[' . $group . '][' . $key . ']';
			$id = 'marcpo-' . $group . '-' . $key;
			echo '<tr><th><label for="' . esc_attr( $id ) . '">' . esc_html( $field[0] . ( $field[2] ? ' *' : '' ) ) . '</label></th><td>';
			if ( 'association_details' === $key ) { echo '<p class="description">(Ex: organisation de marché, implication active dans boutique, CA d’asso, …)</p>'; }
			if ( 'textarea' === $field[1] ) {
				echo '<textarea class="large-text" rows="4" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">' . esc_textarea( $value ) . '</textarea>';
			} elseif ( 'multiple' === $field[1] ) {
				echo '<fieldset id="' . esc_attr( $id ) . '"><legend class="screen-reader-text">' . esc_html( $field[0] ) . '</legend>';
				foreach ( $field[3] as $option => $label ) {
					echo '<label><input type="checkbox" name="' . esc_attr( $name . '[]' ) . '" value="' . esc_attr( $option ) . '" ' . checked( in_array( $option, (array) $value, true ), true, false ) . '> ' . esc_html( $label ) . '</label><br>';
				}
				echo '</fieldset>';
			} elseif ( 'select' === $field[1] ) {
				echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"><option value="">—</option>';
				foreach ( $field[3] as $option => $label ) {
					echo '<option value="' . esc_attr( $option ) . '" ' . selected( $value, $option, false ) . '>' . esc_html( $label ) . '</option>';
				}
				echo '</select>';
			} else {
				$input_type = 'link' === $field[1] ? 'text' : $field[1];
				echo '<input class="regular-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" type="' . esc_attr( $input_type ) . '" value="' . esc_attr( $value ) . '"' . ( 'number' === $field[1] ? ' min="0.01" max="1000" step="0.01"' : '' ) . '>';
			}
			if ( isset( $field[4] ) ) {
				echo '<p class="description">' . esc_html( 'À remplir uniquement si la réponse correspondante est « ' . ( $schema[ $field[4][0] ][3][ $field[4][1] ] ?? $field[4][1] ) . ' ».' ) . '</p>';
			}
			echo '</td></tr>';
		}
		echo '</table>';
	}

	public static function summary( array $schema, array $data ): void {
		$data = self::normalize_status( $data );
		echo '<table class="widefat striped"><tbody>';
		foreach ( $schema as $key => $field ) {
			$value = $data[ $key ] ?? '';
			if ( in_array( $field[1], array( 'select', 'multiple' ), true ) ) {
				$value = implode( ', ', array_map( static fn( $item ) => $field[3][ $item ] ?? '', (array) $value ) );
			}
			echo '<tr><th scope="row">' . esc_html( $field[0] ) . '</th><td>';
			if ( in_array( $field[1], array( 'url', 'link' ), true ) && '' !== $value ) {
				$href = preg_match( '~^https?://~i', (string) $value ) ? esc_url( (string) $value, array( 'http', 'https' ) ) : '';
				// Une saisie libre non reconnue reste du texte : elle n'est jamais transformée en lien.
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $href vaut déjà esc_url() sur une valeur http(s), sinon il est vide.
				if ( '' !== $href ) { echo '<a href="' . $href . '" target="_blank" rel="noopener noreferrer">' . esc_html( $value ) . '</a>'; }
				else { echo nl2br( esc_html( $value ) ); }
			} else {
				echo nl2br( esc_html( '' !== $value ? $value : '—' ) );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}
}
