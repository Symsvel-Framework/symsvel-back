<?php

declare(strict_types=1);

namespace App\Tests\Setup;

use App\Setup\DocumentStorageSetup;
use App\Setup\ProductionEnvironmentWriter;
use App\Setup\StandaloneSetup;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Yaml\Yaml;
use SymSvel\Tooling\Installation\DocumentStorageProvisioner;

final class DocumentStorageSetupTest extends TestCase
{
    private string $workspace;
    private string $backend;

    protected function setUp(): void
    {
        $this->workspace = sys_get_temp_dir().'/symsvel-storage-setup-'.bin2hex(random_bytes(8));
        mkdir($this->workspace, 0700);
        $this->backend = $this->workspace.'/backend';
        mkdir($this->backend, 0700);
    }

    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->workspace, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->workspace);
    }

    public function testNativeDictionariesAndEnglishFallback(): void
    {
        $directory = dirname(__DIR__, 2).'/translations';
        $en = Yaml::parseFile($directory.'/setup_documents.en.yaml');
        $fr = Yaml::parseFile($directory.'/setup_documents.fr.yaml');
        self::assertSame(array_keys($en), array_keys($fr));
        foreach ($en as $key => $message) {
            self::assertNotSame('', trim($message));
            self::assertNotSame('', trim($fr[$key]));
            self::assertSame($message, DocumentStorageSetup::text($key, 'de'));
            self::assertSame($fr[$key], DocumentStorageSetup::text($key, 'fr'));
        }
    }

    public function testSelectedAccountMustMatchTheWriterUid(): void
    {
        foreach (['en', 'fr'] as $locale) {
            $label = DocumentStorageSetup::text('setup.documents.writer_selected', $locale);
            self::assertStringContainsString('%account%', $label);
            self::assertStringContainsString('%uid%', $label);
            self::assertStringContainsString('SYMSVEL_HTTP_USER', DocumentStorageSetup::text('setup.documents.writer_changed', $locale));
        }
        if (!function_exists('posix_getpwuid') || !function_exists('posix_geteuid')) {
            return;
        }
        $uid = posix_geteuid();
        $account = posix_getpwuid($uid);
        self::assertIsArray($account);
        if ($uid > 0) {
            DocumentStorageSetup::assertWriterAccount($account['name'], $uid);
        }
        $this->expectException(\InvalidArgumentException::class);
        DocumentStorageSetup::assertWriterAccount($account['name'], $uid + 1);
    }

    public function testStorageHelpIdentifiesNativePublicDirectoryInBothLanguages(): void
    {
        foreach (['en', 'fr', 'de'] as $locale) {
            $help = DocumentStorageSetup::text('setup.documents.help', $locale);
            foreach (['backend', 'storage/public', 'storage/private', 'storage/system', '/media/'] as $path) {
                self::assertStringContainsString($path, $help);
            }
        }
        self::assertSame(
            DocumentStorageSetup::text('setup.documents.help', 'en'),
            DocumentStorageSetup::text('setup.documents.help', 'de'),
        );
    }

    public function testBothWritersPreserveLiteralStorageAndExistingValues(): void
    {
        $origins = ['back' => 'https://api.example.test', 'bo' => 'https://bo.example.test', 'app' => '', 'front' => ''];
        $storage = ['STORAGE_ROOT' => '/tmp/Projet démo $HOME/storage', 'STORAGE_PUBLIC_URL' => 'https://cdn.example.test/files'];
        $local = new \ReflectionMethod(StandaloneSetup::class, 'writeLocalEnvironment');
        $local->invoke(null, $this->backend, 'sqlite:///%kernel.project_dir%/var/app.sqlite', 'example.test', $origins, 'Example', $storage);
        $path = $this->backend.'/.env.local';
        $dotenv = new Dotenv();
        $values = $dotenv->parse((string) file_get_contents($path));
        self::assertSame($storage['STORAGE_ROOT'], $values['STORAGE_ROOT']);
        self::assertSame($storage['STORAGE_PUBLIC_URL'], $values['STORAGE_PUBLIC_URL']);
        file_put_contents($path, "CUSTOM_SETTING=\"preserved\"\n", FILE_APPEND);
        $storage['STORAGE_PUBLIC_URL'] = '';
        (new ProductionEnvironmentWriter())->write($this->backend, 'sqlite:///%kernel.project_dir%/var/app.sqlite', 'example.test', $origins, 'Example', $storage);
        $content = (string) file_get_contents($path);
        $values = $dotenv->parse($content);
        self::assertSame('', $values['STORAGE_PUBLIC_URL']);
        self::assertSame($storage['STORAGE_ROOT'], $values['STORAGE_ROOT']);
        self::assertSame('preserved', $values['CUSTOM_SETTING']);
        self::assertSame(1, preg_match_all('/^STORAGE_PUBLIC_URL=/m', $content));
        self::assertSame($content, file_get_contents($this->workspace.'/secrets/.env'));
        (new ProductionEnvironmentWriter())->write($this->backend, 'sqlite:///%kernel.project_dir%/var/app.sqlite', 'example.test', $origins, 'Example');
        self::assertSame($storage['STORAGE_ROOT'], $dotenv->parse((string) file_get_contents($path))['STORAGE_ROOT']);
    }

    public function testNativeProvisioningDiagnosticsWhenDocumentsIsInstalled(): void
    {
        if (!DocumentStorageSetup::available()) {
            self::assertSame([], DocumentStorageSetup::prepare($this->backend, [], false));
            return;
        }

        $source = (new \ReflectionClass(DocumentStorageProvisioner::class))->getFileName();
        self::assertIsString($source);
        $directory = dirname($source, 3).'/translations';
        $en = Yaml::parseFile($directory.'/documents_provision.en.yaml');
        $fr = Yaml::parseFile($directory.'/documents_provision.fr.yaml');
        self::assertSame(array_keys($en), array_keys($fr));
        foreach ([
            'documents.provision.probe_failed',
            'documents.provision.probe_cleanup_failed',
            'documents.provision.identity_mismatch',
            'documents.provision.unsafe_permissions',
        ] as $key) {
            self::assertArrayHasKey($key, $en);
            self::assertArrayHasKey($key, $fr);
            self::assertNotSame('', trim($en[$key]));
            self::assertNotSame('', trim($fr[$key]));
            self::assertSame($en[$key], DocumentStorageSetup::text($key, 'de'));
            self::assertSame($fr[$key], DocumentStorageSetup::text($key, 'fr'));
        }

        // Real write denial on unprivileged POSIX runners. The production
        // provisioner itself also exercises this scenario in Tooling QA.
        if ('Windows' !== PHP_OS_FAMILY) {
            $root = (new DocumentStorageProvisioner())->provision($this->backend)['root'];
            $protected = $root.'/private';
            chmod($protected, 0500);
            clearstatcache(true, $protected);
            $previous = $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? null;
            try {
                if (!is_writable($protected)) {
                    $_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'fr';
                    try {
                        DocumentStorageSetup::prepare($this->backend, '', true);
                        self::fail('Expected volume qualification to refuse publication.');
                    } catch (\InvalidArgumentException $exception) {
                        self::assertSame($fr['documents.provision.probe_failed'], $exception->getMessage());
                        self::assertSame('documents.provision.probe_failed', $exception->getPrevious()?->getMessage());
                    }
                    self::assertFileDoesNotExist($this->backend.'/.env.local');
                    self::assertSame(['.', '..', 'private', 'public', 'system'], scandir($root));
                    foreach (['public', 'private', 'system'] as $space) {
                        self::assertSame(['.', '..'], scandir($root.'/'.$space));
                    }
                }
            } finally {
                chmod($protected, 0700);
                if (null === $previous) {
                    unset($_SERVER['HTTP_ACCEPT_LANGUAGE']);
                } else {
                    $_SERVER['HTTP_ACCEPT_LANGUAGE'] = $previous;
                }
            }
        }
    }

    public function testUnsafePermissionsAreTranslatedWithoutRepairOrEnvironmentPublication(): void
    {
        if (!DocumentStorageSetup::available()) {
            self::assertSame([], DocumentStorageSetup::prepare($this->backend, '', true));
            return;
        }
        if ('Windows' === PHP_OS_FAMILY) {
            // NTFS permission qualification is not a POSIX mode check.
            self::assertTrue(DocumentStorageSetup::available());
            return;
        }

        $root = (new DocumentStorageProvisioner())->provision($this->backend)['root'];
        $protected = $root.'/private';
        $original = fileperms($protected) & 0777;
        file_put_contents($protected.'/keep.txt', 'preserved');
        $previousLanguage = $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? null;
        $key = 'documents.provision.unsafe_permissions';
        try {
            chmod($protected, 0750);
            clearstatcache(true, $protected);
            foreach (['fr' => 'fr', 'en' => 'en', 'de' => 'en'] as $requested => $expected) {
                $_SERVER['HTTP_ACCEPT_LANGUAGE'] = $requested;
                foreach ([false, true] as $production) {
                    try {
                        DocumentStorageSetup::prepare($this->backend, '', $production);
                        self::fail('Unsafe document permissions accepted.');
                    } catch (\InvalidArgumentException $exception) {
                        self::assertSame($key, $exception->getPrevious()?->getMessage());
                        self::assertSame(DocumentStorageSetup::text($key, $expected), $exception->getMessage());
                    }
                    clearstatcache(true, $protected);
                    self::assertSame(0750, fileperms($protected) & 0777);
                    self::assertSame('preserved', file_get_contents($protected.'/keep.txt'));
                    self::assertSame(['.', '..', 'private', 'public', 'system'], scandir($root));
                    self::assertSame(['.', '..', 'keep.txt'], scandir($protected));
                    self::assertSame(['.', '..'], scandir($root.'/public'));
                    self::assertSame(['.', '..'], scandir($root.'/system'));
                    self::assertFileDoesNotExist($this->backend.'/.env.local');
                    self::assertFileDoesNotExist($this->workspace.'/secrets/.env');
                }
            }
        } finally {
            chmod($protected, $original);
            if (null === $previousLanguage) {
                unset($_SERVER['HTTP_ACCEPT_LANGUAGE']);
            } else {
                $_SERVER['HTTP_ACCEPT_LANGUAGE'] = $previousLanguage;
            }
        }

        self::assertSame('', DocumentStorageSetup::prepare($this->backend, '', true)['STORAGE_PUBLIC_URL']);
        self::assertSame('preserved', file_get_contents($protected.'/keep.txt'));
    }

    public function testLocalFinalizationChecksExpectedWriterWithoutChangingStorage(): void
    {
        if (!DocumentStorageSetup::available() || 'Windows' === PHP_OS_FAMILY
            || !method_exists(DocumentStorageProvisioner::class, 'assertExpectedPosixWriter')) {
            self::assertNull(DocumentStorageSetup::localWriterUid());
            return;
        }
        $root = (new DocumentStorageProvisioner())->provision($this->backend)['root'];
        $uid = fileowner($root);
        self::assertIsInt($uid);
        file_put_contents($root.'/private/keep.txt', 'preserved');
        DocumentStorageSetup::assertLocalWriter($this->backend, null);
        if ($uid > 0) {
            DocumentStorageSetup::assertLocalWriter($this->backend, $uid);
        }
        $previous = $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? null;
        try {
            foreach (['fr', 'en', 'de'] as $locale) {
                $_SERVER['HTTP_ACCEPT_LANGUAGE'] = $locale;
                try {
                    DocumentStorageSetup::assertLocalWriter($this->backend, $uid + 1);
                    self::fail('Setup must refuse a distinct unqualified writer.');
                } catch (\InvalidArgumentException $error) {
                    self::assertSame('documents.provision.identity_mismatch', $error->getPrevious()?->getMessage());
                    self::assertSame(DocumentStorageSetup::text('setup.documents.writer_handoff', $locale), $error->getMessage());
                }
            }
        } finally {
            if ($previous === null) {
                unset($_SERVER['HTTP_ACCEPT_LANGUAGE']);
            } else {
                $_SERVER['HTTP_ACCEPT_LANGUAGE'] = $previous;
            }
        }
        self::assertSame('preserved', file_get_contents($root.'/private/keep.txt'));
    }

    public function testQualifiedLocalWriterEnvironmentIsNotAcceptedOutsideTheWizard(): void
    {
        $old = getenv('SYMSVEL_SETUP_DOCUMENT_WRITER_QUALIFIED');
        $oldUid = getenv('SYMSVEL_SETUP_DOCUMENT_WRITER_UID');
        try {
            putenv('SYMSVEL_SETUP_DOCUMENT_WRITER_QUALIFIED=1');
            putenv('SYMSVEL_SETUP_DOCUMENT_WRITER_UID=70');
            self::assertNull(DocumentStorageSetup::qualifiedLocalWriterUid());
        } finally {
            putenv($old === false ? 'SYMSVEL_SETUP_DOCUMENT_WRITER_QUALIFIED' : 'SYMSVEL_SETUP_DOCUMENT_WRITER_QUALIFIED='.$old);
            putenv($oldUid === false ? 'SYMSVEL_SETUP_DOCUMENT_WRITER_UID' : 'SYMSVEL_SETUP_DOCUMENT_WRITER_UID='.$oldUid);
        }
    }

    public function testCiStorageEnvironmentIsOptionalAndIsolated(): void
    {
        require_once dirname(__DIR__).'/Fixtures/Deployment/ci-document-storage.php';
        $env = \App\Tests\Fixtures\Deployment\documentStorageEnvironment($this->backend);
        self::assertFileDoesNotExist($this->backend.'/.env.local');
        if (!DocumentStorageSetup::available()) {
            self::assertSame('', $env);
            self::assertDirectoryDoesNotExist($this->workspace.'/storage');
            return;
        }
        $root = str_replace(DIRECTORY_SEPARATOR, '/', realpath($this->workspace).DIRECTORY_SEPARATOR.'storage');
        self::assertSame("STORAGE_ROOT=".$root."\nSTORAGE_PUBLIC_URL=https://storage.ci.example.test/media\n", $env);
        // The resolver must initialize without project-local origin configuration.
        [, $publicUrl] = explode('STORAGE_PUBLIC_URL=', trim($env), 2);
        self::assertInstanceOf(\SymSvel\Module\Documents\Storage\StorageUrlResolver::class, new \SymSvel\Module\Documents\Storage\StorageUrlResolver($publicUrl));
        foreach (['public', 'private', 'system'] as $space) {
            self::assertDirectoryExists($root.'/'.$space);
        }
    }

    public function testRealToolingProvisioningWhenDocumentsIsInstalled(): void
    {
        if (!DocumentStorageSetup::available()) {
            self::assertSame([], DocumentStorageSetup::prepare($this->backend, '', false));
            self::assertDirectoryDoesNotExist($this->workspace.'/storage');
            return;
        }

        $storage = DocumentStorageSetup::prepare($this->backend, 'https://cdn.example.test/files/', true);
        self::assertSame(str_replace(DIRECTORY_SEPARATOR, '/', realpath($this->workspace).DIRECTORY_SEPARATOR.'storage'), $storage['STORAGE_ROOT']);
        self::assertSame('https://cdn.example.test/files', $storage['STORAGE_PUBLIC_URL']);
        self::assertDirectoryExists($storage['STORAGE_ROOT'].'/public');
        self::assertDirectoryExists($storage['STORAGE_ROOT'].'/private');
        file_put_contents($storage['STORAGE_ROOT'].'/private/keep.txt', 'keep');
        $local = DocumentStorageSetup::prepare($this->backend, '', false);
        self::assertSame('', $local['STORAGE_PUBLIC_URL']);
        self::assertSame('keep', file_get_contents($local['STORAGE_ROOT'].'/private/keep.txt'));
        self::assertSame(['.', '..', 'private', 'public', 'system'], scandir($local['STORAGE_ROOT']));
        self::assertSame(['.', '..', 'keep.txt'], scandir($local['STORAGE_ROOT'].'/private'));
        $this->expectException(\InvalidArgumentException::class);
        DocumentStorageSetup::prepare($this->backend, 'http://cdn.example.test', true);
    }
}
