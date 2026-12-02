<?php

use App\Http\Middleware\AuthenticateMcpToken;
use App\Mcp\Servers\PitcarAcademyServer;
use Laravel\Mcp\Facades\Mcp;

// Read-only business data for Claude Desktop, Claude Code and other MCP clients.
Mcp::web('/mcp', PitcarAcademyServer::class)->middleware([AuthenticateMcpToken::class, 'throttle:60,1']);
// The claude.ai connector form takes only a URL, so there the token rides in the path.
Mcp::web('/mcp/{token}', PitcarAcademyServer::class)->middleware([AuthenticateMcpToken::class, 'throttle:60,1'])
    ->where('token', 'pa_mcp_[A-Za-z0-9]+');
