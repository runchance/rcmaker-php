<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Cli/Filesystem.php';
require_once dirname(__DIR__) . '/src/Cli/BuildBinary.php';

use RC\Cli\BuildBinary;
use RC\Cli\BuildComponents;
use RC\Cli\Filesystem;

function checkPayload(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
    echo "PASS {$description}\n";
}

function writePayloadFile(string $path, string $contents): void
{
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('Cannot create payload fixture directory');
    }
    if (file_put_contents($path, $contents) !== strlen($contents)) {
        throw new RuntimeException('Cannot create payload fixture');
    }
}

function inspectPayloadArchive(string $archive, string $framework, string $label): void
{
    $files = [];
    $phar = new Phar($archive);
    foreach (new RecursiveIteratorIterator($phar) as $file) {
        $relative = substr(str_replace('\\', '/', $file->getPathname()),
            strlen('phar://' . str_replace('\\', '/', $archive) . '/'));
        $files[strtolower($relative)] = true;
    }
    $prefix = $framework === '' ? '' : strtolower($framework) . '/';

    foreach ([
        'src/Cli/Filesystem.php',
        'src/Cli/ProcessRunner.php',
        'src/Cli/Banner.php',
        'src/Cli/Interactive.php',
        'src/Cli/DesktopRuntime.php',
        'src/Cli/WindowsRuntime.php',
        'src/Cli/WindowsListener.php',
        'src/Cli/WindowsSupervisor.php',
        'src/Cli/SystemdCommand.php',
        'src/Cli/SystemdService.php',
        'src/Project/Platform.php',
        'src/Rcmaker.php',
        'src/Runtime.php',
    ] as $runtime) {
        checkPayload(isset($files[$prefix . strtolower($runtime)]),
            "{$label} keeps {$runtime}");
    }

    foreach ([
        'src/Cli/BuildBinary.php',
        'src/Cli/BuildComponents.php',
        'src/Cli/BuildConfiguration.php',
        'src/Cli/BuildStaticAssets.php',
        'src/Cli/ArtifactBinary.php',
        'src/Cli/ArtifactDownload.php',
        'src/Cli/ArtifactRepository.php',
        'src/Cli/DesktopPackage.php',
        'src/Cli/MacAppSigner.php',
        'src/Cli/MachOCodeSign.php',
        'src/Cli/MacosMicro.php',
        'src/Cli/MacosDesktopBundle.php',
        'src/Cli/MacPlist.php',
        'src/Cli/EncryptPhp.php',
        'src/Cli/EncryptStatic.php',
        'src/Cli/TokenKey.php',
        'src/Cli/AiDevkit.php',
        'src/Cli/openssl.cnf',
        'src/Project/Initializer.php',
        'src/Project/ComposerPlugin.php',
        'resources/project/config/app.php',
        'resources/fixtures/sample.json',
        'reference/notes.txt',
        'src/ThirdParty/think-helper/fixtures/sample.php',
        'tests/build-payload-exclusions.php',
        'data/tests/sample.txt',
        'scripts/build.php',
        'bin/rcmaker',
    ] as $buildOnly) {
        checkPayload(!isset($files[$prefix . strtolower($buildOnly)]),
            "{$label} omits {$buildOnly}");
    }

    $interactivePath = "phar://{$archive}/{$prefix}src/Cli/Interactive.php";
    $menu = file_get_contents($interactivePath);
    checkPayload(is_string($menu)
        && str_contains($menu, 'SystemdCommand::run')
        && !preg_match('/\b(?:BuildBinary|BuildComponents|ArtifactRepository|EncryptPhp|AiDevkit)::/', $menu),
        "{$label} runtime menu references only retained capabilities");

    // Loading these real implementation files exercises their actual PHAR
    // relative requires (notably WindowsRuntime -> WindowsListener/Supervisor).
    foreach ([
        'src/Cli/Filesystem.php' => \RC\Cli\Filesystem::class,
        'src/Cli/ProcessRunner.php' => \RC\Cli\ProcessRunner::class,
        'src/Cli/Banner.php' => \RC\Cli\Banner::class,
        'src/Cli/DesktopRuntime.php' => \RC\Cli\DesktopRuntime::class,
        'src/Cli/WindowsRuntime.php' => \RC\Cli\WindowsRuntime::class,
        'src/Cli/SystemdService.php' => \RC\Cli\SystemdService::class,
        'src/Cli/SystemdCommand.php' => \RC\Cli\SystemdCommand::class,
        'src/Project/Platform.php' => \RC\Project\Platform::class,
        'src/Cli/Interactive.php' => \RC\Cli\Interactive::class,
    ] as $runtime => $class) {
        if (!class_exists($class, false)) {
            require_once "phar://{$archive}/{$prefix}{$runtime}";
        }
    }
    checkPayload(class_exists(\RC\Cli\DesktopRuntime::class, false)
        && class_exists(\RC\Cli\WindowsRuntime::class, false)
        && class_exists(\RC\Cli\WindowsListener::class, false)
        && class_exists(\RC\Cli\WindowsSupervisor::class, false)
        && class_exists(\RC\Cli\SystemdCommand::class, false)
        && class_exists(\RC\Cli\SystemdService::class, false)
        && class_exists(\RC\Project\Platform::class, false),
        "{$label} loads shared desktop/Windows/systemd classes from PHAR");
    \RC\Project\Platform::check();
    if (PHP_OS_FAMILY !== 'Linux') {
        $result = \RC\Cli\Interactive::run();
        checkPayload($result === 0,
            "{$label} packaged interact dispatch runs without builder classes");
    }
}

