<?php
defined( 'ABSPATH' ) || exit;

/**
 * Per-post controls (FR-21): exclude from the files, and mark as featured in
 * the curated llms.txt. The domain selector arrives with the taxonomy.
 */
class RT_AID_Metabox {

	const EXCLUDE  = '_rt_llms_exclude';
	const FEATURED = '_rt_llms_featured';
	const NONCE    = 'rt_llms_metabox';

	public static function init() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'register' ) );
		add_action( 'save_post', array( __CLASS__, 'save' ), 10, 2 );
	}

	public static function register() {
		foreach ( RT_AID_Settings::get()['post_types'] as $type ) {
			add_meta_box( 'rt_llms_box', 'LLMs.txt', array( __CLASS__, 'render' ), $type, 'side', 'low' );
		}
	}

	public static function render( $post ) {
		wp_nonce_field( self::NONCE, self::NONCE );
		?>
		<p>
			<label>
				<input type="checkbox" name="rt_llms_exclude" value="1" <?php checked( (bool) get_post_meta( $post->ID, self::EXCLUDE, true ) ); ?> <?php disabled( (bool) get_post_meta( $post->ID, self::EXCLUDE, true ) && ! self::can_curate( $post ) ); ?>>
				Exclude from llms files
			</label>
		</p>
		<p>
			<label>
				<input type="checkbox" name="rt_llms_featured" value="1" <?php checked( (bool) get_post_meta( $post->ID, self::FEATURED, true ) ); ?> <?php disabled( ! self::can_curate( $post ) ); ?>>
				Featured in llms.txt
			</label>
		</p>
		<?php
	}

	/** Pages and custom types have their own edit_others_* capability. */
	private static function can_curate( $post ) {
		$obj = get_post_type_object( $post->post_type );
		return current_user_can( $obj && ! empty( $obj->cap->edit_others_posts ) ? $obj->cap->edit_others_posts : 'edit_others_posts' );
	}

	public static function save( $post_id, $post ) {
		if ( ! isset( $_POST[ self::NONCE ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ), self::NONCE ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$was_excluded = (bool) get_post_meta( $post_id, self::EXCLUDE, true );
		$exclude      = ! empty( $_POST['rt_llms_exclude'] );
		// Putting a page back in the files is an editor's call too: an author cannot undo an exclusion.
		if ( $was_excluded && ! $exclude && ! self::can_curate( $post ) ) {
			$exclude = true;
		}
		self::set( $post_id, self::EXCLUDE, $exclude );

		// Featuring decides what AI agents are shown first, so it is an editor's call: an
		// author without edit_others_posts keeps whatever value is stored.
		$featured_changed = false;
		if ( self::can_curate( $post ) ) {
			$was_featured     = (bool) get_post_meta( $post_id, self::FEATURED, true );
			$featured         = ! empty( $_POST['rt_llms_featured'] );
			$featured_changed = ( $featured !== $was_featured );
			self::set( $post_id, self::FEATURED, $featured );
		}

		// FR-24a: excluding a published page removes it from the files right away.
		// Featuring or unfeaturing changes llms.txt too, so it rebuilds as well.
		if ( 'publish' === $post->post_status && ( ( $exclude && ! $was_excluded ) || $featured_changed ) ) {
			RT_AID_Scheduler::mark_dirty();
		}
	}

	private static function set( $post_id, $key, $on ) {
		if ( $on ) {
			update_post_meta( $post_id, $key, 1 );
		} else {
			delete_post_meta( $post_id, $key );
		}
	}
}
