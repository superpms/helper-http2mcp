<?php

declare(strict_types=1);

namespace pms\helper\http2mcp;

use InvalidArgumentException;
use JsonException;
use pms\helper\fetch\Envelope;
use pms\helper\fetch\EnvelopeTemplate;
use pms\helper\fetch\ParamRules;
use stdClass;

/**
 * Http2MCP 信封：站点信息、鉴权声明与接口列表。每个接口以 input 声明参数，以请求信封模板描述请求，
 * 模板中以 {input}、{input.参数} 引用参数。字段契约见 APM《Http2MCP 信封格式》。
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

    /** @var array<string, ParamRules> 接口名 => 参数规则 */
    private array $inputs = [];

    /** @var array<string, EnvelopeTemplate> 接口名 => 请求信封模板 */
    private array $templates = [];

    private function __construct(private readonly stdClass $document)
    {
    }

    /**
     * 从站点声明构建 v1 信封。保留正文中的 JSON 对象与列表，复用导入时的全部检查。
     * @param list<array|stdClass> $interfaces
     */
    public static function build(array $service, array $auth = ['type' => 'none'], array $interfaces = []): self
    {
        if (!array_is_list($interfaces)) {
            throw new InvalidArgumentException('interfaces 须为列表');
        }
        foreach ($interfaces as $i => $interface) {
            if (is_array($interface) && ($interface['input'] ?? null) === []) {
                $interfaces[$i]['input'] = new stdClass();
            }
        }
        return self::fromJson(json_encode([
            'version' => self::VERSION,
            'service' => (object)$service,
            'auth' => (object)($auth === [] ? ['type' => 'none'] : $auth),
            'interfaces' => $interfaces,
        ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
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
        if (!property_exists($document, 'auth')) {
            $document->auth = (object)['type' => 'none'];
        }
        self::checkAuth($document->auth);
        if (!is_array($document->interfaces ?? null)) {
            throw new InvalidArgumentException('interfaces 须为列表');
        }

        $self = new self($document);
        foreach ($document->interfaces as $index => $interface) {
            $path = "interfaces[{$index}]";
            $interface = self::fields($interface, $path, ['name', 'title', 'description', 'read_only', 'input', 'template']);
            $name = $interface->name ?? null;
            if (!is_string($name) || !preg_match('/^[A-Za-z0-9_-]+$/D', $name)) {
                throw new InvalidArgumentException("{$path}.name 只能包含字母、数字、下划线、短横线");
            }
            if (isset($self->interfaces[$name])) {
                throw new InvalidArgumentException("{$path}.name 重复：{$name}");
            }
            self::text($interface, 'title', $path, false);
            self::text($interface, 'description', $path, true);
            if (property_exists($interface, 'read_only') && !is_bool($interface->read_only)) {
                throw new InvalidArgumentException("{$path}.read_only 须为布尔值");
            }
            $self->inputs[$name] = ParamRules::fromArray($interface->input ?? null, "{$path}.input");
            try {
                $self->templates[$name] = $self->checkTemplate($interface->template ?? null, $self->inputs[$name]);
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException("{$path}.template：{$e->getMessage()}", 0, $e);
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
        $auth = (array)$this->document->auth;
        unset($auth['value']);
        return $auth;
    }

    /** 客户端需提交的请求头名称。公开接口与固定密钥均无需提供。 */
    public function credentialHeader(): ?string
    {
        return isset($this->document->auth->value) ? null : $this->upstreamHeader();
    }

    private function upstreamHeader(): ?string
    {
        return match ($this->document->auth->type) {
            'oauth2' => $this->document->auth->header ?? 'Authorization',
            'apiKey' => $this->document->auth->header,
            'none' => null,
        };
    }

    /** 标准 MCP 工具清单，inputSchema 由参数规则转换，read_only 转为 annotations.readOnlyHint。 */
    public function tools(): array
    {
        return array_map(fn(stdClass $interface): array => [
            'name' => $interface->name,
            ...(isset($interface->title) ? ['title' => $interface->title] : []),
            'description' => $interface->description,
            'inputSchema' => $this->inputs[$interface->name]->toJsonSchema(),
            ...(isset($interface->read_only) ? ['annotations' => ['readOnlyHint' => $interface->read_only]] : []),
        ], array_values($this->interfaces));
    }

    public function has(string $name): bool
    {
        return isset($this->interfaces[$name]);
    }

    /** 按参数规则校验调用参数，绑定模板后写入凭据，返回可直接执行的请求信封。 */
    public function request(string $name, stdClass $arguments, ?string $credential = null): Envelope
    {
        $input = (object)$this->inputs[$name]->apply($arguments, 'input');
        $envelope = $this->templates[$name]->bind(
            static fn(array $segments): mixed => EnvelopeTemplate::valueAt($input, array_slice($segments, 1)),
        );
        $header = $this->upstreamHeader();
        if ($header === null) {
            return $envelope;
        }
        $credential = $this->document->auth->value ?? $credential;
        return $envelope->with(['request' => ['headers' => [...$envelope->request['headers'], $header => [$credential]]]]);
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
            self::fields($auth, 'auth', ['type', 'header', 'value']);
            if (property_exists($auth, 'value') && (!is_string($auth->value) || trim($auth->value) === ''
                || strpbrk($auth->value, "\r\n\0") !== false)) {
                throw new InvalidArgumentException('auth.value 须为非空请求头值');
            }
            self::checkHeader($auth);
            return;
        }
        self::fields($auth, 'auth', ['type', 'authorization_servers', 'scopes', 'exchange', 'header']);
        if (property_exists($auth, 'header')) {
            self::checkHeader($auth);
        }
        if (property_exists($auth, 'exchange')) {
            self::checkExchange($auth->exchange);
        }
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

    private static function checkHeader(stdClass $auth): void
    {
        if (!is_string($auth->header ?? null) || !preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/D', $auth->header)) {
            throw new InvalidArgumentException('auth.header 须为有效的请求头名称');
        }
    }

    /** 与运行时共用 Fetch 的响应声明，换票参数由源站提供。 */
    private static function checkExchange(mixed $value): void
    {
        $exchange = self::fields($value, 'auth.exchange', ['path', 'params', 'response']);
        $path = $exchange->path ?? null;
        if (!is_string($path) || !str_starts_with($path, '/') || str_starts_with($path, '//')
            || strpbrk($path, "?#\\") !== false || preg_match('/\s/u', $path)) {
            throw new InvalidArgumentException('auth.exchange.path 须使用源站路径');
        }
        $params = $exchange->params ?? null;
        if (!$params instanceof stdClass || property_exists($params, 'tool') || property_exists($params, 'resource')) {
            throw new InvalidArgumentException('auth.exchange.params 须为对象且不能包含 tool 和 resource');
        }
        $response = $exchange->response ?? null;
        Envelope::fromJson(json_encode([
            'request' => ['method' => 'POST', 'url' => 'http://example.invalid/', 'timeout' => 10],
            'response' => $response,
        ], JSON_THROW_ON_ERROR));
        $complete = false;
        foreach ($response->cases ?? [] as $case) {
            if ($case->result === self::COMPLETE && is_string($case->output->grant ?? null)) {
                $complete = true;
            } elseif (!in_array($case->result, [self::UNAUTHORIZED, 'forbidden', 'insufficient_scope', self::FAIL], true)) {
                throw new InvalidArgumentException('auth.exchange.response 换票分支无效');
            }
        }
        if (!$complete || $response->mode !== 'buffer' || $response->format !== 'json') {
            throw new InvalidArgumentException('auth.exchange.response 须声明 JSON 换票结果及 complete.output.grant');
        }
    }

    /**
     * 模板不写 params，占位符的根只能是 input，按参数规则检查位置；响应须为 buffer，result 只能为 complete、fail、unauthorized；
     * 请求头不得声明凭据请求头。
     */
    private function checkTemplate(mixed $template, ParamRules $input): EnvelopeTemplate
    {
        if (!$template instanceof stdClass) {
            throw new InvalidArgumentException('须为请求信封模板');
        }
        if (property_exists($template, 'params')) {
            throw new InvalidArgumentException('参数由接口 input 声明，模板不写 params');
        }
        $parsed = EnvelopeTemplate::fromJson(json_encode($template, JSON_THROW_ON_ERROR));
        if ($parsed->response['mode'] !== 'buffer') {
            throw new InvalidArgumentException('response.mode 须为 buffer');
        }
        $results = array_column($parsed->response['cases'] ?? [], 'result');
        if (!in_array(self::COMPLETE, $results, true)
            || array_diff($results, [self::COMPLETE, self::FAIL, self::UNAUTHORIZED]) !== []) {
            throw new InvalidArgumentException('response.cases 须含 complete 分支，result 只能为 complete、fail、unauthorized');
        }
        $header = $this->upstreamHeader();
        if ($header !== null && isset(array_change_key_case($parsed->request['headers'] ?? [])[strtolower($header)])) {
            throw new InvalidArgumentException("request.headers 不得声明凭据请求头 {$header}");
        }
        $roots = ParamRules::fromArray(['input' => ['required' => true, 'type' => 'package', 'package' => $input->toArray()]], 'input');
        foreach ($parsed->references as $reference) {
            if ($reference['segments'][0] !== 'input') {
                throw new InvalidArgumentException("占位符 {{$reference['ref']}} 的根须为 input");
            }
            if ($reference['ref'] === 'input' && $reference['position'] !== EnvelopeTemplate::POSITION_JSON) {
                throw new InvalidArgumentException('完整 input 只能用于 JSON 值');
            }
            EnvelopeTemplate::checkReference($roots, $reference, "占位符 {{$reference['ref']}}");
        }
        return $parsed;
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
