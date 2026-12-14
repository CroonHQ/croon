<?php

declare(strict_types=1);

namespace Croon\Mcp;

use Croon\Application;
use Croon\Auth\Actor;
use Croon\Config\Environment;
use Croon\Http\OperationProblem;
use Croon\Operations\AgentDefaults;
use Croon\Operations\Catalog;
use Croon\Operations\Destructive;
use Croon\Operations\Engine;
use Croon\Operations\Operation;
use Croon\Operations\UnknownOperation;
use Croon\Safeguards\Confirmation;
use Croon\Safeguards\ConfirmationRequired;
use Croon\Safeguards\DestructiveGate;
use Croon\Support\Clock;
use Croon\Update\Maintenance;
use Throwable;

/**
 * The Model Context Protocol over the operations engine: every operation
 * the actor may run is a tool with the operation's name, description, and
 * input, and calling a tool runs the engine as the admin API does. It is
 * an adapter, so the engine knows nothing of it, and it keeps no state:
 * each message is answered from the request alone, which is all a PHP
 * host offers. A call gets the inputs an operation declares for agents
 * when it leaves them out (`AgentDefaults`), so long records come back
 * lean unless the agent asks for more.
 *
 * It speaks the protocol revision without a handshake (`2026-07-28`,
 * where every request names its version) and the earlier ones that start
 * with `initialize`, since agents still use them.
 *
 * A destructive call the engine holds for a person's yes is asked in the
 * agent's conversation. A client of the newest revision that can show a
 * dialog gets the question as an elicitation and makes the call again
 * with the answer; any other client gets a code for the agent to send
 * back once the person agreed (`_confirmation`), which is weaker, since
 * then the agent's word stands for the person's.
 *
 * While an update holds the installation in maintenance mode, only the
 * tools that follow and finish it run, so an agent can update Croon and
 * see it through; the others answer that it is being updated.
 */
