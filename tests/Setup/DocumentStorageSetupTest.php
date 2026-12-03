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
        foreach (['documents.provision.probe_failed', 'documents.provision.probe_cleanup_failed'] as $key) {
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
