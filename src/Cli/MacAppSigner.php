<?php

declare(strict_types=1);

namespace RC\Cli;

require_once __DIR__ . '/MacPlist.php';
require_once __DIR__ . '/MachOCodeSign.php';
require_once __DIR__ . '/MacosMicro.php';

use RuntimeException;
use Throwable;

/**
 * Recursively sign and verify macOS bundles, without invoking native signing tools.
 *
 * A custom Mach-O callback has the signature ($path, $options): array, and must
 * return the same architecture records as MachOCodeSign::sign(). It can preserve
 * the layout of a Micro executable while signing, including FAT slice metadata.
 */
final class MacAppSigner
{
    private const BUNDLE_SUFFIXES = ['.app', '.appex', '.xpc', '.framework', '.bundle', '.plugin'];
    private const MACHO_MAGIC = [
        'feedface', 'cefaedfe', 'feedfacf', 'cffaedfe',
        'cafebabe', 'bebafeca', 'cafebabf', 'bfbafeca',
    ];

    public static function sign(string $appPath, ?callable $signMachO = null): array
    {
        $signMachO ??= [MacosMicro::class, 'resign'];
        return self::execute($appPath, $signMachO, false);
    }

    public static function verify(string $appPath): array
    {
        return self::execute($appPath, null, true);
    }

    private static function execute(string $path, ?callable $signMachO, bool $verify): array
    {
        if (self::isLink($path) || !is_dir($path) || !str_ends_with(strtolower($path), '.app')) {
            throw new RuntimeException('macOS signing requires an actual .app directory: ' . $path);
        }
        $root = realpath($path);
        if ($root === false) {
            throw new RuntimeException('Cannot resolve app directory: ' . $path);
        }
        try {
            $bundle = self::processBundle($root, $root, $verify, $signMachO);
            return [
                'path' => $root,
                'identifier' => $bundle['identifier'],
                'architectures' => $bundle['architectures'],
                'code_resources' => $bundle['code_resources'],
                'verified' => true,
            ];
        } catch (Throwable $error) {
            throw new RuntimeException(
                'macOS ' . ($verify ? 'verification' : 'signing') . ' failed in '
                . $root . ': ' . $error->getMessage(), 0, $error
            );
        }
    }

    private static function processBundle(string $path, string $appRoot, bool $verify, ?callable $signMachO): array
    {
        if (self::isFramework($path) && is_dir($path . '/Versions')) {
            $versions = $path . '/Versions';
            $results = [];
            foreach (self::entries($versions) as $name) {
                $entry = $versions . '/' . $name;
                if (self::isLink($entry)) {
                    self::linkTarget($entry, $appRoot);
                } elseif (is_dir($entry)) {
                    $results[$name] = self::processOne(
                        $entry, $appRoot, $verify, $signMachO, basename($path, '.framework')
                    );
                } else {
                    throw new RuntimeException('Unexpected framework version entry: ' . $entry);
                }
            }
            if ($results === []) {
                throw new RuntimeException('No real framework version directory: ' . $versions);
            }
            foreach (self::entries($path) as $name) {
                if ($name !== 'Versions') {
                    $entry = $path . '/' . $name;
                    if (!self::isLink($entry)) {
                        throw new RuntimeException('Unexpected real file at versioned framework root: ' . $entry);
                    }
                    self::linkTarget($entry, $appRoot);
                }
            }
            $current = $versions . '/Current';
            if (self::isLink($current)) {
                $actual = realpath($current);
                if ($actual === false || self::normalized(dirname($actual)) !== self::normalized($versions)
                    || !isset($results[basename($actual)])) {
                    throw new RuntimeException('Invalid framework Versions/Current: ' . $current);
                }
                return $results[basename($actual)];
            }
            if (count($results) !== 1) {
                throw new RuntimeException('Multi-version framework requires Versions/Current: ' . $versions);
            }
            return reset($results);
        }

        return self::processOne(
            $path, $appRoot, $verify, $signMachO,
            self::isFramework($path) ? basename($path, '.framework') : null
        );
    }

