<?php

declare(strict_types=1);

namespace App\Setup;

use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use SymSvel\Module\Documents\DocumentsBundle;
use SymSvel\Tooling\Installation\DocumentStorageProvisioner;

/** Setup-only adapter; the filesystem layout and URL validation belong to Tooling. */
final class DocumentStorageSetup
{
    public static function available(): bool
    {
        return class_exists(DocumentsBundle::class);
    }

    /** @return array<string, string> */
    public static function prepare(string $backend, mixed $publicUrl, bool $production): array
    {
        if (!self::available()) {
            return [];
        }
        if (!is_string($publicUrl)) {
            throw new \InvalidArgumentException(self::text('documents.provision.invalid_public_url'));
        }
        if (!class_exists(DocumentStorageProvisioner::class)
            || !method_exists(DocumentStorageProvisioner::class, 'prepareEnvironment')) {
            throw new \RuntimeException(self::text('setup.documents.incompatible_tooling'));
        }
        try {
            $provisioner = new DocumentStorageProvisioner();
            $uid = $production ? null : self::qualifiedLocalWriterUid();
            if ($uid !== null) {
                if (!method_exists($provisioner, 'prepareQualifiedLocalEnvironment')) {
                    throw new \RuntimeException('setup.documents.incompatible_tooling');
                }
                return $provisioner->prepareQualifiedLocalEnvironment($backend, $publicUrl, $uid);
            }
            return $provisioner->prepareEnvironment($backend, $publicUrl, $production);
        } catch (\InvalidArgumentException|\RuntimeException $error) {
            $key = $error->getMessage();
            if (!in_array($key, [
                'documents.provision.invalid_public_url',
                'documents.provision.invalid_backend',
                'documents.provision.unsafe_path',
                'documents.provision.create_failed',
                'documents.provision.probe_failed',
                'documents.provision.probe_cleanup_failed',
                'documents.provision.identity_mismatch',
                'documents.provision.unsafe_permissions',
                'setup.documents.incompatible_tooling',
            ], true)) {
                $key = 'setup.documents.failed';
            }
            throw new \InvalidArgumentException(self::text($key), 0, $error);
        }
    }

    /** Trusted CLI process environment only; never read a UID from an HTTP form. */
    public static function localWriterUid(): ?int
    {
        if (PHP_SAPI !== 'cli-server' || !self::available()) {
            return null;
        }
        $value = getenv('SYMSVEL_SETUP_DOCUMENT_WRITER_UID', true);
        if ($value === false || $value === '') {
            return null;
        }
        $uid = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($uid === false) {
            throw new \InvalidArgumentException(self::text('setup.documents.writer_handoff'));
        }

        $account = getenv('SYMSVEL_HTTP_USER', true);
        if (is_string($account) && $account !== '') {
            self::assertWriterAccount($account, $uid);
        }

        return $uid;
    }

    /** Match the CLI-selected account to the UID passed to the volume probe. */
    public static function assertWriterAccount(string $account, int $uid): void
    {
        $identity = function_exists('posix_getpwnam') ? posix_getpwnam($account) : false;
        if ($uid <= 0 || $identity === false || $identity['uid'] !== $uid) {
            throw new \InvalidArgumentException(self::text('setup.documents.writer_changed'));
        }
    }

    /** Set exclusively by the CLI after the physical writer probe succeeds. */
    public static function qualifiedLocalWriterUid(): ?int
    {
        if (PHP_SAPI !== 'cli-server' || getenv('SYMSVEL_SETUP_DOCUMENT_WRITER_QUALIFIED', true) !== '1') {
            return null;
        }
        $uid = self::localWriterUid();
        if ($uid === null) {
            throw new \InvalidArgumentException(self::text('setup.documents.writer_handoff'));
        }
        return $uid;
    }

    /** Local finalization must not advertise a ready volume under the wrong UID. */
    public static function assertLocalWriter(string $backend, ?int $uid): void
    {
        if ($uid === null || !self::available()) {
            return;
        }
        if (!method_exists(DocumentStorageProvisioner::class, 'assertExpectedPosixWriter')) {
            throw new \InvalidArgumentException(self::text('setup.documents.incompatible_tooling'));
        }
        try {
            (new DocumentStorageProvisioner())->assertExpectedPosixWriter($backend, $uid);
        } catch (\RuntimeException $error) {
            throw new \InvalidArgumentException(self::text('setup.documents.writer_handoff'), 0, $error);
        }
    }

    /** New fields use Symfony's native translator even before the Kernel boots. */
    public static function text(string $key, ?string $locale = null): string
    {
        $locale ??= Request::createFromGlobals()->getPreferredLanguage(['en', 'fr']) ?? 'en';
        $translator = new Translator(in_array($locale, ['en', 'fr'], true) ? $locale : 'en');
        $translator->setFallbackLocales(['en']);
        $translator->addLoader('yaml', new YamlFileLoader());
        foreach (['en', 'fr'] as $language) {
            $translator->addResource('yaml', dirname(__DIR__, 2).'/translations/setup_documents.'.$language.'.yaml', $language, 'setup_documents');
            if (class_exists(DocumentStorageProvisioner::class)) {
                $source = (new \ReflectionClass(DocumentStorageProvisioner::class))->getFileName();
                if (is_string($source)) {
                    $catalogue = dirname($source, 3).'/translations/documents_provision.'.$language.'.yaml';
                    if (is_file($catalogue)) {
                        $translator->addResource('yaml', $catalogue, $language, 'setup_documents');
                    }
                }
            }
        }
        $translated = $translator->trans($key, [], 'setup_documents');
        return $translated !== $key ? $translated : $translator->trans('setup.documents.failed', [], 'setup_documents');
    }

    /** Only the two owned parameters can enter the existing environment writers. */
    public static function assertParameters(array $storage): void
    {
        if ([] === $storage) {
            return;
        }
        if (count($storage) !== 2 || !is_string($storage['STORAGE_ROOT'] ?? null)
            || '' === $storage['STORAGE_ROOT'] || !is_string($storage['STORAGE_PUBLIC_URL'] ?? null)) {
            throw new \InvalidArgumentException(self::text('setup.documents.failed'));
        }
    }

    /** Encode and verify literal values with the same parser used at runtime. */
    public static function encode(string $key, string $value): string
    {
        try {
            $encoded = str_replace('$', '\\$', json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $parsed = (new Dotenv())->parse($key.'='.$encoded."\n");
            if (($parsed[$key] ?? null) === $value) {
                return $encoded;
            }
        } catch (\Throwable) {
            // Do not expose a path or a raw dotenv diagnostic on the setup page.
        }
        throw new \InvalidArgumentException(self::text('setup.documents.failed'));
    }
}
