# helper-http2mcp

SuperPMS Http2MCP 信封 Composer 包。站点用它校验自己生成的信封，MCP 调度网关用它生成工具清单、校验调用参数并绑定请求信封模板。每个接口以字段规则 `input` 声明参数，以请求信封模板 `template` 描述请求。

## 安装

```sh
composer require superpms/helper-http2mcp
```

需要 PHP 8.2 与 `superpms/helper-fetch`。

## 公开接口

| 接口 | 作用 |
| --- | --- |
| `Http2Mcp::build(array $service, array $auth, array $interfaces)` | 从站点声明生成 v1 信封，执行与导入相同的校验。空参数对象可传空数组，JSON 正文的空对象使用 `new stdClass()` |
| `Http2Mcp::fromJson(string $json)` | 解析并校验信封，失败时抛出 `InvalidArgumentException`，信息包含字段位置 |
| `service()`、`auth()` | 站点信息与鉴权声明，隐藏固定密钥 |
| `credentialHeader()` | 客户端应提供的头名，公开和固定密钥返回 null |
| `tools()` | 标准 MCP 工具清单，inputSchema 由 input 字段规则转换，接口的 read_only 转为 annotations.readOnlyHint |
| `has(string $name)` | 接口是否存在 |
| `request(string $name, stdClass $arguments, ?string $credential)` | 按 input 校验参数、绑定模板并写入凭据，返回 `Envelope`，交给 `Client::fromEnvelope()` 执行；参数不符时抛出 `InvalidArgumentException` |
| `toJson()` | 导出信封 |

## 鉴权声明

| 信封中的 auth | 请求行为 |
|---|---|
| 省略字段、`{"type":"none"}` | 公开接口，无需凭据 |
| `{"type":"apiKey","header":"X-Token","value":"b xxx"}` | 固定使用 `X-Token: b xxx`，客户端不能覆盖 |
| `{"type":"apiKey","header":"X-Token"}` | 透传调用者提供的完整头值 |
| `{"type":"oauth2","authorization_servers":["https://issuer.example"],"scopes":["read"]}` | 发布 OAuth 发现信息，可用 header 指定请求头名称 |

头值中的前缀和空格均由源站声明方或调用者提供。`toJson()` 导出完整信封，包含固定密钥。工具清单只使用 `tools()`。

OAuth 可选 `exchange` 定义源站换票路径 path、参数对象 params 和 Fetch 响应规则 response。resource 和 tool 由运行时填写。complete 分支的 output.grant 指向会话与凭据对象。完整处理流程见 Rust 公共库 `super-http2mcp` 的「鉴权流程」。

格式见 APM：superpms 框架端 → 跨项目协议 →《Http2MCP 信封格式》《请求信封模板格式》。

## 许可

Apache-2.0，见 `LICENSE.txt`。
