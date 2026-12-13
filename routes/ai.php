<?php

use App\Mcp\Servers\BigCatsServer;
use Laravel\Mcp\Facades\Mcp;

// MCP server behind a bearer token (MCP_API_TOKEN). Claude reaches it through the gateway on bot.abysim.com, which
// does the claude.ai OAuth and forwards each call here.
// The throttle (per IP) runs first, so a flood of bad tokens can't fill the log.
Mcp::web('/mcp', BigCatsServer::class)->middleware(['throttle:120,1', 'api.token:mcp']);
