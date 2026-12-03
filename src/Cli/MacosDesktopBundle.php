<?php

declare(strict_types=1);

namespace RC\Cli;

use RC\Config;
use RuntimeException;
use ZipArchive;

final class MacosDesktopBundle
{
    public const NAME = 'rcmaker-desktop.app';
    private const EXECUTABLE = 'rcmaker-desktop';
    private const MARKER = '<key>RCMakerPortableDesktop</key><true/>';

    /** Resolve the portable directory before the application reads .env or its configuration. */
    public static function bootstrap(): string
    {
        return <<<'PHP'
            (static function (): void {
                $directory = dirname(micro_get_self_filename());
                if (basename($directory) === 'MacOS'
                    && basename(dirname($directory)) === 'Contents'
                    && str_ends_with(strtolower(dirname($directory, 2)), '.app')) {
                    $directory = dirname($directory, 3);
                }
                if (!chdir($directory)) {
                    error_log('Cannot enter the Desktop application directory: ' . $directory);
                    exit(1);
                }
                define('RCMAKER_MACOS_DESKTOP_PATH', $directory);
            })();
            PHP . "\n";
    }

    /** Only replace bundles previously produced by this builder. */
    public static function canReplace(string $path): bool
    {
        $path = OutputBatch::target($path, true);
        $contents = $path . '/Contents';
        $plist = $contents . '/Info.plist';
        if (Filesystem::isLinkPath($contents) || Filesystem::isLinkPath($plist) || !is_file($plist)) {
            return false;
        }
        $data = file_get_contents($plist, false, null, 0, 16384);
        return is_string($data) && str_contains($data, self::MARKER);
    }

