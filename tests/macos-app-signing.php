<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Cli/MacAppSigner.php';
require_once dirname(__DIR__) . '/src/Cli/MacosDesktopBundle.php';

use RC\Cli\MacAppSigner;
use RC\Cli\MacPlist;
use RC\Cli\MacPlistData;
use RC\Cli\MacosDesktopBundle;

function appCheck(bool $ok, string $name): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL ' . $name);
    }
    echo 'PASS ' . $name . "\n";
}

function appReject(callable $callback, string $name): void
{
    try {
        $callback();
    } catch (RuntimeException) {
        echo 'PASS ' . $name . "\n";
        return;
    }
    throw new RuntimeException('Expected failure: ' . $name);
}

function testMachO(): string
{
    $n32 = static fn (int $v): string => pack('V', $v);
    $n64 = static fn (int $v): string => pack('V2', $v & 0xffffffff, ($v >> 32) & 0xffffffff);
    $vmaddr = 0x100000000;
    $textName = str_pad('__TEXT', 16, "\0");
    $linkName = str_pad('__LINKEDIT', 16, "\0");
    $sectionName = str_pad('__text', 16, "\0");
    $section = $sectionName . $textName . $n64($vmaddr + 512) . $n64(8)
        . $n32(512) . $n32(2) . str_repeat($n32(0), 6);
    $text = $n32(0x19) . $n32(152) . $textName . $n64($vmaddr)
        . $n64(4096) . $n64(0) . $n64(4096)
        . $n32(5) . $n32(5) . $n32(1) . $n32(0) . $section;
    $link = $n32(0x19) . $n32(72) . $linkName . $n64($vmaddr + 4096)
        . $n64(0) . $n64(4096) . $n64(0)
        . $n32(1) . $n32(1) . $n32(0) . $n32(0);
    $header = $n32(0xfeedfacf) . $n32(0x0100000c) . $n32(0)
        . $n32(2) . $n32(2) . $n32(strlen($text) + strlen($link))
        . $n32(0) . $n32(0);
    return str_pad($header . $text . $link, 512, "\0") . str_repeat("\x90", 8)
        . str_repeat("\0", 4096 - 520);
}

function createFixture(string $root, string $identifier, bool $helper = false): void
{
    mkdir($root . '/Contents/MacOS', 0777, true);
    mkdir($root . '/Contents/Resources', 0777, true);
    $executable = $helper ? 'helper' : 'rcmaker-desktop';
    $plist = MacPlist::encode([
        'CFBundleIdentifier' => $identifier,
        'CFBundleExecutable' => $executable,
        'CFBundlePackageType' => 'APPL',
    ]);
    file_put_contents($root . '/Contents/Info.plist', $plist);
    file_put_contents($root . '/Contents/MacOS/' . $executable, testMachO());
    file_put_contents($root . '/Contents/Resources/hello.txt', 'hello world');
}

/** Independent binary Info.plist fixture, without calling the plist under test. */
function binaryInfoPlist(string $identifier, string $executable): string
{
    $strings = ['CFBundleIdentifier', $identifier, 'CFBundleExecutable', $executable];
    $objects = [chr(0xd2) . chr(1) . chr(3) . chr(2) . chr(4)];
    foreach ($strings as $string) {
        $length = strlen($string);
        $objects[] = $length < 15
            ? chr(0x50 | $length) . $string
            : "\x5f\x10" . chr($length) . $string;
    }
    $bytes = 'bplist00';
    $offsets = [];
    foreach ($objects as $object) {
        $offsets[] = strlen($bytes);
        $bytes .= $object;
    }
    $offsetTableOffset = strlen($bytes);
    foreach ($offsets as $offset) {
        $bytes .= chr($offset);
    }
    return $bytes . str_repeat("\0", 6) . "\x01\x01"
        . pack('N2', 0, count($objects))
        . pack('N2', 0, 0)
        . pack('N2', 0, $offsetTableOffset);
}