    private static function processOne(
        string $bundle,
        string $appRoot,
        bool $verify,
        ?callable $signMachO,
        ?string $frameworkName
    ): array {
        $shallow = $frameworkName !== null;
        $contents = $shallow ? $bundle : $bundle . '/Contents';
        $infoRel = $shallow ? 'Resources/Info.plist' : 'Info.plist';
        $info = $contents . '/' . $infoRel;
        if (self::isLink($contents) || !is_dir($contents) || self::isLink($info) || !is_file($info)) {
            throw new RuntimeException('Missing or symlinked bundle contents/Info.plist: ' . $bundle);
        }
        self::assertContained($contents, $appRoot);
        self::assertContained($info, $appRoot);
        $infoBytes = self::readFile($info);
        $plist = MacPlist::decode($infoBytes);
        if (!is_array($plist)) {
            throw new RuntimeException('Info.plist requires a dictionary: ' . $info);
        }
        $identifier = $plist['CFBundleIdentifier'] ?? null;
        $executableName = $plist['CFBundleExecutable'] ?? $frameworkName;
        if (!is_string($identifier) || $identifier === '' || str_contains($identifier, "\0")
            || !is_string($executableName) || $executableName === ''
            || $executableName === '.' || $executableName === '..'
            || str_contains($executableName, '/') || str_contains($executableName, '\\')) {
            throw new RuntimeException('Invalid CFBundleIdentifier or CFBundleExecutable: ' . $info);
        }
        $mainRel = $shallow ? $executableName : 'MacOS/' . $executableName;
        $main = $contents . '/' . $mainRel;
        if (self::isLink($main) || !is_file($main) || !self::isMachO($main)) {
            throw new RuntimeException('Missing or invalid real main Mach-O executable: ' . $main);
        }
        self::assertContained($main, $appRoot);

        $files = [];
        $files2 = [];
        self::sealDirectory(
            $contents, '', $appRoot, $mainRel, $infoRel, $identifier,
            $shallow, $verify, $signMachO, $files, $files2
        );
        $manifest = [
            'files' => $files,
            'files2' => $files2,
            'rules' => self::rules($shallow),
            'rules2' => self::rules2($shallow),
        ];
        $sealPath = $contents . '/_CodeSignature/CodeResources';
        if ($verify) {
            if (self::isLink($sealPath) || !is_file($sealPath)) {
                throw new RuntimeException('Missing CodeResources: ' . $sealPath);
            }
            $sealBytes = self::readFile($sealPath);
            if (MacPlist::decode($sealBytes) != $manifest) {
                throw new RuntimeException('CodeResources hash, link or rule mismatch: ' . $sealPath);
            }
            $signed = MachOCodeSign::verify($main, [1 => $infoBytes, 3 => $sealBytes]);
        } else {
            $signatureDirectory = $contents . '/_CodeSignature';
            if (!is_dir($signatureDirectory) && !@mkdir($signatureDirectory, 0755)) {
                throw new RuntimeException('Cannot create signature directory: ' . $signatureDirectory);
            }
            if (self::isLink($signatureDirectory) || self::isLink($sealPath)) {
                throw new RuntimeException('Signature output cannot be a symlink: ' . $signatureDirectory);
            }
            $sealBytes = MacPlist::encode($manifest);
            if (@file_put_contents($sealPath, $sealBytes) !== strlen($sealBytes)) {
                throw new RuntimeException('Cannot write CodeResources: ' . $sealPath);
            }
            $signed = self::signBinary($main, [
                'identifier' => $identifier,
                'special_slots' => [1 => $infoBytes, 3 => $sealBytes],
            ], $signMachO);
            $checked = MachOCodeSign::verify($main, [1 => $infoBytes, 3 => $sealBytes]);
            if (($signed['architectures'] ?? null) != ($checked['architectures'] ?? null)) {
                throw new RuntimeException('Signed Mach-O architecture verification mismatch: ' . $main);
            }
        }
        self::assertSignedIdentifier($signed, $identifier, $main);
        return [
            'identifier' => $identifier,
            'architectures' => $signed['architectures'],
            'code_resources' => $sealPath,
        ];
    }

