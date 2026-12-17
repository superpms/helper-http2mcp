# helper-http2mcp

SuperPMS Http2MCP 信封 Composer 包。站点用它校验自己生成的信封，MCP 调度网关用它生成工具清单、绑定调用参数。

## 安装

```sh
composer require superpms/helper-http2mcp
```

需要 PHP 8.2 与 `superpms/helper-fetch`。

## 公开接口

| 接口 | 作用 |
| --- | --- |
| `Http2Mcp::fromJson(string $json)` | 解析并校验信封，失败时抛出 `InvalidArgumentException`，信息包含字段位置 |
| `service()`、`auth()` | 站点信息与鉴权声明 |
| `credentialHeader()` | 携带凭据的请求头名称，公开站点返回 null |
| `tools()` | 标准 MCP 工具清单 |
| `has(string $name)` | 接口是否存在 |
| `request(string $name, stdClass $arguments, ?string $credential)` | 返回绑定参数与凭据后的 `Envelope`，交给 `Client::fromEnvelope()` 执行 |
| `toJson()` | 导出信封 |

格式见 APM：superpms 框架端 → 跨项目协议 →《Http2MCP 信封格式》。

## 许可

Apache-2.0，见 `LICENSE.txt`。