/** Valid RGBA PNG built in PHP, with proper chunk length and CRC. */
function testPng(): string
{
    $chunk = static function (string $type, string $data): string {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    };
    $pixels = str_repeat("\0" . str_repeat("\0", 16 * 4), 16);
    return "\x89PNG\r\n\x1a\n"
        . $chunk('IHDR', pack('N2C5', 16, 16, 8, 6, 0, 0, 0))
        . $chunk('IDAT', gzcompress($pixels))
        . $chunk('IEND', '');
}

$temp = tempnam(sys_get_temp_dir(), 'macapp-');
if ($temp === false || !unlink($temp) || !mkdir($temp)) {
    throw new RuntimeException('Could not create private macOS bundle test directory');
}
define('BASE_PATH', $temp);
define('CONFIG_PATH', $temp . '/config');
define('ENV_PATH', $temp . '/.env');
require_once dirname(__DIR__) . '/src/Cli/Filesystem.php';
require_once dirname(__DIR__) . '/src/FileOperator.php';
require_once dirname(__DIR__) . '/src/Configuration/Files.php';
require_once dirname(__DIR__) . '/src/Config.php';
$app = $temp . '/Example.app';
$zipFile = $temp . '/Example.zip';
try {
    createFixture($app, 'com.example.test');
    mkdir($app . '/Contents/Frameworks');
    createFixture($app . '/Contents/Frameworks/Child.app', 'com.example.child', true);
    $binaryPlist = binaryInfoPlist('com.example.child', 'helper');
    appCheck(MacPlist::decode($binaryPlist)['CFBundleIdentifier'] === 'com.example.child',
        'decode binary Info.plist dictionary without native plutil');
    file_put_contents($app . '/Contents/Frameworks/Child.app/Contents/Info.plist', $binaryPlist);
    $framework = $app . '/Contents/Frameworks/Math.framework';
    mkdir($framework . '/Versions/A/Resources', 0777, true);
    file_put_contents($framework . '/Versions/A/Resources/Info.plist', MacPlist::encode([
        'CFBundleIdentifier' => 'com.example.math',
        'CFBundleExecutable' => 'Math',
        'CFBundlePackageType' => 'FMWK',
    ]));
    file_put_contents($framework . '/Versions/A/Math', testMachO());
    file_put_contents($framework . '/Versions/A/Resources/english.txt', 'hello');
    file_put_contents($app . '/Contents/MacOS/other-helper', testMachO());

    $callbackCalls = [];
    $signed = MacAppSigner::sign($app, static function (string $path, array $options) use (&$callbackCalls): array {
        $callbackCalls[] = $path;
        return \RC\Cli\MachOCodeSign::sign($path, $options);
    });
    appCheck($signed['verified'] && count($callbackCalls) === 4,
        'sign main, helper, nested app and versioned framework');
    appCheck(MacAppSigner::verify($app)['verified'], 'verify entire signed resource envelope');
    $seal = $app . '/Contents/_CodeSignature/CodeResources';
    $manifest = MacPlist::read($seal);
    $entry = $manifest['files2']['Frameworks/Child.app'];
    appCheck($entry['cdhash'] instanceof MacPlistData
        && strlen($entry['cdhash']->bytes) === 20
        && str_starts_with($entry['requirement'], 'cdhash H"'),
        'parent seals nested signed bundle by cdhash and requirement');
    appCheck($manifest['files2']['Frameworks/Math.framework']['cdhash'] instanceof MacPlistData
        && is_file($framework . '/Versions/A/_CodeSignature/CodeResources'),
        'parent seals versioned framework by cdhash');
    $helperSeal = $manifest['files2']['MacOS/other-helper'];
    appCheck($helperSeal['cdhash'] instanceof MacPlistData
        && strlen($helperSeal['cdhash']->bytes) === 20, 'parent seals separate Mach-O helper');
    $hash = $manifest['files2']['Resources/hello.txt']['hash2'];
    appCheck($hash instanceof MacPlistData && strlen($hash->bytes) === 32,
        'CodeResources files2 stores raw SHA-256');
    appCheck(!isset($manifest['files2']['Info.plist'])
        && !isset($manifest['files2']['MacOS/rcmaker-desktop']), 'Info.plist/main executable excluded');
    $original = file_get_contents($app . '/Contents/Resources/hello.txt');
    file_put_contents($app . '/Contents/Resources/hello.txt', 'tampered');
    appReject(static fn () => MacAppSigner::verify($app), 'detect changed bundled resources');
    file_put_contents($app . '/Contents/Resources/hello.txt', $original);

    appReject(static function () use ($app): void {
        $path = $app . '/Contents/Resources/added.bin';
        file_put_contents($path, 'extra');
        try {
            MacAppSigner::verify($app);
        } finally {
            unlink($path);
        }
    }, 'detect unexpected added resource');

    if (function_exists('symlink') && @symlink('hello.txt', $app . '/Contents/Resources/link')) {
        MacAppSigner::sign($app);
        appCheck(MacAppSigner::verify($app)['verified'], 'seal relative symbolic links');
        $sealed = MacPlist::read($seal);
        appCheck($sealed['files2']['Resources/link']['symlink'] === 'hello.txt', 'symlink target stored in resource plist');
    } else {
        echo "SKIP symlink creation unavailable on this host\n";
    }

    MacosDesktopBundle::archive($app, $zipFile);
    $zip = new ZipArchive();
    appCheck($zip->open($zipFile) === true, 'open signed bundle ZIP');
    appCheck($zip->locateName('rcmaker-desktop.app/Contents/_CodeSignature/CodeResources') !== false,
        'ZIP includes CodeResources signature');
    $main = 'rcmaker-desktop.app/Contents/MacOS/rcmaker-desktop';
    appCheck($zip->getExternalAttributesName($main, $os, $mode)
        && $os === ZipArchive::OPSYS_UNIX && (($mode >> 16) & 0170000) === 0100000,
        'ZIP preserves Unix mode for Mach-O');
    if ($zip->locateName('rcmaker-desktop.app/Contents/Resources/link') !== false) {
        appCheck($zip->getExternalAttributesName('rcmaker-desktop.app/Contents/Resources/link', $os, $mode)
            && (($mode >> 16) & 0170000) === 0120000,
            'ZIP preserves symbolic link type');
    }
    $zip->close();

    mkdir($temp . '/config');
    file_put_contents($temp . '/config/desktop.php', "<?php return ['icon' => 'desktop-icon.png'];\n");
    $iconBytes = testPng();
    file_put_contents($temp . '/desktop-icon.png', $iconBytes);
    $iconApp = $temp . '/Icon.app';
    MacosDesktopBundle::write(
        $iconApp, $app . '/Contents/MacOS/rcmaker-desktop', $temp, 'Icon Example'
    );
    $icns = file_get_contents($iconApp . '/Contents/Resources/rcmaker.icns');
    appCheck(substr($icns, 0, 4) === 'icns'
        && unpack('N', substr($icns, 4, 4))[1] === strlen($icns)
        && substr($icns, 8, 4) === 'icp4',
        'desktop.icon PNG is packaged as a valid ICNS container');
    appCheck(str_contains(file_get_contents($iconApp . '/Contents/Info.plist'), '<key>CFBundleIconFile</key>'),
        'Info.plist references the installed ICNS resource');
    appCheck(MacAppSigner::sign($iconApp)['verified'] && MacAppSigner::verify($iconApp)['verified'],
        'sign and verify desktop icon resource through configured build entry');
    file_put_contents($temp . '/desktop-icon.png', substr_replace($iconBytes, "\0\0\0\0", 29, 4));
    appReject(
        static fn () => MacosDesktopBundle::write(
            $temp . '/BadIcon.app', $app . '/Contents/MacOS/rcmaker-desktop', $temp, 'Bad Icon'
        ),
        'corrupt PNG icon fails loudly during bundle generation'
    );
} finally {
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($temp, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $entry) {
        if ($entry->isLink() || $entry->isFile()) {
            unlink($entry->getPathname());
        } else {
            rmdir($entry->getPathname());
        }
    }
    rmdir($temp);
}
