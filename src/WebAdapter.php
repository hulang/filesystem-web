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

    public function __construct(array $config)
    {
        $this->ops      = $config;
        $this->domain   = rtrim((string) ($config['domain'] ?? ''), '/');
        $this->url      = rtrim((string) ($config['url'] ?? ''), '/');
        $this->prefixer = new PathPrefixer('');
    }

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

    public function directoryExists(string $path): bool
    {
        // HTTP 图床没有真实目录概念，目录存在性恒为 false（与对象存储语义一致）
        return false;
    }

    public function write(string $path, string $contents, Config $config): void
    {
        $this->upload($path, $contents);
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        // 流归调用方关闭（Flysystem 契约），这里只读取
        if (ftell($contents) !== 0 && stream_get_meta_data($contents)['seekable']) {
            rewind($contents);
        }

        $this->upload($path, (string) stream_get_contents($contents));
    }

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

    public function delete(string $path): void
    {
        $path = $this->prefixer->prefixPath($path);

        try {
            $this->callAction('delete', ['path' => $path]);
        } catch (Throwable $e) {
            throw UnableToDeleteFile::atLocation($path, $e->getMessage());
        }
    }

    public function deleteDirectory(string $path): void
    {
        $path = $this->prefixer->prefixPath($path);

        try {
            $this->callAction('delete', ['path' => $path, 'directory' => 1]);
        } catch (Throwable $e) {
            throw UnableToDeleteDirectory::atLocation($path, $e->getMessage());
        }
    }

    public function createDirectory(string $path, Config $config): void
    {
        // 图床无目录语义，幂等成功（与对象存储适配器一致）
    }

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

    public function visibility(string $path): FileAttributes
    {
        // 图床文件恒为公开
        return new FileAttributes($this->prefixer->prefixPath($path), null, Visibility::PUBLIC);
    }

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
