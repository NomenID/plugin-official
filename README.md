# Official release feed

官方站专用的发布源插件。**不随核心发布包分发**，普通站点不需要安装；它们只需要在
`config/autoupdate.php` 里把 `feed` 指向官方地址：

```php
'feed' => 'https://nomenid.org/official-api/releases/latest',
```

## 安装（只官方站）

1. 把本目录放到站点 `plugins/official`；
2. 在 `config/plugins.php` 的 `enabled` 里加 `'official'`；
3. 复制 `config.example.json` 到站点 `config/plugins/official.json`，按需要改路由。
   这个文件是站点自己的，不要提交。

## 配置每个接口返回什么

`config/plugins/official.json`：

```json
{
    "base_path": "/official-api",
    "routes": {
        "releases/latest": "data/releases.json",
        "install": {
            "report": "data/install-reports",
            "max_per_ip_per_month": 10
        }
    }
}
```

- `base_path`：接口前缀，默认 `/official-api`。
- `routes`：左边是接口路径。字符串值表示把站点根下的 JSON 文件原样返回；文件必须存在、在站点根内、
  以 `.json` 结尾。对象值表示接收安装上报，`report` 是站点根下的落盘目录，
  `max_per_ip_per_month` 是同一 IP 每个自然月最多收几条（默认 10，范围 1–1000）。
- 想加别的接口就再加一行；没有配置文件或 `routes` 为空时插件不注册任何路由。

`GET` 接口按 IP 限流 60 次 / 分钟，返回头带 `Cache-Control: public, max-age=60`。

## 安装上报

Nomen 核心在安装完成时向 `/official-api/install` 发一次：

```json
{"site": "example.com", "version": "1.16.6"}
```

`site` 是站点主机名；base_url 直接用公网 IP 时就是那个 IP。本机、内网和保留地址不会发。

接收端只接受 POST，按客户端 IP 每个自然月最多写入 `max_per_ip_per_month` 条；
超出返回 429。上报按行追加到 `report` 目录下的 `<YYYY-MM>.jsonl`，每行包含
`received_at`、`site`、`version`，不存明文客户端 IP。限流计数是 `report` 目录下
`.limits/<YYYY-MM>/<sha256(ip)>` 里的小文件。客户端 IP 优先取 `CF-Connecting-IP`
等转发头，官方站走 Cloudflare；源站不要直接暴露。

站点侧想关闭上报，把核心的 `config/install-report.php` 里 `enabled` 设为 `false`，
或者把 `endpoint` 留空。

## 发版流程

发版时只改 JSON 文件，不改插件：

```bash
php code-scripts/build-dist.php --priority=normal --min-supported=1.7.0
# 把 dist/release.json 放到官方站 data/releases.json
```

`release.json` 里应有 `version`、`priority`、`download`、`sha256`、`min_php`、
`min_supported`、`notes`、`released_at`；自动更新客户端读这些字段。