    /** @param array<string,mixed> $files
     *  @param array<string,mixed> $files2
     */
    private static function sealDirectory(
        string $contents,
        string $relative,
        string $appRoot,
        string $mainRel,
        string $infoRel,
        string $identifier,
        bool $shallow,
        bool $verify,
        ?callable $signMachO,
        array &$files,
        array &$files2
    ): void {
        $directory = $relative === '' ? $contents : $contents . '/' . $relative;
        self::assertContained($directory, $appRoot);
        foreach (self::entries($directory) as $name) {
            $rel = $relative === '' ? $name : $relative . '/' . $name;
            $entry = $contents . '/' . $rel;
            if ($rel === $mainRel || $rel === $infoRel || $rel === 'PkgInfo'
                || $rel === '_CodeSignature' || $rel === '_MASReceipt'
                || $name === '.DS_Store' || ($shallow && $rel === 'Resources/PkgInfo')) {
                continue;
            }
            if (self::isLink($entry)) {
                $files2[$rel] = ['symlink' => self::linkTarget($entry, $appRoot)];
                continue;
            }
            if (is_dir($entry)) {
                if (self::isBundle($entry)) {
                    if (!self::isCodeDirectory($rel)) {
                        throw new RuntimeException('Nested bundle is outside a standard code directory: ' . $entry);
                    }
                    $signed = self::processBundle($entry, $appRoot, $verify, $signMachO);
                    $files2[$rel] = self::codeEntry($signed, $rel);
                } else {
                    self::sealDirectory(
                        $contents, $rel, $appRoot, $mainRel, $infoRel,
                        $identifier, $shallow, $verify, $signMachO, $files, $files2
                    );
                }
                continue;
            }
            if (!is_file($entry)) {
                throw new RuntimeException('Unsupported bundle filesystem entry: ' . $entry);
            }
            if (self::isMachO($entry)) {
                $nestedId = $identifier . '.' . pathinfo($name, PATHINFO_FILENAME);
                $signed = $verify
                    ? MachOCodeSign::verify($entry)
                    : self::signBinary($entry, ['identifier' => $nestedId], $signMachO);
                if (self::isCodeDirectory($rel)) {
                    $files2[$rel] = self::codeEntry($signed, $rel);
                    continue;
                }
            }
            $sha256 = @hash_file('sha256', $entry, true);
            $sha1 = @hash_file('sha1', $entry, true);
            if (!is_string($sha256) || !is_string($sha1)) {
                throw new RuntimeException('Cannot hash bundle resource: ' . $entry);
            }
            $optional = self::isOptional($rel);
            $files2[$rel] = [
                'hash' => MacPlist::data($sha1),
                'hash2' => MacPlist::data($sha256),
            ];
            if ($optional) {
                $files2[$rel]['optional'] = true;
            }
            if (self::isLegacyResource($rel, $shallow)) {
                $files[$rel] = $optional
                    ? ['hash' => MacPlist::data($sha1), 'optional' => true]
                    : MacPlist::data($sha1);
            }
        }
    }

    private static function signBinary(string $path, array $options, ?callable $signMachO): array
    {
        if ($signMachO === null) {
            throw new RuntimeException('No Mach-O signing callback for: ' . $path);
        }
        try {
            $signed = $signMachO($path, $options);
            if (!is_array($signed)) {
                throw new RuntimeException('Mach-O signer returned an invalid result');
            }
            $verified = MachOCodeSign::verify($path, $options['special_slots'] ?? []);
            if (($signed['architectures'] ?? null) != ($verified['architectures'] ?? null)) {
                throw new RuntimeException('Mach-O signer result differs from verified signature');
            }
            return $verified;
        } catch (Throwable $error) {
            throw new RuntimeException('Mach-O signing failed at ' . $path . ': ' . $error->getMessage(), 0, $error);
        }
    }

    private static function codeEntry(array $signed, string $location): array
    {
        $architectures = $signed['architectures'] ?? null;
        if (!is_array($architectures) || $architectures === []) {
            throw new RuntimeException('Missing signed architecture at: ' . $location);
        }
        $hashes = [];
        foreach ($architectures as $architecture) {
            $hash = $architecture['cdhash'] ?? null;
            if (!is_string($hash) || !preg_match('/^[a-f0-9]{40}$/i', $hash)) {
                throw new RuntimeException('Malformed cdhash at: ' . $location);
            }
            $hashes[] = strtolower($hash);
        }
        $hashes = array_values(array_unique($hashes));
        $clauses = array_map(static fn (string $hash): string => 'cdhash H"' . $hash . '"', $hashes);
        $requirement = count($clauses) === 1
            ? $clauses[0]
            : implode(' or ', array_map(static fn (string $value): string => '(' . $value . ')', $clauses));
        return ['cdhash' => MacPlist::data(hex2bin($hashes[0])), 'requirement' => $requirement];
    }

    private static function assertSignedIdentifier(array $signed, string $expected, string $file): void
    {
        $architectures = $signed['architectures'] ?? [];
        if (!is_array($architectures) || $architectures === []) {
            throw new RuntimeException('Missing signed main Mach-O architecture: ' . $file);
        }
        foreach ($architectures as $architecture) {
            if (($architecture['identifier'] ?? null) !== $expected) {
                throw new RuntimeException('Signed main executable identifier differs from Info.plist: ' . $file);
            }
        }
    }

    private static function rules(bool $shallow): array
    {
        return [
            '^version.plist$' => true,
            '^Resources/' => true,
            '^Resources/.*\\.lproj/' => ['optional' => true, 'weight' => 1000.0],
            '^Resources/Base\\.lproj/' => ['weight' => 1010.0],
            '^Resources/.*\\.lproj/locversion.plist$' => ['omit' => true, 'weight' => 1100.0],
        ];
    }

