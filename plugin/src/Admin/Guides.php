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
	 * @return list<array{id:string,title:string,intro:string,code:string,note:string,verified:bool,docs:string}>
	 */
	public static function all( string $endpoint, string $key, bool $url_keys ): array {
		$key  = '' === $key ? self::PLACEHOLDER : $key;
		$json = static fn( array $data ): string => (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );

		$url_with_key = add_query_arg( 'key', $key, $endpoint );

		return array(
			array(
				'id'       => 'claude-code',
				'title'    => __( 'Claude Code (CLI)', 'nexoforge' ),
				'intro'    => __( 'Run this command in your terminal:', 'nexoforge' ),
				'code'     => 'claude mcp add --transport http nexoforge ' . $endpoint . ' --header "Authorization: Bearer ' . $key . '"',
				'note'     => '',
				'verified' => true,
				'docs'     => 'https://code.claude.com/docs/en/mcp',
			),
			array(
				'id'       => 'claude-desktop',
				'title'    => __( 'Claude Desktop / claude.ai (custom connector)', 'nexoforge' ),
				'intro'    => $url_keys
					? __( 'Go to Settings → Connectors → Add custom connector and paste this URL (it contains your key, keep it private). Choose "No sign in" for authentication:', 'nexoforge' )
					: __( 'Go to Settings → Connectors → Add custom connector. Paste the URL below, choose "No sign in" and add a request header named X-NexoForge-Key with your key. If your plan has no request headers option, turn on "Allow the key in the URL" above (or wait for OAuth sign-in, which is coming) and use the URL with ?key= instead.', 'nexoforge' ),
				'code'     => $url_keys ? $url_with_key : $endpoint . "\nX-NexoForge-Key: " . $key,
				'note'     => __( 'Custom connectors need request headers, the key in the URL, or OAuth. The key is also accepted as an Authorization: Bearer header.', 'nexoforge' ),
				'verified' => true,
				'docs'     => 'https://support.claude.com/en/articles/11175166-get-started-with-custom-connectors-using-remote-mcp',
			),
			array(
				'id'       => 'chatgpt',
				'title'    => __( 'ChatGPT (developer mode)', 'nexoforge' ),
				'intro'    => __( 'Template, not verified. In ChatGPT go to Settings → Apps → Create (developer mode) and enter the MCP endpoint. Because this connector uses a key and not OAuth, turn on "Allow the key in the URL" and use this URL, or wait for OAuth sign-in:', 'nexoforge' ),
				'code'     => $url_with_key,
				'note'     => __( 'The available authentication options in ChatGPT change often; check the current ChatGPT developer mode documentation.', 'nexoforge' ),
				'verified' => false,
				'docs'     => 'https://help.openai.com/en/articles/12584461-developer-mode-apps-and-full-mcp-connectors-in-chatgpt-beta',
			),
			array(
				'id'       => 'codex',
				'title'    => __( 'Codex (CLI)', 'nexoforge' ),
				'intro'    => __( 'Add this to ~/.codex/config.toml:', 'nexoforge' ),
				'code'     => "[mcp_servers.nexoforge]\nurl = \"" . $endpoint . "\"\nhttp_headers = { \"Authorization\" = \"Bearer " . $key . '" }',
				'note'     => '',
				'verified' => true,
				'docs'     => 'https://developers.openai.com/codex/mcp',
			),
			array(
				'id'       => 'cursor',
				'title'    => __( 'Cursor / generic MCP client (JSON)', 'nexoforge' ),
				'intro'    => __( 'Add this to .cursor/mcp.json (or the MCP settings of your client):', 'nexoforge' ),
				'code'     => $json(
					array(
						'mcpServers' => array(
							'nexoforge' => array(
								'url'     => $endpoint,
								'headers' => array( 'Authorization' => 'Bearer ' . $key ),
							),
						),
					)
				),
				'note'     => '',
				'verified' => true,
				'docs'     => 'https://cursor.com/docs/context/mcp',
			),
			array(
				'id'       => 'gemini',
				'title'    => __( 'Gemini CLI', 'nexoforge' ),
				'intro'    => __( 'Add this to ~/.gemini/settings.json:', 'nexoforge' ),
				'code'     => $json(
					array(
						'mcpServers' => array(
							'nexoforge' => array(
								'httpUrl' => $endpoint,
								'headers' => array( 'Authorization' => 'Bearer ' . $key ),
							),
						),
					)
				),
				'note'     => '',
				'verified' => true,
				'docs'     => 'https://github.com/google-gemini/gemini-cli/blob/main/docs/tools/mcp-server.md',
			),
		);
	}
}
