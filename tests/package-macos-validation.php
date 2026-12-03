<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Cli/MacAppSigner.php';

use RC\Cli\MacosMicro;
use RC\Cli\MachOCodeSign;

$reportPath = realpath($argv[1] ?? '') ?: '';
$output = $argv[2] ?? '';
if ($reportPath === '' || !is_file($reportPath) || $output === '' || file_exists($output) || is_link($output)) {
    throw new RuntimeException('Usage: php tests/package-macos-validation.php <successful-report.json> <new-output.zip>');
}
$report = json_decode(file_get_contents($reportPath), true, 512, JSON_THROW_ON_ERROR);
if (($report['status'] ?? null) !== 'offline_checks_passed' || count($report['outputs'] ?? []) !== 6) {
    throw new RuntimeException('Package the complete successful six-case integration report.');
}
$base = dirname($reportPath);
$fixture = dirname($base);
$script = __DIR__ . '/macos-native-validation.php';
$work = $base . '/.validation-package-' . bin2hex(random_bytes(8));
if (!mkdir($work, 0700)) { throw new RuntimeException('Cannot create validation package staging directory.'); }
$runner = $work . '/validate-macos.bin';
$temporaryZip = $work . '/validation.zip';
$zip = new ZipArchive();
$opened = false;
try {
    MacosMicro::combine([
        'x86_64' => $fixture . '/build/php8.6-micro-macos-origin-x86_64.sfx',
        'aarch64' => $fixture . '/build/php8.6-micro-macos-origin-aarch64.sfx',
    ], $script, $runner, '', ['identifier' => 'com.runchance.rcmaker.validation']);
    MachOCodeSign::verify($runner);
    if ($zip->open($temporaryZip, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
        throw new RuntimeException('Cannot create the validation ZIP.');
    }
    $opened = true;
    $entries = 0;
    $add = static function (string $path, string $name, bool $executable = false) use ($zip, &$entries): void {
        if (!is_file($path) || is_link($path) || !$zip->addFile($path, $name)
            || !$zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, ($executable ? 0100755 : 0100644) << 16)) {
            throw new RuntimeException('Cannot archive validation input: ' . $name);
        }
        ++$entries;
    };
    $add($script, 'macos-native-validation.php');
    $add($runner, 'validate-macos.bin', true);
    $add($reportPath, 'data/report.json');
    if (is_file($base . '/independent-audit.json')) {
        $add($base . '/independent-audit.json', 'data/independent-audit.json');
    }
    foreach ($report['outputs'] as $name => $expected) {
        if (preg_match('/^[a-z0-9_-]+$/D', $name) !== 1) { throw new RuntimeException('Invalid case name.'); }
        $directory = $base . '/results/' . $name;
        $binary = $directory . '/rcmaker.bin';
        if (!hash_equals($expected['sha256'], hash_file('sha256', $binary))) {
            throw new RuntimeException('Test executable changed after verification: ' . $name);
        }
        $add($binary, 'data/results/' . $name . '/rcmaker.bin', true);
        if (isset($expected['app'])) {
            $add($directory . '/rcmaker-desktop.app.zip', 'data/results/' . $name . '/rcmaker-desktop.app.zip');
        }
    }
    $launcher = <<<'SH'
#!/bin/sh
set -eu
rcmaker_validation_dir=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
cd "$rcmaker_validation_dir"
if command -v php >/dev/null 2>&1 && php -r 'exit(PHP_VERSION_ID >= 80500 && extension_loaded("zip") ? 0 : 1);' >/dev/null 2>&1; then
    exec php ./macos-native-validation.php ./data/report.json
fi
exec ./validate-macos.bin ./data/report.json
SH;
    $readme = <<<'MD'
# macOS 签名与启动验收

在 Mac 上将整个 ZIP 解压到可写目录，在该目录打开终端并运行

```sh
sh run.command
```

启动脚本优先使用已安装且启用 Zip 的 PHP，也可自动使用包内的 PHP 8.6 Universal 验收程序。包内同时提供 PHP 源码，可直接执行

```sh
php macos-native-validation.php data/report.json
```

验收会执行 Apple 严格签名检查、运行 SFX，并启动两组桌面测试应用。脚本检查窗口创建记录和进程身份，随后关闭本次创建的测试进程。报告会记录系统版本、可运行的架构及未执行项目的原因。

结束后请回传 `data/native-validation.json`。若在生成报告前失败，请回传终端中的完整错误信息。实机验收结论以目标 Mac 的报告为准。

框架中的签名实现完全使用 PHP。此验收脚本调用系统签名工具执行独立验证。
MD;
    foreach (['run.command' => [$launcher, 0100755], 'README.md' => [$readme, 0100644]] as $name => [$bytes, $mode]) {
        if (!$zip->addFromString($name, str_replace("\r\n", "\n", $bytes) . "\n")
            || !$zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, $mode << 16)) {
            throw new RuntimeException('Cannot add validation instructions: ' . $name);
        }
        ++$entries;
    }
    if (!$zip->close()) { throw new RuntimeException('Cannot finish validation ZIP.'); }
    $opened = false;
    if ($zip->open($temporaryZip, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
        throw new RuntimeException('Validation ZIP consistency check failed.');
    }
    $opened = true;
    if ($zip->numFiles !== $entries) { throw new RuntimeException('Validation ZIP lost an entry.'); }
    $zip->close();
    $opened = false;
    if (file_exists($output) || !rename($temporaryZip, $output)) {
        throw new RuntimeException('Cannot publish validation ZIP.');
    }
    echo json_encode(['status' => 'packaged', 'path' => $output, 'entries' => $entries,
        'bytes' => filesize($output), 'sha256' => hash_file('sha256', $output)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
} finally {
    if ($opened) { $zip->close(); }
    foreach ([$runner, $temporaryZip] as $file) { if (is_file($file)) { unlink($file); } }
    rmdir($work);
}
