<?php

declare(strict_types=1);

namespace Croon\Mcp;

/**
 * What the MCP server answers to one message: an HTTP status and a
 * JSON-RPC response, or no body for a notification it accepted.
 */
final readonly class McpReply
{
    /**
     * @param  array<string, mixed>|null  $body
     */
    private function __construct(
        public int $status,
        public ?array $body,
    ) {}

    public static function accepted(): self
    {
        return new self(202, null);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    public static function result(int|string|null $id, array $result): self
    {
        return new self(200, ['jsonrpc' => '2.0', 'id' => $id, 'result' => (object) $result]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function error(int $status, int|string|null $id, McpError $error, string $message, array $data = []): self
    {
        return new self($status, [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => $error->value, 'message' => $message] + ($data === [] ? [] : ['data' => $data]),
        ]);
    }
}