/** Reproduce the production BuildBinary copy filter and PHAR packaging path. */
function packagePayload(string $source, string $temporary, array $profile, string $label): array
{
    $plan = BuildComponents::plan($source, $profile);
    $stage = "{$temporary}/stage-" . preg_replace('/[^a-z0-9-]/', '-', strtolower($label));
    $archive = "{$temporary}/" . basename($stage) . '.phar';
    $default = new ReflectionMethod(BuildBinary::class, 'shouldExcludeByDefault');
    Filesystem::copyTree($source, $stage, static function (string $relative) use ($default, $plan): bool {
        return $default->invoke(null, $relative) || BuildComponents::excludes($plan, $relative);
    });
    BuildComponents::prepare($stage, $plan);

    $phar = new Phar($archive);
    $phar->startBuffering();
    $phar->buildFromDirectory($stage);
    $phar->setStub('<?php Phar::mapPhar("payload-test"); __HALT_COMPILER();');
    $phar->stopBuffering();
    unset($phar);
    inspectPayloadArchive($archive, $plan['framework'] ?? '', $label);
    return [$plan, $archive];
}

/** Make an installed Composer package with real runtime files and vendor-dir metadata. */
function createVendorProject(string $repository, string $root): void
{
    writePayloadFile($root . '/composer.json', json_encode([
        'name' => 'example/business-app',
        'config' => ['vendor-dir' => 'dependencies/custom'],
    ], JSON_THROW_ON_ERROR));
    $package = "{$root}/dependencies/custom/runchance/rcmaker-php";
    foreach ([
        'src/Runtime.php', 'src/Rcmaker.php', 'src/Start.php',
        'src/Project/Platform.php', 'src/Project/Initializer.php',
        'src/Project/ComposerPlugin.php',
    ] as $path) {
        writePayloadFile("{$package}/{$path}", (string) file_get_contents("{$repository}/{$path}"));
    }
    Filesystem::copyTree("{$repository}/src/Cli", "{$package}/src/Cli", static fn (): bool => false);
    // The custom build planner needs the actual bundled Composer dependency
    // manifests. Code for optional libraries can be a tiny fixture.
    foreach (new DirectoryIterator("{$repository}/src/ThirdParty") as $library) {
        if (!$library->isDir() || $library->isDot()) { continue; }
        $name = $library->getFilename();
        $manifest = $library->getPathname() . '/composer.json';
        if (is_file($manifest)) {
            writePayloadFile("{$package}/src/ThirdParty/{$name}/composer.json",
                (string) file_get_contents($manifest));
        } else {
            writePayloadFile("{$package}/src/ThirdParty/{$name}/fixture.php", '<?php return true;');
        }
    }
    writePayloadFile("{$package}/resources/project/config/app.php", '<?php return [];');
    writePayloadFile("{$package}/resources/fixtures/sample.json", '{}');
    writePayloadFile("{$package}/reference/notes.txt", 'reference');
    writePayloadFile("{$package}/src/ThirdParty/think-helper/fixtures/sample.php", '<?php return true;');
    writePayloadFile("{$package}/data/tests/sample.txt", 'build data');
    writePayloadFile("{$package}/scripts/build.php", '<?php return 1;');
    writePayloadFile("{$package}/bin/rcmaker", '#!/usr/bin/env php');
    writePayloadFile("{$package}/tests/build-payload-exclusions.php", 'test');
    writePayloadFile("{$root}/index.php", '<?php echo "business entry";');
    writePayloadFile("{$root}/app/Cli/BuildBinary.php", '<?php return "business code";');
    writePayloadFile("{$root}/app/Cli/MacosMicro.php", '<?php return "business MacosMicro";');
    writePayloadFile("{$root}/app/resources/project/config/app.php", '<?php return "business template";');
}

