<?php

declare(strict_types=1);

namespace App\Tests;

use PHPUnit\Framework\TestCase;

final class ComposerStableLockTest extends TestCase
{
    public function testNativeDependenciesMatchProjectChannelAndLockIsFresh(): void
    {
        $root = dirname(__DIR__);
        $composer = json_decode(
            (string) file_get_contents($root.'/composer.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $lock = json_decode(
            (string) file_get_contents($root.'/composer.lock'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        // Project metadata is private and normally absent from a CI clone.
        // Infer the channel from the root Core constraint when it is absent.
        $metadataPath = $root.'/.symsvel/project.json';
        $metadata = is_file($metadataPath)
            ? json_decode((string) file_get_contents($metadataPath), true, 512, JSON_THROW_ON_ERROR)
            : [];
        $channel = $this->assertNativeConstraints($composer, $metadata);

        // Equivalent to Composer\Package\Locker::getContentHash(), using
        // Composer's JsonFile::encode($relevantContent, 0) representation.
        $keys = array_fill_keys([
            'name', 'version', 'require', 'require-dev', 'conflict',
            'replace', 'provide', 'minimum-stability', 'prefer-stable',
            'repositories', 'extra',
        ], true);
        $relevant = array_intersect_key($composer, $keys);
        if (isset($composer['config']['platform'])) {
            $relevant['config']['platform'] = $composer['config']['platform'];
        }
        ksort($relevant);
        self::assertSame(md5(json_encode($relevant, JSON_THROW_ON_ERROR)), $lock['content-hash']);

        $packages = array_merge($lock['packages'], $lock['packages-dev']);
        foreach (['symsvel-framework/core', 'symsvel-framework/tooling'] as $name) {
            $matches = array_values(array_filter(
                $packages,
                static fn (array $package): bool => ($package['name'] ?? null) === $name,
            ));
            self::assertCount(1, $matches, $name.' missing from lock');
            $package = $matches[0];
            $version = $package['version'];
            if ($channel === 'dev') {
                self::assertSame('dev-dev', $version);
            } else {
                self::assertMatchesRegularExpression('/^v\d+\.\d+\.\d+$/D', $version);
                $minimum = $name === 'symsvel-framework/tooling' ? '1.5.0' : '1.3.0';
                self::assertTrue(version_compare(ltrim($version, 'v'), $minimum, '>='), $name.' version too old: '.$version);
            }
            self::assertMatchesRegularExpression('/^[a-f0-9]{40}$/D', $package['source']['reference']);
            self::assertSame($package['source']['reference'], $package['dist']['reference']);
            $slug = substr($name, strlen('symsvel-framework/'));
            self::assertSame(
                'https://api.github.com/repos/Symsvel-Framework/symsvel-'.$slug.'/zipball/'.$package['source']['reference'],
                $package['dist']['url'],
            );
        }
    }
    public function testBumpedStableAndDevProjectConstraintsWithoutPrivateMetadata(): void
    {
        $manifest = [
            'require' => ['symsvel-framework/core' => '^1.4'],
            'require-dev' => ['symsvel-framework/tooling' => '^1.7.2'],
        ];
        self::assertSame('stable', $this->assertNativeConstraints($manifest, []));
        $manifest['require']['symsvel-framework/core'] = 'dev-dev';
        $manifest['require-dev']['symsvel-framework/tooling'] = 'dev-dev';
        self::assertSame('dev', $this->assertNativeConstraints($manifest, []));
    }

    private function assertNativeConstraints(array $composer, array $metadata): string
    {
        $core = $composer['require']['symsvel-framework/core'] ?? null;
        $tooling = $composer['require-dev']['symsvel-framework/tooling'] ?? null;
        self::assertIsString($core);
        self::assertIsString($tooling);
        $channel = $metadata['channel'] ?? ($core === 'dev-dev' ? 'dev' : 'stable');
        self::assertContains($channel, ['stable', 'dev']);
        if ($channel === 'dev') {
            self::assertSame('dev-dev', $core);
            self::assertSame('dev-dev', $tooling);
        } else {
            // Composer validates the actual constraint/lock pairing. Allow
            // stable projects to bump their root requirements independently.
            foreach ([$core, $tooling] as $constraint) {
                self::assertNotSame('', trim($constraint));
                self::assertStringNotContainsString('dev', strtolower($constraint));
            }
        }
        return $channel;
    }

}