    private static function rules2(bool $shallow): array
    {
        $rules = [
            '^.*' => true,
            '.*\\.dSYM($|/)' => ['weight' => 11.0],
            '^(.*/)?\\.DS_Store$' => ['omit' => true, 'weight' => 2000.0],
            '^Info\\.plist$' => ['omit' => true, 'weight' => 20.0],
            '^PkgInfo$' => ['omit' => true, 'weight' => 20.0],
            '^version\\.plist$' => ['weight' => 20.0],
            '^embedded\\.provisionprofile$' => ['weight' => 20.0],
            '^Resources/' => ['weight' => 20.0],
            '^Resources/.*\\.lproj/' => ['optional' => true, 'weight' => 1000.0],
            '^Resources/Base\\.lproj/' => ['weight' => 1010.0],
            '^Resources/.*\\.lproj/locversion.plist$' => ['omit' => true, 'weight' => 1100.0],
        ];
        $rules['^[^/]+$'] = ['nested' => true, 'weight' => 10.0];
        $rules['^(Frameworks|SharedFrameworks|PlugIns|Plug-ins|XPCServices|Helpers|MacOS|Library/(Automator|Spotlight|LoginItems|LaunchServices))/']
            = ['nested' => true, 'weight' => 10.0];
        if ($shallow) {
            $rules['^Resources/Info\\.plist$'] = ['omit' => true, 'weight' => 20.0];
        }
        return $rules;
    }

    private static function isCodeDirectory(string $relative): bool
    {
        return preg_match(
            '~^(?:Frameworks|SharedFrameworks|PlugIns|Plug-ins|XPCServices|Helpers|MacOS|Library/(?:Automator|Spotlight|LoginItems|LaunchServices))/~',
            $relative
        ) === 1;
    }

    private static function isLegacyResource(string $relative, bool $shallow): bool
    {
        return $relative === 'version.plist' || str_starts_with($relative, 'Resources/')
            || ($shallow && str_starts_with($relative, 'Resources/'));
    }

    private static function isOptional(string $relative): bool
    {
        return preg_match('~^Resources/(?!Base\\.lproj/)[^/]+\\.lproj/~', $relative) === 1
            && !str_ends_with($relative, '/locversion.plist');
    }

    private static function isFramework(string $path): bool
    {
        return str_ends_with(strtolower($path), '.framework');
    }

    private static function isBundle(string $path): bool
    {
        foreach (self::BUNDLE_SUFFIXES as $suffix) {
            if (str_ends_with(strtolower($path), $suffix)) {
                return true;
            }
        }
        return false;
    }

    private static function isMachO(string $path): bool
    {
        $handle = @fopen($path, 'rb');
        if (!is_resource($handle)) {
            throw new RuntimeException('Cannot inspect bundle file: ' . $path);
        }
        try {
            $signature = fread($handle, 4);
        } finally {
            fclose($handle);
        }
        return is_string($signature) && strlen($signature) === 4
            && in_array(bin2hex($signature), self::MACHO_MAGIC, true);
    }

    /** @return list<string> */
    private static function entries(string $directory): array
    {
        $entries = @scandir($directory, SCANDIR_SORT_ASCENDING);
        if (!is_array($entries)) {
            throw new RuntimeException('Cannot enumerate bundle directory: ' . $directory);
        }
        return array_values(array_filter($entries, static fn (string $name): bool => $name !== '.' && $name !== '..'));
    }

    private static function isLink(string $path): bool
    {
        return is_link($path)
            || (class_exists(Filesystem::class) && Filesystem::isLinkPath($path));
    }

    private static function linkTarget(string $path, string $appRoot): string
    {
        $target = @readlink($path);
        if (!is_string($target) || $target === '' || str_contains($target, "\0")
            || str_starts_with($target, '/') || preg_match('~^[a-zA-Z]:[\\\\/]~', $target)) {
            throw new RuntimeException('Invalid or absolute bundle symlink: ' . $path);
        }
        self::assertContained($path, $appRoot);
        $resolved = realpath($path);
        if ($resolved === false) {
            throw new RuntimeException('Broken or cyclic bundle symlink: ' . $path);
        }
        if (preg_match('~(?:^|/)(?:_CodeSignature|_MASReceipt)(?:/|$)~', self::normalized($resolved))) {
            throw new RuntimeException('Bundle symlink enters a signature directory: ' . $path);
        }
        return $target;
    }

    private static function assertContained(string $path, string $root): void
    {
        $actual = realpath($path);
        if ($actual === false) {
            throw new RuntimeException('Cannot resolve bundle path: ' . $path);
        }
        $realPath = self::normalized($actual);
        $realRoot = rtrim(self::normalized($root), '/');
        if ($realPath !== $realRoot && !str_starts_with($realPath, $realRoot . '/')) {
            throw new RuntimeException('Bundle path escapes application root: ' . $path);
        }
    }

    private static function normalized(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        return PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path;
    }

    private static function readFile(string $path): string
    {
        $data = @file_get_contents($path);
        if (!is_string($data)) {
            throw new RuntimeException('Cannot read bundle file: ' . $path);
        }
        return $data;
    }
}