$repository = dirname(__DIR__);
$temporary = sys_get_temp_dir() . '/rcmaker-payload-' . bin2hex(random_bytes(6));
if (!mkdir($temporary, 0700)) {
    throw new RuntimeException('Cannot create a private payload test directory');
}

try {
    [$directFull] = packagePayload($repository, $temporary,
        ['mode' => 'full', 'keep_cli_tools' => true], 'direct-full-keep-tools');
    checkPayload($directFull['framework'] === '', 'source-root package identity detected');

    [$directCustom] = packagePayload($repository, $temporary,
        ['mode' => 'custom', 'components' => [], 'keep_cli_tools' => false], 'direct-custom');
    checkPayload($directCustom['excluded_libraries'] !== [], 'source-root custom library exclusions applied');

    $application = "{$temporary}/business";
    createVendorProject($repository, $application);
    [$vendorFull, $fullArchive] = packagePayload($application, $temporary,
        ['mode' => 'full', 'keep_cli_tools' => false], 'vendor-full');
    checkPayload($vendorFull['framework'] === 'dependencies/custom/runchance/rcmaker-php',
        'custom Composer vendor-dir identified');

    [$vendorCustom, $customArchive] = packagePayload($application, $temporary,
        ['mode' => 'custom', 'components' => [], 'keep_cli_tools' => true], 'vendor-custom-keep-tools');
    checkPayload($vendorCustom['excluded_libraries'] !== [], 'vendor custom dependency closure applied');
    foreach ([$fullArchive, $customArchive] as $archive) {
        $phar = new Phar($archive);
        checkPayload(isset($phar['app/Cli/BuildBinary.php'])
            && isset($phar['app/Cli/MacosMicro.php'])
            && isset($phar['app/resources/project/config/app.php'])
            && isset($phar['index.php']),
            'business files with builder/template basenames survive');
        unset($phar);
    }

    foreach ([
        'other/components/Cli/BuildBinary.php',
        'dependencies/custom/other/rcmaker-php/resources/project/content.php',
        'app/Cli/MacAppSigner.php',
    ] as $business) {
        checkPayload(!BuildComponents::excludes($vendorCustom, '/' . $business),
            'unrelated business path is not a framework exclusion: ' . $business);
    }

    // A directly embedded framework can use the application's Composer
    // identity, rather than runchance/rcmaker-php as the root package name.
    $embedded = "{$temporary}/embedded";
    Filesystem::copyTree(
        "{$application}/dependencies/custom/runchance/rcmaker-php",
        $embedded,
        static fn (): bool => false
    );
    writePayloadFile("{$embedded}/composer.json", '{"name":"example/embedded-business"}');
    [$embeddedFull] = packagePayload($embedded, $temporary,
        ['mode' => 'full', 'keep_cli_tools' => false], 'embedded-full');
    checkPayload($embeddedFull['framework'] === '', 'embedded source tree recognized by runtime signature');
    [$embeddedCustom] = packagePayload($embedded, $temporary,
        ['mode' => 'custom', 'components' => [], 'keep_cli_tools' => true], 'embedded-custom-keep-tools');
    checkPayload($embeddedCustom['excluded_libraries'] !== [], 'embedded custom exclusions applied');
} finally {
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($temporary, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        if ($item->isDir() && !$item->isLink()) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }
    rmdir($temporary);
}