    public static function write(string $path, string $binary, string $projectPath, string $title): void
    {
        $contents = $path . '/Contents';
        Filesystem::mkdir($contents . '/MacOS');
        $executable = $contents . '/MacOS/' . self::EXECUTABLE;
        if (!copy($binary, $executable) || !chmod($executable, 0755)) {
            throw new RuntimeException('Cannot prepare the macOS Desktop executable.');
        }

        $name = htmlspecialchars($title, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8');
        $manifest = $projectPath . '/composer.json';
        $package = is_file($manifest) ? json_decode((string) file_get_contents($manifest), true) : [];
        $projectName = is_string($package['name'] ?? null) ? $package['name'] : basename($projectPath);
        $identifier = 'com.runchance.rcmaker.desktop.' . substr(hash('sha256', $projectName), 0, 24);
        $entry = self::EXECUTABLE;
        $marker = self::MARKER;
        $plist = <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
            <plist version="1.0">
            <dict>
                <key>CFBundleName</key><string>{$name}</string>
                <key>CFBundleDisplayName</key><string>{$name}</string>
                <key>CFBundleIdentifier</key><string>{$identifier}</string>
                <key>CFBundleExecutable</key><string>{$entry}</string>
                <key>CFBundlePackageType</key><string>APPL</string>
                <key>CFBundleVersion</key><string>1</string>
                {$marker}
            </dict>
            </plist>
            XML;
        if (file_put_contents($contents . '/Info.plist', $plist) !== strlen($plist)) {
            throw new RuntimeException('Cannot write the macOS Desktop Info.plist.');
        }
        self::writeIcon($contents, $projectPath);
    }

    /** Install the configured desktop icon before the bundle resources are sealed. */
    private static function writeIcon(string $contents, string $projectPath): void
    {
        $icon = Config::get('desktop', 'icon');
        if ($icon === null || $icon === '') {
            return;
        }
        if (!is_string($icon)) {
            throw new RuntimeException('desktop.icon must be a path to a PNG or ICNS image.');
        }
        $source = Filesystem::isAbsolute($icon)
            ? $icon
            : $projectPath . '/' . ltrim($icon, '/\\');
        if (is_link($source) || !is_file($source)) {
            throw new RuntimeException('macOS desktop icon must be an existing regular file: ' . $source);
        }
        $bytes = @file_get_contents($source);
        if (!is_string($bytes) || strlen($bytes) < 16 || strlen($bytes) > 33554432) {
            throw new RuntimeException('Cannot read macOS desktop icon (maximum 32 MiB): ' . $source);
        }
        $extension = strtolower(pathinfo($source, PATHINFO_EXTENSION));
        if ($extension === 'icns') {
            if (substr($bytes, 0, 4) !== 'icns' || unpack('N', substr($bytes, 4, 4))[1] !== strlen($bytes)) {
                throw new RuntimeException('Invalid ICNS desktop icon header: ' . $source);
            }
            $cursor = 8;
            while ($cursor < strlen($bytes)) {
                if ($cursor + 8 > strlen($bytes)) {
                    throw new RuntimeException('Truncated ICNS element: ' . $source);
                }
                $length = unpack('N', substr($bytes, $cursor + 4, 4))[1];
                if ($length < 8 || $length > strlen($bytes) - $cursor) {
                    throw new RuntimeException('Invalid ICNS element size: ' . $source);
                }
                $cursor += $length;
            }
        } elseif ($extension === 'png') {
            if (substr($bytes, 0, 8) !== "\x89PNG\r\n\x1a\n"
                || substr($bytes, 12, 4) !== 'IHDR') {
                throw new RuntimeException('Invalid PNG desktop icon: ' . $source);
            }
            $position = 8;
            $hasPixels = false;
            $hasEnd = false;
            while ($position < strlen($bytes)) {
                if ($position + 12 > strlen($bytes)) {
                    throw new RuntimeException('Truncated PNG icon chunk: ' . $source);
                }
                $size = unpack('N', substr($bytes, $position, 4))[1];
                if ($size > strlen($bytes) - $position - 12) {
                    throw new RuntimeException('PNG icon chunk exceeds file boundary: ' . $source);
                }
                $type = substr($bytes, $position + 4, 4);
                $data = substr($bytes, $position + 8, $size);
                $crc = substr($bytes, $position + 8 + $size, 4);
                if (!hash_equals($crc, pack('N', crc32($type . $data)))) {
                    throw new RuntimeException('PNG icon chunk CRC mismatch: ' . $source);
                }
                if ($position === 8 && ($type !== 'IHDR' || $size !== 13)) {
                    throw new RuntimeException('Invalid PNG icon IHDR chunk: ' . $source);
                }
                if ($type === 'IDAT') {
                    $hasPixels = true;
                }
                $position += 12 + $size;
                if ($type === 'IEND') {
                    if ($size !== 0 || $position !== strlen($bytes)) {
                        throw new RuntimeException('Invalid PNG icon end chunk: ' . $source);
                    }
                    $hasEnd = true;
                    break;
                }
            }
            if (!$hasPixels || !$hasEnd) {
                throw new RuntimeException('PNG icon requires IDAT pixels and IEND: ' . $source);
            }
            $dimensions = unpack('Nwidth/Nheight', substr($bytes, 16, 8));
            $width = $dimensions['width'];
            if ($width !== $dimensions['height'] || !in_array($width, [16, 32, 64, 128, 256, 512, 1024], true)) {
                throw new RuntimeException('PNG desktop icon must be square, 16/32/64/128/256/512/1024 pixels: ' . $source);
            }
            $type = match ($width) {
                16 => 'icp4', 32 => 'icp5', 64 => 'icp6',
                128 => 'ic07', 256 => 'ic08', 512 => 'ic09', 1024 => 'ic10',
            };
            $chunk = $type . pack('N', 8 + strlen($bytes)) . $bytes;
            $bytes = 'icns' . pack('N', 8 + strlen($chunk)) . $chunk;
        } else {
            throw new RuntimeException('macOS desktop icon must have .icns or .png extension: ' . $source);
        }
        $resources = $contents . '/Resources';
        Filesystem::mkdir($resources);
        $target = $resources . '/rcmaker.icns';
        if (@file_put_contents($target, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Cannot write macOS desktop icon: ' . $target);
        }
        $plist = $contents . '/Info.plist';
        $xml = @file_get_contents($plist);
        if (!is_string($xml) || !str_contains($xml, '</dict>')) {
            throw new RuntimeException('Cannot update Info.plist with CFBundleIconFile.');
        }
        $updated = preg_replace('~</dict>~', '<key>CFBundleIconFile</key><string>rcmaker.icns</string></dict>', $xml, 1);
        if (!is_string($updated) || @file_put_contents($plist, $updated) !== strlen($updated)) {
            throw new RuntimeException('Cannot set CFBundleIconFile in Info.plist.');
        }
    }

    /** Archive the complete signed bundle, including directory and symbolic link metadata. */
    public static function archive(string $bundle, string $target): void
    {
        if (Filesystem::isLinkPath($bundle) || !is_dir($bundle) || !is_file($bundle . '/Contents/Info.plist')) {
            throw new RuntimeException('Cannot archive invalid macOS desktop bundle: ' . $bundle);
        }
        $zip = new ZipArchive();
        if ($zip->open($target, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new RuntimeException('Cannot create the macOS Desktop ZIP.');
        }
        try {
            self::archiveDirectory($zip, $bundle, '', $bundle);
        } catch (\Throwable $error) {
            $zip->close();
            throw $error;
        }
        if (!$zip->close()) {
            throw new RuntimeException('Cannot finish the macOS Desktop ZIP.');
        }
        $verify = new ZipArchive();
        if ($verify->open($target, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Cannot reopen macOS Desktop ZIP for verification: ' . $target);
        }
        try {
            if ($verify->locateName(self::NAME . '/Contents/Info.plist') === false
                || $verify->locateName(self::NAME . '/Contents/MacOS/' . self::EXECUTABLE) === false
                || $verify->locateName(self::NAME . '/Contents/_CodeSignature/CodeResources') === false) {
                throw new RuntimeException('macOS desktop ZIP is missing required signed application files.');
            }
            for ($i = 0; $i < $verify->numFiles; $i++) {
                $name = $verify->getNameIndex($i);
                if ($name === false || !$verify->getExternalAttributesIndex($i, $os, $attrs)
                    || $os !== ZipArchive::OPSYS_UNIX || (($attrs >> 16) & 0170000) === 0) {
                    throw new RuntimeException('ZIP entry has missing Unix mode: ' . (string) $name);
                }
            }
        } finally {
            $verify->close();
        }
    }

    private static function archiveDirectory(ZipArchive $zip, string $bundle, string $relative, string $root): void
    {
        $path = $relative === '' ? $bundle : $bundle . '/' . $relative;
        $name = self::NAME . '/' . ($relative === '' ? '' : $relative . '/');
        if (!$zip->addEmptyDir($name)
            || !$zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0040755 << 16)) {
            throw new RuntimeException('Cannot archive macOS desktop directory: ' . $name);
        }
        $entries = @scandir($path, SCANDIR_SORT_ASCENDING);
        if (!is_array($entries)) {
            throw new RuntimeException('Cannot read macOS desktop directory: ' . $path);
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $rel = $relative === '' ? $entry : $relative . '/' . $entry;
            $file = $bundle . '/' . $rel;
            $zipName = self::NAME . '/' . $rel;
            if (Filesystem::isLinkPath($file)) {
                $link = @readlink($file);
                $resolved = realpath($file);
                if (!is_string($link) || $link === '' || str_starts_with($link, '/')
                    || preg_match('~^[a-zA-Z]:[\\\\/]~', $link)
                    || $resolved === false || !self::inside($resolved, $root)) {
                    throw new RuntimeException('Invalid or external macOS bundle symlink: ' . $file);
                }
                if (!$zip->addFromString($zipName, $link)
                    || !$zip->setExternalAttributesName($zipName, ZipArchive::OPSYS_UNIX, 0120777 << 16)) {
                    throw new RuntimeException('Cannot archive macOS desktop symlink: ' . $zipName);
                }
            } elseif (is_dir($file)) {
                self::archiveDirectory($zip, $bundle, $rel, $root);
            } elseif (is_file($file)) {
                $isMacho = $rel === 'Contents/MacOS/' . self::EXECUTABLE || self::isMachO($file);
                $permission = $isMacho || ((@fileperms($file) ?: 0) & 0111) !== 0 ? 0100755 : 0100644;
                if (!$zip->addFile($file, $zipName)
                    || !$zip->setExternalAttributesName($zipName, ZipArchive::OPSYS_UNIX, $permission << 16)) {
                    throw new RuntimeException('Cannot archive macOS desktop file: ' . $zipName);
                }
            } else {
                throw new RuntimeException('Unsupported macOS desktop bundle entry: ' . $file);
            }
        }
    }

    private static function isMachO(string $path): bool
    {
        $handle = @fopen($path, 'rb');
        if (!is_resource($handle)) {
            throw new RuntimeException('Cannot inspect macOS desktop file: ' . $path);
        }
        try {
            $magic = fread($handle, 4);
        } finally {
            fclose($handle);
        }
        return is_string($magic) && in_array(bin2hex($magic), [
            'feedface', 'cefaedfe', 'feedfacf', 'cffaedfe',
            'cafebabe', 'bebafeca', 'cafebabf', 'bfbafeca',
        ], true);
    }

    private static function inside(string $path, string $root): bool
    {
        $path = str_replace('\\', '/', $path);
        $root = rtrim(str_replace('\\', '/', $root), '/');
        if (PHP_OS_FAMILY === 'Windows') {
            $path = strtolower($path);
            $root = strtolower($root);
        }
        return $path === $root || str_starts_with($path, $root . '/');
    }
}
