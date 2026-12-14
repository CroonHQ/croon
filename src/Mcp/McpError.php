<?php

declare(strict_types=1);

namespace Croon\Mcp;

/**
 * The JSON-RPC error codes the MCP server answers with: the standard ones
 * and those the protocol adds for its HTTP transport.
 */
enum McpError: int
{
    case ParseError = -32700;
    case InvalidRequest = -32600;
    case MethodNotFound = -32601;
    case InvalidParams = -32602;

    /** A required header is missing or says something else than the body. */
    case HeaderMismatch = -32020;

    case UnsupportedProtocolVersion = -32022;
}
