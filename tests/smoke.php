<?php

/**
 * WebAdapter 冒烟测试（需先启动：php -S 127.0.0.1:8099 tests/router.php）
 *
 * 验证：
 * 1. write / writeStream 真实落盘（服务端收到并存储）
 * 2. read / readStream 走直链读回
 * 3. fileExists / fileSize / mimeType / lastModified 走 HEAD
 * 4. 上传失败（服务端返回 code!=0）抛 UnableToWriteFile
 * 5. delete / list / move / copy 在服务端不支持时抛 UnableTo* 异常（不假成功）
 * 6. writeStream 不关闭调用方的流
 * 7. visibility 恒 public、setVisibility(private) 抛异常
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use hulang\web\WebAdapter;
use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToListContents;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToSetVisibility;
use League\Flysystem\UnableToWriteFile;
use League\Flysystem\Visibility;

$pass = 0;
$fail = 0;

function ok(string $name, bool $cond, string $extra = ''): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "[PASS] {$name}\n";
    } else {
        $fail++;
        echo "[FAIL] {$name} {$extra}\n";
    }
}

function throws(string $name, callable $fn, string $exceptionClass): void
{
    try {
        $fn();
        ok($name, false, "(未抛出 {$exceptionClass})");
    } catch (Throwable $e) {
        ok($name, $e instanceof $exceptionClass, '(实际抛出 ' . get_class($e) . ': ' . $e->getMessage() . ')');
    }
}

$config = [
    'driver'     => 'web',
    'domain'     => 'http://127.0.0.1:8099',
    'url'        => 'http://127.0.0.1:8099/files',
    'secret_id'  => 'test-id',
    'secret_key' => 'test-key',
    'bucket'     => 'file',
];

$fs = new Filesystem(new WebAdapter($config));
$storage = __DIR__ . '/storage';

// 清理旧数据
if (is_dir($storage)) {
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($storage, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
}

// 1. write 落盘
$text = 'hello 世界 ' . random_int(1000, 9999);
$fs->write('a/hello.txt', $text);
ok('write 落盘', is_file($storage . '/a/hello.txt') && file_get_contents($storage . '/a/hello.txt') === $text);

// 2. fileExists
ok('fileExists=true', $fs->fileExists('a/hello.txt') === true);
ok('fileExists=false(不存在)', $fs->fileExists('a/nope.txt') === false);

// 3. read
ok('read 直链读回', $fs->read('a/hello.txt') === $text);

// 4. readStream 返回真 resource
$stream = $fs->readStream('a/hello.txt');
ok('readStream 是 resource', is_resource($stream));
ok('readStream 内容一致', is_resource($stream) && stream_get_contents($stream) === $text);
if (is_resource($stream)) {
    fclose($stream);
}

// 5. 元数据
ok('fileSize', $fs->fileSize('a/hello.txt') === strlen($text));
ok('mimeType', str_contains($fs->mimeType('a/hello.txt'), 'text/plain'), $fs->mimeType('a/hello.txt'));
ok('lastModified', $fs->lastModified('a/hello.txt') > 0);

// 6. writeStream 不关调用方的流
$ext = fopen('php://temp', 'r+');
fwrite($ext, 'stream-content-42');
$fs->writeStream('a/s.txt', $ext);
ok('writeStream 内容落盘', file_get_contents($storage . '/a/s.txt') === 'stream-content-42');
ok('writeStream 不关闭外部流', is_resource($ext));
if (is_resource($ext)) {
    rewind($ext);
    ok('writeStream 后外部流可重读', stream_get_contents($ext) === 'stream-content-42');
    fclose($ext);
}

// 7. 读不存在的文件 → UnableToReadFile
throws('read 不存在抛 UnableToReadFile', fn () => $fs->read('a/gone.txt'), UnableToReadFile::class);

// 8. 服务端不支持 action → 全部抛异常，不假成功
throws('delete 抛 UnableToDeleteFile', fn () => $fs->delete('a/hello.txt'), UnableToDeleteFile::class);
ok('delete 失败后文件仍在', is_file($storage . '/a/hello.txt'));

throws('listContents 抛 UnableToListContents', fn () => iterator_to_array($fs->listContents('a')), UnableToListContents::class);
throws('move 抛 UnableToMoveFile', fn () => $fs->move('a/hello.txt', 'a/moved.txt'), UnableToMoveFile::class);

// 9. 可见性
ok('visibility=public', $fs->visibility('a/hello.txt') === Visibility::PUBLIC);
throws('setVisibility(private) 抛异常', fn () => $fs->setVisibility('a/hello.txt', 'private'), UnableToSetVisibility::class);
$fs->setVisibility('a/hello.txt', Visibility::PUBLIC);
ok('setVisibility(public) 幂等成功', true);

// 10. 目录语义
ok('directoryExists=false(HTTP 无目录)', $fs->directoryExists('a') === false);
$fs->createDirectory('whatever/dir');
ok('createDirectory 幂等成功', true);

// 11. 上传接口不可达 → UnableToWriteFile
$bad = new Filesystem(new WebAdapter(array_merge($config, ['domain' => 'http://127.0.0.1:1', 'url' => ''])));
throws('domain 不可达抛 UnableToWriteFile', fn () => $bad->write('x.txt', 'x'), UnableToWriteFile::class);
throws('无 url 读文件抛 UnableToReadFile', fn () => $bad->read('x.txt'), UnableToReadFile::class);

echo "\n==== 结果：{$pass} 通过，{$fail} 失败 ====\n";
exit($fail === 0 ? 0 : 1);
