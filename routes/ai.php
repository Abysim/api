<?php

use App\Mcp\Servers\BigCatsServer;
use Laravel\Mcp\Facades\Mcp;

// MCP server behind a bearer token (MCP_API_TOKEN). Claude reaches it through the gateway on bot.abysim.com, which
// does the claude.ai OAuth and forwards each call here.
Mcp::web('/mcp', BigCatsServer::class)->middleware('api.token:mcp');
