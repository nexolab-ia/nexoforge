<?php

namespace NexoForge\Admin;

use NexoForge\Access\AiUser;
use NexoForge\Access\WriteMode;
use NexoForge\Mcp\ConnectorKey;
use NexoForge\Mcp\Server;
use NexoForge\OAuth\ConnectedApps;
use NexoForge\Snapshots\Snapshots;

/**
 * The single "NexoForge" wp-admin screen: Connection, AI access and Activity tabs.
 */
final class Screen {

	public const SLUG  = 'nexoforge';
	public const LIMIT = 50;

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		( new Actions() )->register();
		( new ProposalsScreen() )->register();
	}

	public static function tab_url( string $tab ): string {
		return add_query_arg( array( 'page' => self::SLUG, 'tab' => $tab ), admin_url( 'admin.php' ) );
	}

	public static function endpoint(): string {
		return rest_url( Server::NAMESPACE . '/' . Server::ROUTE );
	}

	public function add_menu(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return; // WordPress would hide it anyway; reviewers get the Proposals item (ProposalsScreen)
		}
		add_menu_page(
			__( 'NexoForge', 'nexoforge' ),
			esc_html__( 'NexoForge', 'nexoforge' ) . ProposalsScreen::bubble(),
			'manage_options',
			self::SLUG,
			array( $this, 'render' ),
			'dashicons-rest-api',
			80
		);
		// The first submenu, with its own plain label: otherwise WordPress copies the parent's title (bubble included) into it.
		add_submenu_page( self::SLUG, __( 'NexoForge', 'nexoforge' ), esc_html__( 'NexoForge', 'nexoforge' ), 'manage_options', self::SLUG, array( $this, 'render' ) );
	}

	public function enqueue( string $hook ): void {
		if ( 'toplevel_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'nexoforge-admin', plugins_url( 'assets/admin/admin.css', NEXOFORGE_FILE ), array(), NEXOFORGE_VERSION );
	}

	/**
	 * @return array<string,string> Tab slug => label.
	 */
	private function tabs(): array {
		return array(
			'connection' => __( 'Connection', 'nexoforge' ),
			'ai'         => __( 'AI access', 'nexoforge' ),
			'activity'   => __( 'Activity', 'nexoforge' ),
		);
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nexoforge' ), '', array( 'response' => 403 ) );
		}

		$tabs = $this->tabs();
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'connection'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab choice.
		$tab  = isset( $tabs[ $tab ] ) ? $tab : 'connection';

		echo '<div class="wrap nexoforge-wrap"><h1>' . esc_html__( 'NexoForge', 'nexoforge' ) . '</h1>';
		$this->render_notice();
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $slug => $label ) {
			printf(
				'<a href="%s" class="nav-tab%s">%s</a>',
				esc_url( self::tab_url( $slug ) ),
				$slug === $tab ? ' nav-tab-active' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';

		if ( 'ai' === $tab ) {
			$this->render_ai();
		} elseif ( 'activity' === $tab ) {
			$this->render_activity();
		} else {
			$this->render_connection();
		}
		echo '</div>';
	}

	public function render_notice(): void {
		$name   = Actions::NOTICE_TRANSIENT . get_current_user_id();
		$notice = get_transient( $name );
		if ( ! is_array( $notice ) ) {
			return;
		}
		delete_transient( $name );
		printf(
			'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
			'error' === $notice[0] ? 'error' : 'success',
			esc_html( (string) $notice[1] )
		);
	}

	/**
	 * Opens a form that posts to admin-post.php for one action.
	 */
	private function form_open( string $name, string $nonce_suffix = '' ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( Actions::action_name( $name ) ) . '" />';
		wp_nonce_field( Actions::action_name( $name ) . $nonce_suffix );
	}

	private function confirm_attr( string $message ): string {
		return ' onclick="' . esc_attr( 'return confirm(' . wp_json_encode( $message ) . ');' ) . '"';
	}

	private function render_connection(): void {
		$endpoint  = self::endpoint();
		$connector = new ConnectorKey();
		$exists    = $connector->exists();
		$user_id   = get_current_user_id();

		// Read once, then delete: the plaintext key is never shown again.
		$pending = get_transient( Actions::KEY_TRANSIENT . $user_id );
		$new_key = Actions::open( $pending );
		if ( false !== $pending ) {
			delete_transient( Actions::KEY_TRANSIENT . $user_id );
		}
		$url_keys = '1' === (string) get_option( Actions::QUERY_KEY_OPTION, '0' );

		echo '<h2>' . esc_html__( 'Connection', 'nexoforge' ) . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Endpoint URL', 'nexoforge' ) . '</th><td><code>' . esc_html( $endpoint ) . '</code></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Connector key', 'nexoforge' ) . '</th><td>';
		if ( false !== $pending && '' === $new_key ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The new key could not be displayed. Generate a new key to connect your AI app.', 'nexoforge' ) . '</p></div>';
		}
		if ( '' !== $new_key ) {
			echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'Copy your key now. It is shown only once.', 'nexoforge' ) . '</strong></p>'
				. '<p><code class="nexoforge-key">' . esc_html( $new_key ) . '</code></p></div>';
		}
		echo '<p>' . ( $exists ? esc_html__( 'Status: a key is configured.', 'nexoforge' ) : esc_html__( 'Status: no key configured.', 'nexoforge' ) ) . '</p>';
		$this->form_open( 'generate_key' );
		$label = $exists ? __( 'Regenerate key', 'nexoforge' ) : __( 'Generate key', 'nexoforge' );
		printf(
			'<button type="submit" class="button button-primary"%s>%s</button>',
			$exists ? $this->confirm_attr( __( 'Regenerate the key? The current key stops working immediately.', 'nexoforge' ) ) : '', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in confirm_attr().
			esc_html( $label )
		);
		echo '</form>';
		if ( $exists ) {
			$this->form_open( 'revoke_key' );
			printf(
				'<button type="submit" class="button"%s>%s</button>',
				$this->confirm_attr( __( 'Revoke the key? AI apps using it will stop working.', 'nexoforge' ) ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in confirm_attr().
				esc_html__( 'Revoke key', 'nexoforge' )
			);
			echo '</form>';
		}
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Allow the key in the URL', 'nexoforge' ) . '</th><td>';
		$this->form_open( 'set_query_key' );
		printf(
			'<label><input type="checkbox" name="enabled" value="1"%s /> %s</label> ',
			checked( $url_keys, true, false ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core helper.
			esc_html__( 'Accept ?key=… in the endpoint URL', 'nexoforge' )
		);
		echo '<button type="submit" class="button">' . esc_html__( 'Save', 'nexoforge' ) . '</button>';
		echo '<p class="description"><strong>' . esc_html__( 'Warning:', 'nexoforge' ) . '</strong> '
			. esc_html__( 'URLs that contain the key end up in server and proxy logs and in browser history. Leave this off unless your AI app can only take a URL. Prefer OAuth (sign in with WordPress), which needs no key in the URL.', 'nexoforge' )
			. '</p></form></td></tr>';
		echo '</tbody></table>';

		$this->render_connected_apps();

		echo '<h2>' . esc_html__( 'Connect an AI app', 'nexoforge' ) . '</h2>';
		echo '<p><strong>' . esc_html__( 'Sign in with WordPress (OAuth) is the recommended way:', 'nexoforge' ) . '</strong> '
			. esc_html__( 'paste the endpoint URL in your AI app and approve the connection with your administrator account. The connector key is the alternative for apps without OAuth.', 'nexoforge' ) . '</p>';
		printf(
			'<p>%s <a href="%s">%s</a></p>',
			esc_html__( 'Whichever way you connect, the AI acts as the limited AI user (never as you). It only works if that user exists and AI access is on; check it in the', 'nexoforge' ),
			esc_url( self::tab_url( 'ai' ) ),
			esc_html__( 'AI access tab', 'nexoforge' )
		);
		if ( '' === $new_key ) {
			echo '<p>' . esc_html__( 'The guides show a placeholder instead of your key. Generate a key to see them filled in once.', 'nexoforge' ) . '</p>';
		}
		foreach ( Guides::all( $endpoint, $new_key, $url_keys ) as $guide ) {
			echo '<details class="nexoforge-guide"><summary>' . esc_html( $guide['title'] );
			if ( ! $guide['verified'] ) {
				echo ' <span class="nexoforge-template">(' . esc_html__( 'template, not verified', 'nexoforge' ) . ')</span>';
			}
			echo '</summary><p>' . esc_html( $guide['intro'] ) . '</p><pre class="nexoforge-code"><code>' . esc_html( $guide['code'] ) . '</code></pre>';
			if ( '' !== $guide['alt_code'] ) {
				echo '<p>' . esc_html( $guide['alt_intro'] ) . '</p><pre class="nexoforge-code"><code>' . esc_html( $guide['alt_code'] ) . '</code></pre>';
			}
			if ( '' !== $guide['note'] ) {
				echo '<p class="description">' . esc_html( $guide['note'] ) . '</p>';
			}
			echo '<p class="description"><a href="' . esc_url( $guide['docs'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Official documentation', 'nexoforge' ) . '</a></p></details>';
		}
	}

	private function render_connected_apps(): void {
		$apps = ( new ConnectedApps() )->all();
		$date = static fn( int $time ): string => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $time ), get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );

		echo '<h2>' . esc_html__( 'Connected apps', 'nexoforge' ) . '</h2>';
		if ( ! $apps ) {
			echo '<p>' . esc_html__( 'No apps are connected yet.', 'nexoforge' ) . '</p>';
			return;
		}
		echo '<p>' . esc_html__( 'Apps that signed in with WordPress (OAuth). Disconnecting revokes their access at once; the connector key is not affected.', 'nexoforge' ) . '</p>';
		echo '<table class="widefat striped nexoforge-apps"><thead><tr>';
		foreach ( array( __( 'App', 'nexoforge' ), __( 'Source', 'nexoforge' ), __( 'Approved by', 'nexoforge' ), __( 'Connected since', 'nexoforge' ), __( 'Last used', 'nexoforge' ), __( 'Actions', 'nexoforge' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $apps as $app ) {
			$names = array();
			foreach ( $app['approvers'] as $user_id ) {
				$user    = get_userdata( $user_id );
				$names[] = $user ? $user->display_name : __( '(deleted user)', 'nexoforge' );
			}
			if ( 'dcr' === $app['source'] ) {
				$source = __( 'registered automatically', 'nexoforge' );
			} else {
				$host   = wp_parse_url( $app['client_id'], PHP_URL_HOST );
				$source = is_string( $host ) && '' !== $host ? $host : $app['source'];
			}
			echo '<tr><td>' . esc_html( $app['name'] ) . '</td><td>' . esc_html( $source ) . '</td><td>' . esc_html( implode( ', ', $names ) ) . '</td>';
			echo '<td>' . esc_html( $date( $app['since'] ) ) . '</td><td>' . esc_html( null === $app['last_used'] ? __( 'Never', 'nexoforge' ) : $date( $app['last_used'] ) ) . '</td><td>';
			$this->form_open( 'disconnect_app', $app['client_id'] );
			echo '<input type="hidden" name="client_id" value="' . esc_attr( $app['client_id'] ) . '" />';
			printf(
				'<button type="submit" class="button"%s>%s</button></form>',
				$this->confirm_attr( __( 'Disconnect this app? It will have to sign in again.', 'nexoforge' ) ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in confirm_attr().
				esc_html__( 'Disconnect', 'nexoforge' )
			);
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		$this->form_open( 'disconnect_all_apps' );
		printf(
			'<p><button type="submit" class="button"%s>%s</button></p></form>',
			$this->confirm_attr( __( 'Disconnect all apps? Every app will have to sign in again.', 'nexoforge' ) ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in confirm_attr().
			esc_html__( 'Disconnect all apps', 'nexoforge' )
		);
	}

	private function render_ai(): void {
		$ai      = new AiUser();
		$user_id = $ai->get_ai_user_id();
		$user    = $user_id > 0 ? get_userdata( $user_id ) : false;
		$enabled = '1' === (string) get_option( AiUser::ACCESS_OPTION, '1' );
		$mode    = ( new WriteMode() )->current();

		echo '<h2>' . esc_html__( 'AI access', 'nexoforge' ) . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'AI user', 'nexoforge' ) . '</th><td>';
		if ( $user ) {
			/* translators: %s: login of the AI user. */
			echo '<p>' . esc_html( sprintf( __( 'Status: user "%s" exists.', 'nexoforge' ), $user->user_login ) ) . '</p>';
			$this->form_open( 'delete_ai_user' );
			printf(
				'<button type="submit" class="button"%s>%s</button>',
				$this->confirm_attr( __( 'Delete the AI user? Its content will be reassigned to you.', 'nexoforge' ) ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in confirm_attr().
				esc_html__( 'Delete AI user', 'nexoforge' )
			);
			echo '</form>';
		} else {
			echo '<p>' . esc_html__( 'Status: there is no AI user yet.', 'nexoforge' ) . '</p>';
			$this->form_open( 'create_ai_user' );
			echo '<button type="submit" class="button button-primary">' . esc_html__( 'Create AI user', 'nexoforge' ) . '</button></form>';
		}
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'AI access enabled', 'nexoforge' ) . '</th><td>';
		$this->form_open( 'set_ai_access' );
		printf( '<label><input type="checkbox" name="enabled" value="1"%s /> %s</label> ', checked( $enabled, true, false ), esc_html__( 'The AI may connect and work on the site', 'nexoforge' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core helper.
		echo '<button type="submit" class="button">' . esc_html__( 'Save', 'nexoforge' ) . '</button>';
		echo '<p class="description">' . esc_html__( 'When off, the AI user has no permissions at all and every connection is refused.', 'nexoforge' ) . '</p></form></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'What the AI may do', 'nexoforge' ) . '</th><td>';
		$this->form_open( 'set_write_mode' );
		$levels = array(
			WriteMode::DIRECT    => array( __( 'Apply changes directly', 'nexoforge' ), __( 'The AI creates, edits and publishes content by itself. Every change to existing content is saved as a snapshot you can restore.', 'nexoforge' ) ),
			WriteMode::DRAFTS    => array( __( 'Drafts only', 'nexoforge' ), __( 'The AI cannot publish, and cannot edit or delete content that is already published. It can still create and change drafts.', 'nexoforge' ) ),
			WriteMode::PROPOSALS => array( __( 'Everything as a proposal', 'nexoforge' ), __( 'The AI changes nothing on the site: every page it creates, edits or deletes is stored as a proposal that a person reviews first. It also cannot publish or edit published content directly.', 'nexoforge' ) ),
		);
		foreach ( $levels as $value => $text ) {
			printf(
				'<p><label><input type="radio" name="mode" value="%s"%s /> <strong>%s</strong></label><br /><span class="description">%s</span></p>',
				esc_attr( $value ),
				checked( $mode, $value, false ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core helper.
				esc_html( $text[0] ),
				esc_html( $text[1] )
			);
		}
		echo '<button type="submit" class="button">' . esc_html__( 'Save', 'nexoforge' ) . '</button></form></td></tr>';
		echo '</tbody></table>';
	}

	/**
	 * Human label for the reasons the plugin records; any other reason is shown as stored.
	 */
	private function reason_label( string $reason ): string {
		$labels = array(
			'update'   => __( 'Before an AI update', 'nexoforge' ),
			'delete'   => __( 'Before an AI deletion', 'nexoforge' ),
			'rollback' => __( 'Before a restore', 'nexoforge' ),
		);
		return $labels[ $reason ] ?? $reason;
	}

	private function render_activity(): void {
		$snapshots = get_posts(
			array(
				'post_type'        => Snapshots::POST_TYPE,
				'post_status'      => 'any',
				'numberposts'      => self::LIMIT,
				'orderby'          => 'ID',
				'order'            => 'DESC',
				'suppress_filters' => true,
			)
		);

		echo '<h2>' . esc_html__( 'Activity', 'nexoforge' ) . '</h2>';
		echo '<p>' . esc_html__( 'The most recent snapshots saved before the AI changed your content. Restore one to go back; the current state is saved first.', 'nexoforge' ) . '</p>';
		if ( ! $snapshots ) {
			echo '<p>' . esc_html__( 'No snapshots yet.', 'nexoforge' ) . '</p>';
			return;
		}

		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Content', 'nexoforge' ), __( 'Reason', 'nexoforge' ), __( 'Author', 'nexoforge' ), __( 'Date', 'nexoforge' ), __( 'Actions', 'nexoforge' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		$store = new Snapshots();
		foreach ( $snapshots as $snapshot ) {
			$parent = get_post( (int) $snapshot->post_parent );
			if ( ! $parent ) {
				continue;
			}
			$author = get_userdata( (int) $snapshot->post_author );
			$title  = '' !== get_the_title( $parent ) ? get_the_title( $parent ) : __( '(no title)', 'nexoforge' );
			$edit   = get_edit_post_link( $parent->ID, 'raw' );

			echo '<tr><td>' . ( $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title ) ) . '</td>';
			echo '<td>' . esc_html( $this->reason_label( (string) get_post_meta( $snapshot->ID, Snapshots::REASON_META, true ) ) );
			if ( $store->is_pinned( $snapshot->ID ) ) {
				echo ' <span class="nexoforge-badge">' . esc_html__( 'Pinned', 'nexoforge' ) . '</span>';
			}
			echo '</td><td>' . esc_html( $author ? $author->display_name : '' ) . '</td>';
			echo '<td>' . esc_html( get_date_from_gmt( $snapshot->post_date_gmt, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ) . '</td><td>';
			if ( current_user_can( 'edit_post', $parent->ID ) ) {
				$this->form_open( 'restore_snapshot', (string) $snapshot->ID );
				echo '<input type="hidden" name="snapshot_id" value="' . esc_attr( (string) $snapshot->ID ) . '" />';
				printf(
					'<button type="submit" class="button"%s>%s</button></form>',
					$this->confirm_attr( __( 'Restore this snapshot?', 'nexoforge' ) ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in confirm_attr().
					esc_html__( 'Restore', 'nexoforge' )
				);
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}
}
