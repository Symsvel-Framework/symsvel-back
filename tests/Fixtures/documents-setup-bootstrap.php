<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$loader = require $root.'/vendor/autoload.php';
$loader->addPsr4('SymSvel\\Tooling\\', $root.'/.symdocuments-tooling/src', true);
$loader->addPsr4('SymSvel\\Module\\Documents\\', $root.'/.symdocuments-module/back/src', true);
if (!App\Setup\DocumentStorageSetup::available()
    || !method_exists(SymSvel\Tooling\Installation\DocumentStorageProvisioner::class, 'prepareEnvironment')) {
    throw new RuntimeException('Documents and Tooling integration sources not active.');
}
