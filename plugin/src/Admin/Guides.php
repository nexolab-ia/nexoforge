<?php

namespace NexoForge\Admin;

/**
 * Per-client connection guides shown on the Connection tab.
 *
 * Each guide says whether its syntax was checked against the client's official docs
 * ("verified") or is only a best-effort template.
 */
final class Guides {

	public const PLACEHOLDER = '<YOUR_KEY>';

	/**
	 * @param string $endpoint MCP endpoint URL.
	 * @param string $key      The just-generated key, or '' to show a placeholder.
	 * @param bool   $url_keys Whether `?key=` is enabled on this site.
	 * @return list<array{id:string,title:string,intro:string,code:string,alt_intro:string,alt_code:string,note:string,verified:bool,docs:string}>
	 *         `code` is the recommended way (OAuth where the client supports it); `alt_code` is the connector-key alternative.
	 */
	public static function all( string $endpoint, string $key, bool $url_keys ): array {
		$key  = '' === $key ? self::PLACEHOLDER : $key;
		$json = static fn( array $data ): string => (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );

		$key_alt      = __( 'Alternative without signing in, with the connector key:', 'nexoforge' );
		$url_with_key = add_query_arg( 'key', $key, $endpoint );

		return array(
			array(
				'id'        => 'claude-code',
				'title'     => __( 'Claude Code (CLI)', 'nexoforge' ),
				'intro'     => __( 'Run this command in your terminal, then type /mcp in Claude Code, choose nexoforge and sign in with WordPress in the browser (OAuth):', 'nexoforge' ),
				'code'      => 'claude mcp add --transport http nexoforge ' . $endpoint,
				'alt_intro' => $key_alt,
				'alt_code'  => 'claude mcp add --transport http nexoforge ' . $endpoint . ' --header "Authorization: Bearer ' . $key . '"',
				'note'      => '',
				'verified'  => true,
				'docs'      => 'https://code.claude.com/docs/en/mcp',
			),
			array(
				'id'        => 'claude-desktop',
				'title'     => __( 'Claude Desktop / claude.ai (custom connector)', 'nexoforge' ),
				'intro'     => __( 'Go to Customize → Connectors, click + Add and choose Add custom connector. Enter a name, paste this URL and continue; Claude detects that the site uses OAuth. Keep "Use Claude\'s published identity (Recommended)" (or choose "Register automatically") and sign in with WordPress when asked:', 'nexoforge' ),
				'code'      => $endpoint,
				'alt_intro' => $url_keys ? __( 'OAuth above is preferred. Only if the connector cannot sign in, you can use the connector key in the URL (you enabled this above; the key will appear in server logs):', 'nexoforge' ) : '',
				'alt_code'  => $url_keys ? $url_with_key : '',
				'note'      => __( 'Nothing else to configure: the callback https://claude.ai/api/mcp/auth_callback is accepted automatically. Claude connects from Anthropic\'s servers, so the site must be reachable from the internet. Do not use request headers for the connector key: custom header names need Anthropic approval.', 'nexoforge' ),
				'verified'  => true,
				'docs'      => 'https://support.claude.com/en/articles/11175166-get-started-with-custom-connectors-using-remote-mcp',
			),
			array(
				'id'        => 'chatgpt',
				'title'     => __( 'ChatGPT (custom MCP server)', 'nexoforge' ),
				'intro'     => __( 'In ChatGPT open Plugins, click +, choose Add custom MCP server (older workspaces: Settings → Apps → Create). Enter a name, paste this public HTTPS URL as the MCP endpoint, choose OAuth as the authentication, complete the WordPress sign-in and scan the tools:', 'nexoforge' ),
				'code'      => $endpoint,
				'alt_intro' => $url_keys ? __( 'If your plan only accepts a URL without OAuth, you can use the connector key in the URL (you enabled this above; the key will appear in server logs):', 'nexoforge' ) : '',
				'alt_code'  => $url_keys ? $url_with_key : '',
				'note'      => __( 'Custom MCP servers are available on some plans only, and ChatGPT changes the labels of this screen often; check the documentation if a step differs.', 'nexoforge' ),
				'verified'  => false,
				'docs'      => 'https://help.openai.com/en/articles/12584461-developer-mode-apps-and-full-mcp-connectors-in-chatgpt-beta',
			),
			array(
				'id'        => 'codex',
				'title'     => __( 'Codex (CLI)', 'nexoforge' ),
				'intro'     => __( 'Add this to ~/.codex/config.toml, then run codex mcp login nexoforge and sign in with WordPress (OAuth):', 'nexoforge' ),
				'code'      => "[mcp_servers.nexoforge]\nurl = \"" . $endpoint . '"',
				'alt_intro' => $key_alt,
				'alt_code'  => "[mcp_servers.nexoforge]\nurl = \"" . $endpoint . "\"\nhttp_headers = { \"Authorization\" = \"Bearer " . $key . '" }',
				'note'      => '',
				'verified'  => true,
				'docs'      => 'https://developers.openai.com/codex/mcp',
			),
			array(
				'id'        => 'cursor',
				'title'     => __( 'Cursor / generic MCP client (JSON)', 'nexoforge' ),
				'intro'     => __( 'Add this to .cursor/mcp.json (or the MCP settings of your client) with the URL alone and sign in with WordPress (OAuth) when the client asks:', 'nexoforge' ),
				'code'      => $json( array( 'mcpServers' => array( 'nexoforge' => array( 'url' => $endpoint ) ) ) ),
				'alt_intro' => __( 'Alternative without signing in, with the connector key (for clients without OAuth support for remote servers):', 'nexoforge' ),
				'alt_code'  => $json(
					array(
						'mcpServers' => array(
							'nexoforge' => array(
								'url'     => $endpoint,
								'headers' => array( 'Authorization' => 'Bearer ' . $key ),
							),
						),
					)
				),
				'note'      => __( 'Cursor documents OAuth with dynamic client registration for remote servers; the OAuth variant above was not tested with every client version.', 'nexoforge' ),
				'verified'  => true,
				'docs'      => 'https://cursor.com/docs/context/mcp',
			),
			array(
				'id'        => 'gemini',
				'title'     => __( 'Gemini CLI', 'nexoforge' ),
				'intro'     => __( 'Add this to ~/.gemini/settings.json, then run /mcp auth nexoforge inside Gemini CLI and sign in with WordPress (OAuth):', 'nexoforge' ),
				'code'      => $json( array( 'mcpServers' => array( 'nexoforge' => array( 'httpUrl' => $endpoint ) ) ) ),
				'alt_intro' => $key_alt,
				'alt_code'  => $json(
					array(
						'mcpServers' => array(
							'nexoforge' => array(
								'httpUrl' => $endpoint,
								'headers' => array( 'Authorization' => 'Bearer ' . $key ),
							),
						),
					)
				),
				'note'      => '',
				'verified'  => true,
				'docs'      => 'https://github.com/google-gemini/gemini-cli/blob/main/docs/tools/mcp-server.md',
			),
		);
	}
}
