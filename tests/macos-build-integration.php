<?php

declare(strict_types=1);

namespace RC\Cli {
    function curl_init(string $url): never
    {
        throw new \RuntimeException('This regression suite requires local runtime archives: ' . $url);
    }
}

namespace {
    use RC\Cli\BuildBinary;
    use RC\Cli\BuildConfiguration;
    use RC\Cli\Filesystem;
    use RC\Cli\MacAppSigner;
    use RC\Cli\MacosDesktopBundle;
    use RC\Cli\MacPlist;
    use RC\Cli\MachOCodeSign;
    use RC\Cli\MacosMicro;

    $repository = dirname(__DIR__);
    $archives = realpath($argv[1] ?? '') ?: '';
    if ($archives === '' || !is_dir($archives)) {
        throw new RuntimeException('Usage: php -d phar.readonly=0 tests/macos-build-integration.php <runtime-zip-directory>');
    }
    spl_autoload_register(static function (string $class) use ($repository): void {
        if (str_starts_with($class, 'RC\\')) {
            $path = $repository . '/src/' . str_replace('\\', '/', substr($class, 3)) . '.php';
            if (is_file($path)) { require_once $path; }
        }
    });
    $fixture = $repository . '/data/tests/macos-build-' . date('Ymd-His') . '-' . bin2hex(random_bytes(4));
    foreach (['config', 'public', 'build', 'data/results'] as $directory) {
        Filesystem::mkdir($fixture . '/' . $directory);
    }
    define('ROOT_PATH', $fixture);
    define('BASE_PATH', $fixture);
    define('CONFIG_PATH', $fixture . '/config');
    define('ENV_PATH', $fixture . '/.env');
    function phar_path(): string { return ROOT_PATH; }
    function public_path(): string { return ROOT_PATH . '/public'; }
    chdir($fixture);

    file_put_contents($fixture . '/config/app.php', "<?php return ['default_app'=>'index','enable_static_file'=>true,'document_root'=>'','index_default'=>'index.html','cli_frame'=>'workerman','app'=>[]];\n");
    file_put_contents($fixture . '/config/worker.php', "<?php return ['listen'=>'http://127.0.0.1:18681'];\n");
    file_put_contents($fixture . '/config/desktop.php', "<?php return ['title'=>'RCMAKER signing acceptance','icon'=>'public/icon.png'];\n");
    file_put_contents($fixture . '/composer.json', '{"name":"rcmaker/signing-acceptance"}');
    $body = '<!doctype html><html><title>RCMAKER signing acceptance</title><body>RCMAKER_MACOS_PAYLOAD_OK</body></html>';
    file_put_contents($fixture . '/public/index.html', $body);
    $chunk = static fn(string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    $png = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('N2C5', 32, 32, 8, 6, 0, 0, 0))
        . $chunk('IDAT', gzcompress(str_repeat("\0" . str_repeat("\x20\x80\xc0\xff", 32), 32))) . $chunk('IEND', '');
    file_put_contents($fixture . '/public/icon.png', $png);
    copy($repository . '/src/StaticFile/Cipher.php', $fixture . '/Cipher.php');
    file_put_contents($fixture . '/index.php', <<<'PHP'
<?php
require __DIR__ . '/Cipher.php';
$body = file_get_contents(__DIR__ . '/public/index.html');
$protected = \RC\StaticFile\Cipher::isEncrypted($body);
if ($protected) {
    $settings = require __DIR__ . '/config/static_assets_build.php';
    $profile = $settings['profiles'][$settings['applications']['index']];
    $body = (new \RC\StaticFile\Cipher($profile))->decrypt($body);
}
$result = [
    'php' => PHP_VERSION, 'body' => $body, 'protected' => $protected,
    'beast' => extension_loaded('rcmakerbeast'), 'desktop' => extension_loaded('rcdesktop'),
    'memory_limit' => ini_get('memory_limit'), 'pid' => getmypid(),
];
if (($argv[1] ?? '') === '--launch-window') {
    try {
        $window = new \RcDesktop\Window(['title' => 'RCMAKER signing acceptance', 'width' => 640, 'height' => 400]);
        $window->navigate('data:text/html,' . rawurlencode($body));
        $window->show();
        $result['window_created'] = true;
        file_put_contents($argv[2], json_encode($result, JSON_THROW_ON_ERROR));
        $window->run();
    } catch (\Throwable $error) {
        file_put_contents($argv[2], json_encode(['error' => $error->getMessage()], JSON_THROW_ON_ERROR));
        exit(1);
    }
    exit;
}
echo json_encode($result, JSON_THROW_ON_ERROR), "\n";
PHP);

