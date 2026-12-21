<?php

return [
    'password_hash' => env('MCP_OWNER_PASSWORD_HASH'),

    'scope' => 'mcp:use',

    // Exact-match redirects: Claude (web, Desktop, mobile), ChatGPT connectors, VS Code and Meta Muse,
    // plus any extra ones from MCP_EXTRA_REDIRECT_URIS (comma-separated), e.g. for Cursor.
    'redirect_uris' => array_values(array_unique([
        'https://claude.ai/api/mcp/auth_callback',
        'https://chatgpt.com/connector_platform_oauth_redirect',
        'https://vscode.dev/redirect',
        'https://agent.meta.ai/api/hatch/oauth/callback',
        ...array_filter(array_map('trim', explode(',', (string) env('MCP_EXTRA_REDIRECT_URIS', '')))),
    ])),

    // ChatGPT gives each connector its own callback, https://chatgpt.com/connector/oauth/{callback_id},
    // unless it falls back to the legacy redirect above.
    'redirect_uri_patterns' => [
        '#^https://chatgpt\.com/connector/oauth/[A-Za-z0-9_-]{1,128}$#D',
    ],

    // CLI and desktop clients use a loopback redirect on a random port:
    // Claude Code (/callback), Gemini CLI (/oauth/callback), VS Code and others (/).
    'loopback_hosts' => ['localhost', '127.0.0.1'],
    'loopback_paths' => ['/callback', '/oauth/callback', '/'],

    'code_ttl' => 60,
    'access_token_ttl' => 3600,
    'refresh_token_ttl' => 60 * 60 * 24 * 90,
];
