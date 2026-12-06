<?php

declare(strict_types=1);

namespace hulang\web;

use League\Flysystem\Config;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\PathPrefixer;
use League\Flysystem\UnableToCheckExistence;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToListContents;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToSetVisibility;
use League\Flysystem\UnableToWriteFile;
use League\Flysystem\Visibility;
use Throwable;
use yzh52521\EasyHttp\Http;

/**
 * Web 驱动适配器（HTTP 图床语义）
 *
 * 能力分三层：
 * 1. 上传：POST domain，请求体 {ops, path, content}（与原有协议兼容），校验响应；
 * 2. 直链读取：GET/HEAD url + path，从状态码与响应头取文件信息，无需服务端改动；
 * 3. 操作类：POST domain，请求体 {ops, action, path, ...}，
 *    action 支持 delete / list / move / copy，响应需为 JSON {code:0,msg,data}；
 *    服务端未支持（code!=0 或非约定 JSON）时抛出 Flysystem 标准 UnableTo* 异常，绝不假装成功。
 */
class WebAdapter implements FilesystemAdapter
{
    /**
     * 路径前缀处理器
     *
     * 本适配器的路径前缀为空字符串（即原样使用调用方传入的路径），
     * 引入 PathPrefixer 是为了与 Flysystem 其他适配器保持一致的路径归一化行为。
     */
    private PathPrefixer $prefixer;

    /**
     * 完整配置，随请求以 ops 字段发给服务端（保持原有协议不变）
     *
     * @var array
     */
    private array $ops;

    /**
     * 上传/操作接口地址（配置项 domain）
     */
    private string $domain;

    /**
     * 公开访问直链根地址（配置项 url）
     */
    private string $url;

    /**
     * 构造适配器
     *
     * 配置项说明：
     * - domain      上传/操作接口地址（POST {ops, path, content} 与 {ops, action, ...}）
     * - url         公开访问直链根地址（read / fileExists / 元数据等读取类操作依赖它）
     * - secret_id   密钥ID（随 ops 一起发给服务端鉴权）
     * - secret_key  密钥KEY（同上）
     * - bucket      储存桶名称（同上）
     * 其余自定义键也会随 ops 原样透传，服务端可自行扩展。
     *
     * domain / url 末尾斜杠会被去掉，拼接时统一补 "/";缺失的键按空字符串兜底，
     * 避免旧配置漏键时抛出 undefined array key 错误。
     *
     * @param array $config 磁盘配置
     */
    public function __construct(array $config)
    {
        $this->ops      = $config;
        $this->domain   = rtrim((string) ($config['domain'] ?? ''), '/');
        $this->url      = rtrim((string) ($config['url'] ?? ''), '/');
        $this->prefixer = new PathPrefixer('');
    }

    /**
     * 判断文件是否存在
     *
     * 实现方式：HEAD 请求直链 url + path（不支持 HEAD 的服务器自动回退 GET）：
     * - 2xx          → 存在
     * - 404 / 410    → 不存在
     * - 其他状态码   → 无法判定，抛异常（宁可报错也不给出错误结论）
     * - 网络异常/未配置 url → 抛异常
     *
     * @throws UnableToCheckExistence 无法判定时
     */
    public function fileExists(string $path): bool
    {
        $path = $this->prefixer->prefixPath($path);

        try {
            $response = $this->headRequest($path);
        } catch (Throwable $e) {
            throw UnableToCheckExistence::forLocation($path, $e);
        }

        $status = $response->status();

        if ($status >= 200 && $status < 300) {
            return true;
        }

        if ($status === 404 || $status === 410) {
            return false;
        }

        throw UnableToCheckExistence::forLocation(
            $path,
            new \RuntimeException("意外的 HTTP 状态码 {$status}")
        );
    }

    /**
     * 判断目录是否存在
     *
     * HTTP 图床没有真实目录概念（存储是平面的对象列表），
     * 故恒为 false，与对象存储类适配器语义一致。
     */
    public function directoryExists(string $path): bool
    {
        // HTTP 图床没有真实目录概念，目录存在性恒为 false（与对象存储语义一致）
        return false;
    }

    /**
     * 写入字符串内容（覆盖写）
     *
     * 走上传接口 POST {ops, path, content}，响应校验见 upload()。
     *
     * @param string $path     目标路径
     * @param string $contents 文件内容
     * @param Config $config   Flysystem 配置（本驱动未使用）
     *
     * @throws UnableToWriteFile 未配置 domain / HTTP 非 2xx / 业务 code!=0
     */
    public function write(string $path, string $contents, Config $config): void
    {
        $this->upload($path, $contents);
    }

