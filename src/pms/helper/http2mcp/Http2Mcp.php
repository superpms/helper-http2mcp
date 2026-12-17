<?php

declare(strict_types=1);

namespace pms\helper\http2mcp;

use InvalidArgumentException;
use JsonException;
use pms\helper\fetch\Envelope;
use pms\helper\fetch\RequestTemplate;
use stdClass;

/**
 * Http2MCP 信封：站点信息、鉴权声明与接口列表，每个接口携带一份完整的请求信封。
 * 字段契约见 APM《Http2MCP 信封格式》。
 */
final class Http2Mcp
{
    public const VERSION = 1;
    public const AUTH_TYPES = ['oauth2', 'apiKey', 'none'];

    public const COMPLETE = 'complete';
    public const FAIL = 'fail';
    public const UNAUTHORIZED = 'unauthorized';

    /** @var array<string, stdClass> 接口名 => 接口声明 */
    private array $interfaces = [];

    private function __construct(private readonly stdClass $document)
    {
    }

    /** 解析并校验信封，错误信息包含具体字段。 */
    public static function fromJson(string $json): self
    {
        try {
            $document = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Http2MCP 信封不是有效的 JSON：' . $e->getMessage());
        }
        $document = self::fields($document, 'Http2MCP 信封', ['version', 'service', 'auth', 'interfaces']);
        if (($document->version ?? null) !== self::VERSION) {
            throw new InvalidArgumentException('version 须为 ' . self::VERSION);
        }
        $service = self::fields($document->service ?? null, 'service', ['title', 'description', 'instructions']);
        self::text($service, 'title', 'service', true);
        self::text($service, 'description', 'service', false);
        self::text($service, 'instructions', 'service', false);
        self::checkAuth($document->auth ?? null);
        if (!is_array($document->interfaces ?? null)) {
            throw new InvalidArgumentException('interfaces 须为列表');
        }

        $self = new self($document);
        foreach ($document->interfaces as $index => $interface) {
            $path = "interfaces[{$index}]";
            $interface = self::fields($interface, $path, ['name', 'title', 'description', 'input', 'envelope']);
            $name = $interface->name ?? null;
            if (!is_string($name) || !preg_match('/^[A-Za-z0-9_-]+$/D', $name)) {
                throw new InvalidArgumentException("{$path}.name 只能包含字母、数字、下划线、短横线");
            }
            if (isset($self->interfaces[$name])) {
                throw new InvalidArgumentException("{$path}.name 重复：{$name}");
            }
            self::text($interface, 'title', $path, false);
            self::text($interface, 'description', $path, true);
            self::checkInput($interface->input ?? null, "{$path}.input");
            try {
                $self->checkEnvelope($interface);
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException("{$path}.envelope：{$e->getMessage()}", 0, $e);
            }
            $self->interfaces[$name] = $interface;
        }
        return $self;
    }