final readonly class McpServer
{
    /** The revision whose requests carry their own version and capabilities. */
    public const string MODERN_VERSION = '2026-07-28';

    /** Revisions that start with `initialize`, newest first. */
    private const array LEGACY_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];

    private const string VERSION_META = 'io.modelcontextprotocol/protocolVersion';

    private const string CAPABILITIES_META = 'io.modelcontextprotocol/clientCapabilities';

    private const string SERVER_META = 'io.modelcontextprotocol/serverInfo';

    /** The argument that carries a confirmation code, never passed on to the operation. */
    private const string CONFIRMATION_ARGUMENT = '_confirmation';

    /** What the description of a tool says when its calls are confirmed by the person. */
    private const string ASKED_NOTE = ' The person you work for is asked to confirm each call: make these calls one at a time, never in parallel.';

    /** How much of what a call would do the question shows. */
    private const int CONSEQUENCE_MAX_LENGTH = 300;

    /** The key of the question a confirmation is asked under. */
    private const string CONFIRM_REQUEST = 'confirm';

    /** How long a client may keep the list of tools, which follows the token's role. */
    private const int TOOLS_TTL_MS = 300_000;

    private const string INSTRUCTIONS = 'Croon is a headless CMS. Each tool is an operation of its admin API, limited to what this API token may do. Read the project with `schema.get` before changing it: models and fields have an immutable `id` and an `apiKey`, and record values are keyed by field `apiKey`. When you tell the person what you did, name models, fields, and records as Croon does (a model by its `label`, a record by its title), without translating or pluralizing them. A refused call says why in `reason` or `errors`. Never retype a long value: change a few words of one with `records.patch`, and send long values from a file with `uploads.start` (`purpose: "values"`) and `valuesUpload`. A change to a record sends `version`, its `meta.version` as you read it: `changed` means someone changed it since, so read it again before deciding; `locked` names who is editing it in the panel, so tell the person rather than retry. Saves answer a summary, `records.get` the draft, and `records.list` titles without values; read only the `fields` and `locales` you need.';

    /** What an agent is told on top of that where it builds: nothing is public, and what it makes up can be marked to go. */
    private const string IN_DEVELOPMENT = ' This installation is in development. Records and files you write only to try a site with take `sample: true`, so that `samples.delete` removes them once the real content arrives.';

    /** What it is told where people's content lives and sites may be public, with the environment's name in place of `%s`. */
    private const string WITH_REAL_CONTENT = ' This installation is in %s, where the content is real and a site may show it. Leave what you write as a draft (no `publish`, no `records.publish`) unless the person asked you to publish it, and tell them it is a draft. Records and files cannot be marked as samples here. The person you work for may be asked to confirm each destructive call: make those one at a time, never in parallel, so that they can allow the ones that follow with one answer.';

    /**
     * @param  string|null  $maintenance  why maintenance mode is on (`Maintenance::reason()`), or null when it is off
     */
    public function __construct(
        private Catalog $catalog,
        private Engine $engine,
        private DestructiveGate $gate,
        private Clock $clock,
        private Environment $environment,
        private ?string $maintenance,
    ) {}

    /**
     * Answers one JSON-RPC message.
     *
     * @param  array<mixed>  $message  the decoded request body
     * @param  array{version: string|null, method: string|null, name: string|null}  $headers  `MCP-Protocol-Version`, `Mcp-Method`, and `Mcp-Name`
     */
    public function handle(Actor $actor, array $message, array $headers): McpReply
    {
        $id = $message['id'] ?? null;
        $method = $message['method'] ?? null;

        if (($message['jsonrpc'] ?? null) !== '2.0' || ! is_string($method)) {
            return McpReply::error(400, is_int($id) || is_string($id) ? $id : null, McpError::InvalidRequest, 'The body is not a JSON-RPC 2.0 request.');
        }

        if (! array_key_exists('id', $message)) {
            return McpReply::accepted();
        }

        if (! is_int($id) && ! is_string($id)) {
            return McpReply::error(400, null, McpError::InvalidRequest, 'The request ID must be a string or an integer.');
        }

        $params = $message['params'] ?? [];

        if (! is_array($params)) {
            return McpReply::error(400, $id, McpError::InvalidParams, 'The params must be an object.');
        }

        if ($method === 'initialize') {
            return $this->initialize($id, $params);
        }

        $meta = is_array($params['_meta'] ?? null) ? $params['_meta'] : [];
        $modern = isset($meta[self::VERSION_META])
            || ($headers['version'] !== null && ! in_array($headers['version'], self::LEGACY_VERSIONS, true));

        if (! $modern) {
            return match ($method) {
                'ping' => McpReply::result($id, []),
                'tools/list' => McpReply::result($id, $this->tools($actor)),
                'tools/call' => $this->call($actor, $id, $params, 200, false),
                default => McpReply::error(200, $id, McpError::MethodNotFound, sprintf('Unknown method: %s', $method)),
            };
        }

        $refusal = $this->refuseModern($id, $method, $params, $meta, $headers);

        if ($refusal !== null) {
            return $refusal;
        }

        $server = ['_meta' => [self::SERVER_META => self::serverInfo()]];

        return match ($method) {
            'server/discover' => McpReply::result($id, [
                'resultType' => 'complete',
                'supportedVersions' => [self::MODERN_VERSION],
                'capabilities' => ['tools' => (object) []],
                'instructions' => $this->instructions(),
                'ttlMs' => self::TOOLS_TTL_MS,
                'cacheScope' => 'public',
            ] + $server),
            'tools/list' => McpReply::result($id, ['resultType' => 'complete'] + $this->tools($actor) + ['ttlMs' => self::TOOLS_TTL_MS, 'cacheScope' => 'private'] + $server),
            'tools/call' => $this->call($actor, $id, $params, 400, self::elicits($meta[self::CAPABILITIES_META] ?? null), ['resultType' => 'complete'], $server),
            default => McpReply::error(404, $id, McpError::MethodNotFound, sprintf('Unknown method: %s', $method)),
        };
    }

    /**
     * Whether the capabilities a request declares include asking the
     * user a question the server sends.
     */
    private static function elicits(mixed $capabilities): bool
    {
        $elicitation = is_array($capabilities) ? $capabilities['elicitation'] ?? null : null;

        // No mode named means forms; a client that takes only links is not asked.
        return is_array($elicitation) && ($elicitation === [] || array_key_exists('form', $elicitation));
    }

    /**
     * The handshake of the earlier revisions: the version asked for when
     * it is one of them, or the newest of them.
     *
     * @param  array<mixed>  $params
     */
    private function initialize(int|string $id, array $params): McpReply
    {
        $requested = $params['protocolVersion'] ?? null;

        return McpReply::result($id, [
            'protocolVersion' => in_array($requested, self::LEGACY_VERSIONS, true) ? $requested : self::LEGACY_VERSIONS[0],
            'capabilities' => ['tools' => (object) []],
            'serverInfo' => self::serverInfo(),
            'instructions' => $this->instructions(),
        ]);
    }

    /**
     * What a request of the revision without a handshake must carry: its
     * version, in the body and in the header alike, the method and the
     * tool's name in their headers, and the client's capabilities.
     *
     * @param  array<mixed>  $params
     * @param  array<mixed>  $meta
     * @param  array{version: string|null, method: string|null, name: string|null}  $headers
     */
    private function refuseModern(int|string $id, string $method, array $params, array $meta, array $headers): ?McpReply
    {
        $version = $meta[self::VERSION_META] ?? null;

        if (! is_string($version)) {
            // Only a header, naming a version that is not served.
            return $headers['version'] === null || $headers['version'] === self::MODERN_VERSION
                ? McpReply::error(400, $id, McpError::InvalidParams, sprintf('The request names no protocol version in _meta["%s"].', self::VERSION_META))
                : $this->unsupported($id, $headers['version']);
        }

        if ($headers['version'] !== $version) {
            return McpReply::error(400, $id, McpError::HeaderMismatch, 'Header mismatch: the MCP-Protocol-Version header does not match the protocol version of the body.');
        }

        if ($version !== self::MODERN_VERSION) {
            return $this->unsupported($id, $version);
        }

        if ($headers['method'] !== $method) {
            return McpReply::error(400, $id, McpError::HeaderMismatch, 'Header mismatch: the Mcp-Method header does not match the method of the body.');
        }

        if (! is_array($meta[self::CAPABILITIES_META] ?? null)) {
            return McpReply::error(400, $id, McpError::InvalidParams, sprintf('The request names no client capabilities in _meta["%s"].', self::CAPABILITIES_META));
        }

        if ($method === 'tools/call' && $headers['name'] !== ($params['name'] ?? null)) {
            return McpReply::error(400, $id, McpError::HeaderMismatch, 'Header mismatch: the Mcp-Name header does not match the name of the tool.');
        }

        return null;
    }

    /**
     * Refuses a version with the ones served: the one a request may name,
     * then those a client reaches by starting with `initialize`.
     */
    private function unsupported(int|string $id, string $requested): McpReply
    {
        return McpReply::error(400, $id, McpError::UnsupportedProtocolVersion, 'Unsupported protocol version', [
            'supported' => [self::MODERN_VERSION, ...self::LEGACY_VERSIONS],
            'requested' => $requested,
        ]);
    }

    /**
     * @return array{tools: list<array<string, mixed>>}
     */
    private function tools(Actor $actor): array
    {
        return ['tools' => array_map(
            fn(Operation $operation): array => [
                'name' => $operation->name(),
                'description' => $operation->describe()->summary . self::defaultsNote($operation) . ($this->gate->asks($actor, $operation) ? self::ASKED_NOTE : ''),
                'inputSchema' => $this->inputSchema($actor, $operation),
                'annotations' => $operation->changesData()
                    ? ['readOnlyHint' => false, 'destructiveHint' => $operation instanceof Destructive]
                    : ['readOnlyHint' => true],
            ],
            $this->catalog->runnableBy($actor),
        )];
    }

    /**
     * What the description of a tool says of the inputs an agent's call
     * gets when it leaves them out (see `AgentDefaults`), which differ
     * from those the input schema describes for the admin API.
     */
    private static function defaultsNote(Operation $operation): string
    {
        $defaults = $operation instanceof AgentDefaults ? $operation->agentDefaults() : [];

        if ($defaults === []) {
            return '';
        }

        $members = array_map(
            static fn(string $name, mixed $value): string => sprintf('`%s: %s`', $name, json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
            array_keys($defaults),
            array_values($defaults),
        );

        return sprintf(' Here it defaults to %s; send another value for more.', implode(', ', $members));
    }

    /**
     * The operation's input, with the confirmation argument where the
     * gate may ask this token for one.
     *
     * @return array<string, mixed>
     */
    private function inputSchema(Actor $actor, Operation $operation): array
    {
        $schema = $operation->describe()->input->toArray();

        if (! $this->gate->asks($actor, $operation) || ! is_object($schema['properties'] ?? null)) {
            return $schema;
        }

        $schema['properties'] = (object) ((array) $schema['properties'] + [self::CONFIRMATION_ARGUMENT => [
            'type' => 'string',
            'description' => 'Only after the person you work for agreed to this exact call: the `confirmation` code its refusal gave.',
        ]]);

        return $schema;
    }

    /**
     * Runs the operation a tool stands for. What the engine refuses is a
     * result the agent reads (`isError`), with the problem the admin API
     * would answer; only a call that names no tool is a protocol error.
     *
     * @param  array<mixed>  $params
     * @param  bool  $elicits  whether the client can ask its user a question the server sends
     * @param  array<string, mixed>  $before  members that open the result
     * @param  array<string, mixed>  $after  members that close it
     */
    private function call(Actor $actor, int|string $id, array $params, int $errorStatus, bool $elicits, array $before = [], array $after = []): McpReply
    {
        $name = $params['name'] ?? null;
        $arguments = $params['arguments'] ?? [];

        if (! is_string($name) || ! is_array($arguments) || ($arguments !== [] && array_is_list($arguments))) {
            return McpReply::error($errorStatus, $id, McpError::InvalidParams, 'A tool call takes the name of the tool and its arguments as an object.');
        }

        try {
            $operation = $this->catalog->get($name);
        } catch (UnknownOperation) {
            return McpReply::error($errorStatus, $id, McpError::InvalidParams, sprintf('Unknown tool: %s', $name));
        }

        if ($this->maintenance !== null && ! Maintenance::runs($name)) {
            return self::toolResult($id, ['status' => 503, 'detail' => Maintenance::detail($this->maintenance), 'reason' => 'maintenance'], true, $before, $after);
        }

        $code = is_string($arguments[self::CONFIRMATION_ARGUMENT] ?? null) ? $arguments[self::CONFIRMATION_ARGUMENT] : null;
        unset($arguments[self::CONFIRMATION_ARGUMENT]);

        // Lean answers unless the agent asks for more (see `AgentDefaults`).
        if ($operation instanceof AgentDefaults) {
            $arguments += $operation->agentDefaults();
        }
        $answer = $elicits && is_array($params['inputResponses'] ?? null) ? $params['inputResponses'][self::CONFIRM_REQUEST] ?? null : null;
        $remember = false;

        if (is_array($answer)) {
            if (($answer['action'] ?? null) !== 'accept') {
                return self::toolResult($id, ['status' => 409, 'detail' => 'The person declined this call. Do not make it again unless they ask for it.', 'reason' => 'confirmation_declined'], true, $before, $after);
            }

            $code = is_string($params['requestState'] ?? null) ? $params['requestState'] : null;
            $remember = is_array($answer['content'] ?? null) && ($answer['content']['remember'] ?? null) === true;
        }

        try {
            $result = $this->engine->run($actor, $name, $arguments, new Confirmation($code));
        } catch (ConfirmationRequired $required) {
            return $elicits
                ? McpReply::result($id, [
                    'resultType' => 'input_required',
                    'inputRequests' => [self::CONFIRM_REQUEST => self::question($actor, $name, $required->consequence)],
                    'requestState' => $required->confirmation,
                ] + $after)
                : self::toolResult($id, [
                    'status' => 409,
                    'detail' => sprintf('This would %s, which cannot be undone. Ask the person you work for whether to do it, and only if they agree make the same call again with `%s` set to the code in `confirmation`.', self::shortened($required->consequence), self::CONFIRMATION_ARGUMENT),
                    'reason' => ConfirmationRequired::REASON,
                    'consequence' => self::shortened($required->consequence),
                    'confirmation' => $required->confirmation,
                    'expiresIn' => $required->expiresIn,
                ], true, $before, $after);
        } catch (Throwable $exception) {
            return self::problem($id, $exception, $before, $after);
        }

        if ($remember && $this->gate->asks($actor, $operation)) {
            $this->gate->remember($actor, $name, $this->clock->now());
        }

        return self::toolResult($id, $result, false, $before, $after);
    }

    /**
     * The question a client shows its user before a destructive call:
     * what the agent would do, in the operation's own words. Accepting it
     * is the yes, and ticking the box spares the next ones.
     *
     * @return array<string, mixed>
     */
    private static function question(Actor $actor, string $operation, string $consequence): array
    {
        $minutes = intdiv(DestructiveGate::GRANT_LIFETIME, 60);

        return [
            'method' => 'elicitation/create',
            'params' => [
                'mode' => 'form',
                'message' => sprintf(
                    '%s wants to %s. This cannot be undone. Tick the box to let it run %s again for %d minutes without asking.',
                    $actor->name,
                    self::shortened($consequence),
                    $operation,
                    $minutes,
                ),
                'requestedSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'remember' => ['type' => 'boolean', 'title' => sprintf('Don\'t ask again for %d minutes', $minutes), 'default' => false],
                    ],
                ],
            ],
        ];
    }

    /**
     * What a call would do, cut where a long title or name (a record's,
     * a package's from elsewhere) would push the rest of the question
     * out of the person's sight.
     */
    private static function shortened(string $consequence): string
    {
        return mb_strlen($consequence) > self::CONSEQUENCE_MAX_LENGTH
            ? mb_substr($consequence, 0, self::CONSEQUENCE_MAX_LENGTH) . '…'
            : $consequence;
    }

    /**
     * The refusal of the engine as a result, or the error itself when it
     * is not one.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private static function problem(int|string $id, Throwable $exception, array $before, array $after): McpReply
    {
        $problem = OperationProblem::from($exception) ?? throw $exception;

        return self::toolResult($id, ['status' => $problem->status, 'detail' => $problem->detail, ...$problem->extensions], true, $before, $after);
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private static function toolResult(int|string $id, array $result, bool $failed, array $before, array $after): McpReply
    {
        return McpReply::result($id, $before + [
            'content' => [['type' => 'text', 'text' => json_encode((object) $result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]],
            'structuredContent' => (object) $result,
            'isError' => $failed,
        ] + $after);
    }

    /**
     * What every agent is told when it connects: how the tools work, and
     * how to behave in this installation's environment.
     */
    private function instructions(): string
    {
        return self::INSTRUCTIONS . ($this->environment === Environment::Development
            ? self::IN_DEVELOPMENT
            : sprintf(self::WITH_REAL_CONTENT, $this->environment->value));
    }

    /**
     * @return array{name: string, title: string, version: string}
     */
    private static function serverInfo(): array
    {
        return ['name' => 'croon', 'title' => 'Croon', 'version' => Application::VERSION];
    }
}