    /**
     * 从流写入文件内容（覆盖写）
     *
     * 按 Flysystem 契约：
     * - 调用方负责关闭流，本方法只读取不 fclose；
     * - 若流可定位且不在头部，先 rewind 再读取，保证读到完整内容。
     *
     * @param string   $path     目标路径
     * @param resource $contents 流资源
     * @param Config   $config   Flysystem 配置（本驱动未使用）
     *
     * @throws UnableToWriteFile 同 write()
     */
    public function writeStream(string $path, $contents, Config $config): void
    {
        // 流归调用方关闭（Flysystem 契约），这里只读取
        if (ftell($contents) !== 0 && stream_get_meta_data($contents)['seekable']) {
            rewind($contents);
        }

        $this->upload($path, (string) stream_get_contents($contents));
    }

    /**
     * 读取文件内容（走公开直链）
     *
     * GET url + path，要求服务端/CDN 返回 2xx 与文件内容。
     * 不依赖服务端接口，前提是文件可通过直链公开访问。
     *
     * @throws UnableToReadFile 未配置 url / 网络异常 / HTTP 非 2xx
     */
    public function read(string $path): string
    {
        $path = $this->prefixer->prefixPath($path);

        try {
            $response = Http::get($this->remoteUrl($path));
        } catch (Throwable $e) {
            throw UnableToReadFile::fromLocation($path, $e->getMessage());
        }

        if (!$response->successful()) {
            throw UnableToReadFile::fromLocation($path, 'HTTP ' . $response->status());
        }

        return $response->body();
    }

    /**
     * 以流的形式读取文件内容
     *
     * 实际先用 read() 取到完整内容，再写入 php://temp 内存流返回，
     * 保证返回值是真正的 stream 资源（Flysystem 契约要求），
     * 调用方用完负责 fclose。
     *
     * @return resource
     *
     * @throws UnableToReadFile 同 read()，或内存流创建失败
     */
    public function readStream(string $path)
    {
        $contents = $this->read($path);

        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw UnableToReadFile::fromLocation($path, '无法打开内存流');
        }

        fwrite($stream, $contents);
        rewind($stream);

