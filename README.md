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
| `service()`、`auth()` | 站点信息与鉴权声明 |
| `credentialHeader()` | 携带凭据的请求头名称，公开站点返回 null |
| `tools()` | 标准 MCP 工具清单，inputSchema 由 input 字段规则转换，接口的 read_only 转为 annotations.readOnlyHint |
| `has(string $name)` | 接口是否存在 |
| `request(string $name, stdClass $arguments, ?string $credential)` | 按 input 校验参数、绑定模板并写入凭据，返回 `Envelope`，交给 `Client::fromEnvelope()` 执行；参数不符时抛出 `InvalidArgumentException` |
| `toJson()` | 导出信封 |

格式见 APM：superpms 框架端 → 跨项目协议 →《Http2MCP 信封格式》《请求信封模板格式》。

## 许可

Apache-2.0，见 `LICENSE.txt`。