    $checks = [];
    $outputs = [];
    $archiveHashes = [];
    $check = static function (bool $condition, string $name) use (&$checks): void {
        if (!$condition) { throw new RuntimeException('FAIL ' . $name); }
        $checks[] = $name;
    };
    $seed = static function (string $name, string $entry, string $target) use ($archives, &$archiveHashes): void {
        $path = $archives . '/' . $name;
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) { throw new RuntimeException('Missing runtime archive: ' . $path); }
        try {
            if ($zip->numFiles !== 1 || $zip->getNameIndex(0) !== $entry) { throw new RuntimeException('Unexpected runtime archive contents: ' . $path); }
            $in = $zip->getStream($entry);
            $out = fopen($target, 'wb');
            try {
                if (stream_copy_to_stream($in, $out) !== $zip->statIndex(0)['size']) { throw new RuntimeException('Incomplete runtime extraction.'); }
            } finally { fclose($in); fclose($out); }
        } finally { $zip->close(); }
        chmod($target, 0755);
        $archiveHashes[$path] = hash_file('sha256', $path);
    };

    // Decode the on-disk metadata according to phpmicro/php_micro_fileinfo.c.
    // This deliberately reads binary structures without calling the production payload parser.
    $payload = static function (string $path): array {
        $file = fopen($path, 'rb');
        $read = static function (int $offset, int $size) use ($file): string {
            if (fseek($file, $offset) !== 0) { throw new RuntimeException('Cannot seek in fixture.'); }
            $bytes = fread($file, $size);
            if (strlen($bytes) !== $size) { throw new RuntimeException('Short fixture read.'); }
            return $bytes;
        };
        try {
            $header = $read(0, 32);
            $magic = bin2hex(substr($header, 0, 4));
            $metadata = null;
            if (in_array($magic, ['cafebabe', 'bebafeca'], true)) {
                $format = $magic === 'cafebabe' ? 'N' : 'V';
                $count = unpack($format, substr($header, 4, 4))[1];
                for ($i = 0; $i < $count; ++$i) {
                    $arch = unpack($format . 'cpu/' . $format . 'subtype/' . $format . 'offset/' . $format . 'size/' . $format . 'align', $read(8 + 20 * $i, 20));
                    if ($arch['cpu'] === 7) { $metadata = $read($arch['offset'] + 4096, 16); break; }
                }
            } elseif ($magic === 'cffaedfe') {
                $count = unpack('V', substr($header, 16, 4))[1];
                $position = 32;
                for ($i = 0; $i < $count; ++$i) {
                    $command = unpack('Vtype/Vsize', $read($position, 8));
                    if ($command['type'] === 0x19) {
                        $segment = $read($position, $command['size']);
                        $sections = unpack('V', substr($segment, 64, 4))[1];
                        for ($j = 0; $j < $sections; ++$j) {
                            $section = substr($segment, 72 + 80 * $j, 80);
                            if (rtrim(substr($section, 0, 16), "\0") === '__micro_sfxsize' && rtrim(substr($section, 16, 16), "\0") === '__DATA') {
                                $metadata = $read(unpack('V', substr($section, 48, 4))[1], 16);
                            }
                        }
                    }
                    $position += $command['size'];
                }
            }
            if ($metadata === null) { throw new RuntimeException('SFX has no supported explicit payload metadata.'); }
            $values = unpack('NstartHi/NstartLo/NlimitHi/NlimitLo', $metadata);
            $start = ($values['startHi'] << 32) | $values['startLo'];
            $limit = ($values['limitHi'] << 32) | $values['limitLo'];
            if ($start < 0 || $limit <= $start || $limit > filesize($path)) { throw new RuntimeException('Invalid SFX payload interval.'); }
            $ini = '';
            if ($read($start, 4) === "\xfd\xf6\x69\xe6") {
                $length = unpack('N', $read($start + 4, 4))[1];
                $ini = $read($start + 8, $length);
                $start += 8 + $length;
            }
            return ['start' => $start, 'limit' => $limit, 'ini' => $ini, 'bytes' => $read($start, $limit - $start)];
        } finally { fclose($file); }
    };

    $reportPath = $fixture . '/data/report.json';
    $save = static function (string $status) use ($reportPath, $fixture, &$checks, &$outputs, &$archiveHashes): void {
        file_put_contents($reportPath, json_encode(['status' => $status, 'host_php' => PHP_VERSION,
            'fixture' => $fixture, 'checks' => $checks, 'outputs' => $outputs, 'archives' => $archiveHashes,
            'native_macos_execution' => 'not_run'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    };

    try {
        foreach (['origin-', ''] as $flavor) {
            foreach (['x86_64', 'aarch64'] as $arch) {
                $name = 'php8.6-micro-macos-' . $flavor . $arch;
                $seed($name . '.zip', 'micro.sfx', $fixture . '/build/' . $name . '.sfx');
            }
        }
        $host = \RC\Cli\ArtifactRepository::currentPlatform();
        $hostArch = \RC\Cli\ArtifactRepository::normalizeArch('auto');
        $beast = \RC\Cli\ArtifactRepository::beastEntry($host);
        $seed(\RC\Cli\ArtifactRepository::beastArchive($host, $hostArch), $beast, $fixture . '/build/' . $beast);
        $base = ['mode' => 'cli', 'platform' => 'macos', 'arch' => 'aarch64', 'encrypt' => false,
            'component-profile' => ['mode' => 'full'], 'custom-ini' => 'memory_limit=160M'];
        $static = ['selected' => ['index'], 'extensions' => ['html'], 'algorithm' => 'aes-256-gcm'];
        $cases = [
            'origin-x86_64' => ['arch' => 'x86_64'],
            'origin-aarch64' => [],
            'origin-universal-static' => ['arch' => 'universal', 'static-encryption' => $static],
            'encrypted-universal' => ['arch' => 'universal', 'encrypt' => true, 'static-encryption' => $static],
            'desktop-aarch64' => ['mode' => 'desktop', 'desktop-app' => 'index'],
            'desktop-universal-encrypted' => ['mode' => 'desktop', 'desktop-app' => 'index', 'arch' => 'universal', 'encrypt' => true, 'static-encryption' => $static],
        ];
        if (isset($argv[2])) {
            if (!isset($cases[$argv[2]])) { throw new InvalidArgumentException('Unknown regression case: ' . $argv[2]); }
            $cases = [$argv[2] => $cases[$argv[2]]];
        }
        foreach ($cases as $name => $extra) {
            $options = array_replace($base, $extra);
            $hasIcon = $name !== 'desktop-aarch64';
            if ($options['mode'] === 'desktop') {
                \RC\Config::set('desktop', 'icon', $hasIcon ? 'public/icon.png' : null);
            }
            $result = BuildBinary::execute($fixture, $options);
            $check($result['macos_ad_hoc_signed'] && $result['configuration_saved'], $name . ' signs through BuildBinary and saves options');
            $signed = MachOCodeSign::verify($result['path']);
            $cpus = array_column($signed['architectures'], 'cpu');
            $check(in_array($options['arch'] === 'x86_64' ? 0x1000007 : 0x100000c, $cpus, true)
                && ($options['arch'] !== 'universal' || in_array(0x1000007, $cpus, true)), $name . ' contains selected architectures');
            $decoded = $payload($result['path']);
            $check($decoded['ini'] === 'memory_limit=160M', $name . ' retains custom INI');
            $bytes = $decoded['bytes'];
            $check(substr($bytes, -4) === 'GBMB' && unpack('V', substr($bytes, -8, 4))[1] === Phar::SHA256
                && hash_equals(substr($bytes, -40, 32), hash('sha256', substr($bytes, 0, -40), true)), $name . ' retains exact valid PHAR footer and digest');
            $directory = $fixture . '/data/results/' . $name;
            mkdir($directory);
            $binary = $directory . '/rcmaker.bin';
            copy($result['path'], $binary);
            chmod($binary, 0755);
            file_put_contents($directory . '/payload.phar', $bytes);
            $phar = new Phar($directory . '/payload.phar');
            $check(isset($phar['index.php']) && !$phar->offsetExists('config/build.conf'), $name . ' preserves entry and excludes saved build config');
            if (!$options['encrypt']) {
                $content = $phar['public/index.html']->getContent();
                if (isset($options['static-encryption'])) {
                    $settings = require 'phar://' . $directory . '/payload.phar/config/static_assets_build.php';
                    $cipher = new \RC\StaticFile\Cipher($settings['profiles'][$settings['applications']['index']]);
                    $content = $cipher->decrypt($content);
                }
                $check($content === $body, $name . ' payload content decrypts correctly');
            }
            unset($phar);
            MacosMicro::resign($binary, ['identifier' => 'com.runchance.rcmaker.acceptance.' . $name]);
            MacosMicro::resign($binary, ['identifier' => 'com.runchance.rcmaker.acceptance.' . $name . '.resigned']);
            $repeated = $payload($binary);
            $check($repeated['bytes'] === $bytes && $repeated['ini'] === $decoded['ini'], $name . ' repeated signing preserves payload and INI');
            MachOCodeSign::verify($binary);
            $outputs[$name] = ['path' => $binary, 'arch' => $options['arch'], 'encrypted' => $options['encrypt'],
                'static_encrypted' => isset($options['static-encryption']), 'sha256' => hash_file('sha256', $binary),
                'payload_sha256' => hash('sha256', $bytes)];
            if ($options['mode'] === 'desktop') {
                $bundle = $fixture . '/build/rcmaker-desktop.app';
                MacAppSigner::verify($bundle);
                $check(is_file($bundle . '/Contents/_CodeSignature/CodeResources')
                    && is_file($bundle . '/Contents/Resources/rcmaker.icns') === $hasIcon, $name . ' seals resources with the selected icon setting');
                Filesystem::copyTree($bundle, $directory . '/rcmaker-desktop.app', static fn(string $path): bool => false);
                $outputs[$name]['app'] = $directory . '/rcmaker-desktop.app';
                if ($name === 'desktop-universal-encrypted') {
                    $copiedBundle = $outputs[$name]['app'];
                    $helperContents = $copiedBundle . '/Contents/Helpers/SignatureHelper.app/Contents';
                    Filesystem::mkdir($helperContents . '/MacOS');
                    Filesystem::mkdir($helperContents . '/Resources');
                    copy($result['path'], $helperContents . '/MacOS/helper');
                    chmod($helperContents . '/MacOS/helper', 0755);
                    file_put_contents($helperContents . '/Resources/marker.txt', 'NESTED_SIGNING_RESOURCE');
                    file_put_contents($helperContents . '/Info.plist', MacPlist::encode([
                        'CFBundleIdentifier' => 'com.runchance.rcmaker.acceptance.helper',
                        'CFBundleExecutable' => 'helper',
                        'CFBundlePackageType' => 'APPL',
                        'CFBundleVersion' => '1',
                    ]));
                    MacAppSigner::sign($copiedBundle);
                    MacAppSigner::verify($copiedBundle);
                    $helperPayload = $payload($helperContents . '/MacOS/helper');
                    $parentPayload = $payload($copiedBundle . '/Contents/MacOS/rcmaker-desktop');
                    $check($helperPayload['bytes'] === $bytes && $parentPayload['bytes'] === $bytes,
                        $name . ' nested and outer bundle resigning preserve the complete PHP payload');
                }
                if (PHP_OS_FAMILY === 'Windows') {
                    $zip = new ZipArchive();
                    $check($zip->open($bundle . '.zip', ZipArchive::RDONLY) === true, $name . ' opens app ZIP');
                    $check($zip->locateName('rcmaker-desktop.app/Contents/_CodeSignature/CodeResources') !== false
                        && ($zip->locateName('rcmaker-desktop.app/Contents/Resources/rcmaker.icns') !== false) === $hasIcon,
                        $name . ' ZIP retains signatures and selected icon');
                    $zip->close();
                    MacosDesktopBundle::archive($outputs[$name]['app'], $directory . '/rcmaker-desktop.app.zip');
                }
            }
            echo 'PASS ' . $name . "\n";
            $save('running');
        }
        $previousPath = $result['path'];
        $previous = hash_file('sha256', $previousPath);
        $configuration = file_get_contents($fixture . '/config/build.conf');
        $malformed = $fixture . '/data/truncated.sfx';
        file_put_contents($malformed, substr(file_get_contents($fixture . '/build/php8.6-micro-macos-aarch64.sfx'), 0, 80));
        $failed = false;
        try { BuildBinary::execute($fixture, array_replace($options, ['micro-sfx' => $malformed])); }
        catch (RuntimeException|InvalidArgumentException) { $failed = true; }
        $check($failed && hash_file('sha256', $previousPath) === $previous
            && file_get_contents($fixture . '/config/build.conf') === $configuration, 'Invalid Mach-O cannot replace successful output or saved configuration');
        foreach ($archiveHashes as $path => $hash) { $check(hash_file('sha256', $path) === $hash, 'Source archive preserved ' . basename($path)); }
        $save('offline_checks_passed');
        echo json_encode(['status' => 'offline_checks_passed', 'checks' => count($checks), 'report' => $reportPath], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
    } catch (Throwable $error) {
        $save('failed');
        fwrite(STDERR, $error->getMessage() . "\nReport: " . $reportPath . "\n");
        exit(1);
    }
}
