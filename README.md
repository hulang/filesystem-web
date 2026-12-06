# hulang/filesystem-web

ThinkPHP 8 / Flysystem 3 的 Web 驱动适配器（HTTP 图床语义），实现 `League\Flysystem\FilesystemAdapter` 全部方法。

## 包含

1. php >= 8.0.2
2. league/flysystem ^3.0
3. yzh52521/easyhttp ^1.1

## 安装

```shell
composer require hulang/filesystem-web
```

## 能力矩阵

| 能力 | 实现方式 | 依赖 |
|---|---|---|
| write / writeStream | POST `domain`，请求体 `{ops, path, content}`，校验响应 | 上传接口 |
| read / readStream | GET `url + path` 直链 | 文件公开可访问 |
| fileExists / fileSize / mimeType / lastModified | HEAD `url + path`（不支持 HEAD 时回退 GET），取状态码与响应头 | 文件公开可访问 |
| visibility | 恒为 `public`；`setVisibility('private')` 抛 `UnableToSetVisibility` | — |
| createDirectory | 幂等 no-op（图床无目录语义） | — |
| directoryExists | 恒为 `false`（HTTP 无真实目录概念） | — |
| delete / deleteDirectory / listContents / move / copy | POST `domain`，请求体 `{ops, action, path, ...}` | 服务端支持 action 协议 |

> 服务端未支持 action 协议时，delete / list / move / copy 会抛出 Flysystem 标准的
> `UnableToDeleteFile` / `UnableToListContents` / `UnableToMoveFile` / `UnableToCopyFile` 异常，
> **不会假装成功**。`write()` 失败（HTTP 非 2xx 或业务 `code != 0`）同样抛 `UnableToWriteFile`。

## HTTP 协议约定

所有请求均 POST 到配置的 `domain`，表单编码，`ops` 为全量驱动配置（服务端用其中的 `secret_id` / `secret_key` 鉴权）。

### 1. 上传

```
POST {ops, path, content}
```

响应二选一：

- 约定 JSON：`{"code": 0, "msg": "ok", "data": {}}`（`code != 0` 视为失败）
- 非约定 JSON / HTML：按 HTTP 2xx 视为成功（兼容旧服务端）

### 2. 操作类（服务端需支持）

```
POST {ops, action, path, ...}
```

| action | 附加参数 | 说明 |
|---|---|---|
| `delete` | — | 删除文件 |
| `delete` | `directory: 1` | 删除目录 |
| `list` | `deep: 0/1` | 列目录，`data` 返回条目数组 |
| `move` | `target` | 移动/重命名 |
| `copy` | `target` | 复制 |

条目格式：`{path, type: file|dir, size, lastModified, mimeType, visibility}`（`file` 时 size/mimeType 必填）。

响应统一：`{"code": 0, "msg": "", "data": ...}`；`code != 0` 或非该格式一律抛异常。

### 3. 直链读取

`url`（访问URL）为公开直链根地址，`GET/HEAD {url}/{path}` 提供读取与元数据，
响应头需含 `Content-Length`（fileSize）、`Content-Type`（mimeType）、`Last-Modified`（lastModified）。

## 配置示例

```php
'web' => [
    'type'       => 'web',
    'domain'     => 'https://api.example.com/upload', // 上传/操作接口地址
    'url'        => 'https://cdn.example.com',        // 公开访问直链根地址（必填，读取类操作依赖它）
    'secret_id'  => 'your-secret-id',
    'secret_key' => 'your-secret-key',
    'bucket'     => 'file',
],
```

## 测试

```shell
composer install
php -S 127.0.0.1:8099 tests/router.php   # 终端 1：mock 服务端
php tests/smoke.php                       # 终端 2：冒烟测试
```

MIT

## 感谢

1. thinkphp
2. league/flysystem
