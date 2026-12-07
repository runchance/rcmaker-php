<?php

declare(strict_types=1);

namespace RC\Cli;

use Phar;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/CustomIni.php';
require_once __DIR__ . '/EncryptionSources.php';
require_once __DIR__ . '/LegacyFontAssets.php';
require_once __DIR__ . '/BuildStaticAssets.php';
require_once __DIR__ . '/BuildComponents.php';
require_once __DIR__ . '/BuildConfiguration.php';
require_once __DIR__ . '/DesktopPackage.php';
require_once __DIR__ . '/DesktopIcon.php';
require_once __DIR__ . '/MacosDesktopBundle.php';
require_once __DIR__ . '/MacosMicro.php';
require_once __DIR__ . '/MacAppSigner.php';
require_once __DIR__ . '/OutputBatch.php';

final class BuildBinary
{
    private const DEFAULT_EXCLUDE_PREFIXES = [
        '/.agents',
        '/.claude',
        '/.codex',
        '/.continue',
        '/.cursor',
        '/.gemini',
        '/.github',
        '/.idea',
        '/.roo',
        '/.setting',
        '/.tmp',
        '/.vscode',
        '/agent',
        '/build',
        '/coverage',
        '/data',
        '/node_modules',
        '/official',
        '/php',
        '/php.exe',
        '/composer',
        '/composer.phar',
        '/rcmaker-ai-devkit.zip',
        '/runtime',
        '/rcmaker.db',
        '/rcmaker.db-wal',
        '/rcmaker.db-shm',
        '/rcmaker.db-journal',
        '/scripts',
        '/test',
        '/tests',
        '/tools',
        '/vendor-bin',
        '/vendor/runchance/rcmaker-framework/data',
        '/config/desktop_build.php',
        '/config/desktop_icon.png',
        '/config/desktop_icon.icns',
        '/config/desktop_icon.ico',
        '/config/static_assets_build.php',
        '/config/build.conf',
    ];

    private const DEFAULT_EXCLUDE_DIRECTORY_NAMES = [
        '.agents',
        '.claude',
        '.codex',
        '.continue',
        '.cursor',
        '.gemini',
        '.git',
        '.github',
        '.hg',
        '.idea',
        '.roo',
        '.setting',
        '.svn',
        '.vscode',
        'node_modules',
        'vendor-bin',
    ];

    private const DEFAULT_EXCLUDE_VENDOR_DIRECTORY_NAMES = [
        'benchmark',
        'benchmarks',
        'doc',
        'docs',
        'example',
        'examples',
        'test',
        'tests',
    ];

    private const DEFAULT_EXCLUDE_FILE_NAMES = [
        'windows.bat',
        '.env',
        '.editorconfig',
        '.env.example',
        '.gitattributes',
        '.gitignore',
        '.gitmodules',
        '.git-credentials',
        '.netrc',
        '.npmrc',
        '.pypirc',
        'auth.json',
        'bun.lock',
        'bun.lockb',
        'composer.json',
        'composer.lock',
        'compose.yaml',
        'compose.yml',
        'docker-compose.yaml',
        'docker-compose.yml',
        'dockerfile',
        'jsconfig.json',
        'makefile',
        'package-lock.json',
        'package.json',
        'phpstan.neon',
        'phpstan.neon.dist',
        'phpunit.xml',
        'phpunit.xml.dist',
        'pnpm-lock.yaml',
        'psalm.xml',
        'rector.php',
        'tsconfig.json',
        'windows.bat',
        'windows.php',
        'yarn.lock',
    ];

    private const DEFAULT_EXCLUDE_EXTENSIONS = [
        'map',
        'markdown',
        'md',
        'rst',
    ];

    private static array $activeOutputs = [];

