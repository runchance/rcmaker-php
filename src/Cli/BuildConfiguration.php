<?php

declare(strict_types=1);

namespace RC\Cli;

use JsonException;
use RuntimeException;

/** Remember the last successful build as data, using the current runtime on reuse. */
final class BuildConfiguration
{
    public static function load(string $root): ?array
    {
        $path = self::path($root);
        if (!is_file($path)) { return null; }
        $contents = file_get_contents($path);
        if ($contents === false) { throw new RuntimeException('Cannot read config/build.conf.'); }
        try {
            $configuration = json_decode($contents, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new RuntimeException('Invalid JSON in config/build.conf.', 0, $error);
        }
        if (!is_array($configuration) || ($configuration['schema'] ?? null) !== 1
            || !is_array($configuration['options'] ?? null)) {
            throw new RuntimeException('Unsupported build configuration in config/build.conf.');
        }
        return self::normalize($configuration['options']);
    }

    public static function save(string $root, #[\SensitiveParameter] array $options): void
    {
        $configuration = ['schema' => 1, 'options' => self::normalize($options)];
        try {
            $contents = json_encode($configuration, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
                | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        } catch (JsonException $error) {
            throw new RuntimeException('Cannot encode config/build.conf.', 0, $error);
        }
        $path = self::path($root);
        [$temporary, $stream] = Filesystem::temporaryFile($path, 'rcmaker-build-config');
        try {
            Filesystem::writeToStream($stream, $contents);
            if (!fflush($stream)) { throw new RuntimeException('Cannot flush config/build.conf.'); }
            $closed = fclose($stream);
            $stream = null;
            if (!$closed) { throw new RuntimeException('Cannot finish config/build.conf.'); }
            Filesystem::publishFile($temporary, $path);
        } finally {
            if (is_resource($stream)) { fclose($stream); }
            if (is_file($temporary)) { @unlink($temporary); }
        }
    }

    private static function normalize(#[\SensitiveParameter] array $options): array
    {
        $defaults = [
            'mode' => 'cli',
            'desktop-app' => null,
            'desktop-icon' => null,
            'micro-sfx' => '',
            'platform' => 'auto',
            'arch' => 'auto',
            'exclude-files' => '',
            'encrypt' => false,
            'static-encryption' => null,
            'custom-ini' => '',
            'component-profile' => ['mode' => 'full'],
        ];
        $options = array_replace($defaults, array_intersect_key($options, $defaults));
        foreach (['mode', 'micro-sfx', 'platform', 'arch', 'exclude-files', 'custom-ini'] as $key) {
            if (!is_string($options[$key])) {
                throw new RuntimeException('Invalid build configuration field: ' . $key);
            }
        }
        if (!in_array($options['mode'], ['cli', 'desktop'], true)
            || !is_bool($options['encrypt'])
            || ($options['desktop-app'] !== null && !is_string($options['desktop-app']))
            || ($options['desktop-icon'] !== null && !is_string($options['desktop-icon']))
            || !is_array($options['component-profile'])) {
            throw new RuntimeException('Invalid build options in config/build.conf.');
        }
        $options['platform'] = ArtifactRepository::normalizePlatform($options['platform']);
        $options['arch'] = ArtifactRepository::normalizeArch($options['arch']);
        ArtifactRepository::assertTarget($options['platform'], $options['arch']);
        $options['component-profile'] = BuildComponents::normalize($options['component-profile']);
        $selection = $options['static-encryption'];
        if ($selection === false) { $selection = null; }
        if ($selection !== null) {
            if (!is_array($selection)) { throw new RuntimeException('Invalid saved static encryption selection.'); }
            $applications = $selection['applications'] ?? [];
            $selected = $selection['selected'] ?? (is_array($applications) ? array_keys($applications) : []);
            if (!is_array($selected) || !array_is_list($selected) || $selected === []) {
                throw new RuntimeException('Saved static encryption requires selected applications.');
            }
            foreach ($selected as $name) {
                if ((!is_string($name) && !is_int($name)) || (string) $name === '') {
                    throw new RuntimeException('Invalid saved static application name.');
                }
            }
            $algorithm = $selection['algorithm'] ?? 'aes-256-gcm';
            if (!in_array($algorithm, ['aes-256-gcm', 'xchacha20-poly1305'], true)) {
                throw new RuntimeException('Invalid saved static encryption algorithm.');
            }
            // Resolve directories and source ciphers from current application configuration when building.
            $extensions = $selection['extensions'] ?? '*';
            if (!is_string($extensions) && !is_array($extensions)) {
                throw new RuntimeException('Invalid saved static encryption extensions.');
            }
            $saved = [
                'selected' => array_values(array_unique($selected)),
                'extensions' => \RC\StaticFile\Cipher::normalizeExtensions($extensions),
                'algorithm' => $algorithm,
            ];
            if (isset($selection['max_file_size'])) {
                if (!is_int($selection['max_file_size']) || $selection['max_file_size'] < 0
                    || $selection['max_file_size'] > PHP_INT_MAX - 129) {
                    throw new RuntimeException('Invalid saved static file size limit.');
                }
                $saved['max_file_size'] = $selection['max_file_size'];
            }
            $selection = $saved;
        }
        $options['static-encryption'] = $selection;
        return $options;
    }

    private static function path(string $root): string
    {
        $directory = Filesystem::resolvePath($root) . '/config';
        if (Filesystem::isLinkPath($directory)) {
            throw new RuntimeException('Build configuration directory cannot be a link.');
        }
        if (file_exists($directory) && !is_dir($directory)) {
            throw new RuntimeException('Build configuration parent is not a directory.');
        }
        return Filesystem::fileTarget($directory . '/build.conf');
    }
}