        return $stream;
    }

    /**
     * 删除单个文件（走 action 协议）
     *
     * POST {ops, action: delete, path}；服务端必须支持 action 协议，
     * 未支持或删除失败时抛异常，绝不假装成功。
     *
     * @throws UnableToDeleteFile
     */
    public function delete(string $path): void
    {
        $path = $this->prefixer->prefixPath($path);

        try {
            $this->callAction('delete', ['path' => $path]);
        } catch (Throwable $e) {
            throw UnableToDeleteFile::atLocation($path, $e->getMessage());
        }
    }

    /**
     * 删除目录（走 action 协议）
     *
     * POST {ops, action: delete, path, directory: 1}，
     * 由服务端递归删除该前缀下的内容；服务端未支持时抛异常。
     *
     * @throws UnableToDeleteDirectory
     */
    public function deleteDirectory(string $path): void
    {
        $path = $this->prefixer->prefixPath($path);

        try {
            $this->callAction('delete', ['path' => $path, 'directory' => 1]);
        } catch (Throwable $e) {
            throw UnableToDeleteDirectory::atLocation($path, $e->getMessage());
        }
    }

    /**
     * 创建目录（幂等空操作）
     *
     * 图床是平面存储，没有真实目录语义，目录会随文件写入自然"出现"，
     * 故直接成功返回（与对象存储适配器的 mkdir 行为一致）。
     */
    public function createDirectory(string $path, Config $config): void
    {
        // 图床无目录语义，幂等成功（与对象存储适配器一致）
    }

    /**
     * 设置文件可见性
     *
     * 图床文件恒为公开：设置 public 视为幂等成功；
     * 设置 private 无对应服务能力，抛异常而不是静默忽略。
     *
     * @throws UnableToSetVisibility 请求非 public 可见性时
     */
    public function setVisibility(string $path, string $visibility): void
    {
        if ($visibility === Visibility::PUBLIC) {
            return;
        }

        throw UnableToSetVisibility::atLocation(
            $this->prefixer->prefixPath($path),
            'Web 驱动仅支持 public 可见性'
        );
    }

    /**
     * 读取文件可见性
     *
     * 图床语义下所有文件均公开，恒返回 visibility = public。
     */
    public function visibility(string $path): FileAttributes
    {
        // 图床文件恒为公开
        return new FileAttributes($this->prefixer->prefixPath($path), null, Visibility::PUBLIC);
    }

    /**
     * 读取文件 MIME 类型（走直链 HEAD）
     *
     * 取响应头 Content-Type 并去掉 ";charset=..." 等参数。
     *
     * @throws UnableToRetrieveMetadata 未配置 url / HTTP 非 2xx / 响应头缺失
     */
    public function mimeType(string $path): FileAttributes
    {
        $path = $this->prefixer->prefixPath($path);

        try {
            $response = $this->headRequest($path);
        } catch (Throwable $e) {
            throw UnableToRetrieveMetadata::mimeType($path, $e->getMessage());
        }

        if (!$response->successful()) {
            throw UnableToRetrieveMetadata::mimeType($path, 'HTTP ' . $response->status());
        }

        $mime = $response->header('Content-Type');

        if ($mime === '') {
            throw UnableToRetrieveMetadata::mimeType($path, '响应头缺少 Content-Type');
        }

        // 去掉 charset 等参数
        $mime = trim(explode(';', $mime)[0]);

        return new FileAttributes($path, null, null, null, $mime);
    }

    /**
     * 读取文件最后修改时间（走直链 HEAD）
     *
     * 解析响应头 Last-Modified 为 Unix 时间戳。
     *
     * @throws UnableToRetrieveMetadata 未配置 url / HTTP 非 2xx / 响应头缺失或无法解析
     */
    public function lastModified(string $path): FileAttributes
    {
        $path = $this->prefixer->prefixPath($path);

        try {
            $response = $this->headRequest($path);
        } catch (Throwable $e) {
            throw UnableToRetrieveMetadata::lastModified($path, $e->getMessage());
        }

        if (!$response->successful()) {
            throw UnableToRetrieveMetadata::lastModified($path, 'HTTP ' . $response->status());
        }

        $lastModified = $response->header('Last-Modified');
        $timestamp = $lastModified !== '' ? strtotime($lastModified) : false;

        if ($timestamp === false) {
            throw UnableToRetrieveMetadata::lastModified($path, '响应头缺少或无法解析 Last-Modified');
        }

        return new FileAttributes($path, null, null, $timestamp);
    }

    /**
     * 读取文件大小/字节数（走直链 HEAD）
     *
     * 取响应头 Content-Length。
     *
     * @throws UnableToRetrieveMetadata 未配置 url / HTTP 非 2xx / 响应头缺失
     */
    public function fileSize(string $path): FileAttributes
    {
        $path = $this->prefixer->prefixPath($path);

        try {
            $response = $this->headRequest($path);
        } catch (Throwable $e) {
            throw UnableToRetrieveMetadata::fileSize($path, $e->getMessage());
        }

        if (!$response->successful()) {
            throw UnableToRetrieveMetadata::fileSize($path, 'HTTP ' . $response->status());
        }

        $length = $response->header('Content-Length');

        if ($length === '' || !is_numeric($length)) {
            throw UnableToRetrieveMetadata::fileSize($path, '响应头缺少 Content-Length');
        }

        return new FileAttributes($path, (int) $length);
    }

    /**
     * 列出目录内容（走 action 协议，生成器）
     *
     * POST {ops, action: list, path, deep}，服务端在 data 中返回条目数组：
     * [{path, type: file|dir, size, lastModified, mimeType, visibility}, ...]
     *
     * - 服务端未支持 action 协议 / data 不是数组 → 抛异常（而不是返回空列表）；
     * - 缺少 path 的畸形条目会被跳过；
     * - 目录条目转 DirectoryAttributes，文件条目转 FileAttributes。
     *
     * @return iterable<\League\Flysystem\StorageAttributes>
     *
     * @throws UnableToListContents
     */
    public function listContents(string $path, bool $deep): iterable
    {
        $path = $this->prefixer->prefixPath($path);

        try {
            $items = $this->callAction('list', ['path' => $path, 'deep' => $deep ? 1 : 0]);
        } catch (Throwable $e) {
            throw UnableToListContents::atLocation($path, $deep, $e);
        }

        if (!is_array($items)) {
            throw UnableToListContents::atLocation(
                $path,
                $deep,
                new \RuntimeException('响应 data 不是列表')
            );
        }

        foreach ($items as $item) {
            if (!is_array($item) || !isset($item['path'])) {
                continue;
            }

            $itemPath = (string) $item['path'];
            $type = (string) ($item['type'] ?? 'file');

            if ($type === 'dir' || $type === 'directory') {
                yield new DirectoryAttributes(
                    $itemPath,
                    $item['visibility'] ?? null,
                    isset($item['lastModified']) ? (int) $item['lastModified'] : null
                );

                continue;
            }

            yield new FileAttributes(
                $itemPath,
                isset($item['size']) ? (int) $item['size'] : null,
                $item['visibility'] ?? Visibility::PUBLIC,
                isset($item['lastModified']) ? (int) $item['lastModified'] : null,
                $item['mimeType'] ?? null
            );
        }
    }

    /**
     * 移动/重命名文件（走 action 协议）
     *
     * POST {ops, action: move, path, target}；服务端未支持或失败时抛异常。
     *
     * @throws UnableToMoveFile
     */
    public function move(string $source, string $destination, Config $config): void
    {
        $source = $this->prefixer->prefixPath($source);
        $destination = $this->prefixer->prefixPath($destination);

        try {
            $this->callAction('move', ['path' => $source, 'target' => $destination]);
        } catch (Throwable $e) {
            throw UnableToMoveFile::because($e->getMessage(), $source, $destination);
        }
    }

    /**
     * 复制文件（走 action 协议）
     *
     * POST {ops, action: copy, path, target}；服务端未支持或失败时抛异常。
     *
     * @throws UnableToCopyFile
     */
    public function copy(string $source, string $destination, Config $config): void
    {
        $source = $this->prefixer->prefixPath($source);
        $destination = $this->prefixer->prefixPath($destination);

        try {
            $this->callAction('copy', ['path' => $source, 'target' => $destination]);
        } catch (Throwable $e) {
            throw UnableToCopyFile::because($e->getMessage(), $source, $destination);
        }
    }

    /**
     * 上传文件到接口（POST {ops, path, content}），并校验响应
     *
     * @throws UnableToWriteFile
     */
    public function upload(string $path, string $contents): void
    {
        if ($this->domain === '') {
            throw UnableToWriteFile::atLocation($path, '未配置上传接口 domain');
        }

        $data = [
            'ops'     => $this->ops,
            'path'    => $path,
            'content' => $contents,
        ];

        try {
            $response = Http::post($this->domain, $data);
        } catch (Throwable $e) {
            throw UnableToWriteFile::atLocation($path, $e->getMessage());
        }

        if (!$response->successful()) {
            $snippet = substr($response->body(), 0, 200);
            throw UnableToWriteFile::atLocation($path, 'HTTP ' . $response->status() . ' ' . $snippet);
        }

        // 兼容约定响应 {code:0,msg,data}：code!=0 视为业务失败；
        // 服务端若返回非约定 JSON（如 HTML），按 HTTP 2xx 视为成功，保持向后兼容
        $body = $response->array();

        if (is_array($body) && array_key_exists('code', $body) && (int) $body['code'] !== 0) {
            $message = (string) ($body['msg'] ?? 'unknown error');
            throw UnableToWriteFile::atLocation($path, $message);
        }
    }

    /**
     * 调用操作类接口（POST {ops, action, ...}），返回响应中的 data
     *
     * 服务端必须支持 action 协议；未支持时抛出异常（由调用方包装成 UnableTo*）
     *
     * @throws \RuntimeException
     */
    private function callAction(string $action, array $params): mixed
    {
        if ($this->domain === '') {
            throw new \RuntimeException('未配置操作接口 domain');
        }

        $data = array_merge(['ops' => $this->ops, 'action' => $action], $params);

        $response = Http::post($this->domain, $data);

        if (!$response->successful()) {
            throw new \RuntimeException('HTTP ' . $response->status());
        }

        $body = $response->array();

        if (!is_array($body) || !array_key_exists('code', $body)) {
            $snippet = substr($response->body(), 0, 200);
            throw new \RuntimeException('服务端未支持 action 协议或响应格式不符：' . $snippet);
        }

        if ((int) $body['code'] !== 0) {
            throw new \RuntimeException((string) ($body['msg'] ?? 'unknown error'));
        }

        return $body['data'] ?? [];
    }

    /**
     * 访问直链（url + path）
     *
     * @throws \RuntimeException 未配置 url
     */
    private function remoteUrl(string $path): string
    {
        if ($this->url === '') {
            throw new \RuntimeException('未配置访问直链 url，无法读取文件');
        }

        return $this->url . '/' . ltrim($path, '/');
    }

    /**
     * HEAD 请求直链；部分静态服务器不支持 HEAD 时回退 GET
     *
     * @throws Throwable
     */
    private function headRequest(string $path): \yzh52521\EasyHttp\Response
    {
        $url = $this->remoteUrl($path);

        $response = Http::head($url);

        if (in_array($response->status(), [405, 501], true)) {
            $response = Http::get($url);
        }

        return $response;
    }
}