    public function toJson(): string
    {
        return json_encode($this->document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** 站点信息：title、description、instructions。 */
    public function service(): array
    {
        return (array)$this->document->service + ['description' => '', 'instructions' => ''];
    }

    /** 鉴权声明：type 及该方式的字段。 */
    public function auth(): array
    {
        return (array)$this->document->auth;
    }

    /** 携带凭据的请求头名称，公开站点返回 null。 */
    public function credentialHeader(): ?string
    {
        return match ($this->document->auth->type) {
            'oauth2' => 'Authorization',
            'apiKey' => $this->document->auth->header,
            'none' => null,
        };
    }

    /** 标准 MCP 工具清单。 */
    public function tools(): array
    {
        return array_map(static fn(stdClass $interface): array => [
            'name' => $interface->name,
            ...(isset($interface->title) ? ['title' => $interface->title] : []),
            'description' => $interface->description,
            'inputSchema' => $interface->input,
        ], array_values($this->interfaces));
    }

    public function has(string $name): bool
    {
        return isset($this->interfaces[$name]);
    }

    /** 绑定调用参数与凭据，返回可直接执行的请求信封。 */
    public function request(string $name, stdClass $arguments, ?string $credential): Envelope
    {
        $envelope = Envelope::fromJson(json_encode($this->interfaces[$name]->envelope, JSON_THROW_ON_ERROR));
        $request = RequestTemplate::bind(
            $envelope->request,
            static fn(string $ref): mixed => self::resolve($ref, $arguments),
            true,
        );
        $header = $this->credentialHeader();
        if ($header !== null) {
            $request['headers'][$header] = [$credential];
        }
        return $envelope->with(['request' => $request]);
    }

    private static function resolve(string $ref, stdClass $arguments): mixed
    {
        $value = $arguments;
        foreach (array_slice(explode('.', $ref), 1) as $segment) {
            if (!$value instanceof stdClass || !property_exists($value, $segment)) {
                return RequestTemplate::OMIT;
            }
            $value = $value->{$segment};
        }
        return $value;
    }

    private static function checkAuth(mixed $auth): void
    {
        $type = $auth instanceof stdClass ? ($auth->type ?? null) : null;
        if (!in_array($type, self::AUTH_TYPES, true)) {
            throw new InvalidArgumentException('auth.type 须为 ' . implode('、', self::AUTH_TYPES));
        }
        if ($type === 'none') {
            self::fields($auth, 'auth', ['type']);
            return;
        }
        if ($type === 'apiKey') {
            self::fields($auth, 'auth', ['type', 'header']);
            if (!is_string($auth->header ?? null) || !preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/D', $auth->header)) {
                throw new InvalidArgumentException('auth.header 须为有效的请求头名称');
            }
            return;
        }
        self::fields($auth, 'auth', ['type', 'authorization_servers', 'scopes']);
        $servers = $auth->authorization_servers ?? null;
        if (!is_array($servers) || $servers === []
            || array_filter($servers, static fn($url) => !is_string($url) || !preg_match('#^https?://[^/\s]+#i', $url)) !== []) {
            throw new InvalidArgumentException('auth.authorization_servers 须为授权服务地址列表');
        }
        $scopes = $auth->scopes ?? [];
        if (!is_array($scopes) || array_filter($scopes, static fn($scope) => !is_string($scope) || $scope === '') !== []) {
            throw new InvalidArgumentException('auth.scopes 须为字符串列表');
        }
    }

    private static function checkInput(mixed $input, string $path): void
    {
        if (!$input instanceof stdClass || ($input->type ?? null) !== 'object') {
            throw new InvalidArgumentException("{$path} 须为 type 是 object 的 JSON Schema");
        }
        if (!($input->properties ?? new stdClass()) instanceof stdClass) {
            throw new InvalidArgumentException("{$path}.properties 须为对象");
        }
        $required = $input->required ?? [];
        if (!is_array($required) || array_filter($required, 'is_string') !== $required) {
            throw new InvalidArgumentException("{$path}.required 须为字符串列表");
        }
    }

    /** 请求信封自身规则由 Envelope 校验，此处检查响应约定、占位符和凭据请求头。 */
    private function checkEnvelope(stdClass $interface): void
    {
        if (!($interface->envelope ?? null) instanceof stdClass) {
            throw new InvalidArgumentException('须为请求信封');
        }
        $envelope = Envelope::fromJson(json_encode($interface->envelope, JSON_THROW_ON_ERROR));
        if ($envelope->response['mode'] !== 'buffer') {
            throw new InvalidArgumentException('response.mode 须为 buffer');
        }
        $results = array_column($envelope->response['cases'] ?? [], 'result');
        if (!in_array(self::COMPLETE, $results, true)
            || array_diff($results, [self::COMPLETE, self::FAIL, self::UNAUTHORIZED]) !== []) {
            throw new InvalidArgumentException('response.cases 须含 complete 分支，result 只能为 complete、fail、unauthorized');
        }
        $header = $this->credentialHeader();
        if ($header !== null && isset(array_change_key_case($envelope->request['headers'])[strtolower($header)])) {
            throw new InvalidArgumentException("request.headers 不得声明凭据请求头 {$header}");
        }

        $properties = (array)($interface->input->properties ?? []);
        $required = $interface->input->required ?? [];
        $request = $envelope->request;
        RequestTemplate::bind(['url' => $request['url']], static function (string $ref) use ($required): string {
            if (!in_array(self::parameter($ref), $required, true)) {
                throw new InvalidArgumentException("地址引用的 {$ref} 须在 input.required 中声明");
            }
            return $ref;
        }, true);
        foreach (['query', 'headers', 'body'] as $part) {
            $whole = $part === 'body' && ($request['body']['type'] ?? null) === 'json';
            RequestTemplate::bind([$part => $request[$part]], static function (string $ref) use ($properties, $whole): string {
                if ($ref === 'input' && $whole) {
                    return $ref;
                }
                if (!array_key_exists(self::parameter($ref), $properties)) {
                    throw new InvalidArgumentException("占位符 {$ref} 引用的参数未在 input.properties 中声明");
                }
                return $ref;
            });
        }
    }

    /** 返回引用的顶层参数名。 */
    private static function parameter(string $ref): string
    {
        if (!preg_match('/^input\.([^.]+)(?:\.[^.]+)*$/D', $ref, $matches)) {
            throw new InvalidArgumentException("占位符 {$ref} 须写为 input.参数名，完整参数 input 只用于 JSON 请求体");
        }
        return $matches[1];
    }

    /** 检查对象及其允许的字段，未知字段直接报错。 */
    private static function fields(mixed $value, string $path, array $allowed): stdClass
    {
        if (!$value instanceof stdClass) {
            throw new InvalidArgumentException("{$path} 须为对象");
        }
        $unknown = array_diff(array_keys((array)$value), $allowed);
        if ($unknown !== []) {
            throw new InvalidArgumentException("{$path} 包含未定义的字段：" . implode('、', $unknown));
        }
        return $value;
    }

    private static function text(stdClass $value, string $field, string $path, bool $required): void
    {
        if (!isset($value->{$field})) {
            if ($required) {
                throw new InvalidArgumentException("{$path}.{$field} 不能为空");
            }
            return;
        }
        if (!is_string($value->{$field}) || ($required && trim($value->{$field}) === '')) {
            throw new InvalidArgumentException("{$path}.{$field} 须为" . ($required ? '非空' : '') . '字符串');
        }
    }
}
