<?php
declare(strict_types=1);

$backend = realpath($argv[1] ?? '') ?: throw new RuntimeException('Fixture backend required.');
require $backend.'/vendor/autoload.php';
$check = static function (bool $valid, string $message): void {
    if (!$valid) {throw new RuntimeException($message);}
};
$db = \Doctrine\DBAL\DriverManager::getConnection(['driver'=>'pdo_sqlite','path'=>$backend.'/var/deployment.sqlite']);
$version = 'DoctrineMigrations\\Version20261201000001';
$check((int) $db->fetchOne('SELECT COUNT(*) FROM doctrine_migration_versions WHERE version = ?',[$version]) === 1,'Missing or duplicate Doctrine execution');
$check($db->fetchOne('SELECT value FROM retained_data') === 'keep','Existing data lost');
$check($db->createSchemaManager()->tablesExist(['delivered_module']),'Missing module table');
$entries = (new \SymSvel\Tooling\Module\ModuleMigrationRegistry())->read(dirname($backend));
$check($entries === ['production-fixture/Version20261201000001.php'=>[
    'sha256'=>hash_file('sha256',$backend.'/vendor/symsvel-framework/module-production-fixture/Migration/Version20261201000001.php'),
    'doctrine'=>$version,
]],'Incorrect migration receipt');
$backups = glob($backend.'/.symsvel/transactions/.database-*') ?: [];
$check($backups !== [], 'Database checkpoint missing');
$foundBaseline = false;
foreach ($backups as $backup) {
    $check((fileperms($backup) & 0777) === 0600, 'Non-private checkpoint');
    $snapshot = \Doctrine\DBAL\DriverManager::getConnection(['driver'=>'pdo_sqlite','path'=>$backup]);
    if (!$snapshot->createSchemaManager()->tablesExist(['delivered_module']) && $snapshot->fetchOne('SELECT value FROM retained_data') === 'keep') {
        $foundBaseline = true;
    }
    $snapshot->close();
}
$check($foundBaseline,'No pre-migration checkpoint retained');
