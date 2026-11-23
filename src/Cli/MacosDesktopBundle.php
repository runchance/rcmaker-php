<?php

declare(strict_types=1);

namespace RC\Cli;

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
    }

    /** Record Unix executable permissions when transferring a bundle built on Windows. */
    public static function archive(string $bundle, string $target): void
    {
        $zip = new ZipArchive();
        if ($zip->open($target, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new RuntimeException('Cannot create the macOS Desktop ZIP.');
        }
        try {
            foreach (['Contents/Info.plist' => 0100644, 'Contents/MacOS/' . self::EXECUTABLE => 0100755] as $file => $mode) {
                $entry = self::NAME . '/' . $file;
                if (!$zip->addFile($bundle . '/' . $file, $entry)
                    || !$zip->setExternalAttributesName($entry, ZipArchive::OPSYS_UNIX, $mode << 16)) {
                    throw new RuntimeException('Cannot add a file to the macOS Desktop ZIP: ' . $entry);
                }
            }
        } catch (\Throwable $error) {
            $zip->close();
            throw $error;
        }
        if (!$zip->close()) {
            throw new RuntimeException('Cannot finish the macOS Desktop ZIP.');
        }
    }
}