    /** Build privately and publish one complete executable; failures before publication retain the old program. */
    public static function execute(string $rootPath, #[\SensitiveParameter] array $options, ?callable $output = null): array
    {
        $rootPath = Filesystem::resolvePath($rootPath);
        if (!is_dir($rootPath)) {
            throw new RuntimeException('Project root does not exist: ' . $rootPath);
        }
        if (!class_exists(Phar::class)) {
            throw new RuntimeException("The host PHP must have the 'phar' extension enabled.");
        }
        if (filter_var(ini_get('phar.readonly'), FILTER_VALIDATE_BOOL)) {
            throw new RuntimeException("Binary build requires phar.readonly=0.");
        }

        $version = ArtifactRepository::normalizePhpVersion((string)($options['with-php'] ?? ArtifactRepository::DEFAULT_PHP_VERSION));
        $platform = ArtifactRepository::normalizePlatform((string)($options['platform'] ?? 'auto'));
        $arch = ArtifactRepository::normalizeArch((string)($options['arch'] ?? 'auto'));
        ArtifactRepository::assertTarget($platform, $arch);
        $mode = strtolower(trim((string)($options['mode'] ?? 'cli')));
        if (!in_array($mode, ['cli', 'desktop'], true)) {
            throw new RuntimeException('Binary mode must be cli or desktop.');
        }
        $desktop = $mode === 'desktop' ? DesktopPackage::select($rootPath, $options['desktop-app'] ?? null) : null;
        $desktopIcon = null;
        $desktopIconBytes = null;
        $desktopIconFile = null;
        if ($desktop !== null && in_array($platform, ['linux', 'macos'], true)) {
            $desktopIcon = $options['desktop-icon'] ?? \RC\Config::get('desktop', 'icon') ?? '';
            if (!is_string($desktopIcon)) {
                throw new RuntimeException('desktop-icon must be an image path or null.');
            }
            $iconSource = DesktopIcon::resolve($desktopIcon, $rootPath);
            $desktopIconBytes = $platform === 'macos'
                ? DesktopIcon::toIcns($iconSource)
                : DesktopIcon::toPng($iconSource);
            $desktopIconFile = $platform === 'macos' ? 'config/desktop_icon.icns' : 'config/desktop_icon.png';
        } elseif ($desktop !== null && $platform === 'windows'
            && in_array(\RC\Config::get('desktop', 'icon'), [null, ''], true)) {
            $desktopIconBytes = DesktopIcon::toIco(DesktopIcon::resolve(null, $rootPath));
            $desktopIconFile = 'config/desktop_icon.ico';
        }
        $encrypt = (bool)($options['encrypt'] ?? false);
        $componentProfile = $options['component-profile'] ?? null;
        if ($componentProfile !== null && !is_array($componentProfile)) {
            throw new RuntimeException('component-profile must be a selection array.');
        }
        $componentPlan = BuildComponents::plan($rootPath, $componentProfile);

        $customIni = self::resolveCustomIni((string)($options['custom-ini'] ?? ''), $rootPath);
        $excludePaths = Filesystem::parseExcludePaths((string)($options['exclude-files'] ?? ''));
        $buildDir = $rootPath . DIRECTORY_SEPARATOR . 'build';
        $binaryName = ($mode === 'desktop' ? 'rcmaker-desktop' : 'rcmaker') . ($platform === 'windows' ? '.exe' : '.bin');
        $entryFile = 'index.php';
        $repository = new ArtifactRepository($output, removeLockFiles: true);

        if (Filesystem::isLinkPath($buildDir)) {
            throw new RuntimeException('Build directory must not be a symbolic link or junction.');
        }
        Filesystem::mkdir($buildDir);
        $buildDir = Filesystem::resolvePath($buildDir);
        $binaryPath = Filesystem::fileTarget($buildDir . DIRECTORY_SEPARATOR . $binaryName);
        $bundlePath = $desktop !== null && $platform === 'macos' ? $buildDir . '/' . MacosDesktopBundle::NAME : null;
        $bundleZipPath = $bundlePath !== null && PHP_OS_FAMILY === 'Windows' ? $bundlePath . '.zip' : null;
        $key = PHP_OS_FAMILY === 'Windows' ? strtolower($binaryPath) : $binaryPath;
        if (isset(self::$activeOutputs[$key])) {
            throw new RuntimeException('A binary build is already running for this output.');
        }
        $lockPath = Filesystem::fileTarget($buildDir . '/.rcmaker-output-' . substr(hash('sha256', $binaryName), 0, 24) . '.lock');
        $lock = self::lockOutput($lockPath);
        self::$activeOutputs[$key] = true;
        $publication = $bundlePath === null ? null : new OutputBatch();
        $workDir = $pharPath = $temporaryBinary = null;
        $phar = $stream = null;
        $failure = null;
        $staticProtection = null;
        $stagedIcon = null;
        try {
            $preparedBinary = $binaryPath;
            $preparedBundle = $preparedZip = null;
            if ($publication !== null) {
                $preparedBinary = $publication->stage($binaryPath, false, true, false);
                $preparedBundle = $publication->stage($bundlePath, true, MacosDesktopBundle::canReplace($bundlePath));
                if ($bundleZipPath !== null) {
                    $preparedZip = $publication->stage($bundleZipPath, false, true);
                }
            }
            $candidate = $buildDir . DIRECTORY_SEPARATOR . '.rcmaker-build-' . bin2hex(random_bytes(12));
            if (!@mkdir($candidate, 0700)) {
                throw new RuntimeException('Cannot create a private binary-build workspace.');
            }
            $workDir = $candidate;
            $origin = !$encrypt && $desktop === null && $version !== '8.5';
            $sfxPaths = [];
            if (trim((string)($options['micro-sfx'] ?? '')) !== '') {
                $sfxPaths[$arch] = DesktopPackage::overrideMicro($rootPath, $arch, (string)$options['micro-sfx'], $platform);
                self::emit($output, 'Use explicitly selected Micro SFX ...');
            } else {
                foreach ($arch === 'universal' ? ['x86_64', 'aarch64'] : [$arch] as $targetArch) {
                    $sfxArchive = ArtifactRepository::microArchive($version, $platform, $targetArch, $desktop !== null, $origin);
                    $sfxPaths[$targetArch] = $repository->ensure(
                        $sfxArchive,
                        'micro.sfx',
                        self::artifactTarget($buildDir, $workDir, substr($sfxArchive, 0, -4) . '.sfx')
                    );
                }
            }
            foreach ($sfxPaths as $targetArch => $sfxPath) {
                if ($desktop !== null && !DesktopPackage::verifyMicro($sfxPath, $workDir, $platform, $targetArch)) {
                    self::emit($output, 'Desktop extension verification will run when the executable starts on the target system.');
                }
                if ($encrypt && !DesktopPackage::verifyMicro($sfxPath, $workDir, $platform, $targetArch, true)) {
                    self::emit($output, 'PHP source encryption support will be checked when the executable starts on the target system.');
                }
            }

            $stagingDir = $workDir . DIRECTORY_SEPARATOR . 'source';
            $pharPath = $workDir . DIRECTORY_SEPARATOR . 'payload.phar';
            Filesystem::mkdir($stagingDir);
            Filesystem::copyTree(
                $rootPath,
                $stagingDir,
                static function (string $relativePath) use ($excludePaths, $componentPlan): bool {
                    if (self::shouldExcludeByDefault($relativePath)) {
                        return true;
                    }
                    return BuildComponents::excludes($componentPlan, $relativePath)
                        || Filesystem::shouldExclude($relativePath, $excludePaths);
                }
            );
            if (!is_file($stagingDir . DIRECTORY_SEPARATOR . $entryFile)) {
                throw new RuntimeException("Build entry {$entryFile} is missing or excluded.");
            }
            if ($desktop !== null) {
                if (!is_file($stagingDir . '/' . $desktop['index'])) {
                    throw new RuntimeException('Desktop index page was excluded from the build: ' . $desktop['index']);
                }
                $desktopSettings = ['mode' => 'desktop', 'app' => $desktop['app'], 'url' => $desktop['url']];
                if ($desktopIconFile !== null) {
                    $stagedIcon = $stagingDir . '/' . $desktopIconFile;
                    if (file_put_contents($stagedIcon, $desktopIconBytes) !== strlen($desktopIconBytes)) {
                        throw new RuntimeException('Cannot stage the Desktop application icon.');
                    }
                    $desktopSettings['icon'] = $desktopIconFile;
                    $desktopSettings['icon_sha256'] = hash('sha256', $desktopIconBytes);
                }
                $source = "<?php\n\nreturn " . var_export($desktopSettings, true) . ";\n";
                if (file_put_contents($stagingDir . '/config/desktop_build.php', $source) !== strlen($source)) {
                    throw new RuntimeException('Cannot stage Desktop package settings.');
                }
            }
            $componentStubs = BuildComponents::prepare($stagingDir, $componentPlan);
            if ($componentPlan['mode'] === 'custom') {
                self::emit($output, 'Custom component build: ' . (implode(', ', $componentPlan['components']) ?: 'core only')
                    . '; omitted ' . count($componentPlan['excluded_libraries']) . ' bundled package(s).');
            }

            if (isset($options['static-encryption']) && $options['static-encryption'] !== false) {
                if (!is_array($options['static-encryption'])) { throw new RuntimeException('static-encryption must be a selection array or null.'); }
                $selection = $options['static-encryption'];
                $selection['applications'] ??= BuildStaticAssets::configuredApplications($rootPath);
                $staticProtection = BuildStaticAssets::prepare($rootPath, $stagingDir, $selection, $output);
            }

            if ($encrypt) {
                self::emit($output, 'Encrypt staged project files ...');
                $preservedSources = EncryptionSources::capture($stagingDir);
                $fontAssets = LegacyFontAssets::prepare($stagingDir);
                $hostPlatform = ArtifactRepository::currentPlatform();
                $hostArch = ArtifactRepository::normalizeArch('auto');
                $beastEntry = ArtifactRepository::beastEntry($hostPlatform);
                $beastPath = $repository->ensure(
                    ArtifactRepository::beastArchive($hostPlatform, $hostArch),
                    $beastEntry,
                    self::artifactTarget($buildDir, $workDir, $beastEntry)
                );
                ProcessRunner::run([$beastPath, 'dir', $stagingDir, '--in-place', '--force'], $rootPath);
                if ($preserved = EncryptionSources::restore($preservedSources)) {
                    self::emit($output, 'Retained ' . $preserved . ' source-verified public engine file(s) unencrypted; application PHP remains protected.');
                }
                LegacyFontAssets::finalize($fontAssets);
            }

            self::emit($output, 'Create Phar payload ...');
            // Do not reserve the public runtime alias inside the builder process or reuse a cached filename.
            $phar = new Phar($pharPath);
            $phar->startBuffering();
            $phar->setSignatureAlgorithm(Phar::SHA256);
            $phar->buildFromDirectory($stagingDir);
            $stub = "#!/usr/bin/env php\n"
                . "<?php\n"
                . "define('IN_PHAR', true);\n"
                . ($encrypt ? "if (!extension_loaded('rcmakerbeast')) { fwrite(STDERR, 'PHP source encryption requires the RCMAKER runtime.' . PHP_EOL); exit(1); }\n" : '')
                . ($preparedBundle === null ? '' : MacosDesktopBundle::bootstrap())
                . "Phar::mapPhar('rcmaker');\n"
                . "require 'phar://rcmaker/{$entryFile}';\n"
                . "__HALT_COMPILER();\n";
            $phar->setStub($stub);
            $phar->stopBuffering();
            $phar = null;

            self::emit($output, 'Combine Micro SFX and Phar payload ...');
            [$temporaryBinary, $stream] = Filesystem::temporaryFile($preparedBinary, 'rcmaker-binary');
            if ($platform === 'macos') {
                $closed = fclose($stream); $stream = null;
                if (!$closed) { throw new RuntimeException('Cannot prepare the macOS binary output.'); }
                self::emit($output, 'Apply and verify macOS ad-hoc signatures ...');
                MacosMicro::combine(
                    count($sfxPaths) === 1 ? reset($sfxPaths) : $sfxPaths,
                    $pharPath,
                    $temporaryBinary,
                    $customIni,
                    ['identifier' => $binaryName]
                );
            } else {
                $sfxPath = reset($sfxPaths);
                clearstatcache(true, $sfxPath);
                clearstatcache(true, $pharPath);
                $sfxBytes = filesize($sfxPath);
                $expectedBytes = $sfxBytes + filesize($pharPath)
                    + ($customIni === '' ? 0 : 8 + strlen($customIni));
                Filesystem::copyFileToStream($sfxPath, $stream);
                if ($desktop !== null && $platform === 'windows') {
                    DesktopPackage::windowsGuiSubsystem($stream, $sfxBytes);
                }
                if ($customIni !== '') {
                    Filesystem::writeToStream($stream, "\xfd\xf6\x69\xe6" . pack('N', strlen($customIni)) . $customIni);
                }
                Filesystem::copyFileToStream($pharPath, $stream);
                if (!fflush($stream) || (fstat($stream)['size'] ?? null) !== $expectedBytes) {
                    throw new RuntimeException('Binary output was not written completely.');
                }
                $closed = fclose($stream); $stream = null;
            }
            if (!$closed || !@chmod($temporaryBinary, $platform === 'windows' ? 0644 : 0755)) {
                throw new RuntimeException('Cannot finish binary output or set its permissions.');
            }

            if ($publication !== null) {
                $title = (string) (\RC\Config::get('desktop', 'title') ?? 'rcmaker Desktop');
                MacosDesktopBundle::write($preparedBundle, $temporaryBinary, $rootPath, $title, $stagedIcon);
                self::emit($output, 'Sign and verify the complete macOS application bundle ...');
                MacAppSigner::sign($preparedBundle, [MacosMicro::class, 'resign']);
                MacAppSigner::verify($preparedBundle);
                if ($preparedZip !== null) {
                    MacosDesktopBundle::archive($preparedBundle, $preparedZip);
                }
            }

            // Keep staged resources until the bundle is sealed, then clean up before publication.
            self::cleanupBuild($pharPath, $workDir, null);
            $pharPath = $workDir = null;
            Filesystem::publishFile($temporaryBinary, $preparedBinary);
            $temporaryBinary = null;
            $publication?->commit();
        } catch (Throwable $error) {
            $failure = $error;
            throw $error;
        } finally {
            $cleanupError = null;
            try { $phar = null; } catch (Throwable $error) { $cleanupError = $error; }
            if (is_resource($stream)) {
                try { fclose($stream); } catch (Throwable $error) { $cleanupError = $error; }
            }
            try { self::cleanupBuild($pharPath, $workDir, $temporaryBinary); }
            catch (Throwable $error) { $cleanupError ??= $error; }
            foreach ($publication?->close(removeLockFiles: true) ?? [] as $warning) {
                try { self::emit($output, $warning); }
                catch (Throwable) {}
            }
            try { Filesystem::closeLock($lock, $lockPath); }
            catch (Throwable $error) { $cleanupError ??= $error; }
            finally { unset(self::$activeOutputs[$key]); }
            if ($cleanupError !== null) {
                if ($failure === null) { throw $cleanupError; }
                // Reporting a secondary cleanup failure must not replace the original build/callback error.
                try { self::emit($output, 'Temporary build cleanup failed: ' . $cleanupError->getMessage()); }
                catch (Throwable) {}
            }
        }
        $configurationSaved = false;
        try {
            BuildConfiguration::save($rootPath, array_replace($options, [
                'mode' => $mode,
                'desktop-app' => $desktop['app'] ?? null,
                'desktop-icon' => $desktopIcon,
                'platform' => $platform,
                'arch' => $arch,
                'encrypt' => $encrypt,
                'component-profile' => [
                    'mode' => $componentPlan['mode'],
                    'components' => $componentPlan['components'],
                    'keep_cli_tools' => $componentPlan['keep_cli_tools'],
                ],
            ]));
            $configurationSaved = true;
        } catch (Throwable $error) {
            self::emit($output, 'Binary built, but config/build.conf could not be saved: ' . $error->getMessage());
        }
        // A callback failure after this commit point cannot roll back the successfully published program.
        self::emit($output, 'Binary saved to: ' . $binaryPath);
        if ($configurationSaved) { self::emit($output, 'Build configuration saved to: config/build.conf'); }
        if ($bundlePath !== null) {
            self::emit($output, 'macOS Desktop application saved to: ' . $bundlePath);
        }
        if ($bundleZipPath !== null) {
            self::emit($output, 'macOS Desktop ZIP saved to: ' . $bundleZipPath);
        }

        return [
            'path' => $binaryPath,
            'platform' => $platform,
            'arch' => $arch,
            'php' => $version,
            'mode' => $mode,
            'encrypted' => $encrypt,
            'configuration_saved' => $configurationSaved,
            'component_profile' => [
                'mode' => $componentPlan['mode'],
                'components' => $componentPlan['components'],
                'keep_cli_tools' => $componentPlan['keep_cli_tools'],
                'shared_libraries' => $componentPlan['shared_libraries'],
                'excluded_libraries' => $componentPlan['excluded_libraries'],
                'disabled_entries' => $componentStubs,
            ],
        ] + ($desktop === null ? [] : ['desktop_app' => $desktop['app'], 'desktop_url' => $desktop['url']])
          + ($platform === 'macos' ? ['macos_ad_hoc_signed' => true] : [])
          + ($bundlePath === null ? [] : ['macos_app_path' => $bundlePath])
          + ($bundleZipPath === null ? [] : ['macos_app_zip' => $bundleZipPath])
          + ($staticProtection === null ? [] : ['static_encryption' => $staticProtection]);
    }

    /** Hold the output lock until publication and cleanup are complete. */
    private static function lockOutput(string $path)
    {
        $lock = @fopen($path, 'x+b');
        if (!is_resource($lock)) { $lock = @fopen($path, 'r+b'); }
        if (!is_resource($lock)) { throw new RuntimeException('Cannot open the binary-build output lock.'); }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('A binary build is already running for this output.');
            }
            if (!Filesystem::lockIsCurrent($path, $lock)) {
                throw new RuntimeException('Binary-build lock changed during open.');
            }
            return $lock;
        } catch (Throwable $error) { fclose($lock); throw $error; }
    }

    /** Honor explicit legacy/offline artifacts, but put new downloads only in this build's private workspace. */
    private static function artifactTarget(string $buildDir, string $workDir, string $name): string
    {
        $legacy = $buildDir . DIRECTORY_SEPARATOR . $name;
        return Filesystem::isLinkPath($legacy) || @lstat($legacy) !== false
            ? $legacy : $workDir . DIRECTORY_SEPARATOR . $name;
    }

    /** Remove only paths allocated by this build, attempting all cleanup even when one removal fails. */
    private static function cleanupBuild(?string $pharPath, ?string $workDir, ?string $temporaryBinary): void
    {
        $error = null;
        foreach ([
            static function () use ($pharPath): void { if ($pharPath !== null && is_file($pharPath)) { self::releasePhar($pharPath); } },
            static function () use ($workDir): void { if ($workDir !== null) { Filesystem::removePath($workDir); } },
            static function () use ($temporaryBinary): void { if ($temporaryBinary !== null) { Filesystem::removePath($temporaryBinary); } },
        ] as $cleanup) {
            try { $cleanup(); } catch (Throwable $failure) { $error ??= $failure; }
        }
        if ($error !== null) { throw $error; }
    }

    /** Release only the owned payload filename, including PHP's process-local PHAR cache. */
    private static function releasePhar(string $pharPath): void
    {
        try {
            Phar::unlinkArchive($pharPath);
        } catch (Throwable) {
            Filesystem::removePath($pharPath);
        }
        clearstatcache(true, $pharPath);
    }

    private static function resolveCustomIni(string $value, string $rootPath): string
    {
        return CustomIni::resolve($value, $rootPath);
    }

    private static function containsExcludedDirectory(string $relativePath): bool
    {
        return self::containsDirectoryNamed($relativePath, self::DEFAULT_EXCLUDE_DIRECTORY_NAMES);
    }

    private static function containsDirectoryNamed(string $relativePath, array $directoryNames): bool
    {
        $segments = explode('/', trim(str_replace('\\', '/', $relativePath), '/'));
        foreach ($segments as $segment) {
            if (in_array(strtolower($segment), $directoryNames, true)) {
                return true;
            }
        }
        return false;
    }

    private static function shouldExcludeByDefault(string $relativePath): bool
    {
        $relativePath = Filesystem::normalizeRelative($relativePath);
        $lowerPath = strtolower($relativePath);
        if (self::containsExcludedDirectory($relativePath)) {
            return true;
        }
        // RCMAKER package-only exclusions are resolved by BuildComponents
        // using the project's actual Composer vendor-dir. Matching a package
        // name anywhere in a business path can remove unrelated application data.
        foreach (self::DEFAULT_EXCLUDE_PREFIXES as $prefix) {
            if ($lowerPath === $prefix || str_starts_with($lowerPath, $prefix . '/')) {
                return true;
            }
        }
        if (str_starts_with($lowerPath, '/vendor/')
            && self::containsDirectoryNamed($relativePath, self::DEFAULT_EXCLUDE_VENDOR_DIRECTORY_NAMES)
        ) {
            return true;
        }

        $fileName = strtolower(basename($relativePath));
        if (str_starts_with($lowerPath, '/config/') && str_starts_with($fileName, '.rcmaker-build-config-')
            && str_ends_with($fileName, '.part')) { return true; }
        if (str_starts_with($lowerPath, '/config/') && str_starts_with($fileName, '.rc-config-')
            && (str_ends_with($fileName, '.lock') || str_ends_with($fileName, '.tmp'))) { return true; }
        if (str_starts_with($fileName, '.env.')) {
            return true;
        }
        if (in_array($fileName, self::DEFAULT_EXCLUDE_FILE_NAMES, true)) {
            return true;
        }
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        if (in_array($extension, ['md', 'markdown', 'rst'], true)
            && preg_match('/^(?:licen[cs]e|copying|copyright|notice|authors)(?:[._-].*)?$/D', $fileName)) {
            return false;
        }
        return $extension !== '' && in_array($extension, self::DEFAULT_EXCLUDE_EXTENSIONS, true);
    }

    private static function emit(?callable $output, string $message): void
    {
        if ($output !== null) {
            $output($message);
        }
    }
}
